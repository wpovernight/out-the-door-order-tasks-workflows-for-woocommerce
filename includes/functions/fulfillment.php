<?php
/**
 * Functions other plugins may call to fulfil order lines, such as a picking or barcode plugin once an order is
 * picked. They work once WooCommerce can load orders, so call them on init or later. Check first that they exist,
 * so your plugin keeps working without Out the Door:
 *
 *     if ( function_exists( 'wpo_otd_fulfil_item' ) ) {
 *         $result = wpo_otd_fulfil_item( $item_id, 1, array( 'source' => 'My Plugin' ) );
 *     }
 *
 * They check no capability: check that the current user may fulfil before calling them.
 */

use WPO\OTD\Services\OrderFulfillmentService;

defined( 'ABSPATH' ) || exit;

/**
 * Add fulfilled units to one order line.
 *
 * @param int                  $item_id  The order line.
 * @param int                  $quantity Units to add, at least 1 and at most what is left to fulfil.
 * @param array<string, mixed> $args     {
 *     @type string $source Who fulfilled, such as your plugin's name, shown in the order note. Default none.
 *     @type bool   $note   Whether to add an order note. Default true.
 * }
 *
 * @return int|WP_Error The line's fulfilled units after adding. Error codes: wpo_otd_invalid_item,
 *     wpo_otd_invalid_quantity, wpo_otd_quantity_exceeds (its data holds the units left), wpo_otd_busy (another
 *     request is changing the order's fulfillment), wpo_otd_save_failed and wpo_otd_not_ready.
 */
function wpo_otd_fulfil_item( int $item_id, int $quantity, array $args = array() ): int|WP_Error {
	$service = WPO_OTD()->service( OrderFulfillmentService::class );

	return $service ? $service->fulfil_item( $item_id, $quantity, $args ) : wpo_otd_not_ready_error();
}

/**
 * Add fulfilled units to an order's lines. Every quantity is checked before any is saved, so one wrong quantity
 * saves nothing.
 *
 * @param int                  $order_id The order.
 * @param array<int, int>|null $items    Units to add, keyed by order line ID. Null for all that is left to fulfil. An
 *     empty array is an error, so a call with nothing picked never fulfils the whole order.
 * @param array<string, mixed> $args     See wpo_otd_fulfil_item().
 *
 * @return array<int, int>|WP_Error Each changed line's fulfilled units after adding, keyed by order line ID. Error
 *     codes: those of wpo_otd_fulfil_item(), wpo_otd_invalid_order and wpo_otd_no_items. After wpo_otd_save_failed,
 *     the lines saved before the failure stay saved: the error's data lists them as "fulfilled", in the form this
 *     function returns, so do not send them again.
 */
function wpo_otd_fulfil_order( int $order_id, ?array $items = null, array $args = array() ): array|WP_Error {
	$service = WPO_OTD()->service( OrderFulfillmentService::class );

	return $service ? $service->fulfil_order( $order_id, $items, $args ) : wpo_otd_not_ready_error();
}

/**
 * Get how far an order line is fulfilled.
 *
 * @param int $item_id The order line.
 *
 * @return array{item_id: int, order_id: int, quantity: int, fulfilled: int, left: int, status: string}|null Null
 *     when no order line has that ID, or before Out the Door has loaded. The quantity is the units to fulfil,
 *     refunded units taken off. The status is not-fulfilled, partially-fulfilled or fulfilled.
 */
function wpo_otd_get_item_fulfillment( int $item_id ): ?array {
	return WPO_OTD()->service( OrderFulfillmentService::class )?->get_item_fulfillment( $item_id );
}

/**
 * Get an order's fulfillment status.
 *
 * @param int $order_id The order.
 *
 * @return string|null not-fulfilled, partially-fulfilled or fulfilled. Null when there is no such order, or before
 *     Out the Door has loaded.
 */
function wpo_otd_get_order_fulfillment_status( int $order_id ): ?string {
	return WPO_OTD()->service( OrderFulfillmentService::class )?->get_order_fulfillment_status( $order_id );
}

/**
 * The error the fulfil functions return before Out the Door has loaded.
 *
 * @internal
 *
 * @return WP_Error
 */
function wpo_otd_not_ready_error(): WP_Error {
	return new WP_Error(
		'wpo_otd_not_ready',
		__( 'Out the Door has not loaded yet.', 'out-the-door-order-tasks-workflows-for-woocommerce' )
	);
}
