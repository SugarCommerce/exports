<?php
/**
 * Files
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use SugarCommerce\Exports\Utils\Runtime;
use SugarCommerce\Storage\Files\Path;
use SugarCommerce\Storage\Folders\Folder;
use SugarCommerce\Storage\Folders\Folders;
use WP_Error;

/**
 * Where an export is written while it is being made, and how long it stays.
 *
 * An export is the shop's customer list, or every sign-in on the site with
 * the address it came from. It is written to a folder of its own under
 * uploads that sugarcommerce/storage guards -- an .htaccess that refuses
 * everything, index files, and the rules an nginx site needs to be told
 * about -- under a random name that nothing outside the site knows (not
 * even the download link; see Run), and is only ever handed over by
 * Download, which reads it off disk for a person it has checked.
 *
 * Nothing is kept longer than it is wanted. A finished file is deleted once
 * it has been downloaded, and otherwise when its link stops working, a day
 * at most; a file a browser stopped writing is gone the next day. The
 * clear-out runs daily on WP-Cron, not on Action Scheduler, so a plugin
 * without the background still has its abandoned files removed.
 *
 * @since 1.0.0
 */
final class Files {

	/**
	 * How long a file nobody finished is kept.
	 *
	 * @since 1.0.0
	 */
	public const int UNFINISHED = DAY_IN_SECONDS;

	/**
	 * Where the plugin wants the folder, and anything else it says of it.
	 *
	 * @var array<string, mixed>
	 */
	private static array $place = [];

	/**
	 * Put the folder where the plugin keeps its private files.
	 *
	 * Without this it is `uploads/{prefix}_sugarcommerce_exports/`, a
	 * folder of its own named for the build. A plugin that keeps its
	 * private folders under one guarded root says where, and which
	 * registered folder covers it:
	 *
	 *     Files::locate( 'shop/private', 'exports', [ 'within' => 'shop_private' ] );
	 *     // uploads/shop/private/exports/
	 *
	 * Called before the first export is registered, or again after: the
	 * folder is registered afresh where it is now said to be.
	 *
	 * @since 1.1.0
	 *
	 * @param string               $base   Where under uploads, as a path.
	 * @param string               $slug   The folder's own name in there.
	 * @param array<string, mixed> $config Anything else storage is told of
	 *                                     it, such as `within`.
	 *
	 * @return Folder
	 */
	public static function locate( string $base, string $slug = 'exports', array $config = [] ): Folder {
		self::$place = array_merge( $config, [ 'path' => trim( $base, '/' ) . '/' . trim( $slug, '/' ) ] );

		Folders::forget( Runtime::key() );

		return self::folder();
	}

	/**
	 * The folder, as sugarcommerce/storage keeps it.
	 *
	 * Registered with storage, so its guard files are written on
	 * `admin_init` with every other protected folder's, and a plugin that
	 * checks its folders (`Folders::all()`) checks this one too.
	 *
	 * @since 1.0.0
	 *
	 * @return Folder
	 */
	public static function folder(): Folder {
		$id     = Runtime::key();
		$config = array_merge(
			self::$place,
			[
				'auto_protect' => true,

				// One flat folder: a file lives a day at most, and the
				// clear-out reads it in one listing.
				'dated'        => false,
			]
		);

		return Folders::get( $id ) ?? Folders::register( $id, $config ) ?? new Folder( $id, $config );
	}

	/**
	 * Where the files are, made and guarded if they are not.
	 *
	 * Guarded here as well as on `admin_init`, where storage guards its
	 * folders: an export is started over REST and carried on by Action
	 * Scheduler, and neither runs `admin_init`.
	 *
	 * @since 1.0.0
	 *
	 * @return string|WP_Error
	 */
	public static function directory(): string|WP_Error {
		$folder  = self::folder();
		$guarded = $folder->protect();

		if ( $guarded instanceof WP_Error ) {
			return $guarded;
		}

		return $folder->path();
	}

	/**
	 * Where one export's file, or what is known about it, is kept.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name      The run's stored name (Run::name()), never
	 *                          its token.
	 * @param string $extension `csv` for the file, `json` for its state.
	 *
	 * @return string
	 */
	public static function path( string $name, string $extension = 'csv' ): string {
		return trailingslashit( self::folder()->path() ) . $name . '.' . $extension;
	}

	/**
	 * A path, if it really is one of these files.
	 *
	 * Resolved through realpath and checked to be inside the folder, so a
	 * state file somebody tampered with cannot point the download at
	 * wp-config.php.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path The path.
	 *
	 * @return string|null
	 */
	public static function inside( string $path ): ?string {
		return Path::within( self::folder()->path(), $path );
	}

	/**
	 * Clear out what is no longer wanted.
	 *
	 * An unfinished file -- a browser closed half way, a background run that
	 * gave up -- once nothing has been written to it for a day; a finished
	 * one nobody downloaded once its link has expired; a file with nothing
	 * known about it, after a day. Daily, on WP-Cron.
	 *
	 * @since 1.0.0
	 *
	 * Takes nothing: WP-Cron hands a hook with no arguments an empty
	 * string, which no typed parameter would accept.
	 *
	 * @return int How many runs were removed.
	 */
	public static function sweep(): int {
		return self::sweep_at( time() );
	}

	/**
	 * Clear out what is no longer wanted, as of a moment.
	 *
	 * @since 1.0.0
	 *
	 * @param int $now The moment to judge by.
	 *
	 * @return int How many runs were removed.
	 */
	public static function sweep_at( int $now ): int {
		$directory = self::folder()->path();

		if ( ! is_dir( $directory ) ) {
			return 0;
		}

		$removed = 0;

		foreach ( (array) glob( trailingslashit( $directory ) . '*.json' ) as $state ) {
			$run = Run::read( basename( (string) $state, '.json' ) );

			if ( null === $run ) {
				// Not a run's: written by an older copy of this library, or
				// by hand. Gone after a day like any other stray.
				if ( (int) filemtime( (string) $state ) <= $now - self::UNFINISHED ) {
					wp_delete_file( (string) $state );

					++$removed;
				}

				continue;
			}

			if ( $run->is_ready() ? $run->expires() > $now : $run->touched() > $now - self::UNFINISHED ) {
				continue;
			}

			Exports::queue()?->clear( $run->token() );
			$run->delete();

			++$removed;
		}

		// A file whose state has gone: written before the state could be
		// saved, or left by a copy of the library that crashed between the
		// two deletes.
		foreach ( (array) glob( trailingslashit( $directory ) . '*.csv' ) as $file ) {
			$file = (string) $file;

			if ( file_exists( substr( $file, 0, -4 ) . '.json' ) || (int) filemtime( $file ) > $now - self::UNFINISHED ) {
				continue;
			}

			wp_delete_file( $file );

			++$removed;
		}

		return $removed;
	}
}
