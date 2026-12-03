<?php
/**
 * Writing an export in the background.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Background\Chunk;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Runner;
use SugarCommerce\Exports\Utils\Runtime;
use WP_Error;

/**
 * Over the threshold, or when asked, an export is queued a chunk an action:
 * each action writes its share and queues the next, an action that dies
 * is retried from the last whole batch, and one that keeps failing is
 * given up.
 */
final class BackgroundTest extends TestCase {

	/**
	 * Run every chunk that is waiting, in turn, as Action Scheduler would.
	 *
	 * @param FakeQueue $queue The queue.
	 * @param string    $token The run.
	 *
	 * @return int How many actions ran.
	 */
	private function work( FakeQueue $queue, string $token ): int {
		$actions = 0;

		while ( null !== $queue->next( $token ) && $actions < 100 ) {
			// What is waiting is taken as it runs.
			array_shift( $queue->waiting[ $token ] );

			if ( [] === $queue->waiting[ $token ] ) {
				unset( $queue->waiting[ $token ] );
			}

			Chunk::run( $token );

			++$actions;
		}

		return $actions;
	}

	/**
	 * More rows than the threshold: queued, not written by the browser.
	 */
	public function test_over_the_threshold_an_export_goes_to_the_background(): void {
		$queue = $this->queue();

		add_filter( Runtime::hook( 'threshold' ), static fn(): int => 20 );

		$small = $this->start( $this->numbers( 20 ) );

		$this->assertSame( Run::BROWSER, $small->mode(), 'At the threshold it is still the browser’s.' );

		$big = $this->start( $this->numbers( 21 ) );

		$this->assertSame( Run::BACKGROUND, $big->mode() );
		$this->assertFalse( $big->notify(), 'Nobody asked to be told.' );
		$this->assertSame( 0, $queue->next( $big->token() ) );
		$this->assertSame( [], $this->asked, 'Nothing is written until the action runs.' );
	}

	/**
	 * A run in the background carries the plugin's words for it, asked with
	 * how big it is and whose it is; one the browser writes carries none.
	 */
	public function test_a_background_run_says_what_the_plugin_says(): void {
		$this->queue();

		add_filter( Runtime::hook( 'threshold' ), static fn(): int => 20 );
		add_filter(
			Runtime::hook( 'background_note' ),
			static fn( string $note, string $export, array $run ): string => [] === $run ? $note : sprintf( '%s: %d rows for user %d', $export, $run['total'], $run['user'] ),
			10,
			3
		);

		$small = $this->start( $this->numbers( 20 ) );
		$big   = $this->start( $this->numbers( 21 ) );

		$this->assertSame( '', $small->describe()['note'] );
		$this->assertSame( 'numbers: 21 rows for user ' . $big->user(), $big->describe()['note'] );
	}

	/**
	 * Asked for, it goes to the background whatever its size, noted as
	 * wanting to be told.
	 */
	public function test_asked_for_it_goes_to_the_background(): void {
		$this->queue();

		$run = $this->start( $this->numbers( 3 ), true );

		$this->assertSame( Run::BACKGROUND, $run->mode() );
		$this->assertTrue( $run->notify() );
	}

	/**
	 * Without the background -- no jobs library, or no Action Scheduler --
	 * the browser writes it, however big, and whatever was asked.
	 */
	public function test_without_a_queue_the_browser_writes_it(): void {
		$this->queue( false );

		add_filter( Runtime::hook( 'threshold' ), static fn(): int => 5 );

		$run = $this->start( $this->numbers( 50 ), true );

		$this->assertSame( Run::BROWSER, $run->mode() );
	}

	/**
	 * An export that says it may not be written in the background is not.
	 */
	public function test_an_export_can_refuse_the_background(): void {
		$this->queue();

		$run = $this->start( $this->numbers( 50, [ 'background' => false ] ), true );

		$this->assertSame( Run::BROWSER, $run->mode() );
	}

	/**
	 * Each action writes its chunk, queues the next and stops; the last
	 * says it is ready, once, and queues nothing.
	 */
	public function test_each_action_writes_a_chunk_and_queues_the_next(): void {
		$queue  = $this->queue();
		$export = $this->numbers( 95 );

		add_filter( Runtime::hook( 'chunk_rows' ), static fn(): int => 30 );

		$run     = $this->start( $export, true );
		$actions = $this->work( $queue, $run->token() );
		$done    = Run::find( $run->token() );

		$this->assertSame( 4, $actions, 'Thirty rows an action: 30, 60, 90, then the last five.' );
		$this->assertTrue( $done->is_ready() );
		$this->assertSame( 95, $done->done() );
		$this->assertSame( [], $queue->waiting, 'Nothing left waiting, not even the safety net.' );
		$this->assertCount( 1, $this->fired( 'ready' ) );
		$this->assertSame( 'background', $this->fired( 'ready' )[0][0]['mode'] );
		$this->assertTrue( $this->fired( 'ready' )[0][0]['notify'] );
		$this->assertCount( 96, explode( "\n", trim( $this->csv( $done->file() ) ) ) );

		// Every push but the safety nets was the next chunk, at once.
		$nets = array_filter( $queue->pushed, static fn( array $push ): bool => Chunk::SAFETY_NET === $push[1] );

		$this->assertCount( 4, $nets, 'Each action queued its own retry first.' );
	}

	/**
	 * The background file is the browser's file, byte for byte.
	 */
	public function test_the_background_writes_what_the_browser_would(): void {
		$export  = $this->numbers( 47 );
		$browser = $this->finish( $this->start( $export ), $export );
		$written = $this->csv( $browser->file() );

		$queue = $this->queue();

		add_filter( Runtime::hook( 'chunk_rows' ), static fn(): int => 15 );

		$run = $this->start( $export, true );
		$this->work( $queue, $run->token() );

		$this->assertSame( $written, $this->csv( $run->file() ) );
	}

