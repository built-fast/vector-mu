<?php

declare(strict_types=1);

use VectorMU\Mail\MailLimits;

/**
 * @param array<string, string|null> $overrides Null removes a variable.
 * @return array<string, string>
 */
function mailLimitsEnv( array $overrides = [] ): array {
	$env = array_merge(
		[
			MailLimits::HOURLY_ENV => '100',
			MailLimits::DAILY_ENV  => '1000',
			MailLimits::SENDER_ENV => 'ses',
		],
		$overrides
	);

	return array_filter( $env, static fn ( ?string $value ): bool => null !== $value );
}

it( 'parses valid settings', function ( array $env, int $hourly, int $daily, string $sender ): void {
	$limits = MailLimits::fromEnvironment( mailLimitsEnv( $env ) );

	expect( $limits->hourly )->toBe( $hourly )
		->and( $limits->daily )->toBe( $daily )
		->and( $limits->sender )->toBe( $sender );
} )->with( [
	'defaults'          => [ [], 100, 1000, 'ses' ],
	'zero'              => [ [ MailLimits::HOURLY_ENV => '0', MailLimits::DAILY_ENV => '0' ], 0, 0, 'ses' ],
	'the maximum'       => [ [ MailLimits::DAILY_ENV => '1000000' ], 100, 1000000, 'ses' ],
	'leading zeros'     => [ [ MailLimits::HOURLY_ENV => '007' ], 7, 1000, 'ses' ],
	'wordpress sender'  => [ [ MailLimits::SENDER_ENV => 'wordpress' ], 100, 1000, 'wordpress' ],
] );

it( 'refuses an invalid limit, naming the variable but not the value', function ( string $name, ?string $value ): void {
	expect( fn () => MailLimits::fromEnvironment( mailLimitsEnv( [ $name => $value ] ) ) )
		->toThrow( UnexpectedValueException::class, 'Email not sent: the ' . $name . ' environment variable is missing or isn\'t a whole number from 0 to 1000000' );

	if ( null !== $value && '' !== $value ) {
		try {
			MailLimits::fromEnvironment( mailLimitsEnv( [ $name => $value ] ) );
		} catch ( UnexpectedValueException $e ) {
			expect( $e->getMessage() )->not->toContain( $value );
		}
	}
} )->with(
	[ MailLimits::HOURLY_ENV, MailLimits::DAILY_ENV ],
	[
		'missing'        => [ null ],
		'empty'          => [ '' ],
		'negative'       => [ '-1' ],
		'a plus sign'    => [ '+5' ],
		'a fraction'     => [ '1.5' ],
		'a space before' => [ ' 5' ],
		'a space after'  => [ '5 ' ],
		'a newline'      => [ "5\n" ],
		'over the max'   => [ '1000001' ],
		'far over'       => [ '99999999999999999999' ],
		'hex'            => [ '0x10' ],
		'exponent'       => [ '1e3' ],
		'a word'         => [ 'ten' ],
	]
);

it( 'refuses an unknown sender', function ( ?string $value ): void {
	expect( fn () => MailLimits::fromEnvironment( mailLimitsEnv( [ MailLimits::SENDER_ENV => $value ] ) ) )
		->toThrow( UnexpectedValueException::class, 'Email not sent: the VECTOR_MAIL_SENDER environment variable is missing or isn\'t "ses" or "wordpress"' );
} )->with( [
	'missing'    => [ null ],
	'empty'      => [ '' ],
	'unknown'    => [ 'smtp' ],
	'wrong case' => [ 'SES' ],
	'a space'    => [ 'ses ' ],
] );

it( 'reads getenv without an env array', function (): void {
	$previous = [];

	foreach ( mailLimitsEnv( [ MailLimits::HOURLY_ENV => '12' ] ) as $name => $value ) {
		$previous[ $name ] = getenv( $name );
		putenv( $name . '=' . $value );
	}

	try {
		expect( MailLimits::fromEnvironment()->hourly )->toBe( 12 );
	} finally {
		foreach ( $previous as $name => $value ) {
			putenv( false === $value ? $name : $name . '=' . $value );
		}
	}
} );
