<?php

namespace WPO\OTD\Tests\Integration\Services;

use WPO\OTD\Core\Lock;
use WPO\OTD\Enums\FulfillmentStatuses;
use WPO\OTD\Models\Fulfillment;
use WPO\OTD\Services\FulfillmentService;
use WPO\OTD\Tests\IntegrationTestCase;

class FulfillmentServiceTest extends IntegrationTestCase {
	private FulfillmentService $service;

	public function set_up() {
		parent::set_up();

		$this->service = $this->make( FulfillmentService::class );
	}

	/** ================================
	 *   Item data
	 *  ================================ */

	public function test_an_item_without_fulfillments_has_no_data(): void {
		$item = $this->first_item( $this->create_order() );

		$this->assertNull( $this->service->get_order_item_fulfillment_data( $item ) );
		$this->assertNull( $this->service->get_order_item_fulfillment_data( $item->get_id() ) );
	}

	public function test_item_data_can_be_read_by_id_or_by_item(): void {
		$item = $this->first_item( $this->create_order( array( 3 ) ) );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 2, null );

		$by_id   = $this->service->get_order_item_fulfillment_data( $item->get_id() );
		$by_item = $this->service->get_order_item_fulfillment_data( \WC_Order_Factory::get_order_item( $item->get_id() ) );

