<?php

declare(strict_types=1);

namespace VectorMU\Modules;

use Closure;
use VectorMU\Contracts\ModuleInterface;

/**
 * Keeps a public path from opening the rest of a private site.
 *
 * A public path lets a request past the access gate without a sign-in, by
 * its path. But WordPress routes on query vars too, from the query string
 * and from a POST body, so `/hooks/x` with `rest_route=/wp/v2/pages` would
 * serve the REST API rather than the public path. The gates refuse core's
 * routing keys in the query string; the body only PHP can read.
 *
 * When the request got in only by a public path, the gate says so in
 * `$_SERVER['VECTOR_GATE_PUBLIC']` (`path`): on a dev host nginx passes the
 * dev gate's verdict, and on Lambda the preview gate sets it. Then, before
 * any other parse_request handler (the REST API's included), this refuses
 * the request with a 403 if any of WordPress's public query vars, a
 * plugin's own included, came from `$_GET` or `$_POST`. Requests a cookie,
 * a public site, or the loopback secret let in aren't checked.
 */
final class PublicPathGuard implements ModuleInterface {

	public const SERVER_KEY = 'VECTOR_GATE_PUBLIC';

	public const PATH = 'path';

	public const BODY = "This request isn't public: a public path can't carry WordPress query variables.\n";

	/**
	 * @param array<mixed>|null $server $_SERVER; null reads it when registering.
	 * @param array<mixed>|null $get    $_GET; null reads it when checking.
	 * @param array<mixed>|null $post   $_POST; null reads it when checking.
	 * @param Closure|null      $emit   Sends the refusal and ends the request; null uses emit().
	 *                                  Called with the status, a list of [name, value] headers,
	 *                                  and the body.
	 */
	public function __construct(
		private readonly ?array $server = null,
		private readonly ?array $get = null,
		private readonly ?array $post = null,
		private readonly ?Closure $emit = null
	) {
	}

	public function register(): void {
		$server = $this->server ?? $_SERVER;

		if ( self::PATH !== ( $server[ self::SERVER_KEY ] ?? null ) ) {
			return;
		}

		add_action( 'parse_request', [ $this, 'check' ], PHP_INT_MIN );
	}

	/**
	 * Refuses the request when a public query var came from its query or
	 * body. WordPress has applied the query_vars filter by now.
	 *
	 * @param mixed $wp The WP object.
	 */
	public function check( mixed $wp ): void {
		$vars = is_object( $wp ) && isset( $wp->public_query_vars ) && is_array( $wp->public_query_vars )
			? $wp->public_query_vars
			: null;
		$get  = $this->get ?? $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only key names are read.
		$post = $this->post ?? $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only key names are read.

		// Without the list there's no telling: refuse.
		$refuse = null === $vars;

		foreach ( $vars ?? [] as $var ) {
			if ( is_string( $var ) && ( array_key_exists( $var, $get ) || array_key_exists( $var, $post ) ) ) {
				$refuse = true;
				break;
			}
		}

		if ( ! $refuse ) {
			return;
		}

		( $this->emit ?? self::emit( ... ) )(
			403,
			[
				[ 'Content-Type', 'text/plain; charset=utf-8' ],
				[ 'Cache-Control', PreviewGate::CACHE_CONTROL ],
				[ 'X-Robots-Tag', PreviewGate::ROBOTS ],
			],
			self::BODY
		);
	}

	/**
	 * Sends the refusal and ends the request.
	 *
	 * @param list<array{0: string, 1: string}> $headers
	 */
	private static function emit( int $status, array $headers, string $body ): never {
		if ( ! headers_sent() ) {
			http_response_code( $status );

			foreach ( $headers as [ $name, $value ] ) {
				header( $name . ': ' . $value );
			}
		}

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed text.
		exit;
	}
}
