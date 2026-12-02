<?php
/**
 * Writing an export a batch at a time.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Exports;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Runner;
use SugarCommerce\Exports\Utils\Runtime;

/**
 * Each batch is its own request, starts where the last stopped, and the
 * last one says the export is ready.
 */
final class BatchTest extends TestCase {

	/**
	 * Twenty-five rows in batches of ten: three batches, headings first,
	 * each row once, in order.
	 */
	public function test_an_export_is_written_a_batch_at_a_time(): void {
		$export = $this->numbers( 25 );
		$run    = $this->start( $export );

		$this->assertSame( Run::BROWSER, $run->mode() );
		$this->assertSame( 25, $run->total() );
		$this->assertSame( 0, $run->done() );

		Runner::batch( $run, $export );

		$this->assertSame( 10, $run->done() );
		$this->assertTrue( $run->is_running() );
		$this->assertSame( 'Exporting 10 / 25', $run->progress() );
		$this->assertSame( 40, $run->percent() );

		$this->finish( $run, $export );

		$this->assertTrue( $run->is_ready() );
		$this->assertSame( 25, $run->done() );
		$this->assertCount( 3, $this->asked );

		$lines = explode( "\n", trim( $this->csv( $run->file() ) ) );

		$this->assertSame( 'ID,Name', $lines[0] );
		$this->assertCount( 26, $lines );
		$this->assertSame( '25,"Row 25"', $lines[25] );
	}

	/**
	 * A row source that answers a cursor is handed it back as `after`; one
	 * that answers plain rows is paged by offset.
	 */
	public function test_a_cursor_is_handed_back_and_plain_rows_go_by_offset(): void {
		$keyed = $this->numbers( 25 );
		$this->finish( $this->start( $keyed ), $keyed );

		$this->assertSame( [ null, 10, 20 ], array_column( $this->asked, 'after' ) );

		$this->asked = [];
		$plain       = $this->numbers( 25, [], false );
		$run         = $this->finish( $this->start( $plain ), $plain );

		$this->assertSame( [ null, null, null ], array_column( $this->asked, 'after' ) );
		$this->assertSame( [ 0, 10, 20 ], array_column( $this->asked, 'offset' ) );
		$this->assertSame( 25, substr_count( trim( $this->csv( $run->file() ) ), "\n" ), 'Every row once, whichever way it was paged.' );
	}

	/**
	 * What the page sent becomes what every batch is asked with.
	 */
	public function test_every_batch_is_asked_with_what_the_start_made(): void {
		$export = $this->numbers(
			15,
			[
				'args' => static fn( array $given ): array => [ 'filters' => [ 'status' => $given['status'] ?? '' ] ],
			]
		);

		$this->finish( $this->start( $export, false, [ 'status' => 'refunded' ] ), $export );

		foreach ( $this->asked as $args ) {
			$this->assertSame( [ 'status' => 'refunded' ], $args['filters'] );
			$this->assertSame( 10, $args['limit'] );
		}
	}

	/**
	 * The file is what the reports library always wrote: a byte-order mark,
	 * headings named by the columns in the order of the row's keys, a key
	 * with no heading as itself, and every cell defused.
	 */
	public function test_the_file_is_written_as_it_always_was(): void {
		$export = Exports::register(
			'people',
			[
				'columns'    => [
					'name'  => 'Name',
					'email' => 'Email',
				],
				'count'      => static fn(): int => 2,
				'rows'       => static fn(): array => [
					[
						'email' => 'a@example.test',
						'name'  => '=HYPERLINK("http://evil.test","Click")',
						'extra' => 12.5,
					],
					[
						'email' => 'b@example.test',
						'name'  => 'Ann "Annie" Smith, Jr',
						'extra' => -3,
					],
				],
			]
		);

		$run = $this->finish( $this->start( $export ), $export );

		$this->assertSame(
			"Email,Name,extra\n"
			. "a@example.test,\"'=HYPERLINK(\"\"http://evil.test\"\",\"\"Click\"\")\",12.5\n"
			. "b@example.test,\"Ann \"\"Annie\"\" Smith, Jr\",-3\n",
			$this->csv( $run->file() )
		);
	}

	/**
	 * Short of a batch is the end, whatever the count said; and when the
	 * count is reached the export ends without asking again.
	 */
	public function test_a_short_batch_ends_it(): void {
		$export = $this->numbers( 12, [ 'count' => static fn(): int => 100 ] );
		$run    = $this->finish( $this->start( $export ), $export );

		$this->assertTrue( $run->is_ready() );
		$this->assertSame( 12, $run->done() );
		$this->assertCount( 2, $this->asked );
	}

	/**
	 * Nothing to export is said, and nothing is started.
	 */
	public function test_an_empty_export_is_not_started(): void {
		$export = $this->numbers( 0 );
		$run    = Runner::start( $export, [], false, 1 );

		$this->assertSame( 'export_empty', $run->get_error_code() );
		$this->assertSame( [], glob( $GLOBALS['ex_uploads'] . '/*/*.json' ) );
	}

	/**
	 * Ready is said once, with who, what, how big and where.
	 */
	public function test_ready_is_said_once_with_the_file_and_the_link(): void {
		$export = $this->numbers( 25 );
		$heard  = [];

		add_action(
			Runtime::hook( 'ready' ),
			static function ( array $ready ) use ( &$heard ): void {
				$heard[] = $ready;
			}
		);

		$run = $this->finish( $this->start( $export ), $export );

		$this->assertCount( 1, $heard );
		$this->assertSame( 'numbers', $heard[0]['export'] );
		$this->assertSame( 'Numbers', $heard[0]['title'] );
		$this->assertSame( 1, $heard[0]['user'] );
		$this->assertSame( 25, $heard[0]['rows'] );
		$this->assertSame( $run->file(), $heard[0]['file'] );
		$this->assertSame( filesize( $run->file() ), $heard[0]['bytes'] );
		$this->assertStringContainsString( 'admin-post.php?action=' . Runtime::key( 'download' ), $heard[0]['url'] );
		$this->assertStringStartsWith( '25 rows, ', $heard[0]['summary'] );
		$this->assertSame( 'browser', $heard[0]['mode'] );
		$this->assertCount( 1, $this->fired( 'started' ) );
	}

	/**
	 * A batch the browser sent again, after the first had written part of
	 * its rows, writes them once.
	 */
	public function test_a_batch_sent_again_does_not_write_a_row_twice(): void {
		$export = $this->numbers( 25 );
		$run    = $this->start( $export );

		Runner::batch( $run, $export );

		// What a batch killed half way leaves: rows past the last whole
		// batch, which the run does not count.
		file_put_contents( $run->file(), "11,\"Row 11\"\n12,\"Ro", FILE_APPEND );

		$this->finish( $run, $export );

		$this->assertSame( 1, substr_count( $this->csv( $run->file() ), "\n11,\"Row 11\"\n" ) );
		$this->assertStringNotContainsString( 'Ro1', $this->csv( $run->file() ) );
		$this->assertCount( 26, explode( "\n", trim( $this->csv( $run->file() ) ) ) );
	}
}
