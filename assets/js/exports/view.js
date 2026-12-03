/**
 * What the controls show: the bar and its line, the link once it is ready,
 * what went wrong, and which buttons can be pressed.
 *
 * Everything the server says is put in as text, never as markup. Numbers
 * arrive written as the site writes them -- "120,000 / 508,738" -- and are
 * shown as they came: the script formats nothing.
 */

import { __ } from '@wordpress/i18n';

/**
 * The parts of one set of controls.
 *
 * @param {HTMLElement} box The controls.
 * @return {Object} Functions that change what they show.
 */
export function createView( box ) {
	const find = ( name ) =>
		box.querySelector( '.sugarcommerce-exports-' + name );

	const parts = {
		progress: find( 'progress' ),
		bar: find( 'bar' ),
		fill: find( 'fill' ),
		label: find( 'label' ),
		percent: find( 'percent' ),
		note: find( 'note' ),
		ready: find( 'ready' ),
		summary: find( 'summary' ),
		download: find( 'download' ),
		until: find( 'until' ),
		error: find( 'error' ),
		choice: find( 'background' ),
		start: find( 'start' ),
		cancel: find( 'cancel' ),
	};

	const text = ( element, words ) => {
		if ( element ) {
			element.textContent = words;
		}
	};

	const shown = ( element, on ) => {
		if ( element ) {
			element.hidden = ! on;
		}
	};

	const button = ( words ) =>
		text(
			parts.start && parts.start.querySelector( '.button-text' ),
			words
		);

	const idle = () => {
		shown( parts.progress, false );
		shown( parts.cancel, false );
		shown( parts.choice, true );
		box.classList.remove( 'is-running' );

		if ( parts.start ) {
			parts.start.disabled = false;
		}

		if ( parts.cancel ) {
			parts.cancel.disabled = false;
		}

		button( parts.start ? parts.start.dataset.text || '' : '' );
	};

	const width = ( percent ) => {
		const value = Math.max( 0, Math.min( 100, Number( percent ) || 0 ) );

		if ( parts.fill ) {
			parts.fill.style.width = value + '%';
		}

		if ( parts.bar ) {
			parts.bar.setAttribute( 'aria-valuenow', String( value ) );
		}

		text( parts.percent, value + '%' );
	};

	return {
		parts,

		idle,

		/**
		 * Asking the site to start.
		 */
		starting() {
			shown( parts.error, false );
			shown( parts.ready, false );
			shown( parts.progress, true );
			shown( parts.note, false );
			shown( parts.choice, false );
			box.classList.add( 'is-running' );
			width( 0 );
			text( parts.label, __( 'Preparing…', 'sugarcommerce' ) );
			button( __( 'Exporting…', 'sugarcommerce' ) );

			if ( parts.start ) {
				parts.start.disabled = true;
			}
		},

		/**
		 * Writing, and how far it has got.
		 *
		 * @param {Object} run What the site said about the run.
		 */
		running( run ) {
			shown( parts.error, false );
			shown( parts.ready, false );
			shown( parts.progress, true );
			shown( parts.choice, false );
			shown( parts.note, run.mode === 'background' );
			shown( parts.cancel, true );

			// The site's words for this run -- how big it is, who will be
			// told -- in place of the line drawn before there was one.
			if ( run.note ) {
				text( parts.note, run.note );
			}

			box.classList.add( 'is-running' );
			width( run.percent );
			text( parts.label, run.progress || '' );
			button( __( 'Exporting…', 'sugarcommerce' ) );

			if ( parts.start ) {
				parts.start.disabled = true;
			}
		},

		/**
		 * Asking the site to cancel.
		 */
		cancelling() {
			text( parts.label, __( 'Cancelling…', 'sugarcommerce' ) );

			if ( parts.cancel ) {
				parts.cancel.disabled = true;
			}
		},

		/**
		 * Written, with its link.
		 *
		 * @param {Object} run What the site said about the run.
		 */
		ready( run ) {
			idle();
			width( 100 );
			text( parts.summary, run.summary || '' );
			text( parts.until, run.until || '' );

			if ( parts.download ) {
				parts.download.setAttribute( 'href', run.url || '' );
			}

			shown( parts.ready, true );
		},

		/**
		 * What went wrong.
		 *
		 * @param {string} message What to say.
		 */
		failed( message ) {
			idle();
			text( parts.error, message );
			shown( parts.error, true );
		},
	};
}
