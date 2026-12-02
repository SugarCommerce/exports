<?php
/**
 * Writer
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports;

use SugarCommerce\Text\Csv;

/**
 * Appending a batch of rows to an export's file.
 *
 * Every cell goes through sugarcommerce/text's Csv. A CSV is a text file
 * until somebody opens it in Excel, at which point a cell beginning `=`,
 * `+`, `-`, `@` or `|` is a formula and runs -- and a customer's name, or a
 * username typed at a login form, is exactly where somebody would plant
 * one. Csv puts an apostrophe in front of a cell that would run, leaves a
 * number a number so a column of refunds still sums, and quotes RFC 4180's
 * way.
 *
 * Appended, a batch at a time, rather than written whole: WP_Filesystem
 * only writes whole files, so each batch would rewrite everything before it.
 *
 * @since 1.0.0
 */
final class Writer {

	/**
	 * Append rows to a file.
	 *
	 * The first batch of a file opens with a byte-order mark, so Excel reads
	 * it as UTF-8 rather than mangling every accent, and a row of headings.
	 * The headings follow the first row's keys, in its order, each named as
	 * the export's columns name it -- a key with no heading is its own --
	 * so a row source that adds a column through a filter gets a heading for
	 * it without the file and its headings ever disagreeing.
	 *
	 * @since 1.0.0
	 *
	 * @param string                           $path    The file.
	 * @param array<int, mixed>                $rows    The rows.
	 * @param array<string, string>            $columns Column key => heading.
	 * @param bool                             $first   Whether this starts the file.
	 *
	 * @return int|false The file's length afterwards, or false when it
	 *                   could not be written.
	 */
	public static function append( string $path, array $rows, array $columns, bool $first ): int|false {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- appended a batch at a time; see the class.
		$handle = fopen( $path, $first ? 'w' : 'a' );

		if ( false === $handle ) {
			return false;
		}

		// A row that is not a row is left out rather than fatal.
		$rows  = array_values( array_filter( $rows, 'is_array' ) );
		$lines = [];

		if ( $first && [] !== $rows ) {
			$lines[] = array_map(
				static fn( $key ): string => $columns[ $key ] ?? (string) $key,
				array_keys( (array) reset( $rows ) )
			);
		}

		foreach ( $rows as $row ) {
			$lines[] = array_values( $row );
		}

		$written = Csv::write( $handle, $lines, $first );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		fclose( $handle );

		clearstatcache( true, $path );

		return $written ? (int) filesize( $path ) : false;
	}

	/**
	 * Cut a file back to a length.
	 *
	 * What makes the background's retry exact. A chunk killed by the host
	 * part way through a batch has left half its rows on the end of the
	 * file; cut back to the length after the last batch that was written
	 * in full, the next attempt writes that batch again and no row is in
	 * the file twice.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path   The file.
	 * @param int    $length Its length after the last whole batch.
	 *
	 * @return bool
	 */
	public static function truncate( string $path, int $length ): bool {
		clearstatcache( true, $path );

		if ( ! is_file( $path ) || (int) filesize( $path ) === $length ) {
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- see the class.
		$handle = fopen( $path, 'r+' );

		if ( false === $handle ) {
			return false;
		}

		$cut = ftruncate( $handle, max( 0, $length ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see the class.
		fclose( $handle );

		clearstatcache( true, $path );

		return $cut;
	}
}
