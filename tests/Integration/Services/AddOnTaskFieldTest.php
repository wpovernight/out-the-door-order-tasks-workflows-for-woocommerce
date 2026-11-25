<?php

namespace WPO\OTD\Tests\Integration\Services;

use WPO\OTD\Enums\DefaultTaskFields;
use WPO\OTD\Exceptions\InvalidTaskFieldValuesException;
use WPO\OTD\Services\TaskManagerService;
use WPO\OTD\Tests\IntegrationTestCase;

/**
 * A task field core does not define, added the way an add-on adds one, that holds several values per task.
 */
class AddOnTaskFieldTest extends IntegrationTestCase {
	private TaskManagerService $service;

	private int $field_id;

	private const MALFORMED = 'The value must be a single value or a list of single values.';

	public function set_up() {
		parent::set_up();

		$this->service  = $this->make( TaskManagerService::class );
		$this->field_id = (int) $this->service->create_field(
			array(
				'label' => 'Helpers',
				'slug'  => 'helpers',
				'type'  => 'text',
			)
		);
	}

	public function test_a_list_is_stored_and_read_back_in_the_order_it_was_sent(): void {
		$task = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '12', '11', '13' ) ) ) );

		$this->assertSame( array( '12', '11', '13' ), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertSame( array( '12', '11', '13' ), $this->raw_values( $task ) );
		$this->assertSame( array( '12', '11', '13' ), $this->raw_values( $this->service->get_task_with_fields( $task['id'] ) ) );

		$listed = array_column( $this->service->get_all_tasks_with_fields(), null, 'id' );
		$this->assertSame( array( '12', '11', '13' ), $this->raw_values( $listed[ $task['id'] ] ) );
	}

	public function test_a_list_sent_on_update_replaces_the_stored_values_and_an_empty_list_clears_them(): void {
		$task = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '1', '2' ) ), $this->order( '50' ) ) );

		$this->service->update_task( $task['id'], array(), array( $this->helpers( array( '3', '1' ) ) ) );
		$this->assertSame( array( '3', '1' ), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertSame( '50', $this->field_value( $task['id'], DefaultTaskFields::ORDER ), 'A field not sent keeps its value.' );

		$this->service->update_task( $task['id'], array(), array( $this->helpers( array() ) ) );
		$this->assertSame( array(), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertNull( $this->raw_values( $this->service->get_task_with_fields( $task['id'] ) ) );
	}

	public function test_a_change_to_a_list_is_reported_with_both_values_as_lists(): void {
		$task     = $this->service->create_task( 'Pack', '' );
		$reported = array();
		add_action(
			'wpo_otd_task_updated',
			static function ( $task_id, $task_data, $updated_fields ) use ( &$reported ) {
				$reported[] = $updated_fields;
			},
			10,
			3
		);

		$this->service->update_task( $task['id'], array(), array( $this->helpers( array( '5' ) ) ) );
		$this->service->update_task( $task['id'], array(), array( $this->helpers( array( '5', '7' ) ) ) );
		$this->service->update_task( $task['id'], array(), array( $this->helpers( array( '7', '5' ) ) ) );
		$this->service->update_task( $task['id'], array(), array( $this->helpers( array( '7' ) ) ) );
		$this->service->update_task( $task['id'], array(), array( $this->helpers( array() ) ) );

		$this->assertSame(
			array(
				array( 'helpers' => array( 'old_value' => array(), 'new_value' => array( '5' ) ) ),
				array( 'helpers' => array( 'old_value' => array( '5' ), 'new_value' => array( '5', '7' ) ) ),
				array(),
				array( 'helpers' => array( 'old_value' => array( '7', '5' ), 'new_value' => array( '7' ) ) ),
				array( 'helpers' => array( 'old_value' => array( '7' ), 'new_value' => array() ) ),
			),
			$reported,
			'The same values in another order are no change.'
		);
	}

	public function test_a_single_value_keeps_its_old_value_as_a_single_value(): void {
		$task     = $this->service->create_task( 'Pack', '', array( $this->helpers( 'one' ) ) );
		$reported = null;
		add_action(
			'wpo_otd_task_updated',
			static function ( $task_id, $task_data, $updated_fields ) use ( &$reported ) {
				$reported = $updated_fields;
			},
			10,
			3
		);

		$this->service->update_task( $task['id'], array(), array( $this->helpers( 'two' ) ) );

		$this->assertSame( array( 'helpers' => array( 'old_value' => 'one', 'new_value' => 'two' ) ), $reported );
	}

	public function test_the_filter_gets_each_value_sent_and_its_result_is_stored(): void {
		$calls = array();
		add_filter(
			'wpo_otd_task_set_field_value',
			static function ( $value, $field, $task_id ) use ( &$calls ) {
				$calls[] = array( $field->slug, $value, $task_id );

				return 'helpers' === $field->slug ? array_values( array_unique( array_map( 'trim', $value ) ) ) : $value;
			},
			10,
			3
		);
		$created = null;
		add_action(
			'wpo_otd_task_created',
			static function ( $task_id, $task, $field_values ) use ( &$created ) {
				$created = $field_values;
			},
			10,
			3
		);

		$task = $this->service->create_task( 'Pack', '', array( $this->helpers( array( ' 7', '7', '8' ) ), $this->order( '50' ) ) );

		$this->assertSame( array( '7', '8' ), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertSame( array( '7', '8' ), $created[ $this->field_id ] );
		$this->assertSame(
			array( array( 'helpers', array( ' 7', '7', '8' ), null ), array( 'order', '50', null ) ),
			$calls,
			'Only the values sent are filtered, not those core sets itself, and a new task has no ID yet.'
		);

		$calls = array();
		$this->service->update_task( $task['id'], array(), array( $this->helpers( array( '9 ', '9' ) ) ) );

		$this->assertSame( array( '9' ), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertSame( array( array( 'helpers', array( '9 ', '9' ), $task['id'] ) ), $calls );
	}

	public function test_a_value_the_filter_turns_to_null_clears_the_field(): void {
		$task = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '1', '2' ) ) ) );
		add_filter( 'wpo_otd_task_set_field_value', '__return_null' );

		$this->service->update_task( $task['id'], array(), array( $this->helpers( array( '3' ) ) ) );

		$this->assertSame( array(), $this->field_values( $task['id'], $this->field_id ) );
	}

	public function test_a_null_sent_on_update_clears_the_field_through_the_filter_and_is_reported(): void {
		$task     = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '1', '2' ) ), $this->order( '50' ) ) );
		$filtered = array();
		$reported = array();
		add_filter(
			'wpo_otd_task_set_field_value',
			static function ( $value, $field ) use ( &$filtered ) {
				$filtered[ $field->slug ] = $value;

				return $value;
			},
			10,
			2
		);
		add_action(
			'wpo_otd_task_updated',
			static function ( $task_id, $task_data, $updated_fields ) use ( &$reported ) {
				$reported[] = $updated_fields;
			},
			10,
			3
		);

		$this->service->update_task( $task['id'], array(), array( $this->helpers( null ) ) );

		$this->assertSame( array( 'helpers' => null ), $filtered, 'The filter gets the null.' );
		$this->assertSame( array(), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertSame( '50', $this->field_value( $task['id'], DefaultTaskFields::ORDER ), 'A field left out keeps its value.' );
		$this->assertSame(
			array( array( 'helpers' => array( 'old_value' => array( '1', '2' ), 'new_value' => null ) ) ),
			$reported
		);
	}

	public function test_an_entry_without_a_value_changes_nothing(): void {
		$task = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '1' ) ) ) );

		$this->service->update_task( $task['id'], array(), array( array( 'field_id' => $this->field_id ) ) );

		$this->assertSame( array( '1' ), $this->field_values( $task['id'], $this->field_id ) );
	}

	/**
	 * @dataProvider empty_required_value_provider
	 */
	public function test_a_required_field_refuses_an_empty_value_and_nothing_changes( int $field_id, string $slug, mixed $value ): void {
		$task     = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '1' ) ) ) );
		$required = $this->field_values( $task['id'], $field_id );

		$refusal = $this->catch_refusal(
			fn() => $this->service->update_task(
				$task['id'],
				array(),
				array(
					array(
						'field_id' => $field_id,
						'value'    => $value,
					),
					$this->helpers( array( '2' ) ),
				)
			)
		);

		$this->assertSame( array( $slug => array( 'This field is required and cannot be cleared.' ) ), $refusal->get_errors() );
		$this->assertNotSame( array(), $required );
		$this->assertSame( $required, $this->field_values( $task['id'], $field_id ) );
		$this->assertSame( array( '1' ), $this->field_values( $task['id'], $this->field_id ) );
	}

	public function empty_required_value_provider(): array {
		$cases = array();

		foreach ( array( 'status' => DefaultTaskFields::STATUS, 'position' => DefaultTaskFields::POSITION ) as $slug => $field_id ) {
			foreach (
				array(
					'null'                 => null,
					'an empty string'      => '',
					'an empty list'        => array(),
					'a list of one empty'  => array( '' ),
					'a list of empties'    => array( '', null ),
				) as $label => $value
			) {
				$cases[ "{$slug}, {$label}" ] = array( $field_id, $slug, $value );
			}
		}

		return $cases;
	}

	/**
	 * @dataProvider single_value_field_provider
	 */
	public function test_a_list_for_one_of_cores_single_value_fields_is_refused_on_create( int $field_id, string $slug ): void {
		$refusal = $this->catch_refusal(
			fn() => $this->service->create_task( 'Pack', '', array( array( 'field_id' => $field_id, 'value' => array( '2' ) ), $this->helpers( array( '1' ) ) ) )
		);

		$this->assertSame( array( $slug => array( 'This field takes a single value, not a list.' ) ), $refusal->get_errors() );
		$this->assertSame( 0, $this->count_rows( 'tasks' ) );
	}

	/**
	 * @dataProvider single_value_field_provider
	 */
	public function test_a_list_for_one_of_cores_single_value_fields_is_refused_on_update( int $field_id, string $slug ): void {
		$task   = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '1' ) ) ) );
		$stored = $this->field_values( $task['id'], $field_id );

		$refusal = $this->catch_refusal(
			fn() => $this->service->update_task( $task['id'], array(), array( array( 'field_id' => $field_id, 'value' => array( '2' ) ), $this->helpers( array( '3' ) ) ) )
		);

		$this->assertSame( array( $slug => array( 'This field takes a single value, not a list.' ) ), $refusal->get_errors() );
		$this->assertSame( $stored, $this->field_values( $task['id'], $field_id ) );
		$this->assertSame( array( '1' ), $this->field_values( $task['id'], $this->field_id ) );
	}

	public function single_value_field_provider(): array {
		return array(
			'status'        => array( DefaultTaskFields::STATUS, 'status' ),
			'position'      => array( DefaultTaskFields::POSITION, 'position' ),
			'creator'       => array( DefaultTaskFields::CREATOR, 'creator' ),
			'due date'      => array( DefaultTaskFields::DUE_DATE, 'due_date' ),
			'done date'     => array( DefaultTaskFields::DONE_DATE, 'done_date' ),
			'archived date' => array( DefaultTaskFields::ARCHIVED_DATE, 'archived_date' ),
			'priority'      => array( DefaultTaskFields::PRIORITY, 'priority' ),
		);
	}

	public function test_a_status_sent_as_a_list_of_its_option_is_refused_and_the_task_stays_in_its_column(): void {
		$task   = $this->service->create_task( 'Pack', '' );
		$status = $this->field_value( $task['id'], DefaultTaskFields::STATUS );
		$doing  = (string) $this->status_option_id( 'in_progress' );

		$refusal = $this->catch_refusal(
			fn() => $this->service->update_task( $task['id'], array(), array( array( 'field_id' => DefaultTaskFields::STATUS, 'value' => array( $doing ) ) ) )
		);

		$this->assertSame( array( 'status' => array( 'This field takes a single value, not a list.' ) ), $refusal->get_errors() );
		$this->assertSame( $status, $this->field_value( $task['id'], DefaultTaskFields::STATUS ) );
	}

	public function test_the_order_field_still_takes_a_list(): void {
		$task = $this->service->create_task( 'Pack', '', array( array( 'field_id' => DefaultTaskFields::ORDER, 'value' => array( '50', '51' ) ) ) );

		$this->assertSame( array( '50', '51' ), $this->field_values( $task['id'], DefaultTaskFields::ORDER ) );

		$this->service->update_task( $task['id'], array(), array( array( 'field_id' => DefaultTaskFields::ORDER, 'value' => array( '52' ) ) ) );

		$this->assertSame( array( '52' ), $this->field_values( $task['id'], DefaultTaskFields::ORDER ) );
	}

	public function test_an_empty_list_still_clears_one_of_cores_single_value_fields(): void {
		$high = (string) $this->priority_option_id( 'high' );
		$task = $this->service->create_task( 'Pack', '', array( array( 'field_id' => DefaultTaskFields::PRIORITY, 'value' => $high ) ) );

		$this->service->update_task( $task['id'], array(), array( array( 'field_id' => DefaultTaskFields::PRIORITY, 'value' => array() ) ) );

		$this->assertSame( array(), $this->field_values( $task['id'], DefaultTaskFields::PRIORITY ) );
	}

	public function test_a_value_refused_on_create_saves_nothing(): void {
		$this->refuse_helpers();
		$announced = false;
		add_action(
			'wpo_otd_task_created',
			static function () use ( &$announced ) {
				$announced = true;
			}
		);

		$exception = $this->catch_refusal(
			fn() => $this->service->create_task( 'Pack', '', array( $this->helpers( array( '5' ) ), $this->order( '50' ) ) )
		);

		$this->assertSame( array( 'helpers' => array( 'No helpers here.', 'Not today.' ) ), $exception->get_errors() );
		$this->assertSame( 0, $this->count_rows( 'tasks' ) );
		$this->assertSame( 0, $this->count_rows( 'task_field_values' ) );
		$this->assertFalse( $announced );
	}

	public function test_a_value_refused_on_update_changes_nothing_of_the_task(): void {
		$todo = $this->status_option_id( 'not_started' );
		$task = $this->service->create_task(
			'Before',
			'Old',
			array( $this->helpers( array( '1' ) ), array( 'field_id' => DefaultTaskFields::STATUS, 'value' => $todo ) )
		);
		$this->refuse_helpers();
		$announced = false;
		add_action(
			'wpo_otd_task_updated',
			static function () use ( &$announced ) {
				$announced = true;
			}
		);

		$this->catch_refusal(
			fn() => $this->service->update_task(
				$task['id'],
				array( 'title' => 'After', 'description' => 'New' ),
				array(
					array( 'field_id' => DefaultTaskFields::STATUS, 'value' => $this->status_option_id( 'done' ) ),
					$this->helpers( array( '2' ) ),
				)
			)
		);

		$stored = $this->service->get_task( $task['id'] );
		$this->assertSame( array( 'Before', 'Old' ), array( $stored->title, $stored->description ) );
		$this->assertSame( array( '1' ), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertSame( (string) $todo, $this->field_value( $task['id'], DefaultTaskFields::STATUS ) );
		$this->assertNull( $this->field_value( $task['id'], DefaultTaskFields::DONE_DATE ) );
		$this->assertFalse( $announced );
	}

	public function test_the_errors_of_every_refused_field_are_reported_together(): void {
		add_filter(
			'wpo_otd_task_set_field_value',
			static fn( $value, $field ) => new \WP_Error( 'refused', '', array( 'field' => $field->slug ) ),
			10,
			2
		);

		$exception = $this->catch_refusal(
			fn() => $this->service->create_task( 'Pack', '', array( $this->helpers( array( '5' ) ), $this->order( '50' ) ) )
		);

		$this->assertSame(
			array(
				'helpers' => array( 'The value is not valid.' ),
				'order'   => array( 'The value is not valid.' ),
			),
			$exception->get_errors(),
			'Core\'s own fields are filtered too, and a refusal without a message gets one.'
		);
	}

	/**
	 * @dataProvider malformed_value_provider
	 */
	public function test_a_malformed_value_is_refused_on_create_and_nothing_is_saved( mixed $value ): void {
		$exception = $this->catch_refusal(
			fn() => $this->service->create_task( 'Pack', '', array( $this->helpers( $value ), $this->order( '50' ) ) )
		);

		$this->assertSame( array( 'helpers' => array( self::MALFORMED ) ), $exception->get_errors() );
		$this->assertSame( 0, $this->count_rows( 'tasks' ) );
		$this->assertSame( 0, $this->count_rows( 'task_field_values' ) );
	}

	/**
	 * @dataProvider malformed_value_provider
	 */
	public function test_a_malformed_value_is_refused_on_update_and_nothing_changes( mixed $value ): void {
		$task = $this->service->create_task( 'Before', 'Old', array( $this->helpers( array( '1' ) ), $this->order( '50' ) ) );

		$exception = $this->catch_refusal(
			fn() => $this->service->update_task(
				$task['id'],
				array( 'title' => 'After', 'description' => 'New' ),
				array( $this->order( '60' ), $this->helpers( $value ) )
			)
		);

		$this->assertSame( array( 'helpers' => array( self::MALFORMED ) ), $exception->get_errors() );
		$stored = $this->service->get_task( $task['id'] );
		$this->assertSame( array( 'Before', 'Old' ), array( $stored->title, $stored->description ) );
		$this->assertSame( array( '1' ), $this->field_values( $task['id'], $this->field_id ) );
		$this->assertSame( '50', $this->field_value( $task['id'], DefaultTaskFields::ORDER ) );
	}

	public function malformed_value_provider(): array {
		return array(
			'nested list'          => array( array( array( 'a' ) ) ),
			'object as array'      => array( array( 'a' => '1' ) ),
			'list holding objects' => array( array( array( 'a' => '1' ) ) ),
			'object'               => array( (object) array( 'a' => '1' ) ),
		);
	}

	public function test_a_malformed_value_the_filter_returns_is_refused_with_the_other_refusals(): void {
		add_filter(
			'wpo_otd_task_set_field_value',
			static fn( $value, $field ) => match ( $field->slug ) {
				'helpers' => array( array( '7' ) ),
				'order'   => new \WP_Error( 'no_order', 'No such order.' ),
				default   => $value,
			},
			10,
			2
		);

		$exception = $this->catch_refusal(
			fn() => $this->service->create_task( 'Pack', '', array( $this->helpers( array( '7' ) ), $this->order( '50' ) ) )
		);

		$this->assertSame(
			array(
				'helpers' => array( self::MALFORMED ),
				'order'   => array( 'No such order.' ),
			),
			$exception->get_errors()
		);
		$this->assertSame( 0, $this->count_rows( 'tasks' ) );
	}

	public function test_a_field_id_that_names_no_field_is_not_filtered_and_keeps_its_old_handling(): void {
		$filtered = array();
		add_filter(
			'wpo_otd_task_set_field_value',
			static function ( $value, $field ) use ( &$filtered ) {
				$filtered[] = $field->slug;

				return $value;
			},
			10,
			2
		);
		$task = $this->service->create_task( 'Pack', '' );

		$this->service->update_task( $task['id'], array(), array( array( 'field_id' => 999999, 'value' => 'lost' ) ) );

		$this->assertSame( array(), $filtered );
		$this->assertSame( array(), $this->field_values( $task['id'], 999999 ), 'Skipped on update.' );

		global $wpdb;
		add_filter( 'wpo_otd_logging_enabled', '__return_false' );
		$suppressed = $wpdb->suppress_errors( true );
		$refused    = null;

		try {
			$this->service->create_task( 'Ghost', '', array( array( 'field_id' => 999999, 'value' => 'lost' ) ) );
		} catch ( \Exception $exception ) {
			$refused = $exception->getMessage();
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertStringStartsWith( 'Failed to save the task\'s field values.', (string) $refused, 'The foreign key refuses it.' );
		$this->assertSame( array(), $filtered );
		$this->assertSame( 1, $this->count_rows( 'tasks' ), 'The task is removed again.' );
	}

	public function test_deleting_a_task_removes_its_values_and_archiving_keeps_them(): void {
		$task = $this->service->create_task( 'Pack', '', array( $this->helpers( array( '1', '2' ) ) ) );

		$this->service->archive_task( $task['id'] );
		$this->service->unarchive_task( $task['id'] );
		$this->assertSame( array( '1', '2' ), $this->field_values( $task['id'], $this->field_id ) );

		$this->service->delete_task( $task['id'] );
		$this->assertSame( array(), $this->field_values( $task['id'], $this->field_id ) );
	}

	/**
	 * Refuse every value of the add-on field, with two messages.
	 *
	 * @return void
	 */
	private function refuse_helpers(): void {
		add_filter(
			'wpo_otd_task_set_field_value',
			static function ( $value, $field ) {
				if ( 'helpers' !== $field->slug ) {
					return $value;
				}

				$error = new \WP_Error( 'no_helpers', 'No helpers here.' );
				$error->add( 'not_today', 'Not today.' );

				return $error;
			},
			10,
			2
		);
	}

	/**
	 * Run code expected to refuse field values, and return the refusal.
	 *
	 * @param callable $run
	 *
	 * @return InvalidTaskFieldValuesException
	 */
	private function catch_refusal( callable $run ): InvalidTaskFieldValuesException {
		try {
			$run();
		} catch ( InvalidTaskFieldValuesException $exception ) {
			return $exception;
		}

		$this->fail( 'The field values were not refused.' );
	}

	/**
	 * A field value entry for the order field.
	 *
	 * @param string $order_id
	 *
	 * @return array
	 */
	private function order( string $order_id ): array {
		return array(
			'field_id' => DefaultTaskFields::ORDER,
			'value'    => $order_id,
		);
	}

	/**
	 * A field value entry for the add-on field.
	 *
	 * @param mixed $value
	 *
	 * @return array
	 */
	private function helpers( mixed $value ): array {
		return array(
			'field_id' => $this->field_id,
			'value'    => $value,
		);
	}

	/**
	 * The raw values a task read with its fields holds for the add-on field.
	 *
	 * @param array $task
	 *
	 * @return array|null Null when the field has none.
	 */
	private function raw_values( array $task ): ?array {
		$fields = array_column( $task['fields'], null, 'slug' );

		return null === $fields['helpers']['values'] ? null : array_column( $fields['helpers']['values'], 'raw' );
	}
}
