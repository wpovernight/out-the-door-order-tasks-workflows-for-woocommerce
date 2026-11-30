<?php

namespace WPO\OTD\Core;

use RuntimeException;
use WPO\OTD\Repositories\TaskFieldRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the task fields add-ons register to the task fields table, each found by its slug, never by a fixed ID.
 *
 * The installer adds the registered fields once its tables are made, so a rebuilt table gets them back. On each admin
 * page, the registered fields are added again whenever they changed since they were last added, such as when an
 * add-on is activated or updated: an add-on only registers its fields.
 */
final class AddonTaskFields {
	/**
	 * The option holding a fingerprint of the fields last added. Autoloaded, so checking it costs no query.
	 */
	public const ADDED_OPTION = 'wpo_otd_addon_task_fields_added';

	/**
	 * The columns an add-on's field may set. The ID is the table's to give.
	 *
	 * @var string[]
	 */
	private const COLUMNS = array( 'label', 'type', 'slug', 'is_required', 'is_editable', 'is_protected' );

	/**
	 * The database lock taken while fields are added.
	 */
	private const LOCK = 'addon_task_fields';

	private readonly TaskFieldRepository $fields;

	/**
	 * Constructor.
	 *
	 * @param TaskFieldRepository $fields
	 */
	public function __construct( TaskFieldRepository $fields ) {
		$this->fields = $fields;
	}

	/**
	 * Check the registered fields on each admin page. Hooked after the upgrade, which installs the plugin first.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'maybe_add_registered' ) );
	}

	/**
	 * The fields add-ons register.
	 *
	 * @return array<int, array<string, string|int>>
	 */
	public function registered(): array {
		/**
		 * Filter the task fields add-ons add to the task fields table. A field already in the table, found by its
		 * slug, is left as it is.
		 *
		 * @param array $fields List of field rows, each with a label, type and slug, and optionally is_required,
		 *                      is_editable and is_protected.
		 */
		return (array) apply_filters( 'wpo_otd_addon_task_fields', array() );
	}

	/**
	 * Add each field no field in the table has the slug of. Nothing while the plugin is not installed: the installer
	 * adds the registered fields then.
	 *
	 * Two requests may add at once, such as two admin pages opened after an update, so the fields are added under a
	 * database lock, once read again. A request that finds the lock taken leaves the fields to the one holding it.
	 *
	 * @param array $rows List of field rows, as the filter takes them. A row without a label, type and slug is skipped.
	 *
	 * @return bool Whether every field is in the table now; false while not installed, or when another request is
	 *              adding them.
	 *
	 * @throws RuntimeException When the fields cannot be read, the lock cannot be taken, or a field cannot be added.
	 */
	public function add( array $rows ): bool {
		if ( ! Installer::is_installed() ) {
			return false;
		}

		$rows = $this->valid( $rows );

		if ( array() === $this->missing( $rows ) ) {
			return true;
		}

		$taken = $this->fields->acquire_lock( self::LOCK, 0 );

		if ( null === $taken ) {
			throw new RuntimeException( $this->error( 'Could not lock the task fields to add an add-on\'s fields.' ) );
		}

		if ( ! $taken ) {
			return false;
		}

		try {
			foreach ( $this->missing( $rows ) as $row ) {
				if ( false === $this->fields->insert( $row ) ) {
					$message = sprintf( 'Could not add the "%s" task field.', $row['slug'] );

					throw new RuntimeException( $this->error( $message ) );
				}

				// The repository keeps the fields it read for the request.
				TaskFieldRepository::clear_cache();
			}
		} finally {
			$this->fields->release_lock( self::LOCK );
		}

		return true;
	}

	/**
	 * Add the fields add-ons register.
	 *
	 * @return void
	 */
	public function add_registered(): void {
		$this->add_and_record( false );
	}

	/**
	 * Add the fields add-ons register when they changed since they were last added. Runs on each admin page, so it
	 * reads only an autoloaded option while nothing changed.
	 *
	 * @return void
	 */
	public function maybe_add_registered(): void {
		if ( Installer::is_installed() ) {
			$this->add_and_record( true );
		}
	}

	/**
	 * Add the registered fields and record which were added, logging a failure instead of throwing it: an add-on's
	 * field must not stop the plugin's own install or an admin page. Any failure is caught, from an add-on's filter
	 * to the repository refusing a query when it could not read the table's columns, and logged in a way that cannot
	 * throw either.
	 *
	 * @param bool $only_when_changed Whether to add nothing while the fields are the ones last recorded.
	 *
	 * @return void
	 */
	private function add_and_record( bool $only_when_changed ): void {
		try {
			$rows        = $this->registered();
			$fingerprint = self::fingerprint( $rows );

			if ( $only_when_changed && get_option( self::ADDED_OPTION ) === $fingerprint ) {
				return;
			}

			if ( $this->add( $rows ) ) {
				update_option( self::ADDED_OPTION, $fingerprint, true );
			}
		} catch ( \Throwable $exception ) {
			Logger::log_quietly( 'critical', $exception->getMessage() );
		}
	}

	/**
	 * A fingerprint of the registered fields.
	 *
	 * @param array $rows
	 *
	 * @return string
	 */
	private static function fingerprint( array $rows ): string {
		return md5( (string) wp_json_encode( $rows ) );
	}

	/**
	 * The rows with a label, type and slug, each holding only the columns a field may set, by slug.
	 *
	 * @param array $rows
	 *
	 * @return array<string, array<string, string|int>>
	 */
	private function valid( array $rows ): array {
		$valid = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$row = array_intersect_key( $row, array_flip( self::COLUMNS ) );

			foreach ( array( 'label', 'type', 'slug' ) as $required ) {
				if ( ! is_string( $row[ $required ] ?? null ) || '' === $row[ $required ] ) {
					Logger::error( 'An add-on\'s task field was skipped: it needs a label, a type and a slug.' );

					continue 2;
				}
			}

			$valid[ $row['slug'] ] = $row;
		}

		return $valid;
	}

	/**
	 * The rows no field in the table has the slug of.
	 *
	 * @param array<string, array<string, string|int>> $rows By slug.
	 *
	 * @return array<string, array<string, string|int>>
	 *
	 * @throws RuntimeException When the fields cannot be read.
	 */
	private function missing( array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}

		// Read each time, as another request may have added a field since.
		$existing = $this->fields->select( array( 'slug' ) )->try_get( true );

		if ( null === $existing ) {
			throw new RuntimeException( $this->error( 'Could not read the task fields.' ) );
		}

		return array_diff_key( $rows, array_flip( array_column( $existing, 'slug' ) ) );
	}

	/**
	 * A failure's message, with the database's error.
	 *
	 * @param string $message
	 *
	 * @return string
	 */
	private function error( string $message ): string {
		$error = $this->fields->get_last_db_error();

		return sprintf( '%s Database error: %s', $message, '' !== $error ? $error : 'none reported' );
	}
}
