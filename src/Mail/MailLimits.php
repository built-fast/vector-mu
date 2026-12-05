<?php

declare(strict_types=1);

namespace VectorMU\Mail;

use UnexpectedValueException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go into a WP_Error, never printed.

/**
 * A production site's mail settings: its send limits and its sender.
 *
 * VECTOR_MAIL_HOURLY_LIMIT and VECTOR_MAIL_DAILY_LIMIT are the sends allowed
 * per UTC hour and per UTC day, decimal integers from 0 to MAX written as
 * digits only (no sign, spaces, or decimal point). VECTOR_MAIL_SENDER is
 * SENDER_SES (the bundled fork's SES wp_mail()) or SENDER_WORDPRESS (core's
 * wp_mail(), and so any mailer plugin). Each must be set: a missing, empty,
 * malformed, or unknown value is an error whose message names the variable
 * but never includes its value.
 */
final class MailLimits {

	public const HOURLY_ENV = 'VECTOR_MAIL_HOURLY_LIMIT';

	public const DAILY_ENV = 'VECTOR_MAIL_DAILY_LIMIT';

	public const SENDER_ENV = 'VECTOR_MAIL_SENDER';

	public const SENDER_SES = 'ses';

	public const SENDER_WORDPRESS = 'wordpress';

	/** The largest limit allowed. */
	public const MAX = 1000000;

	private function __construct(
		public readonly int $hourly,
		public readonly int $daily,
		public readonly string $sender
	) {
	}

	/**
	 * Reads the settings from the environment.
	 *
	 * @param array<string, string>|null $env The variables; null reads them with getenv().
	 * @throws UnexpectedValueException When a variable is missing or invalid.
	 */
	public static function fromEnvironment( ?array $env = null ): self {
		$read = static fn ( string $name ): string|false => null === $env ? getenv( $name ) : ( $env[ $name ] ?? false );

		$hourly = self::parseLimit( $read( self::HOURLY_ENV ) );

		if ( null === $hourly ) {
			throw new UnexpectedValueException( self::limitError( self::HOURLY_ENV ) );
		}

		$daily = self::parseLimit( $read( self::DAILY_ENV ) );

		if ( null === $daily ) {
			throw new UnexpectedValueException( self::limitError( self::DAILY_ENV ) );
		}

		$sender = $read( self::SENDER_ENV );

		if ( self::SENDER_SES !== $sender && self::SENDER_WORDPRESS !== $sender ) {
			throw new UnexpectedValueException(
				sprintf(
					'Email not sent: the %s environment variable is missing or isn\'t "%s" or "%s"',
					self::SENDER_ENV,
					self::SENDER_SES,
					self::SENDER_WORDPRESS
				)
			);
		}

		return new self( $hourly, $daily, $sender );
	}

	/**
	 * Parses a limit: digits only, from 0 to MAX. Null when it isn't one.
	 */
	public static function parseLimit( string|false $value ): ?int {
		// At most 7 digits, so the value fits an int before the MAX check.
		if ( false === $value || 1 !== preg_match( '/\A[0-9]{1,7}\z/', $value ) ) {
			return null;
		}

		$limit = (int) $value;

		return $limit <= self::MAX ? $limit : null;
	}

	private static function limitError( string $name ): string {
		return sprintf(
			'Email not sent: the %s environment variable is missing or isn\'t a whole number from 0 to %d',
			$name,
			self::MAX
		);
	}
}
