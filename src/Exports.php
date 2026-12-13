<?php
/**
 * Exports
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use SugarCommerce\Exports\Background\Chunk;
use SugarCommerce\Exports\Background\Queue;
use SugarCommerce\Exports\Background\Scheduled;
use SugarCommerce\Exports\Rest\Controller;
use SugarCommerce\Exports\Utils\Runtime;

/**
 * The registered exports, and the hooks they share.
 *
 *     Exports::register( 'orders', [
 *         'title'      => __( 'Orders', 'my-shop' ),
 *         'capability' => 'manage_options',
 *         'columns'    => [ 'number' => 'Order', 'total' => 'Total' ],
 *         'count'      => fn( array $args ): int => my_shop_count_orders( $args ),
 *         'rows'       => fn( array $args ): array => my_shop_order_rows( $args ),
 *     ] );
 *
 *     Controls::render( 'orders' ); // the button, the bar and Cancel
 *
 * @since 1.0.0
 */
final class Exports {

	/**
	 * The exports, by identifier.
	 *
	 * @var array<string, Export>
	 */
	private static array $exports = [];

	/**
	 * Callbacks that register exports when one is first asked for, by the
	 * start of the identifiers they register.
	 *
	 * @var array<string, callable>
	 */
	private static array $sources = [];

	/**
	 * The background queue, once it has been worked out; false when there
	 * is none.
	 *
	 * @var Queue|false|null
	 */
	private static Queue|false|null $queue = null;

	/**
	 * Whether the shared hooks are attached.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Register an export.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id     Its identifier: lower case,
	 *                                     digits, hyphens and underscores.
	 * @param array<string, mixed> $config {
	 *     @type string   $title      What it is called.
	 *     @type string   $capability What it takes to export it.
	 *                                `manage_options` by default.
	 *     @type array    $columns    Column key => heading, in order.
	 *     @type callable $count      ( array $args ): int, how many rows.
	 *     @type callable $rows       ( array $args ): array, one batch:
	 *                                rows, or `rows` and `cursor`. `$args`
	 *                                has `offset`, `limit` and `after`.
	 *     @type callable $args       ( array $given, Export $export ): array,
	 *                                what the rows are asked for with,
	 *                                from what the page sent. Plain values.
	 *     @type int      $batch_size Rows a batch. 1,000 by default.
	 *     @type string|callable $filename Its name, or ( array $args ):
	 *                                string. The day and `.csv` are added.
	 *     @type bool     $background Whether it may be written in the
	 *                                background. True by default.
	 * }
	 *
	 * @return Export|null Null when it has nothing to count or read.
	 */
	public static function register( string $id, array $config ): ?Export {
		$export = new Export( $id, $config );

		if ( '' === $export->id() || ! $export->is_runnable() ) {
			return null;
		}

		self::hook();

		self::$exports[ $export->id() ] = $export;

		return $export;
	}

	/**
	 * Name the callback that registers a family of exports, for when one is
	 * first asked for.
	 *
	 * For a screen that puts itself together only when something asks --
	 * the reports library builds a report when its page or one of its
	 * routes is requested, not on every request -- and whose exports are
	 * part of what it puts together. A background chunk on Action
	 * Scheduler, or a download link opened from an email, asks for its
	 * export by name, and the screen's exports are registered then.
	 *
	 *     Exports::source( 'shop_reports-', fn() => Reports::get( 'shop_reports' )?->get_exports() );
	 *
	 * @since 1.0.0
	 *
	 * @param string   $prefix What the identifiers it registers start with.
	 * @param callable $load   Registers them.
	 *
	 * @return void
	 */
	public static function source( string $prefix, callable $load ): void {
		self::hook();

		self::$sources[ sanitize_key( $prefix ) ] = $load;
	}

	/**
	 * A registered export.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Its identifier.
	 *
	 * @return Export|null
	 */
	public static function get( string $id ): ?Export {
		$id = sanitize_key( $id );

		if ( '' === $id ) {
			return null;
		}

		if ( isset( self::$exports[ $id ] ) ) {
			return self::$exports[ $id ];
		}

		foreach ( self::$sources as $prefix => $load ) {
			if ( ! str_starts_with( $id, $prefix ) ) {
				continue;
			}

			// Once: whatever it registers stays registered.
			unset( self::$sources[ $prefix ] );

			$load();

			if ( isset( self::$exports[ $id ] ) ) {
				return self::$exports[ $id ];
			}
		}

		return null;
	}

	/**
	 * Every registered export.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, Export>
	 */
	public static function all(): array {
		return self::$exports;
	}

	/**
	 * Forget one.
	 *
	 * @since 1.0.0
	 *
	 * @param string $id Its identifier.
	 *
	 * @return bool
	 */
	public static function unregister( string $id ): bool {
		$id = sanitize_key( $id );

		if ( ! isset( self::$exports[ $id ] ) ) {
			return false;
		}

		unset( self::$exports[ $id ] );

		return true;
	}

