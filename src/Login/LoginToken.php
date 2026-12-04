<?php

declare(strict_types=1);

namespace VectorMU\Login;

use JsonException;
use SodiumException;
use stdClass;
use VectorMU\Gate\GateException;
use VectorMU\Gate\Protocol;

/**
 * Verifies vl1 wp-admin login tokens.
 *
 * Format: vl1.<base64url(payload)>.<base64url(signature)>, unpadded, with
 * signature = Ed25519(key, CONTEXT || payload) over the payload bytes
 * exactly as encoded. The prefix and the signing context differ from the
 * gate's vg1 tokens, signed by the same keys, so neither kind of token can
 * pass for the other.
 */
final class LoginToken {

	public const VERSION = 'vl1';

	/** Prefixed to the payload for signing. */
	public const CONTEXT = "vector-wp-login-token-v1\x00";

	/** A token's longest lifetime, in seconds. */
	public const MAX_LIFETIME = 600;

	public const MAX_TOKEN_LENGTH = 1024;

	/** A login's longest length: WordPress's user_login as the platform installs it. */
	public const MAX_LOGIN_LENGTH = 60;

	private const FIELDS = [ 'kid', 'host', 'login', 'sub', 'jti', 'iat', 'exp' ];

	private const STRINGS = [ 'kid', 'host', 'login', 'sub', 'jti' ];

	private function __construct() {
	}

	/**
	 * Checks $token against $keys for a request to $host at $now and
	 * returns its claims. In order: the token's shape and size, its
	 * payload's strict JSON (no unknown fields, the right types), its key ID
	 * among $keys, the signature over the payload as encoded, the claims'
	 * fields, a lifetime of at most MAX_LIFETIME, iat no more than the clock
	 * skew ahead of now, exp no more than the skew behind it, and host. It
	 * doesn't check one-time use.
	 *
	 * @param array<string, string> $keys Raw 32-byte Ed25519 public keys by key ID.
	 * @throws GateException With a reason for logs.
	 */
	public static function verify( string $token, array $keys, string $host, int $now ): LoginClaims {
		if ( strlen( $token ) > self::MAX_TOKEN_LENGTH ) {
			throw new GateException( 'login token too long' );
		}

		$parts = explode( '.', $token );

		if ( self::VERSION !== $parts[0] ) {
			throw new GateException( 'not a vl1 token' );
		}

		if ( 3 !== count( $parts ) ) {
			throw new GateException( 'login token is not three dot-separated parts' );
		}

		$payload = Protocol::base64UrlDecode( $parts[1] );

		if ( null === $payload || '' === $payload ) {
			throw new GateException( 'login token payload is not unpadded base64url' );
		}

		$signature = Protocol::base64UrlDecode( $parts[2] );

		if ( null === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
			throw new GateException( 'login token signature is not 64 bytes of unpadded base64url' );
		}

		$claims = self::decode( $payload );
		$key    = $keys[ $claims->kid ] ?? null;

		if ( null === $key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key ) ) {
			throw new GateException( 'login token key ID unknown' );
		}

		if ( ! self::signatureValid( $signature, self::CONTEXT . $payload, $key ) ) {
			throw new GateException( 'login token signature bad' );
		}

		self::validate( $claims );

		if ( $claims->iat > $now + Protocol::CLOCK_SKEW ) {
			throw new GateException( 'login token not valid yet' );
		}

		if ( $now > $claims->exp + Protocol::CLOCK_SKEW ) {
			throw new GateException( 'login token expired' );
		}

		if ( $claims->host !== $host ) {
			throw new GateException( 'login token for another host' );
		}

		return $claims;
	}

	/**
	 * Whether $login is 1 to 60 lowercase letters, digits, '.', '_', or
	 * '-', starting with a letter or digit.
	 */
	public static function validLogin( string $login ): bool {
		return strlen( $login ) <= self::MAX_LOGIN_LENGTH && 1 === preg_match( '/\A[a-z0-9][a-z0-9._-]*\z/', $login );
	}

	/**
	 * Decodes the payload strictly: one JSON object holding exactly the
	 * seven claims, strings and integers as they should be.
	 *
	 * @throws GateException
	 */
	private static function decode( string $payload ): LoginClaims {
		try {
			$value = json_decode( $payload, false, 2, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new GateException( 'login token payload is not JSON' );
		}

		if ( ! $value instanceof stdClass ) {
			throw new GateException( 'login token payload is not an object' );
		}

		$fields = get_object_vars( $value );

		foreach ( array_keys( $fields ) as $name ) {
			if ( ! in_array( $name, self::FIELDS, true ) ) {
				throw new GateException( 'login token payload has an unknown field' );
			}
		}

		// A missing or null field is left empty or 0 and fails validation
		// later.
		$strings = [];

		foreach ( self::STRINGS as $name ) {
			$strings[ $name ] = $fields[ $name ] ?? '';

			if ( ! is_string( $strings[ $name ] ) ) {
				throw new GateException( 'login token ' . $name . ' is not a string' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a log reason, never output.
			}
		}

		$ints = [];

		foreach ( [ 'iat', 'exp' ] as $name ) {
			$ints[ $name ] = $fields[ $name ] ?? 0;

			if ( ! is_int( $ints[ $name ] ) ) {
				throw new GateException( 'login token ' . $name . ' is not an integer' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a log reason, never output.
			}
		}

		return new LoginClaims(
			$strings['kid'],
			$strings['host'],
			$strings['login'],
			$strings['sub'],
			$strings['jti'],
			$ints['iat'],
			$ints['exp']
		);
	}

	/**
	 * Checks the claims on their own, without a clock.
	 *
	 * @throws GateException
	 */
	private static function validate( LoginClaims $claims ): void {
		if ( ! Protocol::validKeyId( $claims->kid ) ) {
			throw new GateException( 'login token kid invalid' );
		}

		if ( ! Protocol::validHost( $claims->host ) ) {
			throw new GateException( 'login token host invalid' );
		}

		if ( ! self::validLogin( $claims->login ) ) {
			throw new GateException( 'login token login invalid' );
		}

		if ( ! Protocol::validId( $claims->sub ) ) {
			throw new GateException( 'login token sub invalid' );
		}

		if ( ! Protocol::validId( $claims->jti ) ) {
			throw new GateException( 'login token jti invalid' );
		}

		if ( $claims->iat <= 0 || $claims->exp <= $claims->iat ) {
			throw new GateException( 'login token iat must be positive and before exp' );
		}

		if ( $claims->exp - $claims->iat > self::MAX_LIFETIME ) {
			throw new GateException( 'login token lifetime too long' );
		}
	}

	private static function signatureValid( string $signature, string $message, string $key ): bool {
		if ( '' === $signature || '' === $key ) {
			return false;
		}

		try {
			return sodium_crypto_sign_verify_detached( $signature, $message, $key );
		} catch ( SodiumException ) {
			return false;
		}
	}
}
