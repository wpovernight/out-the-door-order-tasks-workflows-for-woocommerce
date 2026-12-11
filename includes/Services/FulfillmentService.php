<?php

namespace WPO\OTD\Services;

use Automattic\WooCommerce\Caches\OrderCache;
use WPO\OTD\Core\Lock;
use WPO\OTD\Core\Logger;
use WPO\OTD\Enums\FulfillmentStatuses;
use WPO\OTD\Models\Fulfillment;
use WPO\OTD\Utilities\Paginator;

defined( 'ABSPATH' ) || exit;

final class FulfillmentService {
	public const FULFILLMENT_DATA_META_KEY         = '_wpo_otd_fulfillment_data';
	public const ORDER_FULFILLMENT_STATUS_META_KEY = '_wpo_otd_fulfillment_status';

	private readonly Lock $lock;

	/**
	 * Constructor.
	 *
	 * @param Lock $lock
	 */
	public function __construct( Lock $lock ) {
		$this->lock = $lock;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		// Refunded units need no fulfilment, so a refund can change an order's status.
		add_action( 'woocommerce_order_refunded', array( $this, 'refresh_after_refund' ) );
		add_action( 'woocommerce_refund_deleted', array( $this, 'refresh_after_refund_deleted' ), 10, 2 );
		// Deleting a refund through the REST API does not fire woocommerce_refund_deleted.
		add_action( 'woocommerce_rest_delete_shop_order_refund_object', array( $this, 'refresh_after_rest_refund_deletion' ) );
	}

	/**
	 * Recalculate the cached status of a tracked order after a refund.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	public function refresh_after_refund( int $order_id ): void {
		$this->refresh_tracked_order( $order_id );
	}

	/**
	 * Recalculate the cached status of a tracked order after one of its refunds was deleted.
	 *
	 * @param int $refund_id
	 * @param int $order_id
	 *
	 * @return void
	 */
	public function refresh_after_refund_deleted( int $refund_id, int $order_id ): void {
		$this->refresh_tracked_order( $order_id );
	}

	/**
	 * Recalculate the cached status of a tracked order after the REST API deleted one of its refunds.
	 *
	 * @param mixed $refund The deleted refund, which still knows its order.
	 *
	 * @return void
	 */
	public function refresh_after_rest_refund_deletion( mixed $refund ): void {
		if ( $refund instanceof \WC_Order_Refund ) {
			$this->refresh_tracked_order( $refund->get_parent_id() );
		}
	}

	/**
	 * Get fulfillment data for an order item.
	 *
	 * @param int|\WC_Order_Item $item
	 *
	 * @return Fulfillment[]|null
	 */
	public function get_order_item_fulfillment_data( $item ): ?array {
		if ( is_numeric( $item ) ) {
			if ( (int) $item <= 0 ) {
				return null;
			}

			$fulfillment_meta = wc_get_order_item_meta( intval( $item ), self::FULFILLMENT_DATA_META_KEY, true );
		} elseif ( $item instanceof \WC_Order_Item ) {
			$fulfillment_meta = $item->get_meta( self::FULFILLMENT_DATA_META_KEY, true );
		} else {
			return null;
		}

		if ( empty( $fulfillment_meta ) || ! is_array( $fulfillment_meta ) ) {
			return null;
		}

		return array_map( fn( $data ) => new Fulfillment( $data ), $fulfillment_meta );
	}

	/**
	 * Get fulfillment status for an order: fulfilled when every item is, not fulfilled when no item is fulfilled at
	 * all, partially fulfilled otherwise. Each item is measured against its quantity to fulfil, refunds taken off. An
	 * item with nothing to fulfil is left out, and an order none of whose items has anything to fulfil is not
	 * fulfilled, as an order without items is.
	 *
	 * @param \WC_Abstract_Order $order
	 *
	 * @return string
	 */
	public function get_order_fulfillment_status( \WC_Abstract_Order $order ): string {
		$statuses = array();

		foreach ( $order->get_items() as $item ) {
			$ordered   = (int) $item->get_quantity();
			$quantity  = $this->get_quantity_to_fulfil( $item );
			$fulfilled = $this->get_fulfilled_quantity( $item );

			if ( $fulfilled > $ordered ) {
				Logger::warning(
					sprintf(
						'Fulfillment quantity (%d) exceeds the ordered quantity (%d) of item #%d in order #%d.',
						$fulfilled,
						$ordered,
						$item->get_id(),
						$order->get_id()
					)
				);
			}

			if ( $quantity > 0 ) {
				$statuses[ $this->get_item_fulfillment_status( $fulfilled, $quantity ) ] = true;
			}
		}

		$statuses = array_keys( $statuses );

		if ( array() === $statuses || array( FulfillmentStatuses::NOT_FULFILLED ) === $statuses ) {
			return FulfillmentStatuses::NOT_FULFILLED;
		}

		return array( FulfillmentStatuses::FULFILLED ) === $statuses
			? FulfillmentStatuses::FULFILLED
			: FulfillmentStatuses::PARTIALLY_FULFILLED;
	}

