<?php

declare(strict_types=1);

namespace VectorMU\Modules;

use Closure;
use UnexpectedValueException;
use VectorMU\Contracts\ModuleInterface;
use VectorMU\Mail\MailLimits;
use VectorMU\Runtime;
use WP_Error;
use wpdb;

/**
 * Caps how much mail a production site sends.
 *
 * Every wp_mail() call counts against the site's hourly and daily limits
 * (MailLimits), whichever sender then sends it: the bundled fork's SES
 * wp_mail(), or core's and a mailer plugin's. The counts are rows in the
 * {base_prefix}vector_mail_counts table, one per UTC hour and one per UTC
 * day, each raised with one atomic upsert, so concurrent requests can't
 * both take the last send. An attempt counts even when it's refused.
 *
 * It's on in the lambda runtime, except where dev mail capture is on (WP-CLI
 * and cron on a dev host resolve to lambda), and it runs in pre_wp_mail at
 * the earliest priority, before any mailer plugin. It fails closed: when the
 * settings are missing or invalid, a limit is 0, or the database errs, the
 * send is refused. A refusal fires wp_mail_failed, as core does, and makes
 * wp_mail() return false.
 */
final class MailLimit implements ModuleInterface {

	/** The counts table, after the network's base prefix. */
	public const TABLE = 'vector_mail_counts';

	private const DAY = 86400;

	/** Whether this request tried to create the table. */
	private bool $tableEnsured = false;

	/**
	 * @param string|null                $runtime  The runtime; null reads VECTOR_MU_RUNTIME.
	 * @param string                     $sendmail Dev mail capture's binary.
	 * @param array<string, string>|null $env      The variables; null reads them with getenv().
	 * @param Closure(): int|null        $clock    The time, Unix seconds; null uses time().
	 */
	public function __construct(
		private readonly ?string $runtime = null,
		private readonly string $sendmail = DevMailCapture::SENDMAIL,
		private readonly ?array $env = null,
		private readonly ?Closure $clock = null
	) {
	}

	public function register(): void {
		$runtime = $this->runtime ?? ( defined( 'VECTOR_MU_RUNTIME' ) ? VECTOR_MU_RUNTIME : Runtime::LAMBDA );

		if ( Runtime::LAMBDA !== $runtime || DevMailCapture::isActive( $runtime, $this->sendmail ) ) {
			return;
		}

		// First, so a refused send never reaches a mailer plugin's pre_wp_mail.
		add_filter( 'pre_wp_mail', [ $this, 'limit' ], PHP_INT_MIN, 2 );
	}

	/**
	 * The pre_wp_mail filter: null lets the send go on, false refuses it. A
	 * value an earlier filter returned is passed through.
	 *
	 * @param mixed $result Null, or an earlier filter's result.
	 * @param mixed $atts   The wp_mail() arguments.
	 */
	public function limit( mixed $result, mixed $atts ): mixed {
		if ( null !== $result ) {
			return $result;
		}

		$atts = is_array( $atts ) ? $atts : [];

		try {
			$limits = MailLimits::fromEnvironment( $this->env );
		} catch ( UnexpectedValueException $e ) {
			return self::refuse( $atts, $e->getMessage() );
		}

		if ( 0 === $limits->hourly ) {
			return self::refuse( $atts, 'Email not sent: the site\'s hourly send limit is 0' );
		}

		if ( 0 === $limits->daily ) {
			return self::refuse( $atts, 'Email not sent: the site\'s daily send limit is 0' );
		}

		$counts = $this->count();

		if ( null === $counts ) {
			return self::refuse( $atts, 'Email not sent: the site\'s send count could not be recorded' );
		}

		[ $hourly, $daily ] = $counts;

		if ( $hourly > $limits->hourly ) {
			return self::refuse( $atts, 'Email not sent: the site\'s hourly send limit was reached' );
		}

		if ( $daily > $limits->daily ) {
			return self::refuse( $atts, 'Email not sent: the site\'s daily send limit was reached' );
		}

		return null;
	}

