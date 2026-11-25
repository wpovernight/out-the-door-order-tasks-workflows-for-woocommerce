<?php

namespace WPO\OTD\Tests\Unit\Exceptions;

use WPO\OTD\Exceptions\InvalidTaskFieldValuesException;
use WPO\OTD\Tests\TestCase;

class InvalidTaskFieldValuesExceptionTest extends TestCase {
	public function test_it_keeps_the_errors_of_each_field_and_names_them_in_its_message(): void {
		$errors    = array(
			'helpers' => array( 'Pick someone.', 'Not today.' ),
			'order'   => array( 'No such order.' ),
		);
		$exception = new InvalidTaskFieldValuesException( $errors );

		$this->assertSame( $errors, $exception->get_errors() );
		$this->assertSame(
			'Invalid task field values. helpers: Pick someone. Not today.; order: No such order.',
			$exception->getMessage()
		);
		$this->assertNotInstanceOf( \InvalidArgumentException::class, $exception, 'The REST API reads that as a missing task.' );
	}
}