	/**
	 * Get how many units of an order item are to be fulfilled: its quantity less the refunded units, never below 0.
	 *
	 * @param \WC_Order_Item $item
	 * @param int|null       $quantity The item's quantity, when it is about to change; default the saved one.
	 *
	 * @return int
	 */
	public function get_quantity_to_fulfil( \WC_Order_Item $item, ?int $quantity = null ): int {
		$quantity ??= (int) $item->get_quantity();
		$order      = $item->get_order();

		// WooCommerce reports refunded units as a negative number.
		if ( $order instanceof \WC_Abstract_Order ) {
			$quantity += (int) $order->get_qty_refunded_for_item( $item->get_id() );
		}

		return max( 0, $quantity );
	}

	/**
	 * Get how many units of an order item are fulfilled, summed across all its fulfillment entries.
	 *
	 * @param int|\WC_Order_Item $item Order item or its ID.
	 *
	 * @return int
	 */
	public function get_fulfilled_quantity( int|\WC_Order_Item $item ): int {
		$fulfilled = 0;

		foreach ( $this->get_order_item_fulfillment_data( $item ) ?? array() as $fulfillment ) {
			$fulfilled += (int) $fulfillment->quantity;
		}

		return $fulfilled;
	}

	/**
	 * Get the entry a change to a line goes to: the one named, or else the line's first. The order screen shows one
	 * entry per line, so a page opened before the line had an entry updates that entry instead of adding a second one.
	 *
	 * @param int      $item_id
	 * @param int|null $fulfillment_id 0 or null when no entry is named.
	 *
	 * @return int|null Null when the line has no entry yet, so saving adds one.
	 */
	public function entry_to_edit( int $item_id, ?int $fulfillment_id = null ): ?int {
		if ( $fulfillment_id > 0 ) {
			return $fulfillment_id;
		}

		$entries = $this->get_order_item_fulfillment_data( $item_id );

		return $entries ? $entries[0]->id : null;
	}

	/**
	 * Get the most units one entry of a line may hold: the line's quantity to fulfil less what its other entries hold.
	 *
	 * @param \WC_Order_Item $item
	 * @param int|null       $fulfillment_id The entry, or null for a new one.
	 * @param int|null       $quantity       The line's quantity, when it is about to change; default the saved one.
	 *
	 * @return int Never below 0.
	 */
	public function most_for_entry( \WC_Order_Item $item, ?int $fulfillment_id, ?int $quantity = null ): int {
		$others = 0;

		foreach ( $this->get_order_item_fulfillment_data( $item->get_id() ) ?? array() as $entry ) {
			if ( $entry->id !== $fulfillment_id ) {
				$others += $entry->quantity;
			}
		}

		return max( 0, $this->get_quantity_to_fulfil( $item, $quantity ) - $others );
	}

	/**
	 * Take the lock that keeps two requests from changing an order's fulfillments at once. Each save reads a line's
	 * entries and writes them back, so two requests at once could lose units or go past the quantity they checked.
	 * Once taken, what this request cached of the order is dropped, as another request may have changed it meanwhile:
	 * read the order and its lines again after taking it.
	 *
	 * For a change that ends in another hook than it starts in. Others use with_order_lock().
	 *
	 * @param int $order_id
	 *
	 * @return bool|null True when taken, false when another request still held it after the timeout, null when the
	 *                   database refused it: go ahead without it then, see Lock::run().
	 */
	public function acquire_order_lock( int $order_id ): ?bool {
		$locked = $this->lock->acquire( $this->order_lock_name( $order_id ) );

		if ( null === $locked ) {
			Logger::warning( "Order {$order_id}'s fulfillments change without its lock, which the database refused." );
		}

		if ( false !== $locked ) {
			$this->forget_cached_lines( $order_id );
		}

		return $locked;
	}

