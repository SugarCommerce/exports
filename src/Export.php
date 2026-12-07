<?php
/**
 * Export
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use Throwable;
use WP_Error;

/**
 * One kind of spreadsheet a plugin offers: its columns, where its rows come
 * from, and who may have it.
 *
 * Everything here is a question about the export itself, and nothing here
 * knows whether it is being written from a browser or in the background --
 * both ask the same questions in the same order, so a file is the same file
 * whichever way it was made.
 *
 * The callbacks belong to somebody else's plugin, and somebody else's
 * database error is not a thing to show in an admin screen: an exception is
 * turned into an error that says the export could not be read, with the
 * real message only where core shows errors anyway.
 *
 * @since 1.0.0
 */
final class Export {

	/**
	 * Rows a batch writes unless the export says otherwise.
	 *
	 * A batch is one request from a browser, so it has to finish well inside
	 * a host's time limit on a slow query. A thousand has been comfortable on
	 * a million-row table read by key.
	 *
	 * @since 1.0.0
	 */
	public const int BATCH_SIZE = 1000;

	/**
	 * Its identifier.
	 *
	 * @var string
	 */
	private string $id;

	/**
	 * Its configuration.
	 *
	 * @var array<string, mixed>
	 */
	private array $config;

	/**
	 * Describe an export.
	 *
	 * @since 1.0.0
	 *
	 * @param string               $id     Its identifier.
	 * @param array<string, mixed> $config Its configuration. See Exports::register().
	 */
	public function __construct( string $id, array $config ) {
		$this->id     = sanitize_key( $id );
		$this->config = array_merge(
			[
				'title'      => $this->id,
				'capability' => 'manage_options',
				'columns'    => [],
				'count'      => null,
				'rows'       => null,
				'args'       => null,
				'batch_size' => self::BATCH_SIZE,
				'filename'   => $this->id,
				'background' => true,
			],
			$config
		);
	}

	/**
	 * Its identifier.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * One configuration value.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key      The key.
	 * @param mixed  $fallback Returned when it is not set.
	 *
	 * @return mixed
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		return $this->config[ $key ] ?? $fallback;
	}

	/**
	 * Whether it can be written at all: something to count and something to
	 * read.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_runnable(): bool {
		return is_callable( $this->config['count'] ) && is_callable( $this->config['rows'] );
	}

	/**
	 * What it is called, for a person.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function title(): string {
		$title = trim( (string) $this->config['title'] );

		return '' === $title ? $this->id : $title;
	}

	/**
	 * The capability it takes to start it, carry it on or download it.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function capability(): string {
		$capability = (string) $this->config['capability'];

		return '' === $capability ? 'manage_options' : $capability;
	}

	/**
	 * Whether the person asking may have it.
	 *
	 * Asked on every request -- the start, each batch, the cancel, the
	 * download -- and not only where the button is drawn. A link in an email
	 * is opened by whoever has the email, hours later, after their role may
	 * have changed.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_permitted(): bool {
		return is_user_logged_in() && current_user_can( $this->capability() );
	}

	/**
	 * Column key => heading, in the order of the file.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string>
	 */
	public function columns(): array {
		return array_map( 'strval', (array) $this->config['columns'] );
	}

	/**
	 * Rows a batch asks for.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function batch_size(): int {
		$size = (int) $this->config['batch_size'];

		return $size > 0 ? $size : self::BATCH_SIZE;
	}

	/**
	 * Whether it may be written in the background.
	 *
	 * Yes unless it says not: an export whose rows depend on something only
	 * a browser request has -- a session, a cookie -- says no.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function allows_background(): bool {
		return (bool) $this->config['background'];
	}

	/**
	 * What the rows will be asked for with, from what the page sent.
	 *
	 * Worked out once, as the export starts, and kept with it: every batch
	 * after -- including one an hour later in the background, with no page
	 * and no request -- is handed the same. So what comes back has to be
	 * plain values: no objects, no closures.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $given What the page sent, already reduced
	 *                                    to strings and lists of them.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function args( array $given ): array|WP_Error {
		$make = $this->config['args'];

		if ( ! is_callable( $make ) ) {
			return $given;
		}

		try {
			$args = $make( $given, $this );
		} catch ( Throwable $error ) {
			return self::failure( $error );
		}

		return $args instanceof WP_Error ? $args : (array) $args;
	}

	/**
	 * How many rows it will have.
	 *
	 * Asked once, when it starts. The bar is drawn against it and the choice
	 * of the background is made by it.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args What args() made.
	 *
	 * @return int|WP_Error
	 */
	public function count( array $args ): int|WP_Error {
		if ( ! is_callable( $this->config['count'] ) ) {
			return 0;
		}

		try {
			$total = call_user_func( $this->config['count'], $args );
		} catch ( Throwable $error ) {
			return self::failure( $error );
		}

		return $total instanceof WP_Error ? $total : max( 0, (int) $total );
	}

	/**
	 * One batch of rows, and where the next begins.
	 *
	 * The row source answers either a plain list of rows, read by `offset`,
	 * or `[ 'rows' => [...], 'cursor' => $last_key ]`, in which case the
	 * next batch is handed that cursor as `after` and starts there -- which
	 * costs the same however far through the table it is, where an offset
	 * counts its way past every row before.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args What args() made, with `offset`,
	 *                                   `limit` and `after`.
	 *
	 * @return array{rows: array<int, array<string, mixed>>, cursor: mixed}|WP_Error
	 */
	public function rows( array $args ): array|WP_Error {
		if ( ! is_callable( $this->config['rows'] ) ) {
			return [
				'rows'   => [],
				'cursor' => null,
			];
		}

		try {
			$answer = call_user_func( $this->config['rows'], $args );
		} catch ( Throwable $error ) {
			return self::failure( $error );
		}

		if ( $answer instanceof WP_Error ) {
			return $answer;
		}

		$answer = (array) $answer;
		$cursor = null;

		if ( ! array_is_list( $answer ) && array_key_exists( 'rows', $answer ) ) {
			$cursor = $answer['cursor'] ?? null;
			$answer = (array) $answer['rows'];
		}

		return [
			'rows'   => array_values( array_filter( $answer, 'is_array' ) ),
			'cursor' => is_scalar( $cursor ) ? $cursor : null,
		];
	}

	/**
	 * The file's name, without the day or the extension.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, mixed> $args What args() made.
	 *
	 * @return string
	 */
	public function filename( array $args ): string {
		$name = $this->config['filename'];

		if ( is_callable( $name ) ) {
			try {
				$name = call_user_func( $name, $args, $this );
			} catch ( Throwable ) {
				$name = '';
			}
		}

		$name = sanitize_file_name( (string) $name );

		return '' === $name ? $this->id : $name;
	}

	/**
	 * What the browser is told when a consumer's callback throws.
	 *
	 * The exception is somebody else's -- a database error with its query, a
	 * path, an API's reply -- so its message is shown only where core shows
	 * errors, under WP_DEBUG with WP_DEBUG_DISPLAY on.
	 *
	 * @param Throwable $error What was thrown.
	 *
	 * @return WP_Error
	 * @since 1.0.0
	 */
	private static function failure( Throwable $error ): WP_Error {
		$debug = defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_DISPLAY' ) && WP_DEBUG_DISPLAY;

		return new WP_Error(
			'export_unreadable',
			$debug ? $error->getMessage() : __( 'The export could not be read.', 'sugarcommerce' ),
			[ 'status' => 500 ]
		);
	}
}
