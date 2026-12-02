<?php
/**
 * Run
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use SugarCommerce\Exports\Traits\Run\Changes;
use SugarCommerce\Exports\Traits\Run\Describes;
use WP_Error;

/**
 * One export being written, or written: whose it is, how far it has got and
 * where the next batch starts.
 *
 * Kept beside its file, as `{token}.json` in the same guarded folder, rather
 * than in a transient. A transient on a site with an object cache lives in
 * memory and can be evicted under pressure, and a background export half
 * way through half a million rows, or a link emailed for a week, cannot be
 * forgotten because the cache was busy. Kept as a file, the clear-out is
 * one listing of one folder, and a run's state and its rows go together.
 *
 * The token is a UUID and is the only name either file has. It is not a
 * password -- every request is also checked against the person who started
 * the run and the export's capability -- but it does mean the folder cannot
 * be walked.
 *
 * @since 1.0.0
 */
final class Run {

	use Changes;
	use Describes;

	/**
	 * Being written.
	 *
	 * @since 1.0.0
	 */
	public const string RUNNING = 'running';

	/**
	 * Written, and waiting to be downloaded.
	 *
	 * @since 1.0.0
	 */
	public const string READY = 'ready';

	/**
	 * Given up on.
	 *
	 * @since 1.0.0
	 */
	public const string FAILED = 'failed';

	/**
	 * Written a batch a request, by the page that started it.
	 *
	 * @since 1.0.0
	 */
	public const string BROWSER = 'browser';

	/**
	 * Written a chunk an action, by Action Scheduler.
	 *
	 * @since 1.0.0
	 */
	public const string BACKGROUND = 'background';

	/**
	 * What a token looks like: wp_generate_uuid4().
	 *
	 * @since 1.0.0
	 */
	public const string TOKEN = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/';

	/**
	 * What is known about it.
	 *
	 * @var array<string, mixed>
	 */
	private array $state;

	/**
	 * Build one from what was kept.
	 *
	 * @param array<string, mixed> $state What was kept.
	 */
	private function __construct( array $state ) {
		$this->state = array_merge(
			[
				'token'    => '',
				'export'   => '',
				'title'    => '',
				'user'     => 0,
				'mode'     => self::BROWSER,
				'status'   => self::RUNNING,
				'notify'   => false,
				'total'    => 0,
				'done'     => 0,
				'cursor'   => null,
				'bytes'    => 0,
				'args'     => [],
				'filename' => '',
				'started'  => 0,
				'touched'  => 0,
				'finished' => 0,
				'expires'  => 0,
				'attempts' => 0,
				'error'    => '',
			],
			$state
		);
	}

	/**
	 * Start one.
	 *
	 * @since 1.0.0
	 *
	 * @param Export               $export Which export.
	 * @param int                  $user   Who asked.
	 * @param string               $mode   self::BROWSER or self::BACKGROUND.
	 * @param int                  $total  How many rows it will have.
	 * @param array<string, mixed> $args   What the rows are asked for with.
	 * @param bool                 $notify Whether they asked to be told
	 *                                     when it is ready.
	 *
	 * @return self|WP_Error
	 */
	public static function start( Export $export, int $user, string $mode, int $total, array $args, bool $notify = false ): self|WP_Error {
		$directory = Files::directory();

		if ( $directory instanceof WP_Error ) {
			return $directory;
		}

		$now = time();
		$run = new self(
			[
				'token'    => wp_generate_uuid4(),
				'export'   => $export->id(),
				'title'    => $export->title(),
				'user'     => $user,
				'mode'     => self::BACKGROUND === $mode ? self::BACKGROUND : self::BROWSER,
				'notify'   => $notify,
				'total'    => max( 0, $total ),
				'args'     => $args,

				// Resolved now, with the arguments it covers, and kept:
				// a filename callback may be a closure, which cannot be.
				'filename' => $export->filename( $args ),
				'started'  => $now,
				'touched'  => $now,
			]
		);

		if ( ! $run->save( true ) ) {
			return new WP_Error( 'export_not_saved', __( 'The export could not be started: its folder cannot be written to.', 'sugarcommerce' ), [ 'status' => 500 ] );
		}

		return $run;
	}