	/**
	 * The background queue, or null when exports are written in the browser
	 * only.
	 *
	 * Action Scheduler, through sugarcommerce/jobs, when this build bundles
	 * jobs and a copy of Action Scheduler is running. Both, and not just
	 * the second: on a site where another plugin loaded Action Scheduler,
	 * a plugin that left jobs out -- a free plugin that promises never to
	 * queue anything -- must still have no background.
	 *
	 * @since 1.0.0
	 *
	 * @param Queue|null $queue A queue to use instead -- a test's -- or null
	 *                          to ask.
	 *
	 * @return Queue|null
	 */
	public static function queue( ?Queue $queue = null ): ?Queue {
		if ( null !== $queue ) {
			self::$queue = $queue;
		}

		if ( null === self::$queue ) {
			$scheduled   = new Scheduled();
			self::$queue = $scheduled->available() ? $scheduled : false;
		}

		return false === self::$queue ? null : self::$queue;
	}

	/**
	 * Forget the queue, so the next question asks again.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function reset_queue(): void {
		self::$queue = null;
	}

	/**
	 * Whether an export can be written in the background here.
	 *
	 * @since 1.0.0
	 *
	 * @param Export $export The export.
	 *
	 * @return bool
	 */
	public static function background( Export $export ): bool {
		return $export->allows_background() && null !== self::queue() && self::queue()->available();
	}

	/**
	 * How many rows an export may have before it is written in the
	 * background whether or not anybody asked.
	 *
	 * A browser writing half a million rows is a page held open for
	 * minutes, and closed by somebody who did not know it had to stay.
	 *
	 * @since 1.0.0
	 *
	 * @param Export $export The export.
	 * @param int    $total  How many rows it has.
	 *
	 * @return int 0 to leave it to the person.
	 */
	public static function threshold( Export $export, int $total ): int {
		/**
		 * Filters how many rows an export may have before it is written in
		 * the background on its own.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $threshold Rows. 0 never decides for the person.
		 * @param string $export    The export's identifier.
		 * @param int    $total     How many rows this one has.
		 */
		return max( 0, (int) apply_filters( Runtime::hook( 'threshold' ), 100000, $export->id(), $total ) );
	}

	/**
	 * How long a finished export's link works, if nobody downloads it first.
	 *
	 * A day, or less: an export is a whole customer list, and it is kept on
	 * disk only for as long as its link might be followed.
	 *
	 * @since 1.0.0
	 *
	 * @param Export $export The export.
	 *
	 * @return int Seconds, between an hour and a day.
	 */
	public static function lifetime( Export $export ): int {
		/**
		 * Filters how long a finished export's download link works, and so
		 * how long its file is kept when nobody downloads it. It can be made
		 * shorter than a day, down to an hour, never longer.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $seconds A day, unless this says otherwise.
		 * @param string $export  The export's identifier.
		 */
		$seconds = (int) apply_filters( Runtime::hook( 'lifetime' ), DAY_IN_SECONDS, $export->id() );

		return min( DAY_IN_SECONDS, max( HOUR_IN_SECONDS, $seconds ) );
	}

	/**
	 * Stop, for a plugin being switched off.
	 *
	 * The daily clear-out is this library's, and it goes with the plugin:
	 * a file left then is left for good, and an export is a list of
	 * people. So every file goes now, finished or not, and the clear-out
	 * is taken off the schedule rather than left firing into nothing.
	 * Call it from the plugin's deactivation hook. The folder and its
	 * guard files stay, for the plugin being switched on again; a plugin
	 * being deleted removes the folder itself ({@see Files::folder()}).
	 *
	 * @since 1.0.0
	 *
	 * @return int How many runs and stray files were removed.
	 */
	public static function shut_down(): int {
		wp_unschedule_hook( Runtime::hook( 'sweep' ) );

		return Files::sweep_at( PHP_INT_MAX );
	}

	/**
	 * Attach the hooks every export shares, once.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private static function hook(): void {
		if ( self::$hooked ) {
			return;
		}

		self::$hooked = true;

		Controller::boot();
		Download::boot();

		// Registered now, not when the first file is written, so the
		// folder is guarded on admin_init and is among the folders a
		// plugin checks (Folders::all()) from the first request.
		Files::folder();

		add_action( Runtime::hook( 'chunk' ), [ Chunk::class, 'run' ] );

		// Files outlive the pages that were writing them. Once a day is
		// often enough for something kept for a day at least.
		add_action( Runtime::hook( 'sweep' ), [ Files::class, 'sweep' ] );

		if ( ! wp_next_scheduled( Runtime::hook( 'sweep' ) ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Runtime::hook( 'sweep' ) );
		}
	}
}
