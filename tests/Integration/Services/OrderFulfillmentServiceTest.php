<?php

namespace WPO\OTD\Tests\Integration\Services;

use WPO\OTD\Core\Lock;
use WPO\OTD\Enums\FulfillmentStatuses;
use WPO\OTD\Services\FulfillmentService;
use WPO\OTD\Services\OrderFulfillmentService;
use WPO\OTD\Tests\IntegrationTestCase;

/**
 * Fulfilling order lines for other plugins, and the wpo_otd_* functions they call.
 */
class OrderFulfillmentServiceTest extends IntegrationTestCase {
	private OrderFulfillmentService $service;
	private FulfillmentService $fulfillments;

	public function set_up() {
		parent::set_up();

		$this->service      = $this->make( OrderFulfillmentService::class );
		$this->fulfillments = $this->make( FulfillmentService::class );
	}

	/** ================================
	 *   fulfil_item()
	 *  ================================ */

	public function test_fulfilling_an_item_adds_to_its_first_entry(): void {
		$order = $this->create_order( array( 5 ) );
		$item  = $this->items( $order )[0];

		$this->assertSame( 2, $this->service->fulfil_item( $item->get_id(), 2 ) );
		$this->assertSame( 5, $this->service->fulfil_item( $item->get_id(), 3 ) );

		$this->assertSame(
			array( array( 'id' => 1, 'quantity' => 5 ) ),
			wc_get_order_item_meta( $item->get_id(), FulfillmentService::FULFILLMENT_DATA_META_KEY, true )
		);
		$this->assertSame( FulfillmentStatuses::FULFILLED, wc_get_order( $order->get_id() )->get_meta( FulfillmentService::ORDER_FULFILLMENT_STATUS_META_KEY ) );
	}

	public function test_units_go_to_the_entry_the_order_screen_shows(): void {
		$item = $this->items( $this->create_order( array( 5 ) ) )[0];
		$this->fulfillments->save_order_item_fulfillment_quantity( $item->get_id(), 1, null );
		$this->fulfillments->save_order_item_fulfillment_quantity( $item->get_id(), 1, 2 );

		$this->assertSame( 4, $this->service->fulfil_item( $item->get_id(), 2 ) );
		$this->assertSame( 'wpo_otd_quantity_exceeds', $this->service->fulfil_item( $item->get_id(), 2 )->get_error_code(), 'Every entry counts.' );

		$this->assertSame(
			array( array( 'id' => 1, 'quantity' => 3 ), array( 'id' => 2, 'quantity' => 1 ) ),
			wc_get_order_item_meta( $item->get_id(), FulfillmentService::FULFILLMENT_DATA_META_KEY, true )
		);
	}

	public function test_fulfilling_more_than_is_left_saves_nothing(): void {
		$item = $this->items( $this->create_order( array( 3 ) ) )[0];
		$this->service->fulfil_item( $item->get_id(), 2 );

		$result = $this->service->fulfil_item( $item->get_id(), 2 );

		$this->assertWPError( $result );
		$this->assertSame( 'wpo_otd_quantity_exceeds', $result->get_error_code() );
		$this->assertSame( 1, $result->get_error_data()['left'] );
		$this->assertSame( 2, $this->fulfillments->get_fulfilled_quantity( $item->get_id() ) );
	}

	public function test_refunded_units_are_not_left_to_fulfil(): void {
		$order = $this->create_order( array( 3 ) );
		$item  = $this->items( $order )[0];
		$this->refund( $order, $item, 1 );

		$this->assertSame( 'wpo_otd_quantity_exceeds', $this->service->fulfil_item( $item->get_id(), 3 )->get_error_code() );
		$this->assertSame( 2, $this->service->fulfil_item( $item->get_id(), 2 ) );
	}

	/**
	 * @dataProvider invalid_quantity_provider
	 */
	public function test_a_quantity_below_one_is_refused( int $quantity ): void {
		$item = $this->items( $this->create_order( array( 3 ) ) )[0];

		$this->assertSame( 'wpo_otd_invalid_quantity', $this->service->fulfil_item( $item->get_id(), $quantity )->get_error_code() );
	}

