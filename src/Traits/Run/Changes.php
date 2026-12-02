<?php
/**
 * Changing a Run
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Traits\Run;

/**
 * What happens to a run: a batch written, finished, given up, another
 * attempt at a background chunk. Each changes what is known and nothing
 * else -- the caller saves it, so a run is never written half way through
 * a change.
 *
 * @since 1.0.0
 */
trait Changes {

	/**
	 * Note a batch written.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $rows   How many rows it wrote.
	 * @param mixed $cursor Where the next starts, or null to go by offset.
	 * @param int   $bytes  How long the file is now.
	 *
	 * @return void
	 */
	public function advance( int $rows, mixed $cursor, int $bytes ): void {
		$this->state['done']  += $rows;
		$this->state['cursor'] = $cursor;
		$this->state['bytes']  = $bytes;
	}

	/**
	 * Note it written.
	 *
	 * @since 1.0.0
	 *
	 * @param int $lifetime How long its link works, in seconds.
	 *
	 * @return void
	 */
	public function finish( int $lifetime ): void {
		$now = time();

		$this->state['status']   = self::READY;
		$this->state['finished'] = $now;
		$this->state['expires']  = $now + max( 0, $lifetime );
		$this->state['attempts'] = 0;
		$this->state['error']    = '';
	}

	/**
	 * Note it given up on.
	 *
	 * @since 1.0.0
	 *
	 * @param string $why What went wrong, for the person.
	 *
	 * @return void
	 */
	public function fail( string $why ): void {
		$this->state['status'] = self::FAILED;
		$this->state['error']  = $why;
	}

	/**
	 * Note another attempt at the background chunk it is on.
	 *
	 * @since 1.0.0
	 *
	 * @return int Which attempt this is.
	 */
	public function attempt(): int {
		++$this->state['attempts'];

		return (int) $this->state['attempts'];
	}

	/**
	 * Note what went wrong, for the attempt that finally gives up to say.
	 *
	 * @since 1.0.0
	 *
	 * @param string $error What went wrong.
	 *
	 * @return void
	 */
	public function note( string $error ): void {
		$this->state['error'] = $error;
	}

	/**
	 * Note a chunk written cleanly.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function steady(): void {
		$this->state['attempts'] = 0;
		$this->state['error']    = '';
	}
}
