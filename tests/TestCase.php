<?php
/**
 * What every test here starts from.
 *
 * @package SugarCommerce\Exports
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Tests;

use PHPUnit\Framework\TestCase as Base;
use SugarCommerce\Exports\Export;
use SugarCommerce\Exports\Exports;
use SugarCommerce\Exports\Run;
use SugarCommerce\Exports\Runner;
use SugarCommerce\Exports\Utils\Runtime;

/**
 * A clean site, and an export of as many numbered rows as a test asks for.
 */
abstract class TestCase extends Base {

	/**
	 * What each batch's row source was handed.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	protected array $asked = [];

	/**
	 * Start clean.
	 */
	protected function setUp(): void {
		ex_reset();

		$this->asked = [];
	}

	/**
	 * Leave nothing behind.
	 */
	protected function tearDown(): void {
		ex_reset();
	}

	/**
	 * Register an export of rows 1 to $rows.
	 *
	 * @param int                  $rows   How many.
	 * @param array<string, mixed> $config Anything to change.
	 * @param bool                 $keyed  Whether the rows answer a cursor.
	 *
	 * @return Export
	 */
	protected function numbers( int $rows, array $config = [], bool $keyed = true ): Export {
		return Exports::register(
			'numbers',
			$config + [
				'title'      => 'Numbers',
				'capability' => 'manage_options',
				'columns'    => [
					'id'   => 'ID',
					'name' => 'Name',
				],
				'batch_size' => 10,
				'count'      => static fn(): int => $rows,
				'rows'       => function ( array $args ) use ( $rows, $keyed ): array {
					$this->asked[] = $args;

					$after = $args['after'] ?? null;
					$ids   = range( 1, max( 1, $rows ) );
					$ids   = 0 === $rows ? [] : $ids;
					$ids   = null === $after
						? array_slice( $ids, (int) $args['offset'] )
						: array_values( array_filter( $ids, static fn( int $id ): bool => $id > (int) $after ) );
					$list  = array_map(
						static fn( int $id ): array => [
							'id'   => $id,
							'name' => 'Row ' . $id,
						],
						array_slice( $ids, 0, (int) $args['limit'] )
					);

					return $keyed ? [
						'rows'   => $list,
						'cursor' => [] === $list ? null : end( $list )['id'],
					] : $list;
				},
			]
		);
	}

	/**
	 * Use a queue that writes down what it is asked, and say the
	 * background is there.
	 *
	 * @param bool $available Whether anything would run it.
	 *
	 * @return FakeQueue
	 */
	protected function queue( bool $available = true ): FakeQueue {
		$queue = new FakeQueue( $available );

		Exports::queue( $queue );

		return $queue;
	}

	/**
	 * Start an export as the current user.
	 *
	 * @param Export               $export     The export.
	 * @param bool                 $background Whether they asked for it.
	 * @param array<string, mixed> $given      What the page sent.
	 *
	 * @return Run
	 */
	protected function start( Export $export, bool $background = false, array $given = [] ): Run {
		$run = Runner::start( $export, $given, $background, get_current_user_id() );

		$this->assertInstanceOf( Run::class, $run );

		return $run;
	}

	/**
	 * Write batches until it is done.
	 *
	 * @param Run    $run    The run.
	 * @param Export $export The export.
	 *
	 * @return Run
	 */
	protected function finish( Run $run, Export $export ): Run {
		for ( $guard = 0; $run->is_running() && $guard < 1000; $guard++ ) {
			$moved = Runner::batch( $run, $export );

			$this->assertInstanceOf( Run::class, $moved );
		}

		return $run;
	}

	/**
	 * The times a hook fired, with what it was handed.
	 *
	 * @param string $suffix The hook, after the build's prefix.
	 *
	 * @return array<int, array<int, mixed>>
	 */
	protected function fired( string $suffix ): array {
		$hook = Runtime::hook( $suffix );

		return array_values(
			array_map(
				static fn( array $fired ): array => $fired[1],
				array_filter( $GLOBALS['ex_fired'], static fn( array $fired ): bool => $fired[0] === $hook )
			)
		);
	}

	/**
	 * Read a file without its byte-order mark.
	 *
	 * @param string $path The file.
	 *
	 * @return string
	 */
	protected function csv( string $path ): string {
		$contents = (string) file_get_contents( $path );

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $contents, 'The file opens with a byte-order mark, so Excel reads it as UTF-8.' );

		return substr( $contents, 3 );
	}
}
