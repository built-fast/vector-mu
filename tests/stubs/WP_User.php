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
	 * Keeps options rows in memory, and answers only the queries the login
	 * module makes, which prepare() hands it as a tagged array.
	 */
	class wpdb {
		public string $options = 'wp_options';

		/** @var array<string, string> */
		public array $rows = [];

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

		public function query( string $prepared ): int {
			[ $query, $args ] = json_decode( $prepared, true, 4, JSON_THROW_ON_ERROR );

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
