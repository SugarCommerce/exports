<?php
/**
 * Runtime Names
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Utils;

/**
 * Every runtime string this library registers, named for the build it was
 * compiled into.
 *
 * Strauss rewrites class namespaces and leaves string literals alone, so two
 * plugins each bundling a prefixed copy would otherwise register the same
 * REST routes, the same Action Scheduler hook and the same upload folder.
 * The REST routes are the worst of it: core appends a second registration
 * of a path to the first and dispatches to whichever matches first, so one
 * plugin's copy would answer the other's exports -- with its own registry
 * of exports and its own idea of who may have the file.
 *
 *     Runtime::hook( 'ready' );      // sugarcommerce_exports_ready
 *                                    // loginactivity_sugarcommerce_exports_ready in Login Activity's copy
 *     Runtime::rest_namespace();     // sugarcommerce-exports/v1
 *
 * @since 1.0.0
 */
final class Runtime extends \SugarCommerce\Plugin\Runtime {

	/**
	 * This library's own identifier, used when running unprefixed.
	 *
	 * @since 1.0.0
	 */
	protected const string LIBRARY = 'sugarcommerce_exports';

	/**
	 * How many segments this class's own namespace has --
	 * SugarCommerce\Exports\Utils -- before any prefix. Counted rather than
	 * written out: Strauss rewrites a namespace it finds in a string.
	 *
	 * @since 1.0.0
	 */
	protected const int OWN_SEGMENTS = 3;

	/**
	 * The REST namespace for this build.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function rest_namespace(): string {
		return self::handle() . '/v1';
	}
}
