<?php

declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use VectorMU\Gate\Protocol;
use VectorMU\Login\LoginToken;
use VectorMU\Modules\WordPressLogin;
use VectorMU\Runtime;

const LOGIN_HOST = 'acme-shop.dev.example.com';
const LOGIN_NOW  = 1800000000;

/**
 * A vl1 token signed with the test vectors' key (seed: 32 bytes of 7).
 *
 * @param array<string, mixed> $overrides
 */
function loginToken( array $overrides = [], string $context = LoginToken::CONTEXT, string $prefix = LoginToken::VERSION ): string {
	$claims  = $overrides + [
		'kid'   => 'k1',
		'host'  => LOGIN_HOST,
		'login' => 'admin',
		'sub'   => '01JVTESTGATE0000000000000A',
		'jti'   => '01JVTESTVPN00000000000000B',
		'iat'   => LOGIN_NOW,
		'exp'   => LOGIN_NOW + 300,
	];
	$payload = json_encode( $claims, JSON_THROW_ON_ERROR );
	$keypair = sodium_crypto_sign_seed_keypair( str_repeat( "\x07", SODIUM_CRYPTO_SIGN_SEEDBYTES ) );
	$sig     = sodium_crypto_sign_detached( $context . $payload, sodium_crypto_sign_secretkey( $keypair ) );

	return $prefix . '.' . Protocol::base64UrlEncode( $payload ) . '.' . Protocol::base64UrlEncode( $sig );
}

/**
 * @return array<string, string>
 */
function loginServer( array $overrides = [] ): array {
	return $overrides + [ 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => LOGIN_HOST ];
}

beforeEach( function (): void {
	$this->dir = sys_get_temp_dir() . '/vector-mu-login-' . bin2hex( random_bytes( 6 ) );
	mkdir( $this->dir, 0700 );
	$this->keys = $this->dir . '/keys.json';
	$vectors    = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/login-vectors.json' ), true );
	file_put_contents( $this->keys, json_encode( [ 'version' => 1, 'keys' => $vectors['public_keys'] ] ) );

	$this->hostname = LOGIN_HOST;
	$this->now      = LOGIN_NOW;
	$this->module   = fn (): WordPressLogin => new WordPressLogin(
		Runtime::DEV,
		$this->keys,
		false,
		fn ( string $name ): string|false => WordPressLogin::HOSTNAME_ENV === $name ? $this->hostname : false,
		fn (): int => $this->now,
		null,
		function ( string $message ): void {
			$this->logged[] = $message;
		}
	);

	$GLOBALS['wpdb'] = new wpdb();
	$this->users     = [
		'admin'  => new WP_User( 1, 'admin', [ 'administrator' ] ),
		'editor' => new WP_User( 2, 'editor', [ 'editor' ] ),
	];
	Functions\when( 'get_user_by' )->alias( fn ( string $field, string $value ) => $this->users[ $value ] ?? false );
	Functions\when( 'is_super_admin' )->justReturn( false );
	$this->logged = [];
} );

afterEach( function (): void {
	unset( $GLOBALS['wpdb'] );
	array_map( 'unlink', (array) glob( $this->dir . '/*' ) );
	rmdir( $this->dir );
} );

it( 'registers on login_init in the dev runtime', function (): void {
	$dev = new WordPressLogin( Runtime::DEV );
	$dev->register();

	expect( has_action( 'login_init', [ $dev, 'handle' ] ) )->toBe( 0 );
} );

it( 'stays off in production', function (): void {
	$lambda = new WordPressLogin( Runtime::LAMBDA );
	$lambda->register();

	expect( has_action( 'login_init', [ $lambda, 'handle' ] ) )->toBeFalse();
} );

it( 'logs the admin in once', function (): void {
	Functions\expect( 'wp_set_current_user' )->once()->with( 1 );
	Functions\expect( 'wp_set_auth_cookie' )->once()->with( 1, false );
	Actions\expectDone( 'wp_login' )->once()->with( 'admin', $this->users['admin'] );

	$user = ( $this->module )()->login( loginServer(), [ 't' => loginToken() ] );

	expect( $user )->toBe( $this->users['admin'] )
		->and( $GLOBALS['wpdb']->rows )->toBe( [ 'vector_login_used_01JVTESTVPN00000000000000B' => (string) ( LOGIN_NOW + 300 ) ] );

	// The same token again is refused, without logging anyone in.
	expect( ( $this->module )()->login( loginServer(), [ 't' => loginToken() ] ) )->toBeNull()
		->and( $this->logged )->toBe( [ 'vector-mu: wp-admin login link refused: token already used' ] );
} );

