<?php
/**
 * Handing over a finished export.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Download;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Utils\Runtime;

/**
 * The link is signed for one run, one export, one person and one week, and
 * is checked again when it is followed.
 */
final class DownloadTest extends TestCase {

	/**
	 * A finished run, and the query its link carries.
	 *
	 * @param array<string, mixed> $config Anything to change about the export.
	 *
	 * @return array{0: Run, 1: array<string, string>}
	 */
	private function link( array $config = [] ): array {
		$export = $this->numbers( 5, $config );
		$run    = $this->finish( $this->start( $export ), $export );

		parse_str( (string) wp_parse_url_query( Download::url( $run ) ), $query );

		return [ $run, $query ];
	}

	/**
	 * Its own link, followed by the person who started it, is good.
	 */
	public function test_the_link_works_for_who_started_it(): void {
		[ $run, $query ] = $this->link();

		$this->assertSame( Runtime::key( 'download' ), $query['action'] );

		$checked = Download::check( $query );

		$this->assertIsArray( $checked );
		$this->assertSame( $run->token(), $checked[0]->token() );
	}

	/**
	 * Anybody else following it is refused, before anything is looked up.
	 */
	public function test_the_link_is_refused_to_anyone_else(): void {
		[ , $query ] = $this->link();

		$GLOBALS['ex_user'] = 2;

		$refused = Download::check( $query );

		$this->assertSame( 'export_not_yours', $refused->get_error_code() );
		$this->assertSame( 403, $refused->get_error_data()['status'] );
	}

	/**
	 * A link changed in any part -- another run, another week -- fails.
	 */
	public function test_a_changed_link_is_refused(): void {
		[ , $query ] = $this->link();

		foreach ( [ 'expires' => (string) ( (int) $query['expires'] + DAY_IN_SECONDS ), 'export' => 'other', 'run' => '2c1f8d4e-0000-4000-8000-000000000000' ] as $key => $value ) {
			$changed = Download::check( array_merge( $query, [ $key => $value ] ) );

			$this->assertSame( 'export_not_yours', $changed->get_error_code(), $key );
		}
	}

	/**
	 * After a week it has expired.
	 */
	public function test_the_link_expires_after_a_week(): void {
		[ $run, $query ] = $this->link();

		$this->assertIsArray( Download::check( $query, $run->expires() - 60 ) );

		$expired = Download::check( $query, $run->expires() + 1 );

		$this->assertSame( 'export_expired', $expired->get_error_code() );
		$this->assertSame( 410, $expired->get_error_data()['status'] );
	}

	/**
	 * Somebody whose capability has gone since cannot have it, and nor can
	 * somebody signed out.
	 */
	public function test_the_capability_is_asked_again_and_a_session_needed(): void {
		[ , $query ] = $this->link( [ 'capability' => 'view_shop_reports' ] );

		$GLOBALS['ex_caps'] = [ 'manage_options' ];

		$this->assertSame( 'export_forbidden', Download::check( $query )->get_error_code() );

		$GLOBALS['ex_user'] = 0;

		$this->assertSame( 'export_signed_out', Download::check( $query )->get_error_code() );
	}

	/**
	 * Following it records the download, sends the file, and -- for a file
	 * the browser wrote -- deletes it.
	 */
	public function test_following_it_records_and_streams_the_file(): void {
		[ $run, $query ] = $this->link();

		$contents = (string) file_get_contents( $run->file() );

		[ $found, $export ] = Download::check( $query );

		ob_start();
		Download::deliver( $found, $export );
		$sent = (string) ob_get_clean();

		$this->assertSame( $contents, $sent );
		$this->assertCount( 1, $this->fired( 'downloaded' ) );
		$this->assertSame( $run->token(), $this->fired( 'downloaded' )[0][0]['token'] );
		$this->assertFileDoesNotExist( $run->file(), 'A browser export is the browser’s to take once.' );
		$this->assertSame( 'export_gone', Download::check( $query )->get_error_code() );
	}

	/**
	 * The handler stops at a bad link with the status it deserves.
	 */
	public function test_the_handler_refuses_a_bad_link(): void {
		[ , $query ] = $this->link();

		$_GET = array_merge( $query, [ 'signature' => 'forged' ] );

		try {
			Download::serve();
			$this->fail( 'A forged link is refused.' );
		} catch ( \RuntimeException $died ) {
			$this->assertSame( 403, $died->getCode() );
		}
	}

	/**
	 * A file that resolves outside the folder -- a link put in its place --
	 * is not read, whatever the run says.
	 */
	public function test_a_file_outside_the_folder_is_refused(): void {
		[ $run, $query ] = $this->link();

		$outside = sys_get_temp_dir() . '/sugarcommerce-exports-outside-' . getmypid() . '.csv';

		file_put_contents( $outside, "secret\n" );
		unlink( $run->file() );
		symlink( $outside, $run->file() );

		try {
			$this->assertSame( 'export_gone', Download::check( $query )->get_error_code() );
		} finally {
			unlink( $outside );
		}
	}
}
