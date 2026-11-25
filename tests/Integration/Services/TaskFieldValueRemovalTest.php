<?php

namespace WPO\OTD\Tests\Integration\Services;

use WPO\OTD\Enums\DefaultTaskFields;
use WPO\OTD\Services\TaskManagerService;
use WPO\OTD\Tests\IntegrationTestCase;

/**
 * Removing one value of a field from every task, as an add-on does for a user who no longer exists.
 */
class TaskFieldValueRemovalTest extends IntegrationTestCase {
	private TaskManagerService $service;

	private int $field_id;

	/**
	 * Log lines captured through the wpo_otd_logging_enabled filter, as "level: message".
	 *
	 * @var string[]
	 */
	private array $logs = array();

	public function set_up() {
		parent::set_up();

		$this->service  = $this->make( TaskManagerService::class );
		$this->field_id = $this->create_field( 'helpers' );
		$this->logs     = array();

		add_filter(
			'wpo_otd_logging_enabled',
			function ( $enabled, $level, $message ) {
				$this->logs[] = "{$level}: {$message}";

				return false;
			},
			10,
			3
		);
	}

	public function test_the_value_leaves_every_task_of_that_field_only(): void {
		$first  = $this->create_task( array( '5', '7', '9' ), '5' );
		$second = $this->create_task( array( '9', '5' ), '7' );
		$third  = $this->create_task( array( '7' ), '5' );

		$removed = $this->service->remove_field_value_everywhere( 'helpers', '5' );

		sort( $removed );
		$this->assertSame( array( $first, $second ), $removed );
		$this->assertSame( array( '7', '9' ), $this->field_values( $first, $this->field_id ), 'The others keep their order.' );
		$this->assertSame( array( '9' ), $this->field_values( $second, $this->field_id ) );
		$this->assertSame( array( '7' ), $this->field_values( $third, $this->field_id ) );
		$this->assertSame( '5', $this->field_value( $first, DefaultTaskFields::ORDER ), 'Another field keeps the value.' );
		$this->assertSame( '5', $this->field_value( $third, DefaultTaskFields::ORDER ) );
	}

	public function test_a_task_holding_the_value_twice_is_named_once(): void {
		$task = $this->create_task( array( '5', '5', '6' ) );

		$this->assertSame( array( $task ), $this->service->remove_field_value_everywhere( 'helpers', '5' ) );
		$this->assertSame( array( '6' ), $this->field_values( $task, $this->field_id ) );
	}

	public function test_it_is_a_cleanup_that_announces_nothing_and_leaves_the_task_untouched(): void {
		$task = $this->create_task( array( '5' ) );
		$this->age_task( $task );
		$updated = did_action( 'wpo_otd_task_updated' );

		$this->service->remove_field_value_everywhere( 'helpers', '5' );

		$this->assertSame( $updated, did_action( 'wpo_otd_task_updated' ) );
		$this->assertSame( self::AGED, $this->updated_at( $task ) );
	}

	public function test_every_field_with_the_slug_is_cleaned(): void {
		$task  = $this->create_task( array( '5' ) );
		$twin  = $this->create_field( 'helpers' );
		$other = $this->create_task( array(), null, array( $twin => array( '5', '8' ) ) );

		$removed = $this->service->remove_field_value_everywhere( 'helpers', '5' );

		sort( $removed );
		$this->assertSame( array( $task, $other ), $removed );
		$this->assertSame( array( '8' ), $this->field_values( $other, $twin ) );
	}

	public function test_nothing_is_removed_for_a_slug_or_value_no_task_holds(): void {
		$task = $this->create_task( array( '5' ) );

		$this->assertSame( array(), $this->service->remove_field_value_everywhere( 'no_such_field', '5' ) );
		$this->assertSame( array(), $this->service->remove_field_value_everywhere( 'helpers', '6' ) );
		$this->assertSame( array( '5' ), $this->field_values( $task, $this->field_id ) );
		$this->assertSame( array(), $this->logs );
	}

	public function test_a_failed_field_read_is_logged_and_removes_nothing(): void {
		$task = $this->create_task( array( '5' ) );
		$this->fail_queries( '/^SELECT .* FROM `?\w+wpo_otd_task_fields`? WHERE/' );

		$this->assertNull( $this->service->remove_field_value_everywhere( 'helpers', '5' ) );
		$this->assertSame( array( '5' ), $this->field_values( $task, $this->field_id ) );
		$this->assertCount( 1, $this->logs );
		$this->assertStringStartsWith( 'error: Could not read the task field "helpers"', $this->logs[0] );
	}

	public function test_a_failed_delete_is_logged_and_rolled_back(): void {
		$task = $this->create_task( array( '5' ) );
		$this->fail_queries( '/^DELETE FROM `?\w+wpo_otd_task_field_values`?/' );

		$this->assertNull( $this->service->remove_field_value_everywhere( 'helpers', '5' ) );
		$this->assertSame( array( '5' ), $this->field_values( $task, $this->field_id ) );
		$this->assertCount( 1, $this->logs );
		$this->assertStringStartsWith( 'error: Could not remove a value of the task field "helpers"', $this->logs[0] );
	}

	public function test_a_failed_value_read_is_logged_and_removes_nothing(): void {
		$task = $this->create_task( array( '5' ) );
		$this->fail_queries( '/^SELECT task_id FROM `?\w+wpo_otd_task_field_values`?/' );

		$this->assertNull( $this->service->remove_field_value_everywhere( 'helpers', '5' ) );
		$this->assertSame( array( '5' ), $this->field_values( $task, $this->field_id ) );
		$this->assertCount( 1, $this->logs );
	}

	/**
	 * A text field with this slug, added as an add-on adds one.
	 *
	 * @param string $slug
	 *
	 * @return int
	 */
	private function create_field( string $slug ): int {
		global $wpdb;

		// Inserted directly: a second field can take a slug only this way.
		$wpdb->insert(
			$this->table( 'task_fields' ),
			array(
				'label' => 'Helpers',
				'type'  => 'text',
				'slug'  => $slug,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * A task with these helpers, and maybe an order.
	 *
	 * @param string[]                $helpers
	 * @param string|null             $order
	 * @param array<int, string[]>    $more    Other fields' values, by field ID.
	 *
	 * @return int
	 */
	private function create_task( array $helpers, ?string $order = null, array $more = array() ): int {
		$values = array();

		if ( array() !== $helpers ) {
			$values[] = array(
				'field_id' => $this->field_id,
				'value'    => $helpers,
			);
		}

		if ( null !== $order ) {
			$values[] = array(
				'field_id' => DefaultTaskFields::ORDER,
				'value'    => $order,
			);
		}

		foreach ( $more as $field_id => $value ) {
			$values[] = array(
				'field_id' => $field_id,
				'value'    => $value,
			);
		}

		return (int) $this->service->create_task( 'Pack', '', $values )['id'];
	}

	/**
	 * A task's stored updated_at.
	 *
	 * @param int $task_id
	 *
	 * @return string
	 */
	private function updated_at( int $task_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare( "SELECT updated_at FROM {$this->table( 'tasks' )} WHERE id = %d", $task_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}