	public function invalid_quantity_provider(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -1 ),
		);
	}

	public function test_an_unknown_item_is_refused(): void {
		$this->assertSame( 'wpo_otd_invalid_item', $this->service->fulfil_item( 0, 1 )->get_error_code() );
		$this->assertSame( 'wpo_otd_invalid_item', $this->service->fulfil_item( 999999, 1 )->get_error_code() );
	}

	public function test_a_refund_line_is_refused(): void {
		$order  = $this->create_order( array( 3 ) );
		$refund = $this->refund( $order, $this->items( $order )[0], 1 );
		$lines  = $refund->get_items();

		$this->assertSame( 'wpo_otd_invalid_item', $this->service->fulfil_item( reset( $lines )->get_id(), 1 )->get_error_code() );
	}

	/** ================================
	 *   fulfil_order()
	 *  ================================ */

	public function test_fulfilling_an_order_without_items_fulfils_all_that_is_left(): void {
		$order = $this->create_order( array( 2, 3 ) );
		list( $first, $second ) = $this->items( $order );
		$this->service->fulfil_item( $first->get_id(), 1 );

		$this->assertSame(
			array( $first->get_id() => 2, $second->get_id() => 3 ),
			$this->service->fulfil_order( $order->get_id() )
		);
		$this->assertSame( array(), $this->service->fulfil_order( $order->get_id() ) );
	}

	public function test_an_empty_list_fulfils_nothing(): void {
		$order = $this->create_order( array( 2 ) );

		$this->assertSame( 'wpo_otd_no_items', $this->service->fulfil_order( $order->get_id(), array() )->get_error_code() );
		$this->assertSame( 0, $this->fulfillments->get_fulfilled_quantity( $this->items( $order )[0]->get_id() ) );
	}

	public function test_a_failed_save_reports_the_lines_saved_before_it(): void {
		$order = $this->create_order( array( 2, 3 ) );
		list( $first, $second ) = $this->items( $order );
		$added = array();
		add_action(
			'wpo_otd_items_fulfilled',
			static function ( $order, $units ) use ( &$added ) {
				$added[] = $units;
			},
			10,
			2
		);
		add_filter(
			'add_order_item_metadata',
			static fn( $check, $item_id ) => $item_id === $second->get_id() ? false : $check,
			10,
			2
		);

		$result = $this->service->fulfil_order( $order->get_id() );

		$this->assertSame( 'wpo_otd_save_failed', $result->get_error_code() );
		$this->assertSame( array( 'item_id' => $second->get_id(), 'fulfilled' => array( $first->get_id() => 2 ) ), $result->get_error_data() );
		$this->assertSame( array( array( $first->get_id() => 2 ) ), $added );
		$this->assertSame( FulfillmentStatuses::PARTIALLY_FULFILLED, $this->service->get_order_fulfillment_status( $order->get_id() ) );
	}

	public function test_the_action_fires_once_the_lock_is_released(): void {
		$order = $this->create_order( array( 2 ) );
		$other = $this->lock_on_another_connection();
		$free  = null;
		add_action(
			'wpo_otd_items_fulfilled',
			static function ( $order ) use ( $other, &$free ) {
				$free = $other->acquire( 'fulfillment_order_' . $order->get_id(), 0 );
				$other->release( 'fulfillment_order_' . $order->get_id() );
			}
		);

		$this->service->fulfil_order( $order->get_id() );

		$this->assertTrue( $free );
	}

	public function test_one_wrong_line_saves_no_line(): void {
		$order = $this->create_order( array( 2, 3 ) );
		list( $first, $second ) = $this->items( $order );

		$result = $this->service->fulfil_order( $order->get_id(), array( $first->get_id() => 1, $second->get_id() => 4 ) );

		$this->assertSame( 'wpo_otd_quantity_exceeds', $result->get_error_code() );
		$this->assertSame( 0, $this->fulfillments->get_fulfilled_quantity( $first->get_id() ) );
	}

	public function test_a_line_of_another_order_is_refused(): void {
		$order = $this->create_order( array( 2 ) );
		$other = $this->items( $this->create_order( array( 2 ) ) )[0];

		$this->assertSame(
			'wpo_otd_invalid_item',
			$this->service->fulfil_order( $order->get_id(), array( $other->get_id() => 1 ) )->get_error_code()
		);
		$this->assertSame( 0, $this->fulfillments->get_fulfilled_quantity( $other->get_id() ) );
	}

	public function test_an_order_another_request_is_fulfilling_is_refused(): void {
		$order = $this->create_order( array( 2 ) );
		$other = $this->lock_on_another_connection();
		$this->assertTrue( $other->acquire( 'fulfillment_order_' . $order->get_id(), 0 ) );

		try {
			$result = $this->service->fulfil_order( $order->get_id() );
		} finally {
			$other->release( 'fulfillment_order_' . $order->get_id() );
		}

		$this->assertSame( 'wpo_otd_busy', $result->get_error_code() );
		$this->assertSame( 0, $this->fulfillments->get_fulfilled_quantity( $this->items( $order )[0] ) );
	}

	public function test_fulfilling_releases_the_order_lock(): void {
		$order = $this->create_order( array( 2 ) );

		$this->service->fulfil_order( $order->get_id() );

		$other = $this->lock_on_another_connection();
		$this->assertTrue( $other->acquire( 'fulfillment_order_' . $order->get_id(), 0 ) );
		$other->release( 'fulfillment_order_' . $order->get_id() );
	}

	public function test_an_unknown_order_is_refused(): void {
		$this->assertSame( 'wpo_otd_invalid_order', $this->service->fulfil_order( 999999 )->get_error_code() );
	}

	public function test_fulfilling_adds_one_note_naming_the_source_and_fires_an_action(): void {
		$order = $this->create_order( array( 2, 3 ) );
		list( $first, $second ) = $this->items( $order );
		$calls = array();
		add_action(
			'wpo_otd_items_fulfilled',
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
			},
			10,
			3
		);

		$this->service->fulfil_order( $order->get_id(), array( $first->get_id() => 1, $second->get_id() => 3 ), array( 'source' => 'Barcode' ) );

		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertCount( 1, $notes );
		$notes[0]->content = html_entity_decode( $notes[0]->content );
		$this->assertStringContainsString( '"Product 1": 1 of 2 fulfilled.', $notes[0]->content );
		$this->assertStringContainsString( '"Product 2": 3 of 3 fulfilled.', $notes[0]->content );
		$this->assertStringContainsString( 'Fulfilled by Barcode.', $notes[0]->content );

		$this->assertCount( 1, $calls );
		$this->assertSame( $order->get_id(), $calls[0][0]->get_id() );
		$this->assertSame( array( $first->get_id() => 1, $second->get_id() => 3 ), $calls[0][1] );
		$this->assertSame( 'Barcode', $calls[0][2] );
	}

	public function test_the_note_can_be_left_out(): void {
		$order = $this->create_order( array( 2 ) );

		$this->service->fulfil_order( $order->get_id(), null, array( 'note' => false ) );

		$this->assertSame( array(), wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	/** ================================
	 *   Reading
	 *  ================================ */

	public function test_reading_an_item(): void {
		$order = $this->create_order( array( 4 ) );
		$item  = $this->items( $order )[0];
		$this->refund( $order, $item, 1 );
		$this->service->fulfil_item( $item->get_id(), 1 );

		$this->assertSame(
			array(
				'item_id'   => $item->get_id(),
				'order_id'  => $order->get_id(),
				'quantity'  => 3,
				'fulfilled' => 1,
				'left'      => 2,
				'status'    => FulfillmentStatuses::PARTIALLY_FULFILLED,
			),
			$this->service->get_item_fulfillment( $item->get_id() )
		);
		$this->assertNull( $this->service->get_item_fulfillment( 999999 ) );
	}

	public function test_reading_an_order_status(): void {
		$order = $this->create_order( array( 2 ) );

		$this->assertSame( FulfillmentStatuses::NOT_FULFILLED, $this->service->get_order_fulfillment_status( $order->get_id() ) );
		$this->service->fulfil_order( $order->get_id() );
		$this->assertSame( FulfillmentStatuses::FULFILLED, $this->service->get_order_fulfillment_status( $order->get_id() ) );
		$this->assertNull( $this->service->get_order_fulfillment_status( 999999 ) );
	}

	/** ================================
	 *   The wpo_otd_* functions
	 *  ================================ */

	public function test_the_functions_reach_the_service(): void {
		$order = $this->create_order( array( 3 ) );
		$item  = $this->items( $order )[0];

		$this->assertSame( 1, wpo_otd_fulfil_item( $item->get_id(), 1 ) );
		$this->assertSame( array( $item->get_id() => 3 ), wpo_otd_fulfil_order( $order->get_id() ) );
		$this->assertSame( 3, wpo_otd_get_item_fulfillment( $item->get_id() )['fulfilled'] );
		$this->assertSame( FulfillmentStatuses::FULFILLED, wpo_otd_get_order_fulfillment_status( $order->get_id() ) );
	}

	/**
	 * Locks taken on a connection of their own, as another request's would be.
	 *
	 * @return Lock
	 */
	private function lock_on_another_connection(): Lock {
		$connection = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$connection->set_prefix( $GLOBALS['wpdb']->prefix );

		return Lock::on( $connection );
	}

	/**
	 * Get an order's lines, in order.
	 *
	 * @param \WC_Order $order
	 *
	 * @return \WC_Order_Item_Product[]
	 */
	private function items( \WC_Order $order ): array {
		return array_values( $order->get_items() );
	}
}
