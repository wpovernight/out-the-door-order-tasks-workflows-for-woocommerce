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

	public function test_a_failure_while_registered_fields_are_added_is_logged_not_thrown(): void {
		add_filter( 'wpo_otd_addon_task_fields', static fn(): array => array( self::ROW ) );
		$this->fail_queries( '/^INSERT INTO `\w+wpo_otd_task_fields`/' );

		$this->fields()->add_registered();

		$this->assertSame( array(), $this->rows() );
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
		global $wpdb;

		$host  = explode( ':', DB_HOST );
		$other = new \mysqli( $host[0], DB_USER, DB_PASSWORD, DB_NAME, isset( $host[1] ) ? (int) $host[1] : 3306 );
		$lock  = 'wpo_otd_' . md5( DB_NAME . '|' . $wpdb->prefix . '|addon_task_fields' );

		try {
			$other->query( "SELECT GET_LOCK( '{$lock}', 0 )" );

			$this->fields()->add( array( self::ROW ) );

			$this->assertSame( array(), $this->rows() );
		} finally {
			$other->query( "SELECT RELEASE_LOCK( '{$lock}' )" );
			$other->close();
		}

		$this->fields()->add( array( self::ROW ) );

		$this->assertCount( 1, $this->rows(), 'The lock is released after adding fails or succeeds.' );
	}

	public function test_a_field_the_repository_kept_is_forgotten_once_added(): void {
		$repository = new TaskFieldRepository();
		$this->assertNull( $repository->find_by( 'slug', 'probe' ) );

		$this->fields()->add( array( self::ROW ) );

		$this->assertSame( (int) $this->rows()[0]['id'], $repository->find_by( 'slug', 'probe' )->id );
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
