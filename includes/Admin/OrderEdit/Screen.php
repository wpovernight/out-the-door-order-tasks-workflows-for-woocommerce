<?php

namespace WPO\OTD\Admin\OrderEdit;

defined( 'ABSPATH' ) || exit;

use WPO\OTD\Admin\Assets;
use WPO\OTD\Admin\OrderManager\Screen as OrderManagerScreen;
use WPO\OTD\Core\Logger;
use WPO\OTD\Enums\FulfillmentStatuses;
use WPO\OTD\Services\FulfillmentService;
use WPO\OTD\Services\TaskStatusRoleService;

final class Screen {
	private readonly FulfillmentService $fulfillment_service;
	private readonly TaskStatusRoleService $task_status_role_service;

	/**
	 * The orders whose fulfillment lock a save of the order items form holds, keyed by order ID.
	 *
	 * @var array<int, true>
	 */
	private array $held_order_locks = array();

	/**
	 * The order of each line being deleted, and whether the deletion holds its fulfillment lock, keyed by line ID: once
	 * deleted, a line no longer tells its order.
	 *
	 * @var array<int, array{order_id: int, locked: bool}>
	 */
	private array $deleted_items = array();

	/**
	 * Constructor
	 *
	 * @param FulfillmentService    $fulfillment_service
	 * @param TaskStatusRoleService $task_status_role_service
	 */
	public function __construct(
		FulfillmentService $fulfillment_service,
		TaskStatusRoleService $task_status_role_service
	) {
		$this->fulfillment_service      = $fulfillment_service;
		$this->task_status_role_service = $task_status_role_service;
	}