		$this->assertEquals( array( new Fulfillment( array( 'id' => 1, 'quantity' => 2 ) ) ), $by_id );
		$this->assertEquals( $by_id, $by_item );
	}

	/**
	 * @dataProvider invalid_item_provider
	 */
	public function test_invalid_items_have_no_data( $item ): void {
		$this->assertNull( $this->service->get_order_item_fulfillment_data( $item ) );
	}

	public function invalid_item_provider(): array {
		return array(
			'zero'     => array( 0 ),
			'negative' => array( -3 ),
			'string'   => array( 'abc' ),
			'object'   => array( new \stdClass() ),
		);
	}

	public function test_corrupted_meta_is_ignored(): void {
		$item = $this->first_item( $this->create_order() );
		wc_update_order_item_meta( $item->get_id(), FulfillmentService::FULFILLMENT_DATA_META_KEY, 'not an array' );

		$this->assertNull( $this->service->get_order_item_fulfillment_data( $item->get_id() ) );
	}

	/** ================================
	 *   save_order_item_fulfillment_quantity()
	 *  ================================ */

	public function test_saving_creates_then_updates_one_entry(): void {
		$item  = $this->first_item( $this->create_order( array( 5 ) ) );
		$saved = $this->capture( 'wpo_otd_fulfillment_quantity_saved', 2 );

		$this->assertSame( 1, $this->service->save_order_item_fulfillment_quantity( $item->get_id(), 2, null ) );
		$this->assertSame( 1, $this->service->save_order_item_fulfillment_quantity( $item->get_id(), 4, 1 ) );

		$this->assertSame(
			array( array( 'id' => 1, 'quantity' => 4 ) ),
			wc_get_order_item_meta( $item->get_id(), FulfillmentService::FULFILLMENT_DATA_META_KEY, true )
		);
		$this->assertSame( array( array( $item->get_id(), 2 ), array( $item->get_id(), 4 ) ), $saved() );
	}

	public function test_saving_an_unknown_entry_adds_the_next_id(): void {
		$item = $this->first_item( $this->create_order( array( 5 ) ) );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 1, null );

		$this->assertSame( 2, $this->service->save_order_item_fulfillment_quantity( $item->get_id(), 3, 7 ) );
		$this->assertSame( array( 1, 3 ), array_map( static fn( $f ) => $f->quantity, $this->service->get_order_item_fulfillment_data( $item->get_id() ) ) );
	}

	public function test_saving_the_same_quantity_fires_nothing(): void {
		$item = $this->first_item( $this->create_order( array( 5 ) ) );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 2, null );

		$this->assertSame( 1, $this->service->save_order_item_fulfillment_quantity( $item->get_id(), 2, 1 ) );
		$this->assertSame( 1, did_action( 'wpo_otd_fulfillment_quantity_saved' ) );
	}

	public function test_deleting_item_data(): void {
		$item = $this->first_item( $this->create_order() );

		$this->assertFalse( $this->service->delete_order_item_fulfillment_data( $item->get_id() ), 'Nothing to delete.' );

		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 1, null );

		$this->assertTrue( $this->service->delete_order_item_fulfillment_data( $item->get_id() ) );
		$this->assertNull( $this->service->get_order_item_fulfillment_data( $item->get_id() ) );
		$this->assertSame( 1, did_action( 'wpo_otd_fulfillment_data_deleted' ) );
	}

	/** ================================
	 *   Statuses
	 *  ================================ */

	/**
	 * @dataProvider order_status_provider
	 */
	public function test_order_status_compares_shipped_and_ordered_quantities( array $ordered, array $shipped, string $expected ): void {
		$order = $this->create_order( $ordered );
		$this->ship( $order, $shipped );

		$this->assertSame( $expected, $this->service->get_order_fulfillment_status( wc_get_order( $order->get_id() ) ) );
	}

	public function order_status_provider(): array {
		return array(
			'nothing shipped'               => array( array( 2, 1 ), array(), FulfillmentStatuses::NOT_FULFILLED ),
			'zero shipped'                  => array( array( 2 ), array( 0 ), FulfillmentStatuses::NOT_FULFILLED ),
			'some shipped'                  => array( array( 2, 1 ), array( 1 ), FulfillmentStatuses::PARTIALLY_FULFILLED ),
			'one line complete'             => array( array( 2, 1 ), array( 2 ), FulfillmentStatuses::PARTIALLY_FULFILLED ),
			'everything shipped'            => array( array( 2, 1 ), array( 2, 1 ), FulfillmentStatuses::FULFILLED ),
			'more than ordered'             => array( array( 1 ), array( 3 ), FulfillmentStatuses::FULFILLED ),
			'entries add up'                => array( array( 3 ), array( array( 1, 2 ) ), FulfillmentStatuses::FULFILLED ),
			'entries add up past the order' => array( array( 2, 1 ), array( array( 2, 1 ), 1 ), FulfillmentStatuses::FULFILLED ),
			'a surplus never covers a line' => array( array( 1, 1 ), array( 2 ), FulfillmentStatuses::PARTIALLY_FULFILLED ),
		);
	}

	public function test_an_order_without_items_is_not_fulfilled(): void {
		$this->assertSame( FulfillmentStatuses::NOT_FULFILLED, $this->service->get_order_fulfillment_status( wc_create_order() ) );
	}

	public function test_refunded_units_need_no_fulfilment(): void {
		$order = $this->create_order( array( 3 ) );
		$this->ship( $order, array( 2 ) );
		$this->refund( $order, $this->first_item( $order ), 1 );

		$this->assertSame( FulfillmentStatuses::FULFILLED, $this->service->get_order_fulfillment_status( wc_get_order( $order->get_id() ) ) );
	}

	public function test_a_fully_refunded_line_leaves_the_order_to_its_other_lines(): void {
		$order = $this->create_order( array( 2, 1 ) );
		$items = array_values( $order->get_items() );
		$this->ship( $order, array( 2 ) );
		$this->refund( $order, $items[1], 1 );

		$this->assertSame( FulfillmentStatuses::FULFILLED, $this->service->get_order_fulfillment_status( wc_get_order( $order->get_id() ) ) );
	}

	public function test_an_order_with_nothing_left_to_fulfil_is_not_fulfilled(): void {
		$order = $this->create_order( array( 2, 1 ) );
		$items = array_values( $order->get_items() );
		$this->ship( $order, array( 2 ) );
		$this->refund( $order, $items[0], 2 );
		$this->refund( $order, $items[1], 1 );

		$this->assertSame( FulfillmentStatuses::NOT_FULFILLED, $this->service->get_order_fulfillment_status( wc_get_order( $order->get_id() ) ) );
	}

	public function test_the_quantity_to_fulfil_takes_off_refunded_units(): void {
		$order = $this->create_order( array( 3 ) );
		$item  = $this->first_item( $order );

		$this->assertSame( 3, $this->service->get_quantity_to_fulfil( $item ) );

		$this->refund( $order, $item, 1 );

		$this->assertSame( 2, $this->service->get_quantity_to_fulfil( $item ) );
		$this->assertSame( 4, $this->service->get_quantity_to_fulfil( $item, 5 ), 'A quantity about to be saved.' );
		$this->assertSame( 0, $this->service->get_quantity_to_fulfil( $item, 0 ), 'Never below 0.' );
	}

	public function test_a_refund_and_its_deletion_refresh_the_cached_status(): void {
		$order = $this->create_order( array( 3 ) );
		$item  = $this->first_item( $order );
		$this->ship( $order, array( 2 ) );
		$this->service->update_order_fulfillment_status_meta( $order->get_id() );
		$this->service->register_hooks();

		$refund = $this->refund( $order, $item, 1 );

		$this->assertSame( FulfillmentStatuses::FULFILLED, $this->cached_status( $order->get_id() ) );

		$refund_id = $refund->get_id();
		$refund->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order->get_id() );

		$this->assertSame( FulfillmentStatuses::PARTIALLY_FULFILLED, $this->cached_status( $order->get_id() ) );
	}

	public function test_a_refund_starts_tracking_an_order_with_entries_only(): void {
		$tracked   = $this->create_order( array( 3 ) );
		$untracked = $this->create_order( array( 3 ) );
		$this->ship( $tracked, array( 1 ) );
		$this->service->register_hooks();

		$this->refund( $tracked, $this->first_item( $tracked ), 1 );
		$this->refund( $untracked, $this->first_item( $untracked ), 1 );

		$this->assertSame( FulfillmentStatuses::PARTIALLY_FULFILLED, $this->cached_status( $tracked->get_id() ) );
		$this->assertSame( '', $this->cached_status( $untracked->get_id() ), 'An order nobody fulfils stays out of the lists.' );
	}

	public function test_an_order_with_a_cached_status_but_no_entries_is_refreshed(): void {
		$order = $this->create_order( array( 3 ) );
		$order->update_meta_data( FulfillmentService::ORDER_FULFILLMENT_STATUS_META_KEY, FulfillmentStatuses::FULFILLED );
		$order->save();
		$this->service->register_hooks();

		$this->refund( $order, $this->first_item( $order ), 1 );

		$this->assertSame( FulfillmentStatuses::NOT_FULFILLED, $this->cached_status( $order->get_id() ) );
	}

	public function test_a_refund_gets_no_fulfillment_status(): void {
		$order  = $this->create_order( array( 3 ) );
		$refund = $this->refund( $order, $this->first_item( $order ), 1 );

		$this->assertSame( '', $this->service->update_order_fulfillment_status_meta( $refund->get_id() ), 'By id.' );
		$this->assertSame( '', $this->service->update_order_fulfillment_status_meta( $refund ), 'As an object.' );
		$this->assertSame( '', $this->cached_status( $refund->get_id() ) );
	}

	public function test_a_refund_deleted_through_the_rest_api_refreshes_the_cached_status(): void {
		$order = $this->create_order( array( 3 ) );
		$this->ship( $order, array( 2 ) );
		$this->service->update_order_fulfillment_status_meta( $order->get_id() );
		$this->service->register_hooks();
		$refund = $this->refund( $order, $this->first_item( $order ), 1 );
		$this->assertSame( FulfillmentStatuses::FULFILLED, $this->cached_status( $order->get_id() ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$GLOBALS['wp_rest_server'] = null;

		try {
			$request = new \WP_REST_Request( 'DELETE', "/wc/v3/orders/{$order->get_id()}/refunds/{$refund->get_id()}" );
			$request->set_param( 'force', true );
			$response = rest_do_request( $request );
		} finally {
			$GLOBALS['wp_rest_server'] = null;
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( FulfillmentStatuses::PARTIALLY_FULFILLED, $this->cached_status( $order->get_id() ) );
	}

	public function test_shipping_more_than_ordered_is_logged(): void {
		$order = $this->create_order( array( 2, 1 ) );
		$this->ship( $order, array( array( 2, 1 ), 1 ) );
		$items = array_values( $order->get_items() );
		$logs  = array();
		add_filter(
			'wpo_otd_logging_enabled',
			static function ( $enabled, $level, $text ) use ( &$logs ) {
				$logs[] = array( $level, $text );

				return false;
			},
			10,
			3
		);

		$this->service->get_order_fulfillment_status( wc_get_order( $order->get_id() ) );

		$this->assertSame(
			array( array( 'warning', "Fulfillment quantity (3) exceeds the ordered quantity (2) of item #{$items[0]->get_id()} in order #{$order->get_id()}." ) ),
			$logs
		);
	}

	public function test_the_entry_to_edit_is_the_named_one_or_else_the_first(): void {
		$item = $this->first_item( $this->create_order( array( 5 ) ) );

		$this->assertNull( $this->service->entry_to_edit( $item->get_id() ) );

		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 1, null );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 1, 2 );

		$this->assertSame( 1, $this->service->entry_to_edit( $item->get_id() ) );
		$this->assertSame( 1, $this->service->entry_to_edit( $item->get_id(), 0 ) );
		$this->assertSame( 2, $this->service->entry_to_edit( $item->get_id(), 2 ) );
	}

	public function test_an_entry_may_hold_what_the_other_entries_leave(): void {
		$order = $this->create_order( array( 5 ) );
		$item  = $this->first_item( $order );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 1, null );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 2, 2 );

		$this->assertSame( 3, $this->service->most_for_entry( $item, 1 ) );
		$this->assertSame( 4, $this->service->most_for_entry( $item, 2 ) );
		$this->assertSame( 2, $this->service->most_for_entry( $item, null ) );
		$this->assertSame( 0, $this->service->most_for_entry( $item, 1, 1 ), 'Never below 0, for a quantity about to drop.' );

		$this->refund( $order, $item, 1 );

		$this->assertSame( 1, $this->service->most_for_entry( \WC_Order_Factory::get_order_item( $item->get_id() ), null ) );
	}

	public function test_a_change_under_the_order_lock_holds_it(): void {
		$order = $this->create_order();
		$other = $this->lock_on_another_connection();
		$held  = null;

		$result = $this->service->with_order_lock(
			$order->get_id(),
			static function () use ( $other, $order, &$held ) {
				$held = $other->acquire( 'fulfillment_order_' . $order->get_id(), 0 );

				return 'ran';
			},
			static fn() => 'busy'
		);

		$this->assertSame( 'ran', $result );
		$this->assertFalse( $held );
	}

	public function test_taking_the_order_lock_reads_the_entries_again(): void {
		global $wpdb;

		$order = $this->create_order( array( 5 ) );
		$item  = $this->first_item( $order );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 1, null );
		$this->assertSame( 1, $this->service->get_fulfilled_quantity( $item->get_id() ), 'Cached.' );

		// Another request's save, which this request's cache never saw.
		$wpdb->update(
			$wpdb->prefix . 'woocommerce_order_itemmeta',
			array( 'meta_value' => serialize( array( array( 'id' => 1, 'quantity' => 3 ) ) ) ), // phpcs:ignore
			array( 'order_item_id' => $item->get_id(), 'meta_key' => FulfillmentService::FULFILLMENT_DATA_META_KEY ) // phpcs:ignore
		);

		$read = $this->service->with_order_lock(
			$order->get_id(),
			fn() => $this->service->get_fulfilled_quantity( $item->get_id() ),
			static fn() => null
		);

		$this->assertSame( 3, $read );
	}

	public function test_taking_the_order_lock_reads_the_order_meta_again(): void {
		global $wpdb;

		$order = $this->create_order( array( 2 ) );
		$id    = $order->get_id();
		$this->service->update_order_fulfillment_status_meta( $id );
		$this->assertSame( FulfillmentStatuses::NOT_FULFILLED, $this->cached_status( $id ), 'Cached.' );

		// Another request's save, which this request's cache never saw.
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$this->assertSame(
			1,
			$wpdb->update(
				$hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
				array( 'meta_value' => FulfillmentStatuses::FULFILLED ), // phpcs:ignore
				array( $hpos ? 'order_id' : 'post_id' => $id, 'meta_key' => FulfillmentService::ORDER_FULFILLMENT_STATUS_META_KEY ) // phpcs:ignore
			)
		);

		$this->assertSame(
			FulfillmentStatuses::FULFILLED,
			$this->service->with_order_lock( $id, fn() => $this->cached_status( $id ), static fn() => null )
		);
	}

	public function test_taking_the_order_lock_reads_the_line_quantities_again(): void {
		global $wpdb;

		$order = $this->create_order( array( 5 ) );
		$id    = $order->get_id();
		$item  = $this->first_item( $order );
		$read  = fn() => $this->first_item( wc_get_order( $id ) )->get_quantity();
		$this->assertSame( 5, $read(), 'Cached.' );

		// Another request's save, which this request's cache never saw.
		$wpdb->update(
			$wpdb->prefix . 'woocommerce_order_itemmeta',
			array( 'meta_value' => '2' ), // phpcs:ignore
			array( 'order_item_id' => $item->get_id(), 'meta_key' => '_qty' ) // phpcs:ignore
		);

		$this->assertSame( 2, $this->service->with_order_lock( $id, $read, static fn() => null ) );
	}

	public function test_taking_the_order_lock_reads_the_refunds_again(): void {
		$order = $this->create_order( array( 3 ) );
		$item  = $this->first_item( $order );
		$this->refund( $order, $item, 1 );

		// The list as this request read it before another one made the refund.
		wp_cache_set( \WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'refund_ids' . $order->get_id(), array(), 'orders' );
		$read = fn() => $this->service->get_quantity_to_fulfil( \WC_Order_Factory::get_order_item( $item->get_id() ) );
		$this->assertSame( 3, $read(), 'Cached.' );

		$this->assertSame( 2, $this->service->with_order_lock( $order->get_id(), $read, static fn() => null ) );
	}

	public function test_a_refund_leaves_the_status_while_another_request_holds_the_order_lock(): void {
		$order = $this->create_order( array( 2 ) );
		$item  = $this->first_item( $order );
		$this->service->save_order_item_fulfillment_quantity( $item->get_id(), 1, null );
		$this->service->update_order_fulfillment_status_meta( $order->get_id() );
		$other = $this->lock_on_another_connection();
		$name  = 'fulfillment_order_' . $order->get_id();
		$this->assertTrue( $other->acquire( $name, 0 ) );

		try {
			$this->refund( $order, $item, 1 );
		} finally {
			$other->release( $name );
		}

		$this->assertSame( FulfillmentStatuses::PARTIALLY_FULFILLED, $this->cached_status( $order->get_id() ) );

		$this->service->refresh_order_fulfillment_status( $order->get_id() );

		$this->assertSame( FulfillmentStatuses::FULFILLED, $this->cached_status( $order->get_id() ) );
	}

	public function test_the_fulfilled_quantity_adds_up_every_entry(): void {
		$order = $this->create_order( array( 5, 1 ) );
		$this->ship( $order, array( array( 1, 3 ) ) );
		$items = array_values( wc_get_order( $order->get_id() )->get_items() );

		$this->assertSame( 4, $this->service->get_fulfilled_quantity( $items[0] ) );
		$this->assertSame( 4, $this->service->get_fulfilled_quantity( $items[0]->get_id() ) );
		$this->assertSame( 0, $this->service->get_fulfilled_quantity( $items[1] ), 'No entries.' );
	}

	/**
	 * @dataProvider item_status_provider
	 */
	public function test_item_status( int $fulfilled, int $quantity, string $expected ): void {
		$this->assertSame( $expected, $this->service->get_item_fulfillment_status( $fulfilled, $quantity ) );
	}

	public function item_status_provider(): array {
		return array(
			'nothing'           => array( 0, 3, FulfillmentStatuses::NOT_FULFILLED ),
			'some'              => array( 2, 3, FulfillmentStatuses::PARTIALLY_FULFILLED ),
			'all'               => array( 3, 3, FulfillmentStatuses::FULFILLED ),
			'more than ordered' => array( 4, 3, FulfillmentStatuses::FULFILLED ),
			'nothing to fulfil' => array( 0, 0, FulfillmentStatuses::FULFILLED ),
		);
	}

	public function test_updating_the_status_meta_stores_it_and_reports_changes(): void {
		$order   = $this->create_order( array( 2 ) );
		$changes = $this->capture( 'wpo_otd_order_fulfillment_status_changed', 3 );

		$this->assertSame( FulfillmentStatuses::NOT_FULFILLED, $this->service->update_order_fulfillment_status_meta( $order->get_id() ) );
		$this->assertSame( FulfillmentStatuses::NOT_FULFILLED, $this->service->update_order_fulfillment_status_meta( wc_get_order( $order->get_id() ) ), 'Unchanged.' );

		$this->service->save_order_item_fulfillment_quantity( $this->first_item( $order )->get_id(), 2, null );
		$this->assertSame( FulfillmentStatuses::FULFILLED, $this->service->update_order_fulfillment_status_meta( $order->get_id() ) );

		$this->assertSame( FulfillmentStatuses::FULFILLED, wc_get_order( $order->get_id() )->get_meta( FulfillmentService::ORDER_FULFILLMENT_STATUS_META_KEY ) );
		$this->assertSame(
			array(
				array( FulfillmentStatuses::NOT_FULFILLED, '' ),
				array( FulfillmentStatuses::FULFILLED, FulfillmentStatuses::NOT_FULFILLED ),
			),
			array_map( static fn( $args ) => array( $args[1], $args[2] ), $changes() )
		);
	}

	public function test_updating_the_status_meta_of_a_missing_order(): void {
		$this->assertSame( '', $this->service->update_order_fulfillment_status_meta( 999999 ) );
	}

	/** ================================
	 *   Querying and clearing
	 *  ================================ */

	public function test_orders_are_queried_by_their_cached_status(): void {
		$fulfilled   = $this->order_with_status( array( 1 ), array( 1 ) );
		$partial     = $this->order_with_status( array( 2 ), array( 1 ) );
		$unfulfilled = $this->order_with_status( array( 1 ), array() );
		$this->create_order(); // Never had its status cached.

		$this->assertSame( array( $fulfilled ), $this->order_ids( $this->service->get_orders_by_fulfillment_status( FulfillmentStatuses::FULFILLED )->items() ) );
		$this->assertSame( array( $partial ), $this->order_ids( $this->service->get_orders_by_fulfillment_status( FulfillmentStatuses::PARTIALLY_FULFILLED )->items() ) );
		$this->assertEqualsCanonicalizing(
			array( $fulfilled, $partial, $unfulfilled ),
			$this->order_ids( $this->service->get_orders_by_fulfillment_status()->items() )
		);
	}

	public function test_an_invalid_status_matches_nothing(): void {
		$this->order_with_status( array( 1 ), array( 1 ) );

		$this->assertSame( array(), $this->service->get_orders_by_fulfillment_status( 'shipped' )->items() );
	}

	public function test_orders_can_be_paginated_newest_first(): void {
		$ids = array();
		foreach ( array( '2025-01-01', '2025-02-01', '2025-03-01' ) as $date ) {
			$ids[ $date ] = $this->order_with_status( array( 1 ), array(), $date );
		}

		$page = $this->service->get_orders_by_fulfillment_status( '', array(), 2, 2 );

		$this->assertSame( array( $ids['2025-01-01'] ), $this->order_ids( $page->items() ) );
		$this->assertSame( 3, $page->total() );
		$this->assertSame( 2, $page->current_page() );
		$this->assertSame( 2, $page->last_page() );
	}

	public function test_the_query_can_be_limited_by_age_and_filtered(): void {
		$recent = $this->order_with_status( array( 1 ), array() );
		$this->order_with_status( array( 1 ), array(), '-40 days' );

		add_filter( 'wpo_otd_fulfillment_status_query_days', static fn() => 30 );
		$this->assertSame( array( $recent ), $this->order_ids( $this->service->get_orders_by_fulfillment_status()->items() ) );

		add_filter(
			'wpo_otd_fulfillment_status_query_args',
			static function ( $args, $status ) {
				// Every test order is pending.
				$args['status'] = array( 'wc-completed' );

				return $args;
			},
			10,
			2
		);
		$this->assertSame( array(), $this->service->get_orders_by_fulfillment_status()->items() );
	}

	public function test_clear_all_removes_item_data_and_cached_statuses(): void {
		$first  = $this->order_with_status( array( 2 ), array( 1 ) );
		$second = $this->order_with_status( array( 1 ), array( 1 ) );

		$this->assertSame( 2, $this->service->clear_all() );

		foreach ( array( $first, $second ) as $order_id ) {
			$order = wc_get_order( $order_id );
			$this->assertSame( '', $order->get_meta( FulfillmentService::ORDER_FULFILLMENT_STATUS_META_KEY ) );
			$this->assertNull( $this->service->get_order_item_fulfillment_data( $this->first_item( $order ) ) );
		}

		$this->assertSame( 0, $this->service->clear_all() );
	}

	/**
	 * Create an order, ship quantities per line, and cache its status.
	 *
	 * @param int[]       $ordered
	 * @param int[]       $shipped
	 * @param string|null $created
	 *
	 * @return int The order ID.
	 */
	private function order_with_status( array $ordered, array $shipped, ?string $created = null ): int {
		$order = $this->create_order( $ordered );

		if ( $created ) {
			$order->set_date_created( strtotime( $created ) );
			$order->save();
		}

		$this->ship( $order, $shipped );
		$this->service->update_order_fulfillment_status_meta( $order->get_id() );

		return $order->get_id();
	}

	/**
	 * Save fulfillment entries per line, in line order.
	 *
	 * @param \WC_Abstract_Order $order
	 * @param array<int|int[]>   $shipped One quantity, or a list of quantities saved as separate entries, per line.
	 *
	 * @return void
	 */
	private function ship( \WC_Abstract_Order $order, array $shipped ): void {
		foreach ( array_values( $order->get_items() ) as $index => $item ) {
			foreach ( (array) ( $shipped[ $index ] ?? array() ) as $quantity ) {
				$this->service->save_order_item_fulfillment_quantity( $item->get_id(), $quantity, null );
			}
		}
	}

	/**
	 * Get the fulfillment status cached on an order, read fresh.
	 *
	 * @param int $order_id
	 *
	 * @return string Empty when none is cached.
	 */
	private function cached_status( int $order_id ): string {
		return (string) wc_get_order( $order_id )->get_meta( FulfillmentService::ORDER_FULFILLMENT_STATUS_META_KEY );
	}

	/**
	 * Get the first line item of an order.
	 *
	 * @param \WC_Abstract_Order $order
	 *
	 * @return \WC_Order_Item_Product
	 */
	private function first_item( \WC_Abstract_Order $order ): \WC_Order_Item_Product {
		$items = $order->get_items();

		return reset( $items );
	}

	/**
	 * Get the IDs of a list of orders.
	 *
	 * @param \WC_Abstract_Order[] $orders
	 *
	 * @return int[]
	 */
	private function order_ids( array $orders ): array {
		return array_map( static fn( $order ) => $order->get_id(), $orders );
	}

	/**
	 * Record the arguments of every call to an action.
	 *
	 * @param string $action
	 * @param int    $accepted_args
	 *
	 * @return callable Returns the recorded argument lists.
	 */
	private function capture( string $action, int $accepted_args ): callable {
		$calls = array();

		add_action(
			$action,
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
			},
			10,
			$accepted_args
		);

		return static function () use ( &$calls ) {
			return $calls;
		};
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
}
