/**
 * Leaving a page that is still writing an export.
 *
 * An export written from the browser is the browser's to finish: each batch
 * is a request the page makes, and when the page goes, so does the export.
 * So while one runs the browser is asked to warn before the page is left,
 * and if the person leaves anyway, the site is told to cancel it -- with a
 * beacon, the one request a browser sends from a page that is going --
 * so the half-written file is deleted at once rather than at the next
 * day's clear-out.
 *
 * An export written in the background asks for neither: the page can be
 * closed, and that is the point of it.
 */

/**
 * Warn before leaving, and do something if they leave anyway.
 *
 * @param {Window}   win             The page's window.
 * @param {Object}   options         What to do.
 * @param {string}   options.message What the warning says, where a browser
 *                                   still shows a page's own words.
 * @param {Function} options.leave   Called once if the page goes.
 * @return {Function} Stops warning, and forgets `leave`.
 */
export function guardLeaving( win, { message, leave } ) {
	let left = false;

	const warn = ( event ) => {
		// Every browser shows its own words now; asking at all is what
		// preventDefault() and a returnValue do, and older ones read the
		// returnValue for the words.
		event.preventDefault();
		event.returnValue = message;

		return message;
	};

	const release = () => {
		win.removeEventListener( 'beforeunload', warn );
		win.removeEventListener( 'pagehide', gone );
	};

	// Once: a page kept in the back-forward cache and shown again has
	// already cancelled its export, and has nothing left to warn about.
	function gone() {
		if ( left ) {
			return;
		}

		left = true;
		release();
		leave();
	}

	win.addEventListener( 'beforeunload', warn );
	win.addEventListener( 'pagehide', gone );

	return release;
}