	/**
	 * One that is already running, or written.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Its token.
	 *
	 * @return self|null Null when there is no such run, or never was.
	 */
	public static function find( string $token ): ?self {
		if ( 1 !== preg_match( self::TOKEN, $token ) ) {
			return null;
		}

		$path = Files::path( $token, 'json' );

		if ( ! is_file( $path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file in this library's own folder, named by a token checked above; WP_Filesystem would need credentials an Action Scheduler run has no way to ask for.
		$state = json_decode( (string) file_get_contents( $path ), true );

		if ( ! is_array( $state ) || ( $state['token'] ?? '' ) !== $token ) {
			return null;
		}

		return new self( $state );
	}

	/**
	 * Keep what is known about it.
	 *
	 * A run's state is only ever created once. Saving one whose state has
	 * gone -- cancelled while a batch was being written, cleared out while a
	 * background chunk ran -- writes nothing and says so, so the batch that
	 * finishes after a cancel does not bring the run back to life.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $create Whether this is the first time.
	 *
	 * @return bool
	 */
	public function save( bool $create = false ): bool {
		$path = Files::path( $this->token(), 'json' );

		if ( ! $create && ! is_file( $path ) ) {
			return false;
		}

		$this->state['touched'] = time();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a few hundred bytes into this library's own guarded folder, from REST and Action Scheduler, where WP_Filesystem cannot ask for credentials.
		return false !== file_put_contents( $path, (string) wp_json_encode( $this->state ), LOCK_EX );
	}

	/**
	 * Throw it away: its rows and what is known about it.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function delete(): void {
		foreach ( [ 'csv', 'json' ] as $extension ) {
			$path = Files::path( $this->token(), $extension );

			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Its token.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function token(): string {
		return (string) $this->state['token'];
	}

	/**
	 * Which export it is.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function export(): string {
		return (string) $this->state['export'];
	}

	/**
	 * Who started it.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function user(): int {
		return (int) $this->state['user'];
	}

	/**
	 * Whether this person started it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user A user id.
	 *
	 * @return bool
	 */
	public function belongs_to( int $user ): bool {
		return $user > 0 && $this->user() === $user;
	}

	/**
	 * self::BROWSER or self::BACKGROUND.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function mode(): string {
		return (string) $this->state['mode'];
	}

	/**
	 * Whether it is written in the background.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_background(): bool {
		return self::BACKGROUND === $this->mode();
	}

	/**
	 * self::RUNNING, self::READY or self::FAILED.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function status(): string {
		return (string) $this->state['status'];
	}

	/**
	 * Whether it is still being written.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_running(): bool {
		return self::RUNNING === $this->status();
	}

	/**
	 * Whether it is written.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_ready(): bool {
		return self::READY === $this->status();
	}

	/**
	 * Whether the person asked to be told when it is ready.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function notify(): bool {
		return (bool) $this->state['notify'];
	}

	/**
	 * How many rows it will have.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function total(): int {
		return (int) $this->state['total'];
	}

	/**
	 * How many rows are written.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function done(): int {
		return (int) $this->state['done'];
	}

	/**
	 * Where the next batch starts, as the row source said; null to go by
	 * offset.
	 *
	 * @since 1.0.0
	 *
	 * @return mixed
	 */
	public function cursor(): mixed {
		return $this->state['cursor'];
	}

	/**
	 * How long the file was after the last batch written in full.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function bytes(): int {
		return (int) $this->state['bytes'];
	}

	/**
	 * What the rows are asked for with.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, mixed>
	 */
	public function args(): array {
		return (array) $this->state['args'];
	}

	/**
	 * What the export is called.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function title(): string {
		return (string) $this->state['title'];
	}

	/**
	 * When it was last written to, or looked at by the background.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function touched(): int {
		return (int) $this->state['touched'];
	}

	/**
	 * When its link stops working; 0 while it is not written.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function expires(): int {
		return (int) $this->state['expires'];
	}

	/**
	 * Which attempt at its current chunk the background is on.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function attempts(): int {
		return (int) $this->state['attempts'];
	}

	/**
	 * What went wrong, if anything did.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function error(): string {
		return (string) $this->state['error'];
	}

	/**
	 * Where its rows are.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function file(): string {
		return Files::path( $this->token() );
	}

	/**
	 * How big the file is.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function size(): int {
		$file = $this->file();

		return is_file( $file ) ? (int) filesize( $file ) : 0;
	}
}
