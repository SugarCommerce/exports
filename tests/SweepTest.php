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
 * expires; nothing sooner.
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
	 * A finished file is kept until its link expires -- a week, unless the
	 * filter says -- then removed.
	 */
	public function test_a_finished_export_goes_when_its_link_expires(): void {
		$export = $this->numbers( 5 );
		$run    = $this->finish( $this->start( $export ), $export );
		$now    = time();

		$this->assertSame( $now + 7 * DAY_IN_SECONDS, $run->expires() );
		$this->assertSame( 0, Files::sweep_at( $now + 6 * DAY_IN_SECONDS ) );
		$this->assertFileExists( $run->file() );

		$this->assertSame( 1, Files::sweep_at( $now + 7 * DAY_IN_SECONDS + 1 ) );
		$this->assertFileDoesNotExist( $run->file() );
	}

	/**
	 * The lifetime is a filter.
	 */
	public function test_the_lifetime_is_a_filter(): void {
		add_filter( 'sugarcommerce_exports_lifetime', static fn(): int => 2 * DAY_IN_SECONDS );

		$export = $this->numbers( 5 );
		$run    = $this->finish( $this->start( $export ), $export );

		$this->assertSame( 2 * DAY_IN_SECONDS, Exports::lifetime( $export ) );
		$this->assertSame( 1, Files::sweep_at( time() + 2 * DAY_IN_SECONDS + 1 ) );
		$this->assertFileDoesNotExist( $run->file() );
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
}
