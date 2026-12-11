<?php

namespace WPO\OTD\Tests\Integration\Core;

use WPO\OTD\Core\Lock;
use WPO\OTD\Tests\IntegrationTestCase;

class LockTest extends IntegrationTestCase {
	private Lock $lock;

	private Lock $other;

	public function set_up() {
		parent::set_up();

		$this->lock = new Lock();

		$connection = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$connection->set_prefix( $GLOBALS['wpdb']->prefix );
		$this->other = Lock::on( $connection );
	}

	public function test_a_lock_keeps_other_connections_out_until_released(): void {
		$this->assertTrue( $this->lock->acquire( 'job', 0 ) );
		$this->assertTrue( $this->lock->acquire( 'job', 0 ), 'A connection may take a lock it holds.' );
		$this->assertFalse( $this->other->acquire( 'job', 0 ) );

		$this->lock->release( 'job' );
		$this->lock->release( 'job' );

		$this->assertTrue( $this->other->acquire( 'job', 0 ) );
		$this->other->release( 'job' );
	}

	public function test_running_holds_the_lock_and_releases_it(): void {
		$held = null;

		$result = $this->lock->run(
			'job',
			function () use ( &$held ) {
				$held = ! $this->other->acquire( 'job', 0 );

				return 'ran';
			},
			static fn() => 'busy'
		);

		$this->assertSame( 'ran', $result );
		$this->assertTrue( $held );
		$this->assert_free();
	}

	public function test_a_change_that_throws_releases_the_lock(): void {
		try {
			$this->lock->run(
				'job',
				static function (): never {
					throw new \RuntimeException( 'Failed.' );
				},
				static fn() => 'busy'
			);
			$this->fail( 'The exception is passed on.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Failed.', $e->getMessage() );
		}

		$this->assert_free();
	}

	public function test_nothing_runs_while_another_connection_holds_the_lock(): void {
		$this->assertTrue( $this->other->acquire( 'job', 0 ) );

		try {
			$this->assertSame( 'busy', $this->lock->run( 'job', static fn() => 'ran', static fn() => 'busy', 0 ) );
		} finally {
			$this->other->release( 'job' );
		}
	}

	public function test_a_change_runs_without_a_lock_the_database_refuses(): void {
		$this->fail_queries( '/GET_LOCK/' );

		$this->assertSame( 'ran', $this->lock->run( 'job', static fn() => 'ran', static fn() => 'busy' ) );
	}

	public function test_lock_names_are_scoped_to_the_site(): void {
		$connection = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$connection->set_prefix( 'other_site_' );

		$this->assertTrue( $this->lock->acquire( 'job', 0 ) );

		try {
			$this->assertTrue( Lock::on( $connection )->acquire( 'job', 0 ) );
			Lock::on( $connection )->release( 'job' );
		} finally {
			$this->lock->release( 'job' );
		}
	}

	/**
	 * Assert that another connection can take the lock.
	 *
	 * @return void
	 */
	private function assert_free(): void {
		$this->assertTrue( $this->other->acquire( 'job', 0 ) );
		$this->other->release( 'job' );
	}
}
