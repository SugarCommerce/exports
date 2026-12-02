<?php
/**
 * Cancelling an export.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Files;
use SugarCommerce\Exports\Rest\Controller;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Runner;
use WP_REST_Request;

/**
 * Cancel takes the half-written file away at once, whoever is writing it,
 * and nobody but the person who started it can cancel it.
 */
final class CancelTest extends TestCase {

	/**
	 * Cancelled part way, the file and what was known about it are gone.
	 */
	public function test_cancel_deletes_the_partial_file(): void {
		$export = $this->numbers( 25 );
		$run    = $this->start( $export );

		Runner::batch( $run, $export );

		$this->assertFileExists( $run->file() );
		$this->assertFileExists( Files::path( $run->token(), 'json' ) );

		$response = Controller::cancel( new WP_REST_Request( [ 'token' => $run->token() ] ) );

		$this->assertSame( [ 'cancelled' => true ], $response->get_data() );
		$this->assertFileDoesNotExist( $run->file() );
		$this->assertFileDoesNotExist( Files::path( $run->token(), 'json' ) );
		$this->assertNull( Run::find( $run->token() ) );
		$this->assertCount( 1, $this->fired( 'cancelled' ) );
		$this->assertSame( $run->token(), $this->fired( 'cancelled' )[0][0]['token'] );
	}

	/**
	 * A batch that was being written as it was cancelled does not bring
	 * it back: it takes away what it wrote.
	 */
	public function test_a_batch_finishing_after_a_cancel_leaves_nothing(): void {
		$export = $this->numbers( 25 );
		$run    = $this->start( $export );

		// The cancel lands while this request still holds the run.
		Runner::cancel( Run::find( $run->token() ), $export );

		$moved = Runner::batch( $run, $export );

		$this->assertSame( 'export_cancelled', $moved->get_error_code() );
		$this->assertFileDoesNotExist( $run->file() );
		$this->assertFileDoesNotExist( Files::path( $run->token(), 'json' ) );
	}

	/**
	 * Somebody else's run is answered as no run at all, so it can be
	 * neither cancelled, carried on nor looked at.
	 */
	public function test_nobody_else_can_cancel_it(): void {
		$export = $this->numbers( 25 );
		$run    = $this->start( $export );

		$GLOBALS['ex_user'] = 2;

		$request = new WP_REST_Request( [ 'token' => $run->token() ] );
		$refused = Controller::may_continue( $request );

		$this->assertSame( 'export_gone', $refused->get_error_code() );
		$this->assertSame( 404, $refused->get_error_data()['status'] );

		$GLOBALS['ex_user'] = 1;

		$this->assertTrue( Controller::may_continue( $request ) );
	}

	/**
	 * Nor by its starter, once the capability has gone.
	 */
	public function test_cancelling_asks_the_capability(): void {
		$export = $this->numbers( 25 );
		$run    = $this->start( $export );

		$GLOBALS['ex_caps'] = [];

		$refused = Controller::may_continue( new WP_REST_Request( [ 'token' => $run->token() ] ) );

		$this->assertSame( 'rest_forbidden', $refused->get_error_code() );
	}
}
