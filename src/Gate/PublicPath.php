<?php

declare(strict_types=1);

namespace VectorMU\Gate;

/**
 * A site's public paths: requests whose path matches one pass the preview
 * gate without a cookie.
 *
 * An entry is an exact path, such as `/stripe/webhook`, or a prefix ending
 * in `/*`, such as `/hooks/*`, which matches `/hooks` and everything under
 * `/hooks/`. Entries start with `/`, are at most 200 bytes, use only RFC 3986
 * unreserved and sub-delimiter characters, `:`, `@`, and `/`, and have no
 * `//`, `.` or `..` segment; `/`, `/*`, and the gate's own `/__vector`
 * paths are refused. A request compares its raw path, before any `?`, byte
 * for byte; one with `%`, `\`, `//`, a dot segment, or a byte outside
 * printable ASCII never matches, since the server could serve a different
 * path from the one compared.
 *
 * Tested against the fixed vectors in
 * tests/fixtures/public-path-vectors.json, which the dev gate shares.
 */
final class PublicPath {

	public const MAX_PATHS = 20;

	public const MAX_PATH_LENGTH = 200;

	private const PREFIX_SUFFIX = '/*';

	private const RESERVED = [ '/__vector', '/__vector_gate_check' ];

	/**
	 * @param array<string, true> $exact    Exact entries.
	 * @param list<string>        $prefixes Prefix entries without their `/*`.
	 */
	private function __construct(
		private readonly array $exact,
		private readonly array $prefixes
	) {
	}

	/**
	 * A set that matches nothing.
	 */
	public static function none(): self {
		return new self( [], [] );
	}

	/**
	 * Compiles a list of entries.
	 *
	 * @throws GateException When the list or an entry is invalid.
	 */
	public static function compile( mixed $paths ): self {
		if ( ! is_array( $paths ) || ! array_is_list( $paths ) ) {
			throw new GateException( 'public paths are not a list' );
		}

		if ( count( $paths ) > self::MAX_PATHS ) {
			throw new GateException( 'too many public paths' );
		}

		$exact    = [];
		$prefixes = [];
		$seen     = [];

		foreach ( $paths as $path ) {
			if ( ! is_string( $path ) || ! self::valid( $path ) ) {
				throw new GateException( 'invalid public path' );
			}

			if ( isset( $seen[ $path ] ) ) {
				throw new GateException( 'repeated public path' );
			}

			$seen[ $path ] = true;

			[ $base, $prefix ] = self::split( $path );

			if ( $prefix ) {
				$prefixes[] = $base;
			} else {
				$exact[ $base ] = true;
			}
		}

		return new self( $exact, $prefixes );
	}

	/**
	 * Whether $path is a valid entry.
	 */
	public static function valid( string $path ): bool {
		if ( '' === $path || strlen( $path ) > self::MAX_PATH_LENGTH ) {
			return false;
		}

		[ $base ] = self::split( $path );

		if ( '' === $base || '/' === $base ) {
			return false;
		}

		if ( strspn( $base, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~!$&\'()+,;=:@/' ) !== strlen( $base ) ) {
			return false;
		}

		if ( ! self::clean( $base ) || ( str_ends_with( $base, '/' ) && str_ends_with( $path, self::PREFIX_SUFFIX ) ) ) {
			return false;
		}

		foreach ( self::RESERVED as $reserved ) {
			if ( self::covers( $base, $reserved ) || self::under( $base, $reserved ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether this set matches nothing.
	 */
	public function isEmpty(): bool {
		return [] === $this->exact && [] === $this->prefixes;
	}

	/**
	 * Whether a request's raw target (REQUEST_URI) is public.
	 */
	public function matches( string $requestUri ): bool {
		if ( $this->isEmpty() ) {
			return false;
		}

		$path = explode( '?', $requestUri, 2 )[0];

		if ( ! self::requestPathOk( $path ) ) {
			return false;
		}

		if ( isset( $this->exact[ $path ] ) ) {
			return true;
		}

		foreach ( $this->prefixes as $base ) {
			if ( self::covers( $base, $path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An entry without a trailing `/*`, and whether it had one.
	 *
	 * @return array{0: string, 1: bool}
	 */
	private static function split( string $path ): array {
		if ( str_ends_with( $path, self::PREFIX_SUFFIX ) ) {
			return [ substr( $path, 0, -strlen( self::PREFIX_SUFFIX ) ), true ];
		}

		return [ $path, false ];
	}

	/**
	 * Whether prefix entry $base matches $path: $path is $base, or under it.
	 */
	private static function covers( string $base, string $path ): bool {
		return $path === $base || self::under( $path, $base );
	}

	/**
	 * Whether $path is strictly below $base, on a segment boundary.
	 */
	private static function under( string $path, string $base ): bool {
		return str_starts_with( $path, $base . '/' );
	}

	/**
	 * Whether $path starts with `/` and has no `//` and no `.` or `..` segment.
	 */
	private static function clean( string $path ): bool {
		if ( ! str_starts_with( $path, '/' ) || str_contains( $path, '//' ) ) {
			return false;
		}

		foreach ( explode( '/', substr( $path, 1 ) ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a request's raw path is safe to compare: clean, printable
	 * ASCII, with no `%` or `\`.
	 */
	private static function requestPathOk( string $path ): bool {
		if ( 1 === preg_match( '/[\x00-\x20\x7f-\xff%\\\\]/', $path ) ) {
			return false;
		}

		return self::clean( $path );
	}
}
