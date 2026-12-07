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
use SugarCommerce\Exports\Traits\Run\Stored;
use WP_Error;

/**
 * One export being written, or written: whose it is, how far it has got and
 * where the next batch starts.
 *
 * Kept beside its file, as `{name}.json` in the same guarded folder, rather
 * than in a transient. A transient on a site with an object cache lives in
 * memory and can be evicted under pressure, and a background export half
 * way through half a million rows cannot be forgotten because the cache was
 * busy. Kept as a file, the clear-out is one listing of one folder, and a
 * run's state and its rows go together.
 *
 * Two names, which have nothing to do with each other. The token is a UUID
 * that the page, the REST routes and the download link use. The files are
 * named by 32 random letters and digits of their own, and only an option
 * on this site (`{key}_run_{token}`, not autoloaded) says which files are
 * which token's. Knowing a link -- from an email, a browser's history or a
 * proxy's log -- tells nobody where the file is, so a server that ignores
 * the folder's .htaccess (nginx) still has nothing at a URL anybody knows.
 *
 * @since 1.0.0
 */
final class Run {

	use Changes;
	use Describes;
	use Stored;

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
	 * What a stored file's name looks like, without its extension:
	 * wp_generate_password( 32, false ).
	 *
	 * @since 1.0.0
	 */
	public const string NAME = '/^[A-Za-z0-9]{32}$/';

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
	 *
	 * @since 1.0.0
	 */
	private function __construct( array $state ) {
		$this->state = array_merge(
			[
				'token'    => '',
				'name'     => '',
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
				'name'     => wp_generate_password( 32, false, false ),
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

		if ( ! $run->save( true ) || ! update_option( self::index( $run->token() ), $run->name(), false ) ) {
			$run->delete();

			return new WP_Error( 'export_not_saved', __( 'The export could not be started: its folder cannot be written to.', 'sugarcommerce' ), [ 'status' => 500 ] );
		}

		return $run;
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
	 * The name its files are stored under, without an extension: random,
	 * and unrelated to the token.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function name(): string {
		return (string) $this->state['name'];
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
		return Files::path( $this->name() );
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