it( 'prunes the records of long-expired tokens', function (): void {
	Functions\when( 'wp_set_current_user' )->justReturn( null );
	Functions\when( 'wp_set_auth_cookie' )->justReturn( null );
	$GLOBALS['wpdb']->rows = [
		'vector_login_used_OLD' => (string) ( LOGIN_NOW - 121 ),
		'vector_login_used_NEW' => (string) ( LOGIN_NOW - 60 ),
		'blogname'              => 'Acme',
	];

	( $this->module )()->login( loginServer(), [ 't' => loginToken() ] );

	expect( array_keys( $GLOBALS['wpdb']->rows ) )->toBe( [ 'vector_login_used_NEW', 'blogname', 'vector_login_used_01JVTESTVPN00000000000000B' ] );
} );

it( 'refuses', function ( Closure $setup, string $reason ): void {
	Functions\expect( 'wp_set_auth_cookie' )->never();
	[ $server, $query ] = $setup->call( $this );

	expect( ( $this->module )()->login( $server, $query ) )->toBeNull()
		->and( $this->logged )->toBe( [ 'vector-mu: wp-admin login link refused: ' . $reason ] )
		->and( $GLOBALS['wpdb']->rows )->toBe( [] );
} )->with( [
	'a HEAD'              => [ fn () => [ loginServer( [ 'REQUEST_METHOD' => 'HEAD' ] ), [ 't' => loginToken() ] ], 'not a GET' ],
	'another host'        => [ fn () => [ loginServer( [ 'HTTP_HOST' => 'other.dev.example.com' ] ), [ 't' => loginToken() ] ], "the request is not for the site's hostname" ],
	'no hostname'         => [ function () {
		$this->hostname = '';
		return [ loginServer(), [ 't' => loginToken() ] ];
	}, "the request is not for the site's hostname" ],
	'no token'            => [ fn () => [ loginServer(), [] ], 'no token' ],
	'two tokens'          => [ fn () => [ loginServer(), [ 't' => [ loginToken(), loginToken() ] ] ], 'no token' ],
	'a gate token'        => [ fn () => [ loginServer(), [ 't' => loginToken( [], "vector-dev-gate-token-v1\x00", 'vg1' ) ] ], 'not a vl1 token' ],
	'the gate context'    => [ fn () => [ loginServer(), [ 't' => loginToken( [], "vector-dev-gate-token-v1\x00" ) ] ], 'login token signature bad' ],
	'a token for another' => [ fn () => [ loginServer(), [ 't' => loginToken( [ 'host' => 'other.dev.example.com' ] ) ] ], 'login token for another host' ],
	'expired'             => [ function () {
		$this->now = LOGIN_NOW + 361;
		return [ loginServer(), [ 't' => loginToken() ] ];
	}, 'login token expired' ],
	'no such user'        => [ fn () => [ loginServer(), [ 't' => loginToken( [ 'login' => 'gone' ] ) ] ], 'no such user' ],
	'not an admin'        => [ fn () => [ loginServer(), [ 't' => loginToken( [ 'login' => 'editor' ] ) ] ], 'the user is not an administrator' ],
	'no keys file'        => [ function () {
		unlink( $this->keys );
		return [ loginServer(), [ 't' => loginToken() ] ];
	}, 'gate keys file missing' ],
	'a retired key'       => [ function () {
		file_put_contents( $this->keys, '{"version":1,"keys":[]}' );
		return [ loginServer(), [ 't' => loginToken() ] ];
	}, 'login token key ID unknown' ],
] );

it( 'leaves other wp-login.php actions alone', function (): void {
	$_GET = [ 'action' => 'lostpassword' ];
	Functions\expect( 'nocache_headers' )->never();

	( $this->module )()->handle();

	expect( $this->logged )->toBe( [] );
} );

it( 'answers a refused link with a 403', function (): void {
	$_GET    = [ 'action' => WordPressLogin::ACTION, 't' => 'nope' ];
	$_SERVER = loginServer() + $_SERVER;
	Functions\expect( 'nocache_headers' )->once();
	Functions\when( 'esc_html__' )->returnArg();
	Functions\expect( 'wp_die' )->once()->andReturnUsing(
		static function ( string $message, string $title, array $args ): never {
			expect( $args['response'] )->toBe( 403 );
			throw new RuntimeException( 'died' );
		}
	);
	Functions\expect( 'wp_safe_redirect' )->never();

	expect( fn () => ( $this->module )()->handle() )->toThrow( RuntimeException::class, 'died' );
} );
