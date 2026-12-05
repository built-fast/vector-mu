<?php

declare(strict_types=1);

use VectorMU\Modules\PreviewGate;
use VectorMU\Plugin;

/**
 * Starts PHP's built-in server on a free port with gate.php as its
 * auto_prepend_file and $env added to its environment, serving $docroot.
 *
 * @param array<string, string> $env
 * @return array{0: resource, 1: int}
 */
function startGatedServer( string $docroot, array $env ): array {
	$probe = stream_socket_server( 'tcp://127.0.0.1:0' );
	$port  = (int) substr( (string) stream_socket_get_name( $probe, false ), strrpos( (string) stream_socket_get_name( $probe, false ), ':' ) + 1 );
	fclose( $probe );

	$command = [
		PHP_BINARY,
		'-n',
		'-d',
		'auto_prepend_file=' . dirname( __DIR__, 2 ) . '/gate.php',
		'-d',
		'variables_order=EGPCS',
		'-S',
		'127.0.0.1:' . $port,
		'-t',
		$docroot,
	];

	// Only what the test names: the runner's own gate variables, if any,
	// must not leak in. The server logs a few lines a request, well
	// within a pipe's buffer, so nothing reads them.
	$process = proc_open( $command, [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes, $docroot, $env + [ 'PATH' => (string) getenv( 'PATH' ) ] );

	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'PHP\'s built-in server did not start' );
	}

	// The server says it started on stderr once it's listening.
	$read = [ $pipes[2] ];
	$none = null;

	if ( 1 !== stream_select( $read, $none, $none, 10 ) || ! str_contains( (string) fgets( $pipes[2] ), 'started' ) ) {
		proc_terminate( $process );

		throw new RuntimeException( 'PHP\'s built-in server did not start' );
	}

	return [ $process, $port ];
}

/**
 * GETs $path from the server on $port with $host as the Host header.
 *
 * @return array{status: int, body: string}
 */
function gatedGet( int $port, string $path, string $host ): array {
	$context = stream_context_create(
		[
			'http' => [
				'header'        => 'Host: ' . $host,
				'ignore_errors' => true,
				'timeout'       => 5,
			],
		]
	);
	$body    = (string) file_get_contents( 'http://127.0.0.1:' . $port . $path, false, $context );
	$status  = (int) explode( ' ', $http_response_header[0] ?? '' )[1];

	return [
		'status' => $status,
		'body'   => $body,
	];
}

beforeEach( function (): void {
	$this->docroot = sys_get_temp_dir() . '/vector-mu-gate-entry-' . bin2hex( random_bytes( 6 ) );
	mkdir( $this->docroot, 0700 );
	// Site code that never loads WordPress, as a plugin's script might be.
	file_put_contents( $this->docroot . '/raw.php', "<?php echo 'SITE CODE RAN';\n" );
	$this->server = null;
} );

afterEach( function (): void {
	if ( null !== $this->server ) {
		proc_terminate( $this->server );
		proc_close( $this->server );
	}

	unlink( $this->docroot . '/raw.php' );
	rmdir( $this->docroot );

	$gated = new ReflectionProperty( Plugin::class, 'gated' );
	$gated->setValue( null, false );
} );

it( 'refuses a request before site code runs in the lambda runtime', function (): void {
	// No gate variables: the gate refuses every request on a gated host.
	[ $this->server, $port ] = startGatedServer( $this->docroot, [ 'VECTOR_RUNTIME' => 'lambda' ] );

	$response = gatedGet( $port, '/raw.php', 'preview.example.test' );

	expect( $response['status'] )->toBe( 401 )
		->and( $response['body'] )->toContain( 'This preview site is private' )
		->and( $response['body'] )->not->toContain( 'SITE CODE RAN' );
} );

it( 'lets site code run on a public host', function (): void {
	[ $this->server, $port ] = startGatedServer(
		$this->docroot,
		[
			'VECTOR_RUNTIME'      => 'lambda',
			'VECTOR_PUBLIC_HOSTS' => 'www.example.test',
		]
	);

	$response = gatedGet( $port, '/raw.php', 'www.example.test' );

	expect( $response['status'] )->toBe( 200 )
		->and( $response['body'] )->toBe( 'SITE CODE RAN' );
} );

it( 'does nothing in the dev runtime', function (): void {
	[ $this->server, $port ] = startGatedServer( $this->docroot, [ 'VECTOR_RUNTIME' => 'dev' ] );

	$response = gatedGet( $port, '/raw.php', 'preview.example.test' );

	expect( $response['status'] )->toBe( 200 )
		->and( $response['body'] )->toBe( 'SITE CODE RAN' );
} );

it( 'runs the gate once, and boot then skips its module', function (): void {
	expect( Plugin::modules() )->toContain( PreviewGate::class );

	// The CLI is exempt, so this decides nothing but records that it ran.
	Plugin::gate();
	Plugin::gate();

	expect( Plugin::modules() )->not->toContain( PreviewGate::class )
		->and( Plugin::modules() )->toHaveCount( count( ( new ReflectionClass( Plugin::class ) )->getReflectionConstant( 'MODULES' )->getValue() ) - 1 );
} );
