<?php

namespace WPO\OTD\Services;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Fulfils order lines for other plugins, which reach it through the wpo_otd_* functions. It checks no capability: the
 * caller decides who may fulfil.
 */
final class OrderFulfillmentService {
	private readonly FulfillmentService $fulfillment_service;

	/**
	 * Constructor.
	 *
	 * @param FulfillmentService $fulfillment_service
	 */
	public function __construct( FulfillmentService $fulfillment_service ) {
		$this->fulfillment_service = $fulfillment_service;
	}

	/**
	 * Add fulfilled units to one order line.
	 *
	 * @param int                  $item_id  The order line.
	 * @param int                  $quantity Units to add, at least 1 and at most what is left to fulfil.
	 * @param array<string, mixed> $args     See fulfil_order().
	 *
	 * @return int|WP_Error The line's fulfilled units after adding.
	 */
	public function fulfil_item( int $item_id, int $quantity, array $args = array() ): int|WP_Error {
		$item = $this->find_line( $item_id );

		if ( null === $item ) {
			return $this->invalid_item_error( $item_id );
		}

		$result = $this->fulfil_order( $item->get_order_id(), array( $item_id => $quantity ), $args );

		return is_wp_error( $result ) ? $result : $result[ $item_id ];
	}

	/**
	 * Add fulfilled units to an order's lines. Every quantity is checked before any is saved, so one wrong quantity
	 * saves nothing.
	 *
	 * @param int                  $order_id The order.
	 * @param array<int, int>|null $items    Units to add, keyed by order line. Null for all that is left to fulfil.
	 * @param array<string, mixed> $args     {
	 *     @type string $source Who fulfilled, such as a plugin's name, shown in the order note. Default none.
	 *     @type bool   $note   Whether to add an order note. Default true.
	 * }
	 *
	 * @return array<int, int>|WP_Error Each changed line's fulfilled units after adding, keyed by order line. When the
	 *     database fails midway, the error's data holds the lines saved before it, in the same form, as "fulfilled".
	 */
	public function fulfil_order( int $order_id, ?array $items = null, array $args = array() ): array|WP_Error {
		// An empty list must not mean all that is left, or a caller with nothing picked would fulfil the whole order.
		if ( array() === $items ) {
			return new WP_Error(
				'wpo_otd_no_items',
				__( 'No items to fulfil were given.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				array( 'order_id' => $order_id )
			);
		}

		$added  = array();
		$result = $this->fulfillment_service->with_order_lock(
			$order_id,
			function () use ( $order_id, $items, &$added ) {
				return $this->add_units( $order_id, $items, $added );
			},
			static fn() => new WP_Error(
				'wpo_otd_busy',
				__( 'Another request is changing this order\'s fulfillment. Try again.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				array( 'order_id' => $order_id )
			)
		);

		// Announced once the lock is released, so a slow listener keeps no other request waiting.
		if ( array() !== $added ) {
			$this->announce( $order_id, $added, is_wp_error( $result ) ? $result->get_error_data()['fulfilled'] : $result, $args );
		}

		return $result;
	}

	/**
	 * Check and save the units fulfil_order() adds. The caller holds the order's lock.
	 *
	 * @param int                  $order_id
	 * @param array<int, int>|null $items
	 * @param array<int, int>      $added    Receives the units added, keyed by order line.
	 *
	 * @return array<int, int>|WP_Error See fulfil_order().
	 */
	private function add_units( int $order_id, ?array $items, array &$added ): array|WP_Error {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return new WP_Error(
				'wpo_otd_invalid_order',
				__( 'Order not found.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				array( 'order_id' => $order_id )
			);
		}

		$lines      = $order->get_items();
		$quantities = null === $items ? $this->all_left( $lines ) : $this->checked( $items, $lines );

		if ( is_wp_error( $quantities ) ) {
			return $quantities;
		}

		$fulfilled = array();
		$failed    = null;

		foreach ( $quantities as $item_id => $quantity ) {
			if ( ! $this->add_to_line( $item_id, $quantity ) ) {
				$failed = $item_id;
				break;
			}

			$added[ $item_id ]     = $quantity;
			$fulfilled[ $item_id ] = $this->fulfillment_service->get_fulfilled_quantity( $item_id );
		}

		if ( array() !== $fulfilled ) {
			$this->fulfillment_service->update_order_fulfillment_status_meta( $order_id );
		}

		if ( null !== $failed ) {
			return new WP_Error(
				'wpo_otd_save_failed',
				__( 'Failed to save fulfillment quantity.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				array(
					'item_id'   => $failed,
					'fulfilled' => $fulfilled,
				)
			);
		}

		return $fulfilled;
	}

	/**
	 * All that is left to fulfil of an order's lines.
	 *
	 * @param \WC_Order_Item[] $lines Keyed by ID.
	 *
	 * @return array<int, int> Units, keyed by order line. Lines with nothing left are left out.
	 */
	private function all_left( array $lines ): array {
		return array_filter( array_map( fn( $line ) => $this->left_to_fulfil( $line ), $lines ) );
	}

	/**
	 * Check the units to add against an order's lines.
	 *
	 * @param array<int, int>  $items Units to add, keyed by order line.
	 * @param \WC_Order_Item[] $lines The order's lines, keyed by ID.
	 *
	 * @return array<int, int>|WP_Error The units to add, or what is wrong with the first wrong one.
	 */
	private function checked( array $items, array $lines ): array|WP_Error {
		$quantities = array();

		foreach ( $items as $item_id => $quantity ) {
			$item_id = (int) $item_id;
			$line    = $lines[ $item_id ] ?? null;

			if ( null === $line ) {
				return $this->invalid_item_error( $item_id );
			}

			$quantity = filter_var( $quantity, FILTER_VALIDATE_INT );

			if ( false === $quantity || $quantity < 1 ) {
				return new WP_Error(
					'wpo_otd_invalid_quantity',
					__( 'The quantity to fulfil must be a whole number of at least 1.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
					array( 'item_id' => $item_id )
				);
			}

			$left = $this->left_to_fulfil( $line );

			if ( $quantity > $left ) {
				return new WP_Error(
					'wpo_otd_quantity_exceeds',
					sprintf(
						/* translators: 1: product name, 2: units left to fulfil */
						__( 'Only %2$d of "%1$s" is left to fulfil.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
						$line->get_name(),
						$left
					),
					array(
						'item_id' => $item_id,
						'left'    => $left,
					)
				);
			}

			$quantities[ $item_id ] = $quantity;
		}

		return $quantities;
	}

	/**
	 * Add fulfilled units to a line.
	 *
	 * @param int $item_id
	 * @param int $units
	 *
	 * @return bool Whether they were saved.
	 */
	private function add_to_line( int $item_id, int $units ): bool {
		$entry_id = $this->fulfillment_service->entry_to_edit( $item_id );
		$held     = 0;

		foreach ( $this->fulfillment_service->get_order_item_fulfillment_data( $item_id ) ?? array() as $entry ) {
			if ( $entry->id === $entry_id ) {
				$held = $entry->quantity;
			}
		}

		return null !== $this->fulfillment_service->save_order_item_fulfillment_quantity( $item_id, $held + $units, $entry_id );
	}

	/**
	 * Get how many units of a line are left to fulfil: the most a new entry may hold.
	 *
	 * @param \WC_Order_Item $line
	 *
	 * @return int Never below 0.
	 */
	private function left_to_fulfil( \WC_Order_Item $line ): int {
		return $this->fulfillment_service->most_for_entry( $line, null );
	}

	/**
	 * Note the units added on the order, and tell other plugins.
	 *
	 * @param int                  $order_id
	 * @param array<int, int>      $added     Units added, keyed by order line.
	 * @param array<int, int>      $fulfilled Each line's fulfilled units after adding, keyed by order line.
	 * @param array<string, mixed> $args      See fulfil_order().
	 *
	 * @return void
	 */
	private function announce( int $order_id, array $added, array $fulfilled, array $args ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$source = isset( $args['source'] ) && is_string( $args['source'] ) ? sanitize_text_field( $args['source'] ) : '';

		if ( false !== ( $args['note'] ?? true ) ) {
			$this->add_note( $order, $fulfilled, $source );
		}

		/**
		 * Fires after another plugin added fulfilled units to an order's lines, through wpo_otd_fulfil_item() or
		 * wpo_otd_fulfil_order().
		 *
		 * @param \WC_Order       $order  The order.
		 * @param array<int, int> $added  Units added, keyed by order line.
		 * @param string          $source Who fulfilled, as the caller named it, or empty.
		 */
		do_action( 'wpo_otd_items_fulfilled', $order, $added, $source );
	}

	/**
	 * Get how far an order line is fulfilled.
	 *
	 * @param int $item_id The order line.
	 *
	 * @return array{item_id: int, order_id: int, quantity: int, fulfilled: int, left: int, status: string}|null Null
	 *     when no order line has that ID. The quantity is the units to fulfil, refunded units taken off.
	 */
	public function get_item_fulfillment( int $item_id ): ?array {
		$item = $this->find_line( $item_id );

		if ( null === $item ) {
			return null;
		}

		$quantity  = $this->fulfillment_service->get_quantity_to_fulfil( $item );
		$fulfilled = $this->fulfillment_service->get_fulfilled_quantity( $item );

		return array(
			'item_id'   => $item_id,
			'order_id'  => $item->get_order_id(),
			'quantity'  => $quantity,
			'fulfilled' => $fulfilled,
			'left'      => max( 0, $quantity - $fulfilled ),
			'status'    => $this->fulfillment_service->get_item_fulfillment_status( $fulfilled, $quantity ),
		);
	}

	/**
	 * Get an order's fulfillment status, worked out from its lines.
	 *
	 * @param int $order_id The order.
	 *
	 * @return string|null One of the FulfillmentStatuses values, or null when there is no such order.
	 */
	public function get_order_fulfillment_status( int $order_id ): ?string {
		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order ? $this->fulfillment_service->get_order_fulfillment_status( $order ) : null;
	}

	/**
	 * Get an order line, of an order and not a refund.
	 *
	 * @param int $item_id
	 *
	 * @return \WC_Order_Item_Product|null
	 */
	private function find_line( int $item_id ): ?\WC_Order_Item_Product {
		$item = $item_id > 0 ? \WC_Order_Factory::get_order_item( $item_id ) : false;

		if ( ! $item instanceof \WC_Order_Item_Product || ! $item->get_order() instanceof \WC_Order ) {
			return null;
		}

		return $item;
	}

	/**
	 * The error for an order line that is not found.
	 *
	 * @param int $item_id
	 *
	 * @return WP_Error
	 */
	private function invalid_item_error( int $item_id ): WP_Error {
		return new WP_Error(
			'wpo_otd_invalid_item',
			__( 'Order item not found.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
			array( 'item_id' => $item_id )
		);
	}

	/**
	 * Add one order note for the lines just fulfilled.
	 *
	 * @param \WC_Order       $order
	 * @param array<int, int> $fulfilled Each line's fulfilled units, keyed by order line.
	 * @param string          $source    Who fulfilled, or empty.
	 *
	 * @return void
	 */
	private function add_note( \WC_Order $order, array $fulfilled, string $source ): void {
		$lines = array();

		foreach ( $fulfilled as $item_id => $quantity ) {
			$line    = $order->get_item( $item_id );
			$lines[] = sprintf(
				/* translators: 1: product name, 2: fulfilled quantity, 3: total quantity */
				esc_html__( 'Fulfillment updated for "%1$s": %2$d of %3$d fulfilled.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				$line ? esc_html( $line->get_name() ) : '#' . $item_id,
				$quantity,
				$line ? $this->fulfillment_service->get_quantity_to_fulfil( $line ) : $quantity
			);
		}

		if ( '' !== $source ) {
			$lines[] = sprintf(
				/* translators: %s: who fulfilled, such as a plugin's name */
				esc_html__( 'Fulfilled by %s.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				esc_html( $source )
			);
		}

		$order->add_order_note( implode( "\n", $lines ) );
	}
}
