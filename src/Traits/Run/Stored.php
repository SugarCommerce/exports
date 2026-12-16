<?php
/**
 * Keeping a Run
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Traits\Run;

use SugarCommerce\Exports\Files;
use SugarCommerce\Exports\Utils\Runtime;

/**
 * Where a run is kept, and how it is found again: its state in
 * `{name}.json` beside its rows in `{name}.csv`, under a random name, and an
 * option that says which name is which token's.
 *
 * @since 1.0.0
 */
trait Stored {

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

		$name = (string) get_option( self::index( $token ), '' );
		$run  = self::read( $name );

		if ( null === $run || $run->token() !== $token ) {
			// Its files have gone -- cleared out, or deleted by hand -- so
			// what pointed at them goes too.
			delete_option( self::index( $token ) );

			return null;
		}

		return $run;
	}

	/**
	 * One run, from the state file of that name.
	 *
	 * For the clear-out, which lists the folder rather than knowing tokens.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name The files' name, without an extension.
	 *
	 * @return self|null Null when there is no such file, or it is not a run's.
	 */
	public static function read( string $name ): ?self {
		if ( 1 !== preg_match( self::NAME, $name ) ) {
			return null;
		}

		$path = Files::path( $name, 'json' );

		if ( ! is_file( $path ) ) {
			return null;
		}

		$state = json_decode( self::contents( $path ), true );

		if ( ! is_array( $state ) || ( $state['name'] ?? '' ) !== $name || 1 !== preg_match( self::TOKEN, (string) ( $state['token'] ?? '' ) ) ) {
			return null;
		}

		return new self( $state );
	}

	/**
	 * What a state file holds, once nothing is writing it.
	 *
	 * save() empties the file and fills it again under a lock. Read without
	 * one, a page asking how far a background export has got could find it
	 * empty, take the run for gone, and forget it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path The file.
	 *
	 * @return string '' when it cannot be read.
	 */
	private static function contents( string $path ): string {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- a file in this library's own folder, named by a name checked by read(); WP_Filesystem has no locks, and would need credentials an Action Scheduler run has no way to ask for.
		$file = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- cancelled since is_file() is a run that has gone, not a fault.

		if ( false === $file ) {
			return '';
		}

		flock( $file, LOCK_SH );

		$contents = (string) stream_get_contents( $file );

		fclose( $file );
		// phpcs:enable WordPress.WP.AlternativeFunctions

		return $contents;
	}

	/**
	 * The option that says which files are a token's.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token The run's token.
	 *
	 * @return string
	 */
	public static function index( string $token ): string {
		return Runtime::key( 'run_' . $token );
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
		$path = Files::path( $this->name(), 'json' );

		if ( ! $create && ! is_file( $path ) ) {
			return false;
		}

		$this->state['touched'] = time();

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a few hundred bytes into this library's own guarded folder, from REST and Action Scheduler, where WP_Filesystem cannot ask for credentials.
		return false !== file_put_contents( $path, (string) wp_json_encode( $this->state ), LOCK_EX );
	}

	/**
	 * Throw it away: its rows, what is known about it, and the option that
	 * pointed at them.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function delete(): void {
		if ( 1 === preg_match( self::NAME, $this->name() ) ) {
			foreach ( [ 'csv', 'json' ] as $extension ) {
				$path = Files::path( $this->name(), $extension );

				if ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}

		delete_option( self::index( $this->token() ) );
	}
}
