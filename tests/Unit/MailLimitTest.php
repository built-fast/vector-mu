<?php

declare(strict_types=1);

use Brain\Monkey\Actions;
use VectorMU\Mail\MailLimits;
use VectorMU\Modules\MailLimit;
use VectorMU\Runtime;

// 2026-12-04T09:59:59Z.
const MAIL_LIMIT_NOW = 1796378399;

/**
 * @param array<string, string|null> $overrides Null removes a variable.
 * @return array<string, string>
 */
function mailLimitEnv( array $overrides = [] ): array {
	$env = array_merge(
		[
			MailLimits::HOURLY_ENV => '2',
			MailLimits::DAILY_ENV  => '3',
			MailLimits::SENDER_ENV => 'ses',
		],
		$overrides
	);

	return array_filter( $env, static fn ( ?string $value ): bool => null !== $value );
}

/**
 * @return array<string, mixed>
 */
function mailLimitAtts(): array {
	return [
		'to'          => 'ada@example.test',
		'subject'     => 'Hello',
		'message'     => 'Body text',
		'headers'     => [ 'From: Site <site@example.test>' ],
		'attachments' => [],
		'embeds'      => [],
	];
}

beforeEach( function (): void {
	$this->now    = MAIL_LIMIT_NOW;
	$this->env    = mailLimitEnv();
	$this->module = new MailLimit( Runtime::LAMBDA, '/nonexistent/vector-sendmail', $this->env, fn (): int => $this->now );
	$this->send   = fn (): mixed => $this->module->limit( null, mailLimitAtts() );

	$this->failures = [];
	Actions\expectDone( 'wp_mail_failed' )->zeroOrMoreTimes()->whenHappen(
		function ( WP_Error $error ): void {
			$this->failures[] = $error;
		}
	);

	$GLOBALS['wpdb'] = new wpdb();
} );

afterEach( function (): void {
	unset( $GLOBALS['wpdb'] );
} );

/**
 * The failures' messages.
 *
 * @param list<WP_Error> $failures
 * @return list<string>
 */
function mailLimitMessages( array $failures ): array {
	return array_map( static fn ( WP_Error $error ): string => $error->get_error_message(), $failures );
}

it( 'registers pre_wp_mail first in the lambda runtime', function (): void {
	$module = new MailLimit( Runtime::LAMBDA, '/nonexistent/vector-sendmail' );
	$module->register();

	expect( has_filter( 'pre_wp_mail', [ $module, 'limit' ] ) )->toBe( PHP_INT_MIN );
} );

it( 'stays off in the dev runtime', function (): void {
	$module = new MailLimit( Runtime::DEV, '/nonexistent/vector-sendmail' );
	$module->register();

	expect( has_filter( 'pre_wp_mail', [ $module, 'limit' ] ) )->toBeFalse();
} );

it( 'stays off where dev mail capture is on', function (): void {
	$sendmail = (string) tempnam( sys_get_temp_dir(), 'vector-sendmail' );
	chmod( $sendmail, 0700 );

	try {
		$module = new MailLimit( Runtime::LAMBDA, $sendmail );
		$module->register();

		expect( has_filter( 'pre_wp_mail', [ $module, 'limit' ] ) )->toBeFalse();
	} finally {
		unlink( $sendmail );
	}
} );

it( 'passes through an earlier filter\'s result without counting', function ( mixed $earlier ): void {
	expect( $this->module->limit( $earlier, mailLimitAtts() ) )->toBe( $earlier )
		->and( $GLOBALS['wpdb']->queries )->toBe( [] )
		->and( $this->failures )->toBe( [] );
} )->with( [ true, false, 0, 'sent' ] );

it( 'lets sends through up to the hourly limit, then refuses', function (): void {
	expect( ( $this->send )() )->toBeNull()
		->and( ( $this->send )() )->toBeNull()
		->and( $this->failures )->toBe( [] )
		->and( ( $this->send )() )->toBeFalse()
		->and( mailLimitMessages( $this->failures ) )->toBe( [ 'Email not sent: the site\'s hourly send limit was reached' ] )
		->and( $this->failures[0]->get_error_code() )->toBe( 'wp_mail_failed' )
		->and( $this->failures[0]->get_error_data() )->toBe(
			[
				'to'          => 'ada@example.test',
				'subject'     => 'Hello',
				'message'     => 'Body text',
				'headers'     => [ 'From: Site <site@example.test>' ],
				'attachments' => [],
			]
		)
		// The refused attempt still counts.
		->and( $GLOBALS['wpdb']->mailCounts )->toBe( [ '2026-12-04T09' => 3, '2026-12-04' => 3 ] );

	// Creates the table once.
	$creates = array_filter( $GLOBALS['wpdb']->queries, static fn ( string $query ): bool => str_contains( $query, 'CREATE TABLE IF NOT EXISTS' ) );
	expect( $creates )->toHaveCount( 1 )
		->and( array_values( $creates )[0] )->toContain( 'wp_vector_mail_counts' )
		->and( array_values( $creates )[0] )->toEndWith( ' DEFAULT CHARACTER SET utf8mb4' );
} );

