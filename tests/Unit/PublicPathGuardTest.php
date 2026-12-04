<?php

declare(strict_types=1);

use VectorMU\Modules\PublicPathGuard;

/**
 * A guard over the given request, recording what it emits.
 *
 * @param array<mixed>      $get
 * @param array<mixed>      $post
 * @param list<array<mixed>> $emitted
 */
function publicPathGuard( array $get, array $post, array &$emitted ): PublicPathGuard {
	return new PublicPathGuard(
		[ PublicPathGuard::SERVER_KEY => PublicPathGuard::PATH ],
		$get,
		$post,
		function ( int $status, array $headers, string $body ) use ( &$emitted ): void {
			$emitted[] = [ $status, $headers, $body ];
		}
	);
}

/**
 * A WP object with core's public query vars plus a plugin's.
 */
function publicPathWp(): object {
	return (object) [ 'public_query_vars' => [ 'p', 'page_id', 'rest_route', 'feed', 'wc-api' ] ];
}

it( 'hooks parse_request first, and only for a request a public path alone let in', function ( mixed $flag, bool $hooked ): void {
	$guard = new PublicPathGuard( null === $flag ? [] : [ PublicPathGuard::SERVER_KEY => $flag ] );

	$guard->register();

	expect( has_action( 'parse_request', [ $guard, 'check' ] ) )->toBe( $hooked ? PHP_INT_MIN : false );
} )->with( [
	'path'    => [ 'path', true ],
	'none'    => [ null, false ],
	'empty'   => [ '', false ],
	'other'   => [ 'PATH', false ],
] );

it( 'refuses a public query var from the query string or the body, a plugin\'s included', function ( array $get, array $post ): void {
	$emitted = [];

	publicPathGuard( $get, $post, $emitted )->check( publicPathWp() );

	expect( $emitted )->toHaveCount( 1 )
		->and( $emitted[0][0] )->toBe( 403 )
		->and( $emitted[0][1] )->toContain( [ 'Cache-Control', 'private, no-store' ] )
		->and( $emitted[0][1] )->toContain( [ 'X-Robots-Tag', 'noindex, nofollow' ] )
		->and( $emitted[0][2] )->toBe( PublicPathGuard::BODY );
} )->with( [
	'query'         => [ [ 'rest_route' => '/wp/v2/pages' ], [] ],
	'body'          => [ [], [ 'rest_route' => '/wp/v2/pages', '_method' => 'GET' ] ],
	'empty value'   => [ [ 'p' => '' ], [] ],
	'array value'   => [ [], [ 'page_id' => [ '1' ] ] ],
	'plugin\'s var' => [ [ 'wc-api' => 'x' ], [] ],
] );

it( 'lets a webhook or callback through', function ( array $get, array $post ): void {
	$emitted = [];

	publicPathGuard( $get, $post, $emitted )->check( publicPathWp() );

	expect( $emitted )->toBe( [] );
} )->with( [
	'nothing'        => [ [], [] ],
	'OAuth callback' => [ [ 'code' => 'abc', 'state' => 'xyz' ], [] ],
	'form webhook'   => [ [], [ 'txn_id' => '1', 'payment_status' => 'Completed' ] ],
	'a value only'   => [ [ 'q' => 'rest_route' ], [ 'x' => 'p' ] ],
] );

it( 'refuses when it can\'t read the query vars', function ( mixed $wp ): void {
	$emitted = [];

	publicPathGuard( [], [], $emitted )->check( $wp );

	expect( $emitted )->toHaveCount( 1 );
} )->with( [
	'no WP'   => [ null ],
	'no list' => [ (object) [] ],
	'bad list' => [ (object) [ 'public_query_vars' => 'p' ] ],
] );
