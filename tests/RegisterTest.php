<?php
/**
 * Registering an export.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Export;
use SugarCommerce\Exports\Exports;
use SugarCommerce\Exports\Utils\Runtime;

/**
 * An export is something to count and something to read, under a name; a
 * family of them can be registered when one is first asked for.
 */
final class RegisterTest extends TestCase {

	/**
	 * Registered, it is there by its name, with what it said.
	 */
	public function test_an_export_is_registered_by_its_name(): void {
		$export = $this->numbers( 3, [ 'capability' => 'view_shop_reports' ] );

		$this->assertSame( $export, Exports::get( 'numbers' ) );
		$this->assertSame( 'Numbers', $export->title() );
		$this->assertSame( 'view_shop_reports', $export->capability() );
		$this->assertSame( [ 'id' => 'ID', 'name' => 'Name' ], $export->columns() );
		$this->assertSame( 10, $export->batch_size() );
		$this->assertSame( 3, $export->count( [] ) );
	}

	/**
	 * Without something to count and something to read, there is nothing to
	 * register.
	 */
	public function test_an_export_with_nothing_to_read_is_not_registered(): void {
		$this->assertNull( Exports::register( 'nothing', [ 'count' => static fn(): int => 1 ] ) );
		$this->assertNull( Exports::register( 'nothing', [ 'rows' => static fn(): array => [] ] ) );
		$this->assertNull( Exports::register( '!!!', [ 'count' => 'time', 'rows' => 'time' ] ) );
		$this->assertNull( Exports::get( 'nothing' ) );
	}

	/**
	 * The shared hooks are attached with the first: the routes, the
	 * download, the background's action and the daily clear-out.
	 */
	public function test_the_first_registration_attaches_the_hooks(): void {
		$this->numbers( 1 );

		$this->assertArrayHasKey( 'rest_api_init', $GLOBALS['ex_hooks'] );
		$this->assertArrayHasKey( 'admin_post_' . Runtime::key( 'download' ), $GLOBALS['ex_hooks'] );
		$this->assertArrayHasKey( 'admin_post_nopriv_' . Runtime::key( 'download' ), $GLOBALS['ex_hooks'] );
		$this->assertArrayHasKey( Runtime::hook( 'chunk' ), $GLOBALS['ex_hooks'] );
		$this->assertArrayHasKey( Runtime::hook( 'sweep' ), $GLOBALS['ex_hooks'] );
		$this->assertArrayHasKey( Runtime::hook( 'sweep' ), $GLOBALS['ex_cron'], 'The clear-out is on WP-Cron, which every site has.' );
	}

	/**
	 * A family of exports registered by a callback, when one of them is
	 * first asked for, and only then.
	 */
	public function test_a_source_registers_its_exports_when_one_is_asked_for(): void {
		$calls = 0;

		Exports::source(
			'shop-',
			static function () use ( &$calls ): void {
				++$calls;

				Exports::register(
					'shop-orders',
					[
						'count' => static fn(): int => 1,
						'rows'  => static fn(): array => [],
					]
				);
			}
		);

		$this->assertSame( 0, $calls, 'Nothing is built until it is asked for.' );
		$this->assertNull( Exports::get( 'other-orders' ) );
		$this->assertSame( 0, $calls, 'A name it does not start is not its to answer.' );

		$this->assertInstanceOf( Export::class, Exports::get( 'shop-orders' ) );
		$this->assertInstanceOf( Export::class, Exports::get( 'shop-orders' ) );
		$this->assertNull( Exports::get( 'shop-refunds' ) );
		$this->assertSame( 1, $calls, 'Asked once.' );
	}

	/**
	 * A row source's exception is not shown to the browser.
	 */
	public function test_a_row_source_that_throws_says_only_that_it_could_not_be_read(): void {
		$export = Exports::register(
			'broken',
			[
				'count' => static fn(): int => throw new \RuntimeException( 'SELECT * FROM wp_users: access denied' ),
				'rows'  => static fn(): array => throw new \RuntimeException( '/var/www/secret.php' ),
			]
		);

		$count = $export->count( [] );
		$rows  = $export->rows( [] );

		$this->assertSame( 'The export could not be read.', $count->get_error_message() );
		$this->assertSame( 'The export could not be read.', $rows->get_error_message() );
	}
}
