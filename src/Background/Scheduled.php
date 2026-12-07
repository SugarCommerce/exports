<?php
/**
 * Scheduled
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Background;

use SugarCommerce\Exports\Utils\Runtime;
use SugarCommerce\Plugin\Build;

/**
 * The background on Action Scheduler, through sugarcommerce/jobs.
 *
 * Jobs is suggested, not required, and the class is named through
 * Build::sibling() rather than imported. Strauss rewrites only the
 * namespaces of packages a plugin bundles: a plugin that left jobs out
 * would keep a plain `SugarCommerce\Jobs\Scheduler` here, and on a site
 * where SugarCart is active, `class_exists()` would find SugarCart's copy
 * and this plugin would start queueing actions it never meant to have.
 * Asked this way, the name is this build's own, or a class that is not
 * there -- and there is no background.
 *
 * Every action goes in one group, the plugin's own when it names one, so
 * uninstalling the plugin takes them with it.
 *
 * @since 1.0.0
 */
final class Scheduled implements Queue {

	/**
	 * The scheduler class this build would use.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function scheduler(): string {
		return Build::sibling( __NAMESPACE__, 3, 'Jobs\Scheduler' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		$scheduler = self::scheduler();

		return class_exists( $scheduler ) && $scheduler::available();
	}

	/**
	 * {@inheritDoc}
	 */
	public function push( string $token, int $delay = 0 ): bool {
		if ( ! $this->available() ) {
			return false;
		}

		return self::group()->later( Runtime::hook( 'chunk' ), [ $token ], max( 0, $delay ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function clear( string $token ): void {
		if ( $this->available() ) {
			self::group()->unschedule( Runtime::hook( 'chunk' ), [ $token ] );
		}
	}

	/**
	 * The Action Scheduler group the chunks go in.
	 *
	 * @return object The jobs library's Scheduler.
	 * @since 1.0.0
	 */
	private static function group(): object {
		/**
		 * Filters the Action Scheduler group background exports are queued
		 * in: the plugin's own, so its uninstall clears them.
		 *
		 * @since 1.0.0
		 *
		 * @param string $group The group.
		 */
		$group     = (string) apply_filters( Runtime::hook( 'group' ), Runtime::key() );
		$scheduler = self::scheduler();

		return $scheduler::group( '' === $group ? Runtime::key() : $group );
	}
}
