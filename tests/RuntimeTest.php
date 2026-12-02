<?php
/**
 * The names a build uses.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Exports\Background\Scheduled;
use SugarCommerce\Exports\Utils\Runtime;
use SugarCommerce\Plugin\Build;

/**
 * Two plugins bundling prefixed copies never share a hook, a route or a
 * folder, and a copy never reaches for a jobs library it did not bundle.
 */
final class RuntimeTest extends TestCase {

	/**
	 * Unprefixed, the library's own names.
	 */
	public function test_unprefixed_names(): void {
		$this->assertSame( 'sugarcommerce_exports', Runtime::prefix() );
		$this->assertSame( 'sugarcommerce_exports_ready', Runtime::hook( 'ready' ) );
		$this->assertSame( 'sugarcommerce-exports', Runtime::handle() );
	}

	/**
	 * Prefixed, the plugin's in front of every one.
	 */
	public function test_prefixed_names(): void {
		$this->assertSame( 'loginactivity_sugarcommerce_exports', Runtime::prefix_for( 'LoginActivity\Lib\Exports\Utils' ) );
	}

	/**
	 * The scheduler asked for is this build's: SugarCart's copy of jobs is
	 * never found from inside another plugin's copy.
	 */
	public function test_the_scheduler_is_this_builds_own(): void {
		$this->assertSame( 'SugarCommerce\Jobs\Scheduler', Scheduled::scheduler() );
		$this->assertSame( 'LoginActivity\Lib\Jobs\Scheduler', Build::sibling( 'LoginActivity\Lib\Exports\Background', 3, 'Jobs\Scheduler' ) );
		$this->assertFalse( ( new Scheduled() )->available(), 'Not bundled here: no background.' );
	}
}
