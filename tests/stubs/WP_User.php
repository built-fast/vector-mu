<?php
/**
 * A minimal WP_User and wpdb for unit tests, which run without WordPress.
 */

declare(strict_types=1);

// phpcs:ignoreFile -- stand-ins for core's classes, named as core names them.

if ( ! class_exists( 'WP_User' ) ) {
	class WP_User {
		/**
		 * @param list<string> $roles
		 */
		public function __construct( public int $ID, public string $user_login, public array $roles ) {
		}
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	/**
	 * Keeps options rows and mail counts in memory, and answers only the
	 * queries the login and mail limit modules make, which prepare() hands
	 * it as a tagged array.
	 */
	class wpdb {
		public string $options = 'wp_options';

		public string $base_prefix = 'wp_';

		public string $last_error = '';

		public int $rows_affected = 0;

		/** @var array<string, string> */
		public array $rows = [];

		/** Whether the mail counts table exists. */
		public bool $mailTable = false;

		/** @var array<string, int> The mail counts, by bucket. */
		public array $mailCounts = [];

		/** @var list<string> Every query, as run. */
		public array $queries = [];

		/** A query prefix that fails with an error, or null. */
		public ?string $failOn = null;

		private int $lastInsertId = 0;

		public function get_charset_collate(): string {
			return 'DEFAULT CHARACTER SET utf8mb4';
		}

		public function get_var( string $query ): ?string {
			$this->queries[] = $query;
			$this->last_error = '';

			if ( null !== $this->failOn && str_starts_with( $query, $this->failOn ) ) {
				$this->last_error = 'fake error';

				return null;
			}

			if ( 'SELECT LAST_INSERT_ID()' === $query ) {
				return (string) $this->lastInsertId;
			}

			throw new RuntimeException( 'unexpected query ' . $query );
		}

		/**
		 * @param mixed ...$args
		 * @return string
		 */
		public function prepare( string $query, ...$args ): string {
			return json_encode( [ $query, $args ], JSON_THROW_ON_ERROR );
		}

		public function esc_like( string $text ): string {
			return addcslashes( $text, '_%\\' );
		}

		public function query( string $prepared ): int|bool {
			$this->queries[] = $prepared;
			$this->last_error = '';

			// The create statement has the charset after the prepared part.
			[ $query, $args ] = json_decode( preg_replace( '/ DEFAULT CHARACTER SET utf8mb4\z/', '', $prepared ), true, 4, JSON_THROW_ON_ERROR );

			if ( null !== $this->failOn && str_starts_with( $query, $this->failOn ) ) {
				$this->last_error = 'fake error';

				return false;
			}

			if ( str_starts_with( $query, 'CREATE TABLE IF NOT EXISTS' ) ) {
				$this->mailTable = true;

				return true;
			}

			if ( str_starts_with( $query, 'INSERT INTO' ) ) {
				[ , $bucket ] = $args;

				if ( ! $this->mailTable ) {
					$this->last_error = 'no table';

					return false;
				}

				if ( isset( $this->mailCounts[ $bucket ] ) ) {
					$this->lastInsertId = ++$this->mailCounts[ $bucket ];
					$this->rows_affected = 2;
				} else {
					$this->mailCounts[ $bucket ] = 1;
					$this->rows_affected = 1;
				}

				return $this->rows_affected;
			}

			if ( str_starts_with( $query, 'DELETE FROM %i WHERE bucket' ) ) {
				[ , $cutoff ] = $args;
				$before       = count( $this->mailCounts );
				$this->mailCounts = array_filter( $this->mailCounts, static fn ( string $bucket ): bool => strcmp( $bucket, $cutoff ) >= 0, ARRAY_FILTER_USE_KEY );

				return $before - count( $this->mailCounts );
			}

			if ( str_starts_with( $query, 'INSERT IGNORE' ) ) {
				[ , $name, $value ] = $args;

				if ( isset( $this->rows[ $name ] ) ) {
					return 0;
				}

				$this->rows[ $name ] = $value;

				return 1;
			}

			if ( str_starts_with( $query, 'DELETE' ) ) {
				[ , , $before ] = $args;
				$deleted        = 0;

				foreach ( $this->rows as $name => $value ) {
					if ( str_starts_with( $name, 'vector_login_used_' ) && (int) $value < $before ) {
						unset( $this->rows[ $name ] );
						++$deleted;
					}
				}

				return $deleted;
			}

			throw new RuntimeException( 'unexpected query ' . $query );
		}
	}
}
