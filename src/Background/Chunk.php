<?php
/**
 * Chunk
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Background;

use SugarCommerce\Exports\Export;
use SugarCommerce\Exports\Exports;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Runner;
use SugarCommerce\Exports\Utils\Runtime;
use WP_Error;

/**
 * One background action's worth of an export.
 *
 * An action writes batches until it has written enough rows or spent
 * enough time, then queues the next action and stops -- so no single action
 * runs long enough for a host to kill it, and Action Scheduler's own
 * runner, which gives each batch of actions a time limit, is never held up.
 *
 * Resuming is exact. The run's state is saved after every batch written in
 * full, with the file's length then, and the next batch cuts the file back
 * to that length before it writes. An action killed in the middle of a
 * batch -- a fatal error, a host's time limit, a deploy -- leaves the
 * state at the last whole batch, and the retry carries on from there.
 *
 * Retrying cannot rely on the action failing, because an action that is
 * killed never gets to say so. So each action first queues its own retry,
 * a few minutes out, and takes it back out once it has written its chunk
 * and queued the next. An action that dies leaves the retry in place; an
 * action that fails cleanly brings it forward. After three attempts at the
 * same chunk the export is given up and its half-written file deleted.
 *
 * @since 1.0.0
 */
final class Chunk {

	/**
	 * Attempts at one chunk before the export is given up.
	 *
	 * @since 1.0.0
	 */
	public const int ATTEMPTS = 3;

	/**
	 * Seconds until the retry an action queues for itself, in case it is
	 * killed. Long enough that it never runs beside an action that is only
	 * slow.
	 *
	 * @since 1.0.0
	 */
	public const int SAFETY_NET = 10 * MINUTE_IN_SECONDS;

	/**
	 * Seconds to wait after an attempt that failed cleanly, by attempt.
	 *
	 * @since 1.0.0
	 */
	public const array WAITS = [
		1 => MINUTE_IN_SECONDS,
		2 => 5 * MINUTE_IN_SECONDS,
	];

	/**
	 * Write a chunk of a background export.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $token The run, as Action Scheduler hands it over.
	 *
	 * @return void
	 */
	public static function run( $token ): void {
		$run = Run::find( (string) $token );

		// Cancelled, finished, or cleared out since it was queued.
		if ( null === $run || ! $run->is_running() || ! $run->is_background() ) {
			return;
		}

		$queue  = Exports::queue();
		$export = Exports::get( $run->export() );

		if ( null === $export ) {
			// The plugin that registered it has gone, or renamed it.
			$run->fail( __( 'The export is no longer offered.', 'sugarcommerce' ) );
			$run->save();
			$queue?->clear( $run->token() );

			return;
		}

		if ( $run->attempts() >= self::ATTEMPTS ) {
			$queue?->clear( $run->token() );

			Runner::fail( $run, $export, new WP_Error( 'export_gave_up', '' !== $run->error() ? $run->error() : __( 'The export stopped part way and could not be carried on.', 'sugarcommerce' ) ) );

			return;
		}

		$attempt = $run->attempt();
		$run->save();

		// In case this action is killed before it can say anything.
		$queue?->push( $run->token(), self::SAFETY_NET );

		$deadline = microtime( true ) + self::seconds();
		$limit    = self::rows();
		$from     = $run->done();

		do {
			$moved = Runner::batch( $run, $export );

			if ( $moved instanceof WP_Error ) {
				self::failed( $run, $export, $moved, $attempt );

				return;
			}
		} while ( $run->is_running() && $run->done() - $from < $limit && microtime( true ) < $deadline && ! self::full() );

		$queue?->clear( $run->token() );

		if ( ! $run->is_running() ) {
			return;
		}

		$run->steady();

		if ( $run->save() ) {
			$queue?->push( $run->token() );
		}
	}

	/**
	 * A chunk that failed cleanly: tried again soon, or given up.
	 *
	 * @param Run      $run     The run.
	 * @param Export   $export  Its export.
	 * @param WP_Error $error   What went wrong.
	 * @param int      $attempt Which attempt this was.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private static function failed( Run $run, Export $export, WP_Error $error, int $attempt ): void {
		$queue = Exports::queue();

		$queue?->clear( $run->token() );

		// Cancelled while the batch was written: nothing left to retry.
		if ( 'export_cancelled' === $error->get_error_code() ) {
			return;
		}

		$latest = Run::find( $run->token() );

		if ( null === $latest ) {
			return;
		}

		if ( $attempt >= self::ATTEMPTS ) {
			Runner::fail( $latest, $export, $error );

			return;
		}

		// Kept, so the attempt that finally gives up can say why.
		$latest->note( $error->get_error_message() );
		$latest->save();

		$queue?->push( $run->token(), self::WAITS[ $attempt ] ?? self::SAFETY_NET );
	}

	/**
	 * Whether this process has used enough memory to stop for.
	 *
	 * Every row read in one process stays in WordPress's runtime object
	 * cache, and Action Scheduler runs one action after another in the same
	 * process: half a million orders read in a loop is a fatal error part
	 * way, found on a real shop at fifteen thousand rows and 256 MB. So the
	 * runtime cache is let go after every batch, as Action Scheduler lets it
	 * go between actions -- only the runtime copy, never a persistent
	 * cache's -- and an action that is still past six tenths of the memory
	 * it may have stops there and queues the next, which starts afresh.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function full(): bool {
		$flushes = function_exists( 'wp_cache_supports' ) ? wp_cache_supports( 'flush_runtime' ) : function_exists( 'wp_cache_flush_runtime' );

		if ( $flushes && function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}

		$limit = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : -1;
		$used  = memory_get_usage( true );

		/**
		 * Filters whether a background action has used enough memory to
		 * stop and queue the next.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $full  Past six tenths of the limit; never without one.
		 * @param int  $used  Bytes in use.
		 * @param int  $limit The limit, in bytes; -1 for none.
		 */
		return (bool) apply_filters( Runtime::hook( 'chunk_full' ), $limit > 0 && $used > 0.6 * $limit, $used, $limit );
	}

	/**
	 * How long one action writes for.
	 *
	 * @return float Seconds.
	 * @since 1.0.0
	 */
	private static function seconds(): float {
		/**
		 * Filters how long one background action writes an export for
		 * before it queues the next and stops.
		 *
		 * @since 1.0.0
		 *
		 * @param int $seconds 20, well inside the 30 Action Scheduler gives
		 *                     a batch of actions on a default site.
		 */
		return max( 1.0, (float) apply_filters( Runtime::hook( 'chunk_seconds' ), 20 ) );
	}

	/**
	 * How many rows one action writes, at most.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	private static function rows(): int {
		/**
		 * Filters how many rows one background action writes, at most.
		 *
		 * @since 1.0.0
		 *
		 * @param int $rows 25,000.
		 */
		return max( 1, (int) apply_filters( Runtime::hook( 'chunk_rows' ), 25000 ) );
	}
}
