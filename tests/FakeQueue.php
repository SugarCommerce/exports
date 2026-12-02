<?php
/**
 * A queue that writes down what it is asked.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use SugarCommerce\Exports\Background\Queue;

/**
 * Action Scheduler, as far as a test needs it: what is waiting, by run,
 * with how long each was to wait. Nothing runs on its own; a test runs the
 * chunks and reads what each one queued.
 */
final class FakeQueue implements Queue {

	/**
	 * What is waiting: token => delays, in the order they were queued.
	 *
	 * @var array<string, int[]>
	 */
	public array $waiting = [];

	/**
	 * Every push, in order.
	 *
	 * @var array<int, array{0: string, 1: int}>
	 */
	public array $pushed = [];

	/**
	 * Build one.
	 *
	 * @param bool $available Whether anything would run what is queued.
	 */
	public function __construct( public bool $available = true ) {}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return $this->available;
	}

	/**
	 * {@inheritDoc}
	 */
	public function push( string $token, int $delay = 0 ): bool {
		$this->waiting[ $token ][] = $delay;
		$this->pushed[]            = [ $token, $delay ];

		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function clear( string $token ): void {
		unset( $this->waiting[ $token ] );
	}

	/**
	 * How long the first action waiting for a run is to wait, or null.
	 *
	 * @param string $token The run.
	 *
	 * @return int|null
	 */
	public function next( string $token ): ?int {
		return $this->waiting[ $token ][0] ?? null;
	}
}
