<?php

declare(strict_types=1);

namespace VectorMU;

use VectorMU\Contracts\ModuleInterface;
use VectorMU\Modules\BuildEndpoint;
use VectorMU\Modules\DevMailCapture;
use VectorMU\Modules\LoopbackHeader;
use VectorMU\Modules\MailLimit;
use VectorMU\Modules\PreviewGate;
use VectorMU\Modules\PublicPathGuard;
use VectorMU\Modules\VendorPlugins;
use VectorMU\Modules\WordPressLogin;
use VectorMU\Modules\YmirConflictGuard;

final class Plugin {

	public const VERSION = '0.11.1';

	private static bool $booted = false;

	/** Whether gate() ran the preview gate for this request. */
	private static bool $gated = false;

	/** @var list<class-string<ModuleInterface>> */
	private const MODULES = [
		// First, so the preview hostname is gated (or, after launch,
		// redirected to the live site) before any other module or site code
		// runs. It exempts the build endpoint.
		PreviewGate::class,
		// After the gate, which marks a request only a public path let in.
		PublicPathGuard::class,
		// Next, so it answers before any other module or site code runs.
		BuildEndpoint::class,
		YmirConflictGuard::class,
		VendorPlugins::class,
		LoopbackHeader::class,
		DevMailCapture::class,
		// Production's send limits; off wherever dev mail capture is on.
		MailLimit::class,
		WordPressLogin::class,
	];

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}

		self::$booted = true;
		self::defineConstants();
		self::registerModules();
	}

	/**
	 * Runs the preview gate before WordPress loads, at most once a request.
	 *
	 * The early entry, gate.php, calls it. Loaded through PHP's
	 * auto_prepend_file, or required from the site's configuration, it lets
	 * the gate decide a request before any of the site's own code runs: a
	 * PHP file requested directly, wp-config.php, drop-ins such as
	 * advanced-cache.php, and must-use plugins that sort before this one.
	 * boot() then skips the gate's module.
	 */
	public static function gate(): void {
		if ( self::$gated ) {
			return;
		}

		self::$gated = true;
		self::defineConstants();
		( new PreviewGate() )->register();
	}

	private static function defineConstants(): void {
		if ( ! defined( 'VECTOR_MU_VERSION' ) ) {
			define( 'VECTOR_MU_VERSION', self::VERSION );
		}

		if ( ! defined( 'VECTOR_MU_PATH' ) ) {
			define( 'VECTOR_MU_PATH', dirname( __DIR__ ) );
		}

		if ( ! defined( 'VECTOR_MU_RUNTIME' ) ) {
			define( 'VECTOR_MU_RUNTIME', Runtime::fromEnvironment() );
		}
	}

	private static function registerModules(): void {
		foreach ( self::modules() as $moduleClass ) {
			$module = new $moduleClass();
			$module->register();
		}
	}

	/**
	 * The modules boot() registers, in order: every module but the preview
	 * gate once gate() has decided the request.
	 *
	 * @return list<class-string<ModuleInterface>>
	 */
	public static function modules(): array {
		if ( ! self::$gated ) {
			return self::MODULES;
		}

		return array_values( array_filter( self::MODULES, static fn ( string $module ): bool => PreviewGate::class !== $module ) );
	}
}
