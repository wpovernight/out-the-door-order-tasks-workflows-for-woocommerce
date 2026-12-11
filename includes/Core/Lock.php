<?php

namespace WPO\OTD\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Named database locks, which keep two requests from changing the same thing at once. A lock is held until it is
 * released or the request's database connection ends, and a connection may take a lock it holds already.
 *
 * MySQL lock names are shared by every database on the server, so each name is scoped to this site's database and
 * table prefix.
 */
final class Lock {
	/**
	 * The connection the locks are taken on, or null for WordPress's.
	 *
	 * @var \wpdb|null
	 */
	private ?\wpdb $connection = null;

	/**
	 * Locks taken on a given connection.
	 *
	 * @param \wpdb $connection
	 *
	 * @return self
	 */
	public static function on( \wpdb $connection ): self {
		$lock             = new self();
		$lock->connection = $connection;

		return $lock;
	}

	/**
	 * Take a lock.
	 *
	 * @param string $name
	 * @param int    $timeout Seconds to wait while another connection holds the lock.
	 *
	 * @return bool|null True when taken, false when another connection still held it after the timeout, null when
	 *                   the database could not take it.
	 */
	public function acquire( string $name, int $timeout = 3 ): ?bool {
		$wpdb  = $this->connection();
		$query = $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $this->server_name( $name ), $timeout );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared on the line above.
		$result = $wpdb->get_var( $query );

		return null === $result ? null : '1' === (string) $result;
	}

	/**
	 * Release a lock this connection took.
	 *
	 * @param string $name
	 *
	 * @return void
	 */
	public function release( string $name ): void {
		$wpdb  = $this->connection();
		$query = $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $this->server_name( $name ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $query is prepared on the line above.
		$wpdb->query( $query );
	}

	/**
	 * Run a change while holding a lock.
	 *
	 * When the database refuses the lock outright, rather than waiting for it, the change runs without it, which is
	 * logged: a server that refuses named locks would otherwise block every change.
	 *
	 * @template T
	 * @param string        $name
	 * @param callable(): T $callback  The change.
	 * @param callable(): T $when_busy Run instead when another connection still holds the lock after the timeout.
	 * @param int           $timeout   Seconds to wait while another connection holds the lock.
	 *
	 * @return T
	 */
	public function run( string $name, callable $callback, callable $when_busy, int $timeout = 3 ): mixed {
		$locked = $this->acquire( $name, $timeout );

		if ( null === $locked ) {
			Logger::warning( "A change runs without the {$name} lock, which the database refused: " . $this->connection()->last_error );

			return $callback();
		}

		if ( ! $locked ) {
			return $when_busy();
		}

		try {
			return $callback();
		} finally {
			$this->release( $name );
		}
	}

	/**
	 * The server-wide name of a lock of this site, short enough for MySQL's 64 characters.
	 *
	 * @param string $name
	 *
	 * @return string
	 */
	private function server_name( string $name ): string {
		$database = defined( 'DB_NAME' ) ? DB_NAME : '';

		return 'wpo_otd_' . md5( $database . '|' . $this->connection()->prefix . '|' . $name );
	}

	/**
	 * The connection the locks are taken on.
	 *
	 * @return \wpdb
	 */
	private function connection(): \wpdb {
		global $wpdb;

		return $this->connection ?? $wpdb;
	}
}
