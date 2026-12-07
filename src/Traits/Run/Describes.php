<?php
/**
 * Describing a Run
 *
 * @package     SugarCommerce\Exports
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL2+
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Exports\Traits\Run;

use SugarCommerce\Exports\Download;
use SugarCommerce\Exports\Utils\Runtime;

/**
 * What a run is said to be, to the page and to the hooks: how far it has
 * got, in words and as a percentage, and what a finished one is.
 *
 * Every figure is written here with number_format_i18n() and size_format(),
 * as the rest of the screen writes them, so the script prints what it is
 * handed and formats nothing.
 *
 * @since 1.0.0
 */
trait Describes {

	/**
	 * The name the file is saved under: the export's name and the day it was
	 * made.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function filename(): string {
		$made = (int) ( $this->state['finished'] ?: time() );

		return sanitize_file_name( (string) $this->state['filename'] . '-' . gmdate( 'Y-m-d', $made ) . '.csv' );
	}

	/**
	 * The line under the bar: "Exporting 120,000 / 508,738".
	 *
	 * Written here, with number_format_i18n(), so it reads as the figures on
	 * the rest of the screen do -- "120.000 / 508.738" on a German site. The
	 * script never formats a number.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function progress(): string {
		return sprintf(
			/* translators: 1: rows written so far, 2: rows in all, each already written as the site writes numbers ("508,738"). */
			__( 'Exporting %1$s / %2$s', 'sugarcommerce' ),
			number_format_i18n( min( $this->done(), $this->total() ) ),
			number_format_i18n( $this->total() )
		);
	}

	/**
	 * How far through it is, as a whole percentage.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function percent(): int {
		if ( $this->is_ready() ) {
			return 100;
		}

		return $this->total() > 0 ? (int) min( 99, floor( $this->done() / $this->total() * 100 ) ) : 0;
	}

	/**
	 * What a finished one is: "508,738 rows, 96 MB".
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function summary(): string {
		$size = $this->size();

		return sprintf(
			/* translators: 1: a number of rows, already formatted ("508,738"), 2: a file size ("96 MB"). */
			_n( '%1$s row, %2$s', '%1$s rows, %2$s', $this->done(), 'sugarcommerce' ),
			number_format_i18n( $this->done() ),
			// "96 MB", but "1.4 MB": a tenth matters only to a small file.
			size_format( $size, $size >= 10 * MB_IN_BYTES ? 0 : 1 )
		);
	}

	/**
	 * What the page and the hooks are told about it.
	 *
	 * Never the path on disk to a browser, never the arguments; the URL only
	 * once there is a file to fetch, and it is signed for the person who
	 * started it.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $with_file Whether to say where the file is on disk: for
	 *                        a hook, never for a browser.
	 *
	 * @return array<string, mixed>
	 */
	public function describe( bool $with_file = false ): array {
		$ready = $this->is_ready();
		$about = [
			'file' => $with_file && $ready ? $this->file() : '',
		];

		return $about + [
			'token'    => $this->token(),
			'export'   => $this->export(),
			'title'    => $this->title(),
			'mode'     => $this->mode(),
			'status'   => $this->status(),
			'user'     => $this->user(),
			'notify'   => $this->notify(),
			'done'     => min( $this->done(), $this->total() ),
			'total'    => $this->total(),
			'percent'  => $this->percent(),
			'progress' => $this->progress(),
			'rows'     => $this->done(),
			'bytes'    => $ready ? $this->size() : 0,
			'summary'  => $ready ? $this->summary() : '',
			'filename' => $this->filename(),
			'expires'  => $this->expires(),
			'until'    => $ready ? self::until( $this->expires() ) : '',
			'url'      => $ready ? Download::url( $this ) : '',
			'error'    => $this->error(),
			'note'     => $this->background_note(),
		];
	}

	/**
	 * What is said under the bar of a run written in the background: the
	 * plugin's words for this one, which can say how big it is and who
	 * will be told. '' for a run the browser writes.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public function background_note(): string {
		if ( self::BACKGROUND !== $this->mode() ) {
			return '';
		}

		/** This filter is documented in src/Controls.php */
		return (string) apply_filters(
			Runtime::hook( 'background_note' ),
			__( 'This carries on if you close the page.', 'sugarcommerce' ),
			$this->export(),
			[
				'title' => $this->title(),
				'total' => $this->total(),
				'user'  => $this->user(),
			]
		);
	}

	/**
	 * "The link works once, until 9 December 14:30": when the link stops,
	 * as the site writes a date and a time.
	 *
	 * @param int $expires A Unix time.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function until( int $expires ): string {
		return sprintf(
			/* translators: %s: a date and time, as the site writes them. */
			__( 'The link works once, until %s.', 'sugarcommerce' ),
			wp_date( get_option( 'date_format', 'j F Y' ) . ' ' . get_option( 'time_format', 'H:i' ), $expires )
		);
	}
}