	/**
	 * Release the lock acquire_order_lock() took.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	public function release_order_lock( int $order_id ): void {
		$this->lock->release( $this->order_lock_name( $order_id ) );
	}

	/**
	 * Run a change to an order's fulfillments while holding the order's lock, see acquire_order_lock().
	 *
	 * @template T
	 * @param int           $order_id
	 * @param callable(): T $callback  The change, which reads the order and checks the quantities once it holds the lock.
	 * @param callable(): T $when_busy Run instead when another request still holds the lock after the timeout.
	 *
	 * @return T
	 */
	public function with_order_lock( int $order_id, callable $callback, callable $when_busy ): mixed {
		return $this->lock->run(
			$this->order_lock_name( $order_id ),
			function () use ( $order_id, $callback ) {
				$this->forget_cached_lines( $order_id );

				return $callback();
			},
			$when_busy
		);
	}

	/**
	 * Recalculate an order's cached status while holding the order's lock: without it, the status worked out here could
	 * overwrite a newer one another request saves meanwhile. When another request keeps the lock, the status stays as
	 * it is.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	public function refresh_order_fulfillment_status( int $order_id ): void {
		$this->with_order_lock(
			$order_id,
			fn() => $this->update_order_fulfillment_status_meta( $order_id ),
			fn() => $this->log_stale_status( $order_id )
		);
	}

	/**
	 * Log that an order's cached status was not recalculated.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	private function log_stale_status( int $order_id ): void {
		Logger::warning( "The fulfillment status of order {$order_id} was not refreshed: another request held the order's lock." );
	}

	/**
	 * The name of an order's fulfillment lock.
	 *
	 * @param int $order_id
	 *
	 * @return string
	 */
	private function order_lock_name( int $order_id ): string {
		return "fulfillment_order_{$order_id}";
	}

	/**
	 * Drop what this request cached of an order and its lines, so they are read again from the database.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	private function forget_cached_lines( int $order_id ): void {
		$this->forget_cached_order( $order_id );

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Abstract_Order ) {
			return;
		}

		foreach ( array_keys( $order->get_items() ) as $item_id ) {
			wp_cache_delete( 'item-' . $item_id, 'order-items' );
			wp_cache_delete( $item_id, 'order_item_meta' );
			\WC_Cache_Helper::invalidate_cache_group( 'object_' . $item_id );
		}

		wp_cache_delete( 'order-items-' . $order_id, 'orders' );

		// Reading the order above may have cached it again, with its old lines.
		$this->forget_cached_order( $order_id );
	}

	/**
	 * Drop what this request cached of an order itself, its lines aside.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	private function forget_cached_order( int $order_id ): void {
		wp_cache_delete( \WC_Order::generate_meta_cache_key( $order_id, 'orders' ), 'orders' );
		wp_cache_delete( \WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'refund_ids' . $order_id, 'orders' );

		$store = \WC_Data_Store::load( 'order' );
		if ( $store->has_callable( 'clear_cached_data' ) ) {
			$store->clear_cached_data( array( $order_id ) );
		}

		if ( class_exists( OrderCache::class ) ) {
			wc_get_container()->get( OrderCache::class )->remove( $order_id );
		}
	}

	/**
	 * Get the fulfillment status of an order item: fulfilled once the fulfilled quantity reaches the item's quantity,
	 * going past it included.
	 *
	 * @param int $fulfilled_quantity Units fulfilled, summed across the item's entries.
	 * @param int $quantity           Units to fulfil.
	 *
	 * @return string
	 */
	public function get_item_fulfillment_status( int $fulfilled_quantity, int $quantity ): string {
		if ( $fulfilled_quantity >= $quantity ) {
			return FulfillmentStatuses::FULFILLED;
		}

		return $fulfilled_quantity > 0 ? FulfillmentStatuses::PARTIALLY_FULFILLED : FulfillmentStatuses::NOT_FULFILLED;
	}