	/**
	 * Hook the meta box, the order items table's fulfillment column and its saves, the fulfillment cleanup when an
	 * item is deleted, and the screen's assets.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 10, 2 );
		add_action( 'woocommerce_admin_order_item_headers', array( $this, 'order_items_headers' ) );
		add_action( 'woocommerce_admin_order_item_values', array( $this, 'order_items_values' ), 10, 3 );
		add_action( 'woocommerce_before_save_order_items', array( $this, 'save_posted_fulfillment_quantities' ), 10, 2 );
		add_action( 'woocommerce_saved_order_items', array( $this, 'refresh_order_fulfillment_status' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'on_delete_order_item' ) );
		add_action( 'woocommerce_delete_order_item', array( $this, 'on_deleted_order_item' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'wp_ajax_wpo_otd_save_fulfillment', array( $this, 'ajax_save_fulfillment' ) );
	}

	/**
	 * The order edit screen's ID, which WooCommerce's orders list shares.
	 *
	 * @return string
	 */
	private static function order_screen_id(): string {
		return is_callable( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	}

	/**
	 * Add meta box to the order edit screen.
	 *
	 * @param string $post_type
	 * @param \WP_Post|\Automattic\WooCommerce\Admin\Overrides\Order $post
	 *
	 * @return void
	 */
	public function add_meta_box( string $post_type, object $post ): void {
		$screen_id = self::order_screen_id();

		if ( $screen_id !== $post_type ) {
			return;
		}

		add_meta_box(
			'wpo-otd-order-meta-box',
			esc_html__( 'Out the Door', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
			array( $this, 'render_meta_box' ),
			$screen_id,
			'normal',
			'high'
		);
	}

	/**
	 * Enqueue scripts for the order edit metabox.
	 *
	 * @param string $hook The current admin page hook.
	 *
	 * @return void
	 */
	public function enqueue_scripts( string $hook ): void {
		$screen = get_current_screen();

		if ( ! $screen || self::order_screen_id() !== $screen->id ) {
			return;
		}

		// The screen ID is shared between the orders list and the edit/new screens (especially on HPOS).
		// Restrict to the edit/new context only.
		$action         = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_edit_screen = in_array( $action, array( 'edit', 'new' ), true ) || 'add' === $screen->action;

		if ( ! $is_edit_screen ) {
			return;
		}

		$order_id = 0;

		// Preferred: WooCommerce sets $GLOBALS['theorder'] on the order edit screen
		// for both HPOS and legacy CPT storage.
		if ( isset( $GLOBALS['theorder'] ) && $GLOBALS['theorder'] instanceof \WC_Order ) {
			$order_id = absint( $GLOBALS['theorder']->get_id() );
		}

		// Fallback: resolve from query args (HPOS uses `id`, legacy uses `post`).
		if ( 0 === $order_id ) {
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reading admin URL args to resolve the order ID; no form data is processed.
			if ( isset( $_GET['id'] ) ) {
				$order_id = absint( wp_unslash( $_GET['id'] ) );
			} elseif ( isset( $_GET['post'] ) ) {
				$order_id = absint( wp_unslash( $_GET['post'] ) );
			}
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
		}

		// Fallback: global $post (legacy auto-draft).
		if ( 0 === $order_id ) {
			global $post;
			if ( $post instanceof \WP_Post && $post->ID > 0 ) {
				$order_id = absint( $post->ID );
			}
		}

		if ( $order_id > 0 && ! wc_get_order( $order_id ) ) {
			$order_id = 0;
		}

		Assets::register_runtime();
		/**
		 * Filters the script dependencies of the order edit metabox app.
		 *
		 * @param string[] $deps Script handles the metabox depends on.
		 */
		$dependencies = apply_filters( 'wpo_otd_order_edit_metabox_script_deps', Assets::runtime_dependencies() );

		// Do not need the suffix, since it's a React app and we are using webpack to handle the minification.
		wp_enqueue_script(
			'wpo-otd-order-edit-metabox',
			WPO_OTD()->plugin_url() . '/assets/js/order-edit-metabox.js',
			$dependencies,
			WPO_OTD_VERSION,
			true
		);

		wp_set_script_translations( 'wpo-otd-order-edit-metabox', 'out-the-door-order-tasks-workflows-for-woocommerce', WPO_OTD()->plugin_path() . '/languages' );

		wp_localize_script(
			'wpo-otd-order-edit-metabox',
			'WPO_OTD_OrderEdit_MetaBox',
			array(
				'orderId'                  => absint( $order_id ),
				'apiRoot'                  => esc_url_raw( rest_url( '/wc/v3' ) ),
				'apiNamespace'             => 'wpo/otd',
				'nonce'                    => wp_create_nonce( 'wp_rest' ),
				'isWooFulfillmentsEnabled' => wc_string_to_bool( get_option( 'woocommerce_feature_fulfillments_enabled', 'no' ) ),
				'archivePageUrl'           => esc_url_raw( OrderManagerScreen::task_archive_url() ),
				'statusRoles'              => array(
					'done'   => $this->task_status_role_service->get_done_field_option_id(),
					'undone' => $this->task_status_role_service->get_undone_field_option_id(),
				),
			)
		);

		wp_enqueue_script(
			'wpo-otd-order-edit',
			WPO_OTD()->plugin_url() . '/assets/js/order-edit.js',
			array(),
			WPO_OTD_VERSION,
			true
		);

		wp_localize_script(
			'wpo-otd-order-edit',
			'WPO_OTD_OrderEdit',
			array(
				'nonce' => wp_create_nonce( 'wpo_otd_order_edit' ),
			)
		);

		Assets::enqueue_styles(
			array(
				'wpo-otd-admin-common'        => 'common',
				'wpo-otd-admin-skeleton'      => 'skeleton',
				'wpo-otd-admin-task-card'     => 'task-card',
				'wpo-otd-admin-sidebar-modal' => 'sidebar-modal',
				'wpo-otd-admin-order-edit'    => 'order-edit',
			)
		);
	}

	/**
	 * Render the meta box content.
	 *
	 * @return void
	 */
	public function render_meta_box(): void {
		echo '<div id="wpo-otd-order-meta-box-content"></div>';
	}

	/**************************
	 * Fulfillment
	 **************************/

	/**
	 * Add fulfillment column header in order items table.
	 *
	 * @return void
	 */
	public function order_items_headers(): void {
		echo '<th>' . esc_html__( 'Fulfillments', 'out-the-door-order-tasks-workflows-for-woocommerce' ) . '</th>';
	}

	/**
	 * Add fulfillment column values in order items table.
	 *
	 * @param \WC_Product|bool $product
	 * @param \WC_Order_Item|object $item
	 * @param int $item_id
	 *
	 * @return void
	 */
	public function order_items_values( $product, $item, int $item_id ): void {
		// Display only for product line items.
		if ( ! $product instanceof \WC_Product || ! $item instanceof \WC_Order_Item ) {
			return;
		}

		$fulfillment_data = $this->fulfillment_service->get_order_item_fulfillment_data( $item );

		// The editor changes the item's first fulfillment entry; the progress counts every entry.
		$fulfillment          = $fulfillment_data[0] ?? null;
		$fulfillment_quantity = $fulfillment ? (int) $fulfillment->quantity : 0;
		$fulfilled_quantity   = $this->fulfillment_service->get_fulfilled_quantity( $item );
		$total_quantity       = $this->fulfillment_service->get_quantity_to_fulfil( $item );
		$fulfillment_status   = $this->fulfillment_service->get_item_fulfillment_status( $fulfilled_quantity, $total_quantity );

		// View mode
		$fulfillment_status_html = $this->get_fulfillment_status_html( $fulfillment_status, $fulfilled_quantity, $total_quantity );
		$edit_button_html        = sprintf(
			'<button type="button" class="wpo-button wpo-button-icon wpo-otd-edit-fulfillment" data-item-id="%1$d" title="%2$s">
				<span class="screen-reader-text">%2$s</span>
			</button>',
			esc_attr( $item_id ),
			esc_html__( 'Edit fulfillment quantity', 'out-the-door-order-tasks-workflows-for-woocommerce' )
		);
		$view_html               = sprintf( '<div class="view">%s%s</div>', $fulfillment_status_html, $edit_button_html );

		// Edit mode. The field is posted with every order update, and a browser refuses to submit a form whose field
		// holds more than its max, so the max never falls below the saved value, which a refund can take past the cap.
		$edit_input_html  = sprintf(
			'<label>
				<input
					type="number"
					name="wpo-otd-fulfillment-quantity[%1$d][%4$s]"
					min="0"
					max="%2$d"
					class="wpo-otd-fulfillment-quantity"
					value="%3$d"
					data-fulfillment-id="%4$s"
				/>
				<input type="hidden" name="wpo-otd-fulfillment-rendered[%1$d][%4$s]" class="wpo-otd-fulfillment-rendered" value="%3$d" />
				<span class="screen-reader-text">%5$s</span>
			</label>',
			esc_attr( $item_id ),
			esc_attr( max( $this->fulfillment_service->most_for_entry( $item, $fulfillment ? $fulfillment->id : null ), $fulfillment_quantity ) ),
			esc_attr( $fulfillment_quantity ),
			esc_attr( $fulfillment ? $fulfillment->id : '' ),
			esc_html__( 'Fulfillment Quantity', 'out-the-door-order-tasks-workflows-for-woocommerce' )
		);
		$edit_button_html = sprintf(
			'<ul class="wpo-otd-fulfillment-actions" style="display: none;">
					<li>
						<button
							type="button"
							class="wpo-button wpo-button-icon wpo-otd-save-fulfillment"
							data-item-id="%1$d"
							data-fulfillment-id="%2$s"
							data-order-id="%5$d"
							title="%3$s"
						>
							<span class="screen-reader-text">%3$s</span>
						</button>
					</li>
					<li>
						<button
							type="button"
							class="wpo-button wpo-button-icon wpo-otd-cancel-fulfillment"
							data-item-id="%1$d"
							data-fulfillment-id="%2$s"
							title="%4$s"
						>
							<span class="screen-reader-text">%4$s</span>
						</button>
					</li>
				</ul>',
			esc_attr( $item_id ),
			esc_attr( $fulfillment ? $fulfillment->id : '' ),
			esc_html__( 'Save fulfillment quantity', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
			esc_html__( 'Cancel fulfillment edit', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
			esc_attr( $item->get_order_id() )
		);
		$edit_html        = sprintf(
			'<div class="edit" style="display:none;">%s%s</div>',
			$edit_input_html,
			$edit_button_html
		);

		printf(
			'<td class="wpo-otd-fulfillment">%s%s</td>',
			$view_html, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$edit_html  // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	/**
	 * Get fulfillment status HTML.
	 *
	 * @param string $fulfillment_status
	 * @param int    $shipped_quantity
	 * @param int    $total_quantity
	 *
	 * @return string
	 */
	public function get_fulfillment_status_html( string $fulfillment_status, int $shipped_quantity, int $total_quantity ): string {
		$class = match ( $fulfillment_status ) {
			FulfillmentStatuses::FULFILLED           => 'fully-fulfilled',
			FulfillmentStatuses::PARTIALLY_FULFILLED => 'partially-fulfilled',
			default                                  => 'not-fulfilled',
		};

		$label = sprintf(
			'%1$d / %2$d %3$s',
			$shipped_quantity,
			$total_quantity,
			esc_html__( 'fulfilled', 'out-the-door-order-tasks-workflows-for-woocommerce' )
		);

		return sprintf(
			'<span class="wpo-otd-tag %1$s">%2$s</span>',
			esc_attr( $class ),
			$label // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	/**
	 * Persist the fulfillment quantities submitted with the order items form.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $items Order items to save.
	 *
	 * @return void
	 */
	public function save_posted_fulfillment_quantities( int $order_id, array $items ): void {
		// The caps depend on the line quantities WooCommerce saves after this hook, so the lock is held until
		// refresh_order_fulfillment_status(), when they are saved.
		$locked = $this->fulfillment_service->acquire_order_lock( $order_id );

		if ( false === $locked ) {
			// This form has no way to report an error.
			Logger::warning( "The fulfillment quantities posted for order {$order_id} were not saved: another request held the order's lock." );

			return;
		}

		if ( $locked ) {
			$this->held_order_locks[ $order_id ] = true;
		}

		if (
			! isset( $items['wpo-otd-fulfillment-quantity'] ) ||
			! is_array( $items['wpo-otd-fulfillment-quantity'] ) ) {
			return;
		}

		$rendered = isset( $items['wpo-otd-fulfillment-rendered'] ) && is_array( $items['wpo-otd-fulfillment-rendered'] )
			? $items['wpo-otd-fulfillment-rendered']
			: array();

		foreach ( $items['wpo-otd-fulfillment-quantity'] as $item_id => $fulfillment_data ) {
			$item_id = absint( $item_id );
			if ( ! $item_id || ! is_array( $fulfillment_data ) || empty( $fulfillment_data ) ) {
				continue;
			}

			$item = \WC_Order_Factory::get_order_item( $item_id );
			if ( ! $item || $item->get_order_id() !== $order_id ) {
				continue;
			}

			$posted_id            = absint( array_key_first( $fulfillment_data ) );
			$fulfillment_quantity = isset( $fulfillment_data[ $posted_id ] )
				? absint( $fulfillment_data[ $posted_id ] )
				: 0;

			// Every line's field is posted with each order update. One left as the page rendered it is skipped: another
			// user may have changed the entry since, and the page would put back what it showed.
			if ( is_array( $rendered[ $item_id ] ?? null ) && isset( $rendered[ $item_id ][ $posted_id ] ) && absint( $rendered[ $item_id ][ $posted_id ] ) === $fulfillment_quantity ) {
				continue;
			}

			$fulfillment_id = $this->fulfillment_service->entry_to_edit( $item_id, $posted_id );

			if ( null === $fulfillment_id && 0 === $fulfillment_quantity ) {
				continue;
			}

			// The same save may change the line's quantity, which WooCommerce stores after this hook.
			$quantity = isset( $items['order_item_qty'][ $item_id ] ) ? (int) wc_stock_amount( $items['order_item_qty'][ $item_id ] ) : null;

			// This form has no way to report an error, so a quantity over the cap is left unsaved.
			if ( $fulfillment_quantity > $this->fulfillment_service->most_for_entry( $item, $fulfillment_id, $quantity ) ) {
				continue;
			}

			$this->fulfillment_service->save_order_item_fulfillment_quantity( $item_id, $fulfillment_quantity, $fulfillment_id );
		}
	}

	/**
	 * Update the order-level fulfillment status cache after order items have been saved.
	 *
	 * Runs on `woocommerce_saved_order_items` rather than the `before` hook, since the status depends on the item
	 * quantities WooCommerce stores in between. Releases the order's lock save_posted_fulfillment_quantities() took.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $items Order items that were saved.
	 *
	 * @return void
	 */
	public function refresh_order_fulfillment_status( int $order_id, array $items ): void {
		$locked = isset( $this->held_order_locks[ $order_id ] );
		unset( $this->held_order_locks[ $order_id ] );

		$this->finish_change( $order_id, $locked );
	}

	/**
	 * Update an order's fulfillment status after a change that spans two hooks, and release the lock it held.
	 *
	 * @param int  $order_id
	 * @param bool $locked   Whether the change holds the order's lock.
	 *
	 * @return void
	 */
	private function finish_change( int $order_id, bool $locked ): void {
		try {
			$this->fulfillment_service->refresh_order_fulfillment_status( $order_id );
		} finally {
			if ( $locked ) {
				$this->fulfillment_service->release_order_lock( $order_id );
			}
		}
	}

	/**
	 * Handle cleanup of fulfillment data when an order item is about to be deleted. Holds the order's lock until
	 * on_deleted_order_item(), so no other request fulfils the line while WooCommerce deletes it.
	 *
	 * @param int $item_id Order item ID.
	 *
	 * @return void
	 */
	public function on_delete_order_item( int $item_id ): void {
		// Resolve the order before deleting fulfillment data.
		$order_item = \WC_Order_Factory::get_order_item( $item_id );
		$order_id   = $order_item ? $order_item->get_order_id() : 0;

		if ( $order_id > 0 ) {
			// The deletion goes ahead even when another request keeps the lock: this hook cannot stop it.
			$this->deleted_items[ $item_id ] = array(
				'order_id' => $order_id,
				'locked'   => true === $this->fulfillment_service->acquire_order_lock( $order_id ),
			);

			$this->fulfillment_service->delete_order_item_fulfillment_data( $item_id );
		}
	}

	/**
	 * Update the order-level fulfillment status cache once an order item is deleted, so it no longer counts.
	 *
	 * @param int $item_id Order item ID.
	 *
	 * @return void
	 */
	public function on_deleted_order_item( int $item_id ): void {
		$deleted = $this->deleted_items[ $item_id ] ?? null;
		unset( $this->deleted_items[ $item_id ] );

		if ( null !== $deleted ) {
			$this->finish_change( $deleted['order_id'], $deleted['locked'] );
		}
	}

	/**
	 * AJAX handler for saving fulfillment quantity.
	 *
	 * @return void
	 */
	public function ajax_save_fulfillment(): void {
		if (
			! isset( $_POST['nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'wpo_otd_order_edit' )
		) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Security verification failed.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				)
			);
		}

		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'You do not have permission to perform this action.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				)
			);
		}

		$order_id       = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$item_id        = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0;
		$fulfillment_id = isset( $_POST['fulfillment_id'] ) ? absint( $_POST['fulfillment_id'] ) : null;
		$quantity       = isset( $_POST['quantity'] ) ? absint( $_POST['quantity'] ) : 0;

		if ( $item_id <= 0 ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Invalid item ID.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				)
			);
		}

		$order_item = \WC_Order_Factory::get_order_item( $item_id );
		if ( ! $order_item || $order_item->get_order_id() !== $order_id ) {
			wp_send_json_error(
				array(
					'message' => esc_html__( 'Order item not found.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				)
			);
		}

		$saved_fulfillment_id = $this->fulfillment_service->with_order_lock(
			$order_id,
			fn() => $this->save_edited_entry( $order_item, $fulfillment_id, $quantity ),
			static fn() => esc_html__( 'Another request is changing this order\'s fulfillment. Try again.', 'out-the-door-order-tasks-workflows-for-woocommerce' )
		);

		if ( is_string( $saved_fulfillment_id ) ) {
			wp_send_json_error( array( 'message' => $saved_fulfillment_id ) );
		}

		// Read again: another request may have changed the line while this one waited for the lock.
		$order_item         = \WC_Order_Factory::get_order_item( $item_id ) ?: $order_item;
		$total_quantity     = $this->fulfillment_service->get_quantity_to_fulfil( $order_item );
		$fulfilled_quantity = $this->fulfillment_service->get_fulfilled_quantity( $item_id );
		$fulfillment_status = $this->fulfillment_service->get_item_fulfillment_status( $fulfilled_quantity, $total_quantity );

		$order = $order_item->get_order();
		if ( $order ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: product name, 2: fulfilled quantity, 3: total quantity */
					esc_html__( 'Fulfillment updated for "%1$s": %2$d of %3$d fulfilled.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
					$order_item->get_name(),
					$fulfilled_quantity,
					$total_quantity
				)
			);
		}

		wp_send_json_success(
			array(
				'message'        => esc_html__( 'Fulfillment quantity saved successfully.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				'html'           => $this->get_fulfillment_status_html( $fulfillment_status, $fulfilled_quantity, $total_quantity ),
				'fulfillment_id' => $saved_fulfillment_id,
				'quantity'       => $quantity,
			)
		);
	}

	/**
	 * Save the quantity the editor posted for a line's entry, and the order's status. The caller holds the order's lock.
	 *
	 * @param \WC_Order_Item $order_item
	 * @param int|null       $fulfillment_id The entry the editor named, or 0 or null for none.
	 * @param int            $quantity
	 *
	 * @return int|string The id of the saved entry, or a message saying why nothing was saved.
	 */
	private function save_edited_entry( \WC_Order_Item $order_item, ?int $fulfillment_id, int $quantity ): int|string {
		// Read again: another request may have changed the line while this one waited for the lock.
		$order_item = \WC_Order_Factory::get_order_item( $order_item->get_id() );

		if ( ! $order_item ) {
			return esc_html__( 'Order item not found.', 'out-the-door-order-tasks-workflows-for-woocommerce' );
		}

		$fulfillment_id = $this->fulfillment_service->entry_to_edit( $order_item->get_id(), $fulfillment_id );
		$most           = $this->fulfillment_service->most_for_entry( $order_item, $fulfillment_id );

		if ( $quantity > $most ) {
			return sprintf(
				/* translators: %d: the most the fulfillment may hold */
				esc_html__( 'Fulfillment quantity cannot exceed %d.', 'out-the-door-order-tasks-workflows-for-woocommerce' ),
				$most
			);
		}

		$saved = $this->fulfillment_service->save_order_item_fulfillment_quantity( $order_item->get_id(), $quantity, $fulfillment_id );

		if ( null === $saved ) {
			return esc_html__( 'Failed to save fulfillment quantity.', 'out-the-door-order-tasks-workflows-for-woocommerce' );
		}

		$this->fulfillment_service->update_order_fulfillment_status_meta( $order_item->get_order_id() );

		return $saved;
	}
}