	/**
	 * An action killed part way through a batch leaves its retry queued;
	 * the retry cuts the half-written rows off and carries on, and no row
	 * is in the file twice.
	 */
	public function test_an_action_that_dies_is_retried_from_the_last_whole_batch(): void {
		$queue  = $this->queue();
		$export = $this->numbers( 40 );

		add_filter( Runtime::hook( 'chunk_rows' ), static fn(): int => 20 );

		$run = $this->start( $export, true );

		// The first action, as far as its second batch, which the host
		// kills half way: its rows are on the file, the run never heard.
		array_shift( $queue->waiting[ $run->token() ] );

		$killed = Run::find( $run->token() );
		$killed->attempt();
		$killed->save();
		$queue->push( $run->token(), Chunk::SAFETY_NET );
		Runner::batch( $killed, $export );
		file_put_contents( $killed->file(), "11,\"Row 11\"\n12,\"Ro", FILE_APPEND );

		$this->assertSame( Chunk::SAFETY_NET, $queue->next( $run->token() ), 'The retry it queued for itself is still waiting.' );

		$this->work( $queue, $run->token() );

		$done  = Run::find( $run->token() );
		$lines = explode( "\n", trim( $this->csv( $done->file() ) ) );

		$this->assertTrue( $done->is_ready() );
		$this->assertCount( 41, $lines );
		$this->assertSame( array_map( static fn( int $id ): string => $id . ',"Row ' . $id . '"', range( 1, 40 ) ), array_slice( $lines, 1 ) );
	}

	/**
	 * A chunk that fails cleanly is tried again after a wait, three times
	 * in all, then given up: the half-written file deleted, and said.
	 */
	public function test_a_chunk_that_keeps_failing_is_given_up(): void {
		$queue = $this->queue();
		$fail  = true;
		$tries = 0;

		$export = $this->numbers(
			40,
			[
				'rows' => static function ( array $args ) use ( &$fail, &$tries ): array|WP_Error {
					if ( null !== $args['after'] && $fail ) {
						++$tries;

						return new WP_Error( 'database_gone', 'The database went away.' );
					}

					return [
						'rows'   => [ [ 'id' => 1 ], [ 'id' => 2 ], [ 'id' => 3 ], [ 'id' => 4 ], [ 'id' => 5 ], [ 'id' => 6 ], [ 'id' => 7 ], [ 'id' => 8 ], [ 'id' => 9 ], [ 'id' => 10 ] ],
						'cursor' => 10,
					];
				},
			]
		);

		$run     = $this->start( $export, true );
		$actions = $this->work( $queue, $run->token() );
		$failed  = Run::find( $run->token() );

		$this->assertSame( 3, $actions, 'Given up by the third attempt itself, not left for a fourth.' );

		$this->assertSame( Run::FAILED, $failed->status() );
		$this->assertSame( 3, $tries );
		$this->assertSame( 'The database went away.', $failed->error() );
		$this->assertFileDoesNotExist( $failed->file() );
		$this->assertCount( 1, $this->fired( 'failed' ) );
		$this->assertCount( 0, $this->fired( 'ready' ) );
		$this->assertSame( [], $queue->waiting );

		$waits = array_values( array_filter( array_column( $queue->pushed, 1 ), static fn( int $wait ): bool => Chunk::SAFETY_NET !== $wait ) );

		$this->assertSame( [ 0, MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS ], $waits, 'Started at once, then a minute, then five.' );
	}

	/**
	 * One background run a person an export: asked again while it runs,
	 * they are handed the one that is running.
	 */
	public function test_one_background_export_a_person_at_a_time(): void {
		$queue  = $this->queue();
		$export = $this->numbers( 50 );

		$first  = $this->start( $export, true );
		$second = $this->start( $export, true );

		$this->assertSame( $first->token(), $second->token() );
		$this->assertCount( 1, $this->fired( 'started' ) );

		// Somebody else is not held up by it.
		$GLOBALS['ex_user'] = 2;

		$theirs = $this->start( $export, true );

		$this->assertNotSame( $first->token(), $theirs->token() );

		// Once it is written, another can start.
		$GLOBALS['ex_user'] = 1;

		$this->work( $queue, $first->token() );

		$this->assertNotSame( $first->token(), $this->start( $export, true )->token() );
	}

	/**
	 * Cancelled in the background, its waiting action is taken out and the
	 * action that does run finds nothing to do.
	 */
	public function test_a_cancelled_background_export_stops(): void {
		$queue  = $this->queue();
		$export = $this->numbers( 50 );
		$run    = $this->start( $export, true );

		Runner::cancel( $run, $export );

		$this->assertSame( [], $queue->waiting );

		Chunk::run( $run->token() );

		$this->assertFileDoesNotExist( $run->file() );
		$this->assertSame( [], $this->asked );
		$this->assertNull( Runner::current( $export, 1 ) );
	}

	/**
	 * An action that has used enough memory stops after the batch it is on
	 * and queues the next, which starts in a process of its own.
	 */
	public function test_an_action_short_of_memory_stops_and_queues_the_next(): void {
		$queue = $this->queue();

		add_filter( Runtime::hook( 'chunk_full' ), static fn(): bool => true );

		$run     = $this->start( $this->numbers( 35 ), true );
		$actions = $this->work( $queue, $run->token() );

		$this->assertSame( 4, $actions, 'A batch of ten an action: 10, 20, 30, 35.' );
		$this->assertTrue( Run::find( $run->token() )->is_ready() );
	}
}
