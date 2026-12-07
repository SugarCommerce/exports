<?php
/**
 * Runner
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use SugarCommerce\Exports\Utils\Runtime;
use WP_Error;

/**
 * Starting an export, writing it a batch at a time, finishing and
 * cancelling it -- the same steps whether a browser or Action Scheduler is
 * doing the asking.
 *
 * One path for both, so a file written in the background is byte for byte
 * the file the browser would have written, and every way an export can end
 * fires the same hook: a plugin that logs them, or emails a link, listens
 * once.
 *
 * @since 1.0.0
 */
final class Runner {

	/**
	 * Start an export.
	 *
	 * In the background when it can be and either the person asked, or there
	 * are more rows than the threshold; in the browser otherwise. A person
	 * already writing this export in the background is handed that run
	 * rather than a second: two of the same file racing each other help
	 * nobody, and the second click is usually somebody who did not see the
	 * bar.
	 *
	 * @since 1.0.0
	 *
	 * @param Export               $export     The export.
	 * @param array<string, mixed> $given      What the page sent.
	 * @param bool                 $background Whether they asked for the
	 *                                         background.
	 * @param int                  $user       Who is asking.
	 *
	 * @return Run|WP_Error
	 */
	public static function start( Export $export, array $given, bool $background, int $user ): Run|WP_Error {
		$args = $export->args( $given );

		if ( $args instanceof WP_Error ) {
			return self::status( $args, 400 );
		}

		$total = $export->count( $args );

		if ( $total instanceof WP_Error ) {
			return self::status( $total, 500 );
		}

		if ( 0 === $total ) {
			return new WP_Error( 'export_empty', __( 'There is nothing to export.', 'sugarcommerce' ), [ 'status' => 400 ] );
		}

		$threshold = Exports::threshold( $export, $total );
		$queued    = Exports::background( $export ) && ( $background || ( $threshold > 0 && $total > $threshold ) );

		if ( $queued ) {
			$running = self::current( $export, $user );

			if ( null !== $running && $running->is_running() ) {
				return $running;
			}
		}

		$run = Run::start( $export, $user, $queued ? Run::BACKGROUND : Run::BROWSER, $total, $args, $queued && $background );

		if ( $run instanceof WP_Error ) {
			return $run;
		}

		if ( $queued ) {
			self::remember( $export, $user, $run->token() );

			Exports::queue()?->push( $run->token() );
		}

		/**
		 * Fires when an export starts.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $run    What is known about it. See Run::describe().
		 * @param Export               $export The export.
		 */
		do_action( Runtime::hook( 'started' ), $run->describe(), $export );

		return $run;
	}

	/**
	 * Write the next batch.
	 *
	 * The file is cut back first to its length after the last batch written
	 * in full, so a batch that was killed half way, or a request the browser
	 * gave up waiting for and sent again, never leaves a row in the file
	 * twice.
	 *
	 * @since 1.0.0
	 *
	 * @param Run    $run    The run.
	 * @param Export $export Its export.
	 *
	 * @return Run|WP_Error The run, moved on; an error when the batch could
	 *                      not be read or written, or the run was cancelled
	 *                      while it was.
	 */
	public static function batch( Run $run, Export $export ): Run|WP_Error {
		if ( ! $run->is_running() ) {
			return $run;
		}

		if ( ! Writer::truncate( $run->file(), $run->bytes() ) ) {
			return new WP_Error( 'export_not_written', __( 'The export’s file could not be written.', 'sugarcommerce' ), [ 'status' => 500 ] );
		}

		$size   = $export->batch_size();
		$answer = $export->rows(
			array_merge(
				$run->args(),
				[
					'offset' => $run->done(),
					'limit'  => $size,
					// Where the last batch stopped, when the rows said: the
					// next starts after it instead of counting its way past
					// every row before. Null on the first batch.
					'after'  => $run->cursor(),
				]
			)
		);

		if ( $answer instanceof WP_Error ) {
			return self::status( $answer, 500 );
		}

		$rows  = $answer['rows'];
		$bytes = Writer::append( $run->file(), $rows, $export->columns(), 0 === $run->bytes() );

		if ( false === $bytes ) {
			return new WP_Error( 'export_not_written', __( 'The export’s file could not be written.', 'sugarcommerce' ), [ 'status' => 500 ] );
		}

		$run->advance( count( $rows ), $answer['cursor'], $bytes );

		// Short of a batch is the end, whatever the count said: a row
		// deleted while the export ran is a row that is not coming.
		$finished = $run->done() >= $run->total() || count( $rows ) < $size;

		if ( $finished ) {
			$run->finish( Exports::lifetime( $export ) );
		}

		if ( ! $run->save() ) {
			// Cancelled while this batch was being written: the cancel
			// took the state away, so this takes away what it wrote.
			$run->delete();

			return new WP_Error( 'export_cancelled', __( 'The export was cancelled.', 'sugarcommerce' ), [ 'status' => 409 ] );
		}

		if ( $finished ) {
			self::ready( $run, $export );
		}

		return $run;
	}

