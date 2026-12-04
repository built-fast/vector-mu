<?php

declare(strict_types=1);

namespace VectorMU\Login;

use JsonException;
use VectorMU\Gate\GateException;
use VectorMU\Gate\Protocol;
use VectorMU\Support\OpenBasedir;

/**
 * Reads the gate's public keys from the file the host publishes for login
 * tokens.
 *
 * The file is JSON, {"version": 1, "keys": [{"kid": …, "public_key": …}]},
 * each key 32 bytes in standard, padded base64. The host writes it
 * root-owned and world-readable, since the keys are public; every site on
 * the host trusts the same set. A file that is missing, not root's,
 * oversized, or malformed in any way gives no keys, so no login succeeds.
 */
final class GateKeys {

	public const FILE = '/etc/vector/gate/keys.json';

	public const VERSION = 1;

	/** Longest file read. */
	public const MAX_FILE_BYTES = 4096;

	private function __construct() {
	}

	/**
	 * The keys in $path, as raw 32-byte public keys by key ID.
	 *
	 * @param bool $requireRoot Whether the file must be owned by root; tests turn it off.
	 * @return array<string, string>
	 * @throws GateException With a reason for logs.
	 */
	public static function load( string $path = self::FILE, bool $requireRoot = true ): array {
		if ( ! OpenBasedir::allows( $path ) || ! is_file( $path ) || is_link( $path ) || ! is_readable( $path ) ) {
			throw new GateException( 'gate keys file missing' );
		}

		if ( $requireRoot && 0 !== fileowner( $path ) ) {
			throw new GateException( 'gate keys file is not owned by root' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, not a URL.
		$json = file_get_contents( $path, false, null, 0, self::MAX_FILE_BYTES + 1 );

		if ( false === $json || strlen( $json ) > self::MAX_FILE_BYTES ) {
			throw new GateException( 'gate keys file unreadable or too large' );
		}

		return self::parse( $json );
	}

	/**
	 * Parses the file's JSON.
	 *
	 * @return array<string, string>
	 * @throws GateException
	 */
	public static function parse( string $json ): array {
		try {
			$doc = json_decode( $json, true, 4, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new GateException( 'gate keys file is not JSON' );
		}

		if ( ! is_array( $doc ) || self::VERSION !== ( $doc['version'] ?? null ) || ! is_array( $doc['keys'] ?? null ) || ! array_is_list( $doc['keys'] ) ) {
			throw new GateException( 'gate keys file has the wrong shape' );
		}

		if ( count( $doc['keys'] ) > Protocol::MAX_KEYS ) {
			throw new GateException( 'gate keys file has too many keys' );
		}

		$keys = [];

		foreach ( $doc['keys'] as $entry ) {
			$kid = is_array( $entry ) ? ( $entry['kid'] ?? null ) : null;
			$b64 = is_array( $entry ) ? ( $entry['public_key'] ?? null ) : null;

			if ( ! is_string( $kid ) || ! Protocol::validKeyId( $kid ) || isset( $keys[ $kid ] ) || ! is_string( $b64 ) ) {
				throw new GateException( 'gate keys file has a bad key ID' );
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the key file's encoding.
			$raw = base64_decode( $b64, true );

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- one encoding per key.
			if ( false === $raw || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $raw ) || base64_encode( $raw ) !== $b64 ) {
				throw new GateException( 'gate keys file has a bad public key' );
			}

			$keys[ $kid ] = $raw;
		}

		return $keys;
	}
}
