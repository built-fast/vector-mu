<?php
/**
 * Runs Vector MU's preview gate before WordPress loads.
 *
 * Point PHP's auto_prepend_file at this file, or require it from the site's
 * configuration, so the gate decides each request before any of the site's
 * own code runs. It does nothing outside the lambda runtime, and nothing the
 * second time; the must-use plugin then skips the gate.
 *
 * It needs no WordPress, so it has no ABSPATH guard.
 */

declare(strict_types=1);

$vector_mu_autoloader = __DIR__ . '/vendor/autoload.php';

if ( ! file_exists( $vector_mu_autoloader ) ) {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	error_log( 'Vector MU: autoloader missing, run "composer install --no-dev" in ' . __DIR__ );

	// The gate exempts the CLI. Any other request fails closed, since it
	// can't be gated.
	if ( 'cli' === PHP_SAPI || 'phpdbg' === PHP_SAPI ) {
		return;
	}

	if ( ! headers_sent() ) {
		http_response_code( 503 );
		header( 'Cache-Control: private, no-store' );
	}

	exit;
}

require_once $vector_mu_autoloader;

\VectorMU\Plugin::gate();
