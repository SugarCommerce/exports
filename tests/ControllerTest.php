<?php
/**
 * The endpoints.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Rest\Controller;
use SugarCommerce\Exports\Utils\Runtime;
use WP_REST_Request;

/**
 * Start, batch, cancel and status, each asking the export's capability and,
 * for a run, whose it is.
 */
final class ControllerTest extends TestCase {

	/**
	 * The routes are this build's own.
	 */
	public function test_the_routes_are_this_builds(): void {
		$this->numbers( 1 );

		Controller::register();

		foreach ( [ 'start', 'batch', 'cancel', 'status' ] as $route ) {
			$this->assertArrayHasKey( Runtime::rest_namespace() . '/' . $route, $GLOBALS['ex_routes'] );
		}

		$this->assertSame( 'sugarcommerce-exports/v1', Runtime::rest_namespace() );
	}

	/**
	 * Starting asks the export's own capability, and an export nobody
	 * registered is not found.
	 */
	public function test_starting_asks_the_exports_capability(): void {
		$this->numbers( 5, [ 'capability' => 'view_shop_reports' ] );

		$this->assertSame( 'rest_forbidden', Controller::may_start( new WP_REST_Request( [ 'export' => 'numbers' ] ) )->get_error_code() );

		$GLOBALS['ex_caps'] = [ 'view_shop_reports' ];

		$this->assertTrue( Controller::may_start( new WP_REST_Request( [ 'export' => 'numbers' ] ) ) );
		$this->assertSame( 404, Controller::may_start( new WP_REST_Request( [ 'export' => 'other' ] ) )->get_error_data()['status'] );
	}

	/**
	 * A start answers the run, a batch moves it on, and the last batch
	 * answers the link -- never the path on disk.
	 */
	public function test_start_then_batches_to_the_link(): void {
		$this->numbers( 15 );

		$started = Controller::start( new WP_REST_Request( [ 'export' => 'numbers', 'args' => [] ] ) )->get_data();

		$this->assertSame( 'browser', $started['mode'] );
		$this->assertSame( 'running', $started['status'] );
		$this->assertSame( 'Exporting 0 / 15', $started['progress'] );
		$this->assertSame( '', $started['url'] );

		$request = new WP_REST_Request( [ 'token' => $started['token'] ] );
		$first   = Controller::batch( $request )->get_data();
		$last    = Controller::batch( $request )->get_data();

		$this->assertSame( 66, $first['percent'] );
		$this->assertSame( 'ready', $last['status'] );
		$this->assertSame( 100, $last['percent'] );
		$this->assertStringContainsString( 'signature=', $last['url'] );
		$this->assertSame( '', $last['file'], 'A browser is never told where the file is.' );
		$this->assertSame( 'ready', Controller::status( $request )->get_data()['status'] );
	}

	/**
	 * What the page sent is reduced to plain values before anything sees
	 * it.
	 */
	public function test_what_the_page_sent_is_cleaned(): void {
		$this->assertSame(
			[
				'filters'     => [
					'status'  => 'refunded',
					'country' => [ 'GB', 'FR' ],
				],
				'date_preset' => 'last_30',
				'note'        => 'hi',
				'yes'         => true,
				'badkey'      => [],
			],
			Controller::clean(
				[
					'filters'      => [
						'status'  => 'refunded',
						'country' => [ 'GB', 'FR', [ 'too' => [ 'deep' ] ] ],
					],
					'date_preset'  => 'last_30',
					'note'         => '<script>alert(1)</script>hi',
					'yes'          => true,
					'Bad Key!'     => [],
					'object'       => new \stdClass(),
				]
			)
		);
	}

	/**
	 * The page's arguments go through the route's own sanitizer as core
	 * calls it: with the request and the parameter's name as well.
	 */
	public function test_the_routes_sanitizer_takes_what_core_hands_it(): void {
		$this->numbers( 1 );

		Controller::register();

		$sanitize = $GLOBALS['ex_routes'][ Runtime::rest_namespace() . '/start' ]['args']['args']['sanitize_callback'];

		$this->assertSame(
			[ 'filters' => [ 'status' => 'paid' ] ],
			call_user_func( $sanitize, [ 'filters' => [ 'status' => '<i>paid</i>' ] ], new WP_REST_Request( [] ), 'args' )
		);
	}
}
