<?php

namespace WPO\OTD\Tests\Integration\Core;

use RuntimeException;
use WPO\OTD\Core\AddonTaskFields;
use WPO\OTD\Core\Container\Container;
use WPO\OTD\Repositories\TaskFieldRepository;
use WPO\OTD\Tests\IntegrationTestCase;

/**
 * The task fields add-ons register, added to the task fields table by their slug.
 */
class AddonTaskFieldsTest extends IntegrationTestCase {
	private const ROW = array(
		'label'        => 'Probe',
		'type'         => 'text',
		'slug'         => 'probe',
		'is_required'  => 0,
		'is_editable'  => 1,
		'is_protected' => 1,
	);

	public function test_a_missing_field_is_added_once_with_the_next_free_id(): void {
		$max = (int) $this->max_id();

		$this->fields()->add( array( self::ROW ) );
		$this->fields()->add( array( self::ROW ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertGreaterThan( $max, (int) $rows[0]['id'] );
		$this->assertSame( '1', $rows[0]['is_protected'] );
	}

	public function test_a_field_whose_slug_is_taken_is_left_as_it_is(): void {
		$before = $this->count_fields();

		$this->fields()->add(
			array(
				array(
					'label' => 'Another status',
					'type'  => 'text',
					'slug'  => 'status',
				),
			)
		);

		$this->assertSame( $before, $this->count_fields() );
	}

	public function test_a_row_without_a_label_type_or_slug_is_skipped_and_an_id_is_never_taken(): void {
		$before = $this->count_fields();

		$this->fields()->add(
			array(
				'not a row',
				array(
					'label' => 'No slug',
					'type'  => 'text',
				),
				self::ROW + array(
					'id'     => 1,
					'colour' => 'red',
				),
			)
		);

		$this->assertSame( $before + 1, $this->count_fields() );
		$this->assertNotSame( '1', $this->rows()[0]['id'] );
	}

	public function test_nothing_is_added_while_the_plugin_is_not_installed(): void {
		delete_option( 'wpo_otd_version' );

		$this->fields()->add( array( self::ROW ) );

		$this->assertSame( array(), $this->rows() );
	}

	public function test_the_registered_fields_are_what_add_ons_filter_in(): void {
		add_filter(
			'wpo_otd_addon_task_fields',
			static fn( array $fields ): array => array_merge( $fields, array( self::ROW ) )
		);

		$this->assertSame( array( self::ROW ), $this->fields()->registered() );
	}

	public function test_registered_fields_are_added_when_they_changed_and_not_read_while_unchanged(): void {
		global $wpdb;

		$this->register_probe();
		$this->fields()->maybe_add_registered();

		$this->assertCount( 1, $this->rows() );

		$queries = $wpdb->num_queries;
		$wpdb->delete( $this->table( 'task_fields' ), array( 'slug' => 'probe' ) );
		$queries = $wpdb->num_queries - $queries;

		$before = $wpdb->num_queries;
		$this->fields()->maybe_add_registered();

		$this->assertSame( 0, $wpdb->num_queries - $before, 'Unchanged: no query.' );
		$this->assertSame( array(), $this->rows(), 'Unchanged: nothing added.' );
		$this->assertSame( 1, $queries );
	}

	public function test_registered_fields_are_added_again_once_an_add_on_registers_another(): void {
		$this->fields()->maybe_add_registered();
		$this->register_probe();

		$this->fields()->maybe_add_registered();

		$this->assertCount( 1, $this->rows() );
	}

	public function test_what_was_added_is_not_recorded_while_another_request_adds_them(): void {
		global $wpdb;

		$this->register_probe();
		$added = get_option( AddonTaskFields::ADDED_OPTION );

		$host  = explode( ':', DB_HOST );
		$other = new \mysqli( $host[0], DB_USER, DB_PASSWORD, DB_NAME, isset( $host[1] ) ? (int) $host[1] : 3306 );
		$lock  = 'wpo_otd_' . md5( DB_NAME . '|' . $wpdb->prefix . '|addon_task_fields' );

		try {
			$other->query( "SELECT GET_LOCK( '{$lock}', 0 )" );

			$this->fields()->maybe_add_registered();
		} finally {
			$other->query( "SELECT RELEASE_LOCK( '{$lock}' )" );
			$other->close();
		}

		$this->assertSame( $added, get_option( AddonTaskFields::ADDED_OPTION ) );

		$this->fields()->maybe_add_registered();

		$this->assertCount( 1, $this->rows(), 'The next admin page adds them.' );
	}

	public function test_nothing_is_checked_while_the_plugin_is_not_installed(): void {
		$this->register_probe();
		$added = get_option( AddonTaskFields::ADDED_OPTION );
		delete_option( 'wpo_otd_version' );

		$this->fields()->maybe_add_registered();

		$this->assertSame( $added, get_option( AddonTaskFields::ADDED_OPTION ) );
		$this->assertSame( array(), $this->rows() );
	}

	public function test_a_failure_while_registered_fields_are_added_is_logged_not_thrown(): void {
		add_filter( 'wpo_otd_addon_task_fields', static fn(): array => array( self::ROW ) );
		$added = get_option( AddonTaskFields::ADDED_OPTION );
		$logs  = $this->logs();
		$this->fail_queries( '/^INSERT INTO `\w+wpo_otd_task_fields`/' );

		$this->fields()->add_registered();

		$this->assertSame( array(), $this->rows() );
		$this->assert_logged( $logs, 'Could not add the "probe" task field.' );
		$this->assertSame( $added, get_option( AddonTaskFields::ADDED_OPTION ), 'Tried again on the next admin page.' );
	}

	public function test_an_add_on_filter_that_throws_is_logged_not_thrown(): void {
		$added = get_option( AddonTaskFields::ADDED_OPTION );
		$logs  = $this->logs();

		add_filter(
			'wpo_otd_addon_task_fields',
			static function (): array {
				throw new \LogicException( 'A broken add-on.' );
			}
		);

		$this->fields()->add_registered();
		$this->fields()->maybe_add_registered();

		$this->assertCount( 2, $logs );
		$this->assert_logged( $logs, 'A broken add-on.' );
		$this->assertSame( $added, get_option( AddonTaskFields::ADDED_OPTION ) );
	}

	public function test_a_failed_read_or_insert_or_lock_throws(): void {
		foreach (
			array(
				'/^SELECT `?slug`? FROM/'                 => 'Could not read the task fields.',
				'/^INSERT INTO `\w+wpo_otd_task_fields`/' => 'Could not add the "probe" task field.',
				'/^SELECT GET_LOCK\(/'                    => 'Could not lock the task fields',
			) as $pattern => $message
		) {
			remove_all_filters( 'query' );
			$this->fail_queries( $pattern );

			try {
				$this->fields()->add( array( self::ROW ) );
				$this->fail( "No exception for {$pattern}." );
			} catch ( RuntimeException $exception ) {
				$this->assertStringContainsString( $message, $exception->getMessage() );
			}
		}
	}

	public function test_a_request_finding_the_lock_taken_leaves_the_fields_to_the_one_holding_it(): void {
		$other = $this->other_connection();

		try {
			$this->assertSame( '1', $this->lock_on( $other ) );

			$this->assertFalse( $this->fields()->add( array( self::ROW ) ) );
			$this->assertSame( array(), $this->rows() );
		} finally {
			$other->query( "SELECT RELEASE_LOCK( '{$this->lock_name()}' )" );
			$other->close();
		}

		$this->assertTrue( $this->fields()->add( array( self::ROW ) ) );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_the_lock_is_released_after_adding_succeeds_and_after_it_fails(): void {
		global $wpdb;

		$other = $this->other_connection();

		try {
			$this->fields()->add( array( self::ROW ) );

			$this->assertCount( 1, $this->rows() );
			$this->assertSame( '1', $this->lock_on( $other ), 'Released once added.' );
			$other->query( "SELECT RELEASE_LOCK( '{$this->lock_name()}' )" );

			$wpdb->delete( $this->table( 'task_fields' ), array( 'slug' => 'probe' ) );
			$this->fail_queries( '/^INSERT INTO `\w+wpo_otd_task_fields`/' );

			try {
				$this->fields()->add( array( self::ROW ) );
				$this->fail( 'The insert failed.' );
			} catch ( RuntimeException $exception ) {
				$this->assertSame( '1', $this->lock_on( $other ), 'Released when adding failed.' );
			}
		} finally {
			$other->query( "SELECT RELEASE_LOCK( '{$this->lock_name()}' )" );
			$other->close();
		}
	}

	public function test_a_failure_reading_the_tables_columns_is_logged_not_thrown(): void {
		$columns = new \ReflectionProperty( \WPO\OTD\Repositories\BaseRepository::class, 'column_names' );
		$kept    = $columns->getValue();

		$this->register_probe();
		$added = get_option( AddonTaskFields::ADDED_OPTION );
		$logs  = $this->logs();
		$columns->setValue( null, null );
		$this->fail_queries( '/^DESCRIBE /' );

		try {
			$this->fields()->add_registered();
		} finally {
			remove_all_filters( 'query' );
			$columns->setValue( null, $kept );
		}

		$this->assertSame( array(), $this->rows() );
		$this->assert_logged( $logs, 'Column slug does not exist in the table.' );
		$this->assertSame( $added, get_option( AddonTaskFields::ADDED_OPTION ) );

		$this->fields()->maybe_add_registered();

		$this->assertCount( 1, $this->rows(), 'Added once the table can be read.' );
	}

	public function test_a_field_the_repository_kept_is_forgotten_once_added_again(): void {
		global $wpdb;

		$this->fields()->add( array( self::ROW ) );

		$repository = new TaskFieldRepository();
		$old        = $repository->find_by( 'slug', 'probe' )->id;

		$wpdb->delete( $this->table( 'task_fields' ), array( 'slug' => 'probe' ) );
		$this->fields()->add( array( self::ROW ) );

		$this->assertNotSame( $old, $repository->find_by( 'slug', 'probe' )->id );
		$this->assertSame( (int) $this->rows()[0]['id'], $repository->find_by( 'slug', 'probe' )->id );
	}

	/**
	 * Collect what is logged from now on, instead of writing it.
	 *
	 * @return \ArrayObject<int, array{0: string, 1: string}> Each entry's level and message.
	 */
	private function logs(): \ArrayObject {
		$logs = new \ArrayObject();

		add_filter(
			'wpo_otd_logging_enabled',
			static function ( $enabled, $level, $message ) use ( $logs ): bool {
				$logs->append( array( (string) $level, (string) $message ) );

				return false;
			},
			10,
			3
		);

		return $logs;
	}

	/**
	 * Check that a critical entry holding a message was logged.
	 *
	 * @param \ArrayObject $logs    As logs() collects them.
	 * @param string       $message
	 *
	 * @return void
	 */
	private function assert_logged( \ArrayObject $logs, string $message ): void {
		foreach ( $logs as list( $level, $logged ) ) {
			if ( 'critical' === $level && str_contains( $logged, $message ) ) {
				$this->addToAssertionCount( 1 );

				return;
			}
		}

		$this->fail( "Not logged as critical: {$message}" );
	}

	/**
	 * A second database connection, which holds locks apart from $wpdb's.
	 *
	 * @return \mysqli
	 */
	private function other_connection(): \mysqli {
		$host = explode( ':', DB_HOST );

		return new \mysqli( $host[0], DB_USER, DB_PASSWORD, DB_NAME, isset( $host[1] ) ? (int) $host[1] : 3306 );
	}

	/**
	 * Take the fields' lock on another connection, without waiting.
	 *
	 * @param \mysqli $connection
	 *
	 * @return string|null "1" when taken.
	 */
	private function lock_on( \mysqli $connection ): ?string {
		$result = $connection->query( "SELECT GET_LOCK( '{$this->lock_name()}', 0 )" );

		return $result instanceof \mysqli_result ? (string) $result->fetch_row()[0] : null;
	}

	/**
	 * The fields' lock's server-wide name, as the repository builds it.
	 *
	 * @return string
	 */
	private function lock_name(): string {
		global $wpdb;

		return 'wpo_otd_' . md5( DB_NAME . '|' . $wpdb->prefix . '|addon_task_fields' );
	}

	/**
	 * Register the probe field, as an add-on does.
	 *
	 * @return void
	 */
	private function register_probe(): void {
		add_filter(
			'wpo_otd_addon_task_fields',
			static fn( array $fields ): array => array_merge( $fields, array( self::ROW ) )
		);
	}

	/**
	 * A new instance, as the container builds it.
	 *
	 * @return AddonTaskFields
	 */
	private function fields(): AddonTaskFields {
		return ( new Container() )->get( AddonTaskFields::class );
	}

	/**
	 * The rows with the probe's slug.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function rows(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table name.
		$sql = "SELECT * FROM {$this->table( 'task_fields' )} WHERE slug = %s";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared here.
		return $wpdb->get_results( $wpdb->prepare( $sql, 'probe' ), ARRAY_A );
	}

	/**
	 * How many fields the table holds.
	 *
	 * @return int
	 */
	private function count_fields(): int {
		return $this->count_rows( 'task_fields' );
	}

	/**
	 * The highest field ID.
	 *
	 * @return string|null
	 */
	private function max_id(): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table name.
		return $wpdb->get_var( "SELECT MAX(id) FROM {$this->table( 'task_fields' )}" );
	}
}
