/**
 * Asking how a background export is getting on, while the page is open.
 *
 * A request every few seconds, the next only once the last has answered,
 * so a slow site is never asked twice at once. It stops when it is told to,
 * or when the answer says the export is no longer running.
 */

/**
 * Ask, and keep asking.
 *
 * @param {Function} ask            Returns a promise of the run.
 * @param {Object}   options        How.
 * @param {number}   options.every  Milliseconds between answers and asks.
 * @param {Function} options.update Handed each answer.
 * @param {Function} options.failed Handed a failure; asking stops.
 * @param {Window}   options.win    Whose timers.
 * @return {Function} Stops asking.
 */
export function poll( ask, { every, update, failed, win = window } ) {
	let timer = null;
	let stopped = false;

	const next = () => {
		timer = win.setTimeout( () => {
			timer = null;

			ask().then(
				( run ) => {
					if ( stopped ) {
						return;
					}

					update( run );

					if ( run && run.status === 'running' ) {
						next();
					}
				},
				( error ) => {
					if ( ! stopped ) {
						failed( error );
					}
				}
			);
		}, every );
	};

	next();

	return () => {
		stopped = true;

		if ( null !== timer ) {
			win.clearTimeout( timer );
			timer = null;
		}
	};
}