	/**
	 * Save fulfillment quantity for an order item. The caller checks the quantity, and holds the order's lock, see
	 * with_order_lock().
	 *
	 * @param int      $item_id
	 * @param int      $quantity
	 * @param int|null $fulfillment_id
	 *
	 * @return int|null The id of the saved fulfillment entry, or null on failure.
	 */
	public function save_order_item_fulfillment_quantity( int $item_id, int $quantity, ?int $fulfillment_id ): ?int {
		$fulfillment_data = $this->get_order_item_fulfillment_data( $item_id ) ?? array();

		$saved_id = null;
		foreach ( $fulfillment_data as $index => $fulfillment ) {
			if ( $fulfillment->id === $fulfillment_id ) {
				$fulfillment->quantity      = $quantity;
				$fulfillment_data[ $index ] = $fulfillment;
				$saved_id                   = $fulfillment->id;
				break;
			}
		}

		// If not updated, create a new fulfillment entry.
		if ( null === $saved_id ) {
			// Find the next available ID.
			$new_id = empty( $fulfillment_data )
				? 1
				: max( array_map( fn( $f ) => $f->id, $fulfillment_data ) ) + 1;

			$new_fulfillment    = new Fulfillment(
				array(
					'id'       => $new_id,
					'quantity' => $quantity,
				)
			);
			$fulfillment_data[] = $new_fulfillment;
			$saved_id           = $new_id;
		}

		$fulfillment_data_array = array_map( fn( $f ) => $f->to_array(), $fulfillment_data );

		$existing = wc_get_order_item_meta( $item_id, self::FULFILLMENT_DATA_META_KEY, true );
		if ( $existing === $fulfillment_data_array ) {
			return $saved_id;
		}

		$result = (bool) wc_update_order_item_meta( $item_id, self::FULFILLMENT_DATA_META_KEY, $fulfillment_data_array );

		if ( $result ) {
			// Order item objects cache their meta apart from the meta table's cache, which the update cleared.
			\WC_Cache_Helper::invalidate_cache_group( 'object_' . $item_id );

			/**
			 * Fires after a fulfillment quantity has been saved for an order item.
			 *
			 * @param int $item_id  The order item ID.
			 * @param int $quantity The fulfillment quantity that was saved.
			 */
			do_action( 'wpo_otd_fulfillment_quantity_saved', $item_id, $quantity );
		}

		return $result ? $saved_id : null;
	}

	/**
	 * Delete fulfillment data for an order item.
	 *
	 * @param int $item_id
	 *
	 * @return bool
	 */
	public function delete_order_item_fulfillment_data( int $item_id ): bool {
		$result = wc_delete_order_item_meta( $item_id, self::FULFILLMENT_DATA_META_KEY );

		if ( $result ) {
			/**
			 * Fires after fulfillment data has been deleted for an order item.
			 *
			 * @param int $item_id The order item ID.
			 */
			do_action( 'wpo_otd_fulfillment_data_deleted', $item_id );
		}

		return $result;
	}

	/**
	 * Recalculate and persist the order-level fulfillment status as order meta.
	 *
	 * This is a denormalized cache that enables efficient queries.
	 *
	 * The caller holds the order's lock, see with_order_lock(). refresh_order_fulfillment_status() takes it.
	 *
	 * @param \WC_Abstract_Order|int $order Order object or order ID. Given an ID, the order is read again, not taken
	 *                                      from WooCommerce's caches, which may predate a save.
	 *
	 * @return string The computed fulfillment status, or empty string on failure or for a refund.
	 */
	public function update_order_fulfillment_status_meta( $order ): string {
		if ( ! $order instanceof \WC_Abstract_Order ) {
			$this->forget_cached_order( (int) $order );
			$order = wc_get_order( $order );
		}

		// A refund is no order: its lines are refunded units, with nothing to fulfil.
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}

		$old_status = $order->get_meta( self::ORDER_FULFILLMENT_STATUS_META_KEY );
		$status     = $this->get_order_fulfillment_status( $order );

		$order->update_meta_data( self::ORDER_FULFILLMENT_STATUS_META_KEY, $status );
		$order->save_meta_data();

		if ( $status !== $old_status ) {
			/**
			 * Fires after the order-level fulfillment status has changed.
			 *
			 * @param \WC_Abstract_Order $order      The order whose status changed.
			 * @param string             $status     The new fulfillment status.
			 * @param string             $old_status The previous fulfillment status.
			 */
			do_action( 'wpo_otd_order_fulfillment_status_changed', $order, $status, $old_status );
		}

