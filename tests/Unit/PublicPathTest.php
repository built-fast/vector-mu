<?php

declare(strict_types=1);

use VectorMU\Gate\GateException;
use VectorMU\Gate\PublicPath;

// The cases come from fixed test vectors
// (tests/fixtures/public-path-vectors.json), shared with the dev gate, so both
// gates open exactly the same requests.

/**
 * @return array<string, mixed>
 */
function publicPathVectors(): array {
	$json = file_get_contents( dirname( __DIR__ ) . '/fixtures/public-path-vectors.json' );

	return json_decode( (string) $json, true, 16, JSON_THROW_ON_ERROR );
}

it( 'has the shared limits', function (): void {
	expect( PublicPath::MAX_PATHS )->toBe( publicPathVectors()['max_paths'] )
		->and( PublicPath::MAX_PATH_LENGTH )->toBe( publicPathVectors()['max_path_len'] );
} );

it( 'refuses the shared routing keys', function (): void {
	expect( PublicPath::ROUTING_KEYS )->toBe( publicPathVectors()['routing_keys'] );
} );

it( 'accepts and refuses the vectors\' entries', function (): void {
	foreach ( publicPathVectors()['entries'] as $entry ) {
		expect( PublicPath::valid( $entry['path'] ) )->toBe( $entry['valid'], $entry['path'] );
	}
} );

it( 'matches the vectors\' requests', function (): void {
	foreach ( publicPathVectors()['matches'] as $vector ) {
		$set = PublicPath::compile( $vector['paths'] );

		foreach ( $vector['requests'] as $case ) {
			expect( $set->matches( $case['request'] ) )->toBe( $case['match'], $vector['name'] . ': ' . $case['request'] );
		}
	}
} );

it( 'never matches a path the server would serve as another', function ( string $request ): void {
	expect( PublicPath::compile( [ '/hooks/*' ] )->matches( $request ) )->toBeFalse();
} )->with( [
	'/hooks/../wp-admin/',
	'/hooks/%2e%2e/wp-admin/',
	'/hooks/./x',
	'/hooks//x',
	'/hooks\\x',
	"/hooks/\x00",
	"/hooks/\x7f",
	'/hooks/é',
	'/HOOKS/x',
	'http://h/hooks/x',
] );

it( 'refuses entries the dev gate refuses', function ( string $path ): void {
	expect( PublicPath::valid( $path ) )->toBeFalse();
} )->with( [
	'',
	'/',
	'/*',
	'hooks',
	'//hooks',
	'/hooks/./x',
	'/hooks/..',
	'/hooks/%2e',
	'/hooks?x=1',
	'/hooks#x',
	'/hooks\\x',
	'/hooks x',
	'/hooks/*/x',
	'/hooks*',
	'/hooks//*',
	'/hooks/é',
	'/__vector',
	'/__vector/*',
	'/__vector/auth',
	'/__vector_gate_check',
	'/' . str_repeat( 'a', 200 ),
] );

it( 'accepts an entry of 200 bytes and the reserved names\' neighbours', function (): void {
	expect( PublicPath::valid( '/' . str_repeat( 'a', 199 ) ) )->toBeTrue()
		->and( PublicPath::valid( '/__vectorx' ) )->toBeTrue()
		->and( PublicPath::valid( '/.well-known/acme' ) )->toBeTrue();
} );

it( 'refuses an invalid list', function ( mixed $paths ): void {
	expect( fn () => PublicPath::compile( $paths ) )->toThrow( GateException::class );
} )->with( [
	'not a list'    => [ [ 'a' => '/hooks' ] ],
	'a string'      => [ '/hooks' ],
	'not a string'  => [ [ 1 ] ],
	'repeated'      => [ [ '/a', '/a' ] ],
	'invalid entry' => [ [ '/a', '/' ] ],
	'too many'      => [ array_map( fn ( int $i ): string => '/p' . $i, range( 1, 21 ) ) ],
] );

it( 'matches nothing when empty', function (): void {
	expect( PublicPath::none()->isEmpty() )->toBeTrue()
		->and( PublicPath::none()->matches( '/' ) )->toBeFalse()
		->and( PublicPath::compile( [] )->matches( '/hooks' ) )->toBeFalse();
} );
