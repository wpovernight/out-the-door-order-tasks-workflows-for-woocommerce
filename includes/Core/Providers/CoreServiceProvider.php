<?php

namespace WPO\OTD\Core\Providers;

use WPO\OTD\Core\Container\Container;
use WPO\OTD\Core\Container\ServiceProvider;
use WPO\OTD\Core\AddonTaskFields;
use WPO\OTD\Core\Installer;
use WPO\OTD\Admin\Notices\DowngradeNotice;
use WPO\OTD\Services\EmailService;
use WPO\OTD\Services\CustomOrderStatusService;
use WPO\OTD\Services\FulfillmentService;
use WPO\OTD\Services\TaskManagerService;
use WPO\OTD\REST\TaskController;
use WPO\OTD\REST\FulfillmentController;
use WPO\OTD\REST\CustomOrderStatusController;
use WPO\OTD\Admin\OrderManager\Screen as OrderManagerScreen;
use WPO\OTD\Admin\OrderEdit\Screen as OrderEditScreen;

defined( 'ABSPATH' ) || exit;

final class CoreServiceProvider implements ServiceProvider {
	/**
	 * {@inheritDoc}
	 *
	 * Nothing is bound: the container autowires any class whose constructor depends on other resolvable classes.
	 */
	public function register( Container $container ): void {
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ): void {
		// REST controllers
		add_action(
			'rest_api_init',
			static function () use ( $container ) {
				$container->get( TaskController::class )->register_routes();
				$container->get( FulfillmentController::class )->register_routes();
				$container->get( CustomOrderStatusController::class )->register_routes();
			}
		);

		// Data compatibility, so an older release installed later can tell it was downgraded.
		Installer::record_compatible_version();

		// Upgrade migrations
		add_action(
			'admin_init',
			static function () use ( $container ) {
				if ( Installer::is_upgrade_due() ) {
					$container->get( Installer::class )->upgrade();
				}

				// An add-on activated or updated since registers fields to add.
				$container->get( AddonTaskFields::class )->maybe_add_registered();
			}
		);

		// Admin screens
		if ( is_admin() ) {
			( new DowngradeNotice() )->register_hooks();
			$container->get( OrderManagerScreen::class )->register_hooks();
			$container->get( OrderEditScreen::class )->register_hooks();
		}

		// Services that always hook in, regardless of request context.
		$container->get( TaskManagerService::class )->register_hooks();
		$container->get( EmailService::class )->register_hooks();
		$container->get( CustomOrderStatusService::class )->register_hooks();
		$container->get( FulfillmentService::class )->register_hooks();
	}
}
