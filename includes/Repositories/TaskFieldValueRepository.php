<?php

namespace WPO\OTD\Repositories;

use WPO\OTD\Models\TaskFieldValue;

defined( 'ABSPATH' ) || exit;

class TaskFieldValueRepository extends BaseRepository {
	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct( 'task_field_values', TaskFieldValue::class );
	}

	/**
	 * Find a TaskFieldValue by field ID and task ID.
	 *
	 * @param int $task_id
	 * @param int $field_id
	 *
	 * @return TaskFieldValue|null
	 */
	public function find_by_task_and_field( int $task_id, int $field_id ): ?TaskFieldValue {
		return $this
			->where( 'task_id', $task_id )
			->where( 'field_id', $field_id )
			->first();
	}

	/**
	 * Delete a field value by task ID and field ID. No-op if it doesn't exist.
	 *
	 * @param int $task_id
	 * @param int $field_id
	 *
	 * @return void
	 */
	public function delete_by_task_and_field( int $task_id, int $field_id ): void {
		$this->where( 'task_id', $task_id )
		     ->where( 'field_id', $field_id )
		     ->delete_raw();
	}

	/**
	 * Delete one value of a field from every task that holds it, in one transaction: the rows are read with a lock,
	 * so the IDs returned are those of the tasks whose rows were deleted.
	 *
	 * @param int    $field_id
	 * @param string $value    Compared as stored.
	 *
	 * @return int[]|false The IDs of the tasks that held the value, each once; false when the database failed.
	 * @throws \Throwable
	 */
	public function delete_value_of_field( int $field_id, string $value ): array|false {
		return $this->transaction(
			function () use ( $field_id, $value ) {
				$rows = $this->select( array( 'task_id' ) )
					->where( 'field_id', $field_id )
					->where( 'value', $value )
					->lock_for_update()
					->get( true );

				if ( '' !== $this->get_last_db_error() ) {
					return false;
				}

				if ( empty( $rows ) ) {
					return array();
				}

				$deleted = $this->where( 'field_id', $field_id )
					->where( 'value', $value )
					->delete_raw();

				if ( false === $deleted ) {
					return false;
				}

				return array_values(
					array_unique( array_map( static fn( array $row ): int => (int) $row['task_id'], $rows ) )
				);
			}
		);
	}

	/**
	 * Update multiple field values for a task.
	 * Deletes existing values and inserts new ones in a transaction.
	 *
	 * @param int $task_id
	 * @param array<int, mixed> $field_values Field ID => value (string or array of strings)
	 *
	 * @return int|false Number of rows inserted or false on failure.
	 * @throws \Throwable
	 */
	public function update_task_multiple_field_values( int $task_id, array $field_values ): int|false {
		if ( empty( $field_values ) ) {
			return 0;
		}

		$field_ids = array_map( 'intval', array_keys( $field_values ) );

		$rows     = array();
		$bindings = array();

		foreach ( $field_values as $field_id => $value ) {
			// null means "delete this field value without re-inserting".
			if ( is_null( $value ) ) {
				continue;
			}

			$field_id = (int) $field_id;

			foreach ( (array) $value as $single ) {
				$rows[]     = '(%d, %d, %s)';
				$bindings[] = $task_id;
				$bindings[] = $field_id;
				$bindings[] = $single;
			}
		}

		return $this->transaction( function () use ( $task_id, $field_ids, $rows, $bindings ) {
			$this->where( 'task_id', $task_id )
			     ->where( 'field_id', 'IN', $field_ids )
			     ->delete_raw();

			// If all values were null (delete-only), skip the insert.
			if ( empty( $rows ) ) {
				return 0;
			}

			return $this->insert_raw(
				'`task_id`, `field_id`, `value`',
				$rows,
				$bindings
			);
		} );
	}
}
