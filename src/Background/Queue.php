<?php
/**
 * Queue
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Background;

/**
 * Somewhere a background export's next chunk can be put to run later.
 *
 * Action Scheduler on a site, through Scheduled; something that writes down
 * what it was asked in a test, so a test can run the chunks itself and see
 * what each one queued.
 *
 * @since 1.0.0
 */
interface Queue {

	/**
	 * Whether anything will ever run what is put here.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function available(): bool;

	/**
	 * Run a run's next chunk, after a wait.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token The run.
	 * @param int    $delay Seconds from now.
	 *
	 * @return bool Whether it was queued.
	 */
	public function push( string $token, int $delay = 0 ): bool;

	/**
	 * Take a run's waiting chunks out again.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token The run.
	 *
	 * @return void
	 */
	public function clear( string $token ): void;
}
