<?php
/**
 * The daily clear-out.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Exports;
use SugarCommerce\Exports\Files;
use SugarCommerce\Exports\Run;

/**
 * A file nobody finished goes after a day; a finished one when its link
 * expires, a day at most; nothing sooner.
 */
final class SweepTest extends TestCase {

	/**
	 * An unfinished file is kept for a day after it was last written to,
	 * then removed.
	 */
	public function test_an_unfinished_export_goes_after_a_day(): void {
		$export = $this->numbers( 25 );
		$run    = $this->start( $export );
		$now    = time();

		$this->assertSame( 0, Files::sweep_at( $now + DAY_IN_SECONDS - 60 ) );
		$this->assertNotNull( Run::find( $run->token() ) );

		$this->assertSame( 1, Files::sweep_at( $now + DAY_IN_SECONDS + 60 ) );
		$this->assertNull( Run::find( $run->token() ) );
		$this->assertFileDoesNotExist( $run->file() );
	}

	/**
	 * A finished file nobody downloaded is kept until its link expires --
	 * a day -- then removed, with its state and the option that named it.
	 */
	public function test_a_finished_export_goes_when_its_link_expires(): void {
		$export = $this->numbers( 5 );
		$run    = $this->finish( $this->start( $export ), $export );
		$now    = time();
		$state  = Files::path( $run->name(), 'json' );

		$this->assertSame( $now + DAY_IN_SECONDS, $run->expires() );
		$this->assertSame( 0, Files::sweep_at( $now + DAY_IN_SECONDS - 60 ) );
		$this->assertFileExists( $run->file() );

		$this->assertSame( 1, Files::sweep_at( $now + DAY_IN_SECONDS + 1 ) );
		$this->assertFileDoesNotExist( $run->file() );
		$this->assertFileDoesNotExist( $state );
		$this->assertArrayNotHasKey( Run::index( $run->token() ), $GLOBALS['ex_options'] );
	}

	/**
	 * The lifetime is a filter, which can make it shorter -- to an hour --
	 * but never longer than a day.
	 */
	public function test_the_lifetime_is_a_filter_up_to_a_day(): void {
		$export = $this->numbers( 5 );

		add_filter( 'sugarcommerce_exports_lifetime', static fn(): int => 2 * HOUR_IN_SECONDS );
		$this->assertSame( 2 * HOUR_IN_SECONDS, Exports::lifetime( $export ) );

		$run = $this->finish( $this->start( $export ), $export );

		$this->assertSame( 1, Files::sweep_at( time() + 2 * HOUR_IN_SECONDS + 1 ) );
		$this->assertFileDoesNotExist( $run->file() );

		$GLOBALS['ex_hooks'] = [];
		add_filter( 'sugarcommerce_exports_lifetime', static fn(): int => 7 * DAY_IN_SECONDS );
		$this->assertSame( DAY_IN_SECONDS, Exports::lifetime( $export ), 'A week is cut to a day.' );

		$GLOBALS['ex_hooks'] = [];
		add_filter( 'sugarcommerce_exports_lifetime', static fn(): int => 60 );
		$this->assertSame( HOUR_IN_SECONDS, Exports::lifetime( $export ), 'A minute is raised to an hour.' );
	}

	/**
	 * A state file that is not a run's -- left by an older copy of the
	 * library, named by its token -- goes after a day too.
	 */
	public function test_a_state_file_that_is_not_a_runs_goes_after_a_day(): void {
		$this->numbers( 5 );

		$directory = Files::directory();
		$old       = $directory . '/2c1f8d4e-0000-4000-8000-000000000000.json';

		file_put_contents( $old, '{"token":"2c1f8d4e-0000-4000-8000-000000000000","status":"ready"}' );

		$this->assertSame( 0, Files::sweep(), 'Not before a day.' );

		touch( $old, time() - DAY_IN_SECONDS - 60 );

		$this->assertSame( 1, Files::sweep() );
		$this->assertFileDoesNotExist( $old );
	}

	/**
	 * A file with nothing known about it goes after a day too, and the
	 * folder's guard files are left alone.
	 */
	public function test_a_file_with_no_state_goes_after_a_day(): void {
		$this->numbers( 5 );

		$directory = Files::directory();
		$stray     = $directory . '/2c1f8d4e-0000-4000-8000-000000000000.csv';

		file_put_contents( $stray, 'a,b' );
		touch( $stray, time() - DAY_IN_SECONDS - 60 );

		$this->assertSame( 1, Files::sweep() );
		$this->assertFileDoesNotExist( $stray );
		$this->assertFileExists( $directory . '/.htaccess' );
		$this->assertFileExists( $directory . '/index.php' );
	}

	/**
	 * Switched off, the plugin's clear-out never runs again: everything
	 * goes at once -- a run still being written, a finished one whose link
	 * has a day to go, a file with nothing known about it -- and the job
	 * with it. The folder stays, guarded.
	 */
	public function test_shutting_down_removes_every_file_and_the_job(): void {
		$export   = $this->numbers( 25 );
		$writing  = $this->start( $export );
		$finished = $this->finish( $this->start( $export ), $export );
		$stray    = Files::path( 'left-behind' );

		file_put_contents( $stray, "a,b\n" );

		$GLOBALS['ex_cron']['sugarcommerce_exports_sweep'] = time() + HOUR_IN_SECONDS;

		// The daily clear-out, today, would keep all three.
		$this->assertSame( 0, Files::sweep() );

		$this->assertSame( 3, Exports::shut_down() );

		$this->assertFileDoesNotExist( $writing->file() );
		$this->assertFileDoesNotExist( $finished->file() );
		$this->assertFileDoesNotExist( $stray );
		$this->assertNull( Run::find( $writing->token() ) );
		$this->assertNull( Run::find( $finished->token() ) );
		$this->assertSame( [], (array) glob( trailingslashit( Files::folder()->path() ) . '*.{csv,json}', GLOB_BRACE ) );
		$this->assertFalse( wp_next_scheduled( 'sugarcommerce_exports_sweep' ) );
		$this->assertDirectoryExists( Files::folder()->path() );
	}
}