it( 'starts a new hour at the boundary, and the daily limit still caps', function (): void {
	expect( ( $this->send )() )->toBeNull()
		->and( ( $this->send )() )->toBeNull();

	// 10:00:00, a new hour bucket.
	++$this->now;

	expect( ( $this->send )() )->toBeNull()
		->and( $this->failures )->toBe( [] )
		->and( ( $this->send )() )->toBeFalse()
		->and( mailLimitMessages( $this->failures ) )->toBe( [ 'Email not sent: the site\'s daily send limit was reached' ] )
		->and( $GLOBALS['wpdb']->mailCounts )->toBe( [ '2026-12-04T09' => 2, '2026-12-04' => 4, '2026-12-04T10' => 2 ] );
} );

it( 'refuses every send for a limit of 0 without touching the database', function ( string $name, string $message ): void {
	$module = new MailLimit( Runtime::LAMBDA, '/nonexistent/vector-sendmail', mailLimitEnv( [ $name => '0' ] ), fn (): int => $this->now );

	expect( $module->limit( null, mailLimitAtts() ) )->toBeFalse()
		->and( mailLimitMessages( $this->failures ) )->toBe( [ $message ] )
		->and( $GLOBALS['wpdb']->queries )->toBe( [] );
} )->with( [
	'hourly' => [ MailLimits::HOURLY_ENV, 'Email not sent: the site\'s hourly send limit is 0' ],
	'daily'  => [ MailLimits::DAILY_ENV, 'Email not sent: the site\'s daily send limit is 0' ],
] );

it( 'refuses on invalid settings without touching the database', function (): void {
	$module = new MailLimit( Runtime::LAMBDA, '/nonexistent/vector-sendmail', mailLimitEnv( [ MailLimits::DAILY_ENV => '-1' ] ), fn (): int => $this->now );

	expect( $module->limit( null, mailLimitAtts() ) )->toBeFalse()
		->and( mailLimitMessages( $this->failures ) )->toBe( [ 'Email not sent: the VECTOR_MAIL_DAILY_LIMIT environment variable is missing or isn\'t a whole number from 0 to 1000000' ] )
		->and( $GLOBALS['wpdb']->queries )->toBe( [] );
} );

it( 'refuses on a database error', function ( string $failOn ): void {
	$GLOBALS['wpdb']->failOn = $failOn;

	expect( ( $this->send )() )->toBeFalse()
		->and( mailLimitMessages( $this->failures ) )->toBe( [ 'Email not sent: the site\'s send count could not be recorded' ] );
} )->with( [
	'create table' => [ 'CREATE TABLE' ],
	'upsert'       => [ 'INSERT INTO' ],
	'prune'        => [ 'DELETE FROM' ],
] );

it( 'refuses when reading the count fails', function (): void {
	expect( ( $this->send )() )->toBeNull();

	$GLOBALS['wpdb']->failOn = 'SELECT LAST_INSERT_ID()';

	expect( ( $this->send )() )->toBeFalse()
		->and( mailLimitMessages( $this->failures ) )->toBe( [ 'Email not sent: the site\'s send count could not be recorded' ] );
} );

it( 'refuses without a database', function (): void {
	unset( $GLOBALS['wpdb'] );

	expect( ( $this->send )() )->toBeFalse()
		->and( mailLimitMessages( $this->failures ) )->toBe( [ 'Email not sent: the site\'s send count could not be recorded' ] );
} );

it( 'prunes buckets from before yesterday on the first send of a day', function (): void {
	$GLOBALS['wpdb']->mailTable  = true;
	$GLOBALS['wpdb']->mailCounts = [
		'2026-12-01'    => 9,
		'2026-12-01T23' => 1,
		'2026-12-02'    => 9,
		'2026-12-02T00' => 1,
		'2026-12-03'    => 9,
		'2026-12-03T23' => 1,
	];

	expect( ( $this->send )() )->toBeNull()
		->and( $GLOBALS['wpdb']->mailCounts )->toBe(
			[
				'2026-12-02'    => 9,
				'2026-12-02T00' => 1,
				'2026-12-03'    => 9,
				'2026-12-03T23' => 1,
				'2026-12-04T09' => 1,
				'2026-12-04'    => 1,
			]
		);

	// Later sends that day don't prune.
	$GLOBALS['wpdb']->mailCounts['2026-11-30'] = 1;

	expect( ( $this->send )() )->toBeNull()
		->and( $GLOBALS['wpdb']->mailCounts )->toHaveKey( '2026-11-30' );
} );
