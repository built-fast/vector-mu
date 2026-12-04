<?php

declare(strict_types=1);

namespace VectorMU\Modules;

use Closure;
use VectorMU\Contracts\ModuleInterface;
use VectorMU\Gate\GateException;
use VectorMU\Gate\Protocol;
use VectorMU\Login\GateKeys;
use VectorMU\Login\LoginClaims;
use VectorMU\Login\LoginToken;
use VectorMU\Runtime;
use WP_User;
use wpdb;

/**
 * One-time wp-admin login links on dev sites.
 *
 * The control panel hands a signed-in user a link that passes the site's
 * dev gate and lands on /wp-login.php?action=vector_login&t=<token>, with a
 * vl1 token (see LoginToken) bound to the site's hostname and its
 * WordPress admin's login. This module answers that action on login_init:
 * it verifies the token with the gate's public keys, which the host
 * publishes in GateKeys::FILE, records the token's ID so it logs in once,
 * logs the user in, and redirects to wp-admin.
 *
 * It runs only in the dev runtime. Every refusal is the same 403 page;
 * the reason goes to the PHP error log, never the token.
 */
final class WordPressLogin implements ModuleInterface {

	public const ACTION = 'vector_login';

	public const TOKEN_PARAM = 't';

	/** The options holding used token IDs, by name: this prefix and the ID. */
	public const USED_PREFIX = 'vector_login_used_';

	/** The site's hostname, which the dev host sets in the PHP-FPM pool. */
	public const HOSTNAME_ENV = 'VECTOR_SITE_HOSTNAME';

	/**
	 * @param string|null                          $runtime     The runtime; null reads VECTOR_MU_RUNTIME.
	 * @param string                               $keysFile    The gate's public keys.
	 * @param bool                                 $requireRoot Whether the keys file must be root's.
	 * @param Closure(string): (string|false)|null $env         Reads a variable; null uses getenv().
	 * @param Closure(): int|null                  $clock       The time, Unix seconds; null uses time().
	 * @param Closure(): never|null                $finish      Ends the request after a response; null exits.
	 * @param Closure(string): void|null           $log         Logs a refusal's reason; null uses error_log().
	 */
	public function __construct(
		private readonly ?string $runtime = null,
		private readonly string $keysFile = GateKeys::FILE,
		private readonly bool $requireRoot = true,
		private readonly ?Closure $env = null,
		private readonly ?Closure $clock = null,
		private readonly ?Closure $finish = null,
		private readonly ?Closure $log = null
	) {
	}

	public function register(): void {
		$runtime = $this->runtime ?? ( defined( 'VECTOR_MU_RUNTIME' ) ? VECTOR_MU_RUNTIME : Runtime::LAMBDA );

		if ( Runtime::DEV !== $runtime ) {
			return;
		}

		add_action( 'login_init', [ $this, 'handle' ], 0 );
	}

	/**
	 * Answers wp-login.php?action=vector_login, and leaves every other
	 * request to WordPress.
	 */
	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- compared to a constant; the signed token is the request's proof.
		if ( self::ACTION !== ( $_GET['action'] ?? null ) ) {
			return;
		}

		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signed token is the request's proof.
		$user = $this->login( $_SERVER, $_GET );

		if ( null === $user ) {
			wp_die(
				esc_html__( 'This login link is invalid, expired, or already used. Ask for a new one from the control panel.', 'vector-mu' ),
				esc_html__( 'Login link', 'vector-mu' ),
				[ 'response' => 403 ]
			);
		}

		wp_safe_redirect( admin_url() );
		$this->finish();
	}

	/**
	 * Verifies the request's token and logs in its user: the user, or null
	 * after logging why not.
	 *
	 * @param array<array-key, mixed> $server The request's server variables.
	 * @param array<array-key, mixed> $query  The request's query parameters.
	 */
	public function login( array $server, array $query ): ?WP_User {
		try {
			$claims = $this->verify( $server, $query );
			$user   = self::administrator( $claims->login );
			$this->claim( $claims );
		} catch ( GateException $e ) {
			$this->log( 'vector-mu: wp-admin login link refused: ' . $e->getMessage() );

			return null;
		}

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, false );
		do_action( 'wp_login', $user->user_login, $user );

		return $user;
	}

	/**
	 * Checks the request and its token: a GET (a HEAD from a link preview
	 * mustn't use it up) to this site's own hostname with exactly one
	 * token, verified with the host's keys.
	 *
	 * @param array<array-key, mixed> $server
	 * @param array<array-key, mixed> $query
	 * @throws GateException
	 */
	private function verify( array $server, array $query ): LoginClaims {
		if ( 'GET' !== ( $server['REQUEST_METHOD'] ?? null ) ) {
			throw new GateException( 'not a GET' );
		}

		$env      = $this->env ?? static fn ( string $name ): string|false => getenv( $name );
		$hostname = $env( self::HOSTNAME_ENV );
		$header   = $server['HTTP_HOST'] ?? null;
		$host     = is_string( $header ) ? Protocol::requestHost( $header ) : null;

		if ( ! is_string( $hostname ) || '' === $hostname || $host !== $hostname ) {
			throw new GateException( 'the request is not for the site\'s hostname' );
		}

		$token = $query[ self::TOKEN_PARAM ] ?? null;

		if ( ! is_string( $token ) ) {
			throw new GateException( 'no token' );
		}

		return LoginToken::verify( $token, GateKeys::load( $this->keysFile, $this->requireRoot ), $host, $this->now() );
	}

	/**
	 * The administrator whose login is $login.
	 *
	 * @throws GateException When there's no such user, or they aren't an administrator.
	 */
	private static function administrator( string $login ): WP_User {
		$user = get_user_by( 'login', $login );

		if ( ! $user instanceof WP_User ) {
			throw new GateException( 'no such user' );
		}

		if ( ! in_array( 'administrator', $user->roles, true ) && ! is_super_admin( $user->ID ) ) {
			throw new GateException( 'the user is not an administrator' );
		}

		return $user;
	}

	/**
	 * Records the token's ID, failing if it was recorded before, and drops
	 * the records of tokens long expired. The insert is atomic: of two
	 * requests with one token, one logs in.
	 *
	 * @throws GateException
	 */
	private function claim( LoginClaims $claims ): void {
		global $wpdb;

		if ( ! $wpdb instanceof wpdb ) {
			throw new GateException( 'no database' );
		}

		$insert = $wpdb->prepare(
			"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$wpdb->options,
			self::USED_PREFIX . $claims->jti,
			(string) $claims->exp
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- an atomic insert-if-absent, prepared above; the options API can't do one.
		if ( ! is_string( $insert ) || 1 !== $wpdb->query( $insert ) ) {
			throw new GateException( 'token already used' );
		}

		$prune = $wpdb->prepare(
			'DELETE FROM %i WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d',
			$wpdb->options,
			$wpdb->esc_like( self::USED_PREFIX ) . '%',
			$this->now() - 2 * Protocol::CLOCK_SKEW
		);

		if ( is_string( $prune ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- pruning the records above, prepared above.
			$wpdb->query( $prune );
		}
	}

	private function log( string $message ): void {
		if ( null !== $this->log ) {
			( $this->log )( $message );

			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the only place a refusal's reason goes.
		error_log( $message );
	}

	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )();
	}

	private function finish(): never {
		if ( null !== $this->finish ) {
			( $this->finish )();
		}

		exit;
	}
}
