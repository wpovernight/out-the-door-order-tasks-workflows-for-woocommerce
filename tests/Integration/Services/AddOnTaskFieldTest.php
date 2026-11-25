<?php

namespace WPO\OTD\Tests\Integration\Services;

use WPO\OTD\Enums\DefaultTaskFields;
use WPO\OTD\Services\TaskManagerService;
use WPO\OTD\Tests\IntegrationTestCase;

/**
 * A task field core does not define, added the way an add-on adds one, that holds several values per task.
 */
class AddOnTaskFieldTest extends IntegrationTestCase {
	private TaskManagerService $service;

	private int $field_id;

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