		return $status;
	}

	/**
	 * Recalculate an order's cached status, when it has one or any of its items has fulfillment entries. Other orders
	 * stay out of the fulfillment lists.
	 *
	 * @param int $order_id
	 *
	 * @return void
	 */
	private function refresh_tracked_order( int $order_id ): void {
		$this->with_order_lock(
			$order_id,
			function () use ( $order_id ) {
				$order = wc_get_order( $order_id );

				if ( ! $order instanceof \WC_Abstract_Order ) {
					return;
				}

				if ( '' === $order->get_meta( self::ORDER_FULFILLMENT_STATUS_META_KEY ) && ! $this->has_fulfillment_entries( $order ) ) {
					return;
				}

				$this->update_order_fulfillment_status_meta( $order );
			},
			fn() => $this->log_stale_status( $order_id )
		);
	}

	/**
	 * Whether any item of an order has fulfillment entries.
	 *
	 * @param \WC_Abstract_Order $order
	 *
	 * @return bool
	 */
	private function has_fulfillment_entries( \WC_Abstract_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( null !== $this->get_order_item_fulfillment_data( $item ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove all fulfillment data: per-item data meta and the order-level status meta.
	 *
	 * @return int Number of orders cleared.
	 */
	public function clear_all(): int {
		$orders = $this->get_orders_by_fulfillment_status()->items();
		$count  = 0;

		foreach ( $orders as $order ) {
			$order_id = $order->get_id();

			$count += $this->with_order_lock(
				$order_id,
				fn() => $this->clear_order( $order_id ),
				static function () use ( $order_id ): int {
					Logger::warning( "The fulfillment data of order {$order_id} was not cleared: another request held the order's lock." );

					return 0;
				}
			);
		}

		return $count;
	}

	/**
	 * Remove an order's fulfillment data. The caller holds the order's lock.
	 *
	 * @param int $order_id
	 *
	 * @return int 1, or 0 when the order is gone.
	 */
	private function clear_order( int $order_id ): int {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Abstract_Order ) {
			return 0;
		}

		foreach ( $order->get_items() as $item ) {
			$this->delete_order_item_fulfillment_data( $item->get_id() );
		}

		$order->delete_meta_data( self::ORDER_FULFILLMENT_STATUS_META_KEY );
		$order->save();

		return 1;
	}

	/**
	 * Query orders by their cached fulfillment status.
	 *
	 * @param string   $status   One of FulfillmentStatuses constants, or empty for all.
	 * @param array    $args     Additional wc_get_orders() arguments.
	 * @param int|null $page     Page number (1-based), or null for the full list.
	 * @param int|null $per_page Orders per page (required when $page is provided).
	 *
	 * @return Paginator
	 */
	public function get_orders_by_fulfillment_status(
		string $status = '',
		array $args = array(),
		?int $page = null,
		?int $per_page = null
	): Paginator {
		if ( ! empty( $status ) && ! FulfillmentStatuses::is_valid( $status ) ) {
			return Paginator::full( array() );
		}

		$query_args = $this->build_status_query_args( $status, $args );

		// No pagination requested: return the full list as a single page.
		if ( null === $page ) {
			return Paginator::full( wc_get_orders( $query_args ) );
		}

		$page     = max( 1, $page );
		$per_page = max( 1, (int) $per_page );

		$query_args = array_merge(
			$query_args,
			array(
				'paginate' => true,
				'limit'    => $per_page,
				'paged'    => $page,
				'orderby'  => 'date',
				'order'    => 'DESC',
			)
		);

		$result = wc_get_orders( $query_args );

		return new Paginator( $result->orders, (int) $result->total, $per_page, $page );
	}

	/**
	 * Build the shared wc_get_orders() arguments for fulfillment-status queries.
	 *
	 * @param string $status One of FulfillmentStatuses constants, or empty for all.
	 * @param array  $args   Additional wc_get_orders() arguments.
	 *
	 * @return array<string,mixed>
	 */
	private function build_status_query_args( string $status, array $args ): array {
		/**
		 * Filter the number of days to look back when querying orders by fulfillment status. The value is cast to a
		 * whole number, and 0 or less sets no limit.
		 *
		 * @param int $days Number of days. Default 0 (no date limit).
		 */
		$days = (int) apply_filters( 'wpo_otd_fulfillment_status_query_days', 0 );

		$defaults = array(
			'meta_key' => self::ORDER_FULFILLMENT_STATUS_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'limit'    => -1,
			'status'   => 'any',
		);

		if ( ! empty( $status ) ) {
			$defaults['meta_value'] = $status; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		} else {
			$defaults['meta_compare'] = 'EXISTS'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}

		if ( $days > 0 ) {
			$defaults['date_created'] = '>' . gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );
		}

		/**
		 * Filter the wc_get_orders() arguments for fulfillment status queries.
		 *
		 * @param array  $query_args The merged query arguments.
		 * @param string $status     The fulfillment status being queried (empty = all).
		 */
		return apply_filters( 'wpo_otd_fulfillment_status_query_args', wp_parse_args( $args, $defaults ), $status );
	}
}