	/**
	 * Say an export is ready.
	 *
	 * @since 1.0.0
	 *
	 * @param Run    $run    The run.
	 * @param Export $export Its export.
	 *
	 * @return void
	 */
	public static function ready( Run $run, Export $export ): void {
		/**
		 * Fires when an export is written and can be downloaded.
		 *
		 * For a plugin to tell the person who asked: `user` is who, `url`
		 * the signed download link (for that person only, until
		 * `expires`), `summary` the rows and the size in words, `file` the
		 * path on disk and `bytes` its size, `mode` whether it was written
		 * in the background, and `notify` whether they asked to be told.
		 * This library sends nothing itself.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $ready  What is known about it. See Run::describe().
		 * @param Export               $export The export.
		 */
		do_action( Runtime::hook( 'ready' ), $run->describe( true ), $export );
	}

	/**
	 * Stop an export and throw away what it wrote.
	 *
	 * @since 1.0.0
	 *
	 * @param Run         $run    The run.
	 * @param Export|null $export Its export, if it is still registered.
	 *
	 * @return void
	 */
	public static function cancel( Run $run, ?Export $export ): void {
		$about = $run->describe();

		Exports::queue()?->clear( $run->token() );

		$run->delete();

		if ( null === $export ) {
			return;
		}

		self::forget( $export, $run->user(), $run->token() );

		/**
		 * Fires when an export is cancelled and its file deleted: by its
		 * Cancel button, or by the person leaving the page it was being
		 * written from.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $run    What was known about it. See Run::describe().
		 * @param Export               $export The export.
		 */
		do_action( Runtime::hook( 'cancelled' ), $about, $export );
	}

	/**
	 * Give an export up, and say so.
	 *
	 * @since 1.0.0
	 *
	 * @param Run      $run    The run.
	 * @param Export   $export Its export.
	 * @param WP_Error $error  Why.
	 *
	 * @return void
	 */
	public static function fail( Run $run, Export $export, WP_Error $error ): void {
		$run->fail( $error->get_error_message() );
		$run->save();

		// The rows written so far are half a file nobody can use.
		$file = $run->file();

		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}

		/**
		 * Fires when the background gives an export up.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, mixed> $run    What is known about it. See Run::describe().
		 * @param Export               $export The export.
		 * @param WP_Error             $error  What went wrong last.
		 */
		do_action( Runtime::hook( 'failed' ), $run->describe(), $export, $error );
	}

	/**
	 * The background run of an export a person last started, if it is
	 * still there.
	 *
	 * @since 1.0.0
	 *
	 * @param Export $export The export.
	 * @param int    $user   Who.
	 *
	 * @return Run|null
	 */
	public static function current( Export $export, int $user ): ?Run {
		if ( $user < 1 ) {
			return null;
		}

		$runs  = (array) get_user_meta( $user, Runtime::key( 'background' ), true );
		$token = (string) ( $runs[ $export->id() ] ?? '' );
		$run   = '' === $token ? null : Run::find( $token );

		if ( null === $run || ! $run->belongs_to( $user ) || $run->export() !== $export->id() ) {
			return null;
		}

		return $run;
	}

	/**
	 * Note the background run a person has of an export.
	 *
	 * @param Export $export The export.
	 * @param int    $user   Who.
	 * @param string $token  The run.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private static function remember( Export $export, int $user, string $token ): void {
		$runs = array_filter( (array) get_user_meta( $user, Runtime::key( 'background' ), true ) );

		$runs[ $export->id() ] = $token;

		update_user_meta( $user, Runtime::key( 'background' ), $runs );
	}

	/**
	 * Forget it, when it is the one remembered.
	 *
	 * @param Export $export The export.
	 * @param int    $user   Who.
	 * @param string $token  The run.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private static function forget( Export $export, int $user, string $token ): void {
		$runs = array_filter( (array) get_user_meta( $user, Runtime::key( 'background' ), true ) );

		if ( ( $runs[ $export->id() ] ?? '' ) !== $token ) {
			return;
		}

		unset( $runs[ $export->id() ] );

		if ( [] === $runs ) {
			delete_user_meta( $user, Runtime::key( 'background' ) );

			return;
		}

		update_user_meta( $user, Runtime::key( 'background' ), $runs );
	}

	/**
	 * Give an error a status, so the browser can tell a refusal from a bug.
	 *
	 * @param WP_Error $error  The error.
	 * @param int      $status The status, unless it has one.
	 *
	 * @return WP_Error
	 * @since 1.0.0
	 */
	private static function status( WP_Error $error, int $status ): WP_Error {
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
			$error->add_data( [ 'status' => $status ] );
		}

		return $error;
	}
}