	/**
	 * Counts this send in the current hour's and day's buckets: the new
	 * counts, or null on any database error.
	 *
	 * @return array{int, int}|null
	 */
	private function count(): ?array {
		global $wpdb;

		if ( ! $wpdb instanceof wpdb ) {
			return null;
		}

		$table = $wpdb->base_prefix . self::TABLE;

		if ( ! $this->ensureTable( $wpdb, $table ) ) {
			return null;
		}

		$now    = $this->now();
		$day    = gmdate( 'Y-m-d', $now );
		$hourly = self::increment( $wpdb, $table, gmdate( 'Y-m-d\TH', $now ) );

		if ( null === $hourly ) {
			return null;
		}

		$daily = self::increment( $wpdb, $table, $day );

		if ( null === $daily ) {
			return null;
		}

		// The first send of a day drops buckets from before yesterday. Hour
		// buckets ("2026-12-02T05") sort after their day's bucket
		// ("2026-12-02"), so one cutoff keeps both kinds from that day on.
		if ( 1 === $daily && ! self::prune( $wpdb, $table, gmdate( 'Y-m-d', $now - 2 * self::DAY ) ) ) {
			return null;
		}

		return [ $hourly, $daily ];
	}

	/**
	 * Creates the counts table if it doesn't exist, trying once a request.
	 */
	private function ensureTable( wpdb $wpdb, string $table ): bool {
		if ( $this->tableEnsured ) {
			return true;
		}

		$this->tableEnsured = true;

		$create = $wpdb->prepare(
			'CREATE TABLE IF NOT EXISTS %i (bucket VARCHAR(16) NOT NULL PRIMARY KEY, count INT UNSIGNED NOT NULL)',
			$table
		);

		if ( ! is_string( $create ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the counts table, prepared above; dbDelta needs wp-admin's upgrade code on every send.
		return self::succeeded( $wpdb, $wpdb->query( $create . ' ' . $wpdb->get_charset_collate() ) );
	}

	/**
	 * Adds one to a bucket and returns its new count, or null on an error.
	 *
	 * The upsert inserts the bucket at 1, or raises it and hands the new
	 * count to LAST_INSERT_ID(expr). MySQL reports 1 affected row for an
	 * insert and 2 for an update; on an insert LAST_INSERT_ID() still holds
	 * whatever the connection had before (the table has no AUTO_INCREMENT),
	 * so it's read only after an update.
	 */
	private static function increment( wpdb $wpdb, string $table, string $bucket ): ?int {
		$upsert = $wpdb->prepare(
			'INSERT INTO %i (bucket, count) VALUES (%s, 1) ON DUPLICATE KEY UPDATE count = LAST_INSERT_ID(count + 1)',
			$table,
			$bucket
		);

		if ( ! is_string( $upsert ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- an atomic counter, prepared above.
		if ( ! self::succeeded( $wpdb, $wpdb->query( $upsert ) ) ) {
			return null;
		}

		if ( 1 === $wpdb->rows_affected ) {
			return 1;
		}

		if ( 2 !== $wpdb->rows_affected ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the upsert's count on this connection; nothing to prepare.
		$count = $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );

		if ( '' !== $wpdb->last_error || ! is_numeric( $count ) || (int) $count < 2 ) {
			return null;
		}

		return (int) $count;
	}

	/**
	 * Deletes the buckets that sort before $cutoff.
	 */
	private static function prune( wpdb $wpdb, string $table, string $cutoff ): bool {
		$delete = $wpdb->prepare( 'DELETE FROM %i WHERE bucket < %s', $table, $cutoff );

		if ( ! is_string( $delete ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- pruning the counts, prepared above.
		return self::succeeded( $wpdb, $wpdb->query( $delete ) );
	}

	/**
	 * Whether a query succeeded: no false result and no error.
	 */
	private static function succeeded( wpdb $wpdb, mixed $result ): bool {
		return false !== $result && '' === $wpdb->last_error;
	}

	/**
	 * Fires wp_mail_failed as core does, and returns false for wp_mail().
	 *
	 * @param array<mixed> $atts The wp_mail() arguments.
	 */
	private static function refuse( array $atts, string $reason ): bool {
		$data = [
			'to'          => $atts['to'] ?? '',
			'subject'     => $atts['subject'] ?? '',
			'message'     => $atts['message'] ?? '',
			'headers'     => $atts['headers'] ?? '',
			'attachments' => $atts['attachments'] ?? [],
		];

		/** This action is documented in wp-includes/pluggable.php */
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $reason, $data ) );

		return false;
	}

	private function now(): int {
		return null === $this->clock ? time() : ( $this->clock )();
	}
}
