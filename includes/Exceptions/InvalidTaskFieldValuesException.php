<?php

namespace WPO\OTD\Exceptions;

use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Task field values were refused, so nothing of the task was saved.
 *
 * Not an InvalidArgumentException, which callers read as a task that does not exist.
 */
final class InvalidTaskFieldValuesException extends Exception {
	/**
	 * @var array<string, string[]>
	 */
	private array $errors;

	/**
	 * Constructor.
	 *
	 * @param array<string, string[]> $errors The messages for each refused field, keyed by its slug.
	 */
	public function __construct( array $errors ) {
		$this->errors = $errors;

		$parts = array();
		foreach ( $errors as $slug => $messages ) {
			$parts[] = $slug . ': ' . implode( ' ', $messages );
		}

		parent::__construct( 'Invalid task field values. ' . implode( '; ', $parts ) );
	}

	/**
	 * The messages for each refused field, keyed by its slug.
	 *
	 * @return array<string, string[]>
	 */
	public function get_errors(): array {
		return $this->errors;
	}
}
