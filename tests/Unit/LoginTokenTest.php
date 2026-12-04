<?php

declare(strict_types=1);

use VectorMU\Gate\GateException;
use VectorMU\Login\GateKeys;
use VectorMU\Login\LoginToken;

// The cases come from fixed test vectors (tests/fixtures/login-vectors.json),
// shared with the platform that signs the tokens.

/**
 * @return array<string, mixed>
 */
function loginVectors(): array {
	$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/login-vectors.json' );

	return json_decode( (string) $json, true, 16, JSON_THROW_ON_ERROR );
}

/**
 * @return array<string, string>
 */
function loginVectorKeys(): array {
	return GateKeys::parse( json_encode( [ 'version' => 1, 'keys' => loginVectors()['public_keys'] ], JSON_THROW_ON_ERROR ) );
}

/**
 * @return array<string, array{0: array<string, mixed>}>
 */
function loginCases(): array {
	$cases = [];

	foreach ( loginVectors()['vectors'] as $case ) {
		$cases[ $case['name'] ] = [ $case ];
	}

	return $cases;
}

it( 'verifies login tokens', function ( array $case ): void {
	try {
		$claims = LoginToken::verify( $case['token'], loginVectorKeys(), $case['host'], $case['now'] );
	} catch ( GateException ) {
		$claims = null;
	}

	expect( null !== $claims )->toBe( $case['valid'] );

	if ( $case['valid'] ) {
		expect( get_object_vars( $claims ) )->toBe( $case['claims'] );
	}
} )->with( loginCases() );

it( 'checks logins', function ( string $login, bool $valid ): void {
	expect( LoginToken::validLogin( $login ) )->toBe( $valid );
} )->with( [
	[ 'admin', true ],
	[ 'a.b_c-d', true ],
	[ '0day', true ],
	[ '', false ],
	[ 'Admin', false ],
	[ '-admin', false ],
	[ 'ad min', false ],
	[ str_repeat( 'a', 60 ), true ],
	[ str_repeat( 'a', 61 ), false ],
] );

it( 'parses the keys file', function (): void {
	$keys = loginVectorKeys();

	expect( array_keys( $keys ) )->toBe( [ 'k1' ] )
		->and( strlen( $keys['k1'] ) )->toBe( SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES );
	expect( GateKeys::parse( '{"version":1,"keys":[]}' ) )->toBe( [] );
} );

it( 'refuses a bad keys file', function ( string $json ): void {
	expect( fn () => GateKeys::parse( $json ) )->toThrow( GateException::class );
} )->with( [
	'not JSON'        => [ '{' ],
	'version'         => [ '{"version":2,"keys":[]}' ],
	'keys not a list' => [ '{"version":1,"keys":{"k1":"x"}}' ],
	'bad kid'         => [ '{"version":1,"keys":[{"kid":"K1","public_key":"6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw="}]}' ],
	'duplicate kid'   => [ '{"version":1,"keys":[{"kid":"k1","public_key":"6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw="},{"kid":"k1","public_key":"6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw="}]}' ],
	'short key'       => [ '{"version":1,"keys":[{"kid":"k1","public_key":"AAAA"}]}' ],
	'unpadded key'    => [ '{"version":1,"keys":[{"kid":"k1","public_key":"6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw"}]}' ],
	'too many'        => [ json_encode( [ 'version' => 1, 'keys' => array_map( static fn ( int $i ): array => [ 'kid' => 'k' . $i, 'public_key' => '6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw=' ], range( 1, 9 ) ) ] ) ],
] );

it( 'loads only a file it may trust', function (): void {
	$dir = sys_get_temp_dir() . '/vector-mu-keys-' . bin2hex( random_bytes( 6 ) );
	mkdir( $dir, 0700 );
	$file = $dir . '/keys.json';
	file_put_contents( $file, json_encode( [ 'version' => 1, 'keys' => loginVectors()['public_keys'] ] ) );

	expect( GateKeys::load( $file, false ) )->toBe( loginVectorKeys() );
	// A test runs as someone other than root.
	expect( fn () => GateKeys::load( $file ) )->toThrow( GateException::class, 'not owned by root' );
	expect( fn () => GateKeys::load( $dir . '/missing.json', false ) )->toThrow( GateException::class );

	symlink( $file, $dir . '/link.json' );
	expect( fn () => GateKeys::load( $dir . '/link.json', false ) )->toThrow( GateException::class );

	file_put_contents( $dir . '/big.json', str_repeat( ' ', GateKeys::MAX_FILE_BYTES + 1 ) );
	expect( fn () => GateKeys::load( $dir . '/big.json', false ) )->toThrow( GateException::class, 'too large' );

	array_map( 'unlink', (array) glob( $dir . '/*' ) );
	rmdir( $dir );
} );
