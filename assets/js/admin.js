/**
 * Drives a backup job from the browser.
 *
 * The server does a bounded slice of work per request and returns its state, so
 * this loop is what turns a job too long for one PHP request into many short ones.
 */
( function () {
	'use strict';

	var data = window.sitecarryData || {};

	var startButton = document.getElementById( 'sitecarry-start' );
	var progress = document.getElementById( 'sitecarry-progress' );
	var fill = document.getElementById( 'sitecarry-fill' );
	var status = document.getElementById( 'sitecarry-status' );
	var errorBox = document.getElementById( 'sitecarry-error' );
	var errorText = document.getElementById( 'sitecarry-error-text' );

	// Which job this page is following, and whether a stop has been asked for.
	var currentJob = '';
	var stopping = false;

	// Everything below the backup runner — the test buttons, the destination
	// toggle — lives on screens that have no Create Backup button, so this file
	// must not stop at the door when there isn't one.

	/**
	 * Posts an action to admin-ajax and unwraps the WordPress envelope.
	 *
	 * @param {string} action Action name, without the sitecarry_ prefix.
	 * @param {Object} body   Extra fields.
	 * @return {Promise<Object>} Resolved payload.
	 */
	function post( action, body ) {
		var form = new FormData();

		form.append( 'action', 'sitecarry_' + action );
		form.append( 'nonce', data.nonce );

		Object.keys( body || {} ).forEach( function ( key ) {
			form.append( key, body[ key ] );
		} );

		return fetch( data.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: form
		} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( data.i18n.network );
				}

				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( ( json && json.data && json.data.message ) || data.i18n.failed );
				}

				return json.data;
			} );
	}

	/**
	 * @param {string} message Message to show, or an empty string to hide.
	 */
	function showError( message ) {
		if ( ! message ) {
			errorBox.hidden = true;
			return;
		}

		errorText.textContent = message;
		errorBox.hidden = false;
	}

	/**
	 * @param {number} percent 0-100.
	 * @param {string} label   Human-readable step.
	 * @param {Object} [state] Full progress payload, when there is one.
	 */
	function render( percent, label, state ) {
		fill.style.width = Math.max( 0, Math.min( 100, percent ) ) + '%';

		fill.parentNode.setAttribute( 'aria-valuenow', Math.round( percent ) );

		// While scanning, the count of files found is a fact and the percentage is
		// a guess — a site with a deep folder tree spends a long while at a low
		// number, which reads as broken. Show the fact.
		if ( state && 'scan' === state.step && state.files ) {
			status.textContent = label + ' — ' + state.files.toLocaleString() + ' ' + data.i18n.found;
			return;
		}

		// Once a step can say what it is actually doing — "3,200 of 11,045 files" —
		// say that instead of a percentage that sits still for minutes.
		if ( state && state.detail ) {
			status.textContent = label + ' — ' + state.detail + ' (' + percent + '%)';
			return;
		}

		status.textContent = label + ' — ' + percent + '%';
	}

	/**
	 * Follows a job to completion.
	 *
	 * For a background job the server is already working in its own process, so
	 * this only polls for status — calling tick as well would have two writers on
	 * the same job. For a browser-driven job this loop *is* the engine.
	 *
	 * @param {string}  id         Job id.
	 * @param {boolean} background Whether the server drives itself.
	 * @return {Promise<Object>} Final job state.
	 */
	function drive( id, background ) {
		var action = background ? 'status' : 'tick';

		// Set the moment a stop is asked for, so the loop lets go rather than
		// racing the server to write the job back into existence.
		if ( stopping ) {
			return Promise.resolve( { status: 'cancelled' } );
		}

		return post( action, { id: id } ).then( function ( state ) {
			if ( stopping ) {
				return { status: 'cancelled' };
			}

			render( state.percent, state.label, state );

			var hint = document.getElementById( 'sitecarry-stop-hint' );

			if ( hint ) {
				hint.hidden = ! state.stalled;
			}

			if ( 'error' === state.status ) {
				throw new Error( state.message || data.i18n.failed );
			}

			if ( 'running' !== state.status ) {
				return state;
			}

			// The server said it would carry on by itself and then did not. That
			// can happen where a site cannot reliably call itself, and a test
			// request answering proves nothing about a real one — so rather than
			// watch a bar that will never move, take over and do the work here.
			if ( background && state.stalled ) {
				var mode = document.getElementById( 'sitecarry-mode' );

				if ( mode ) {
					mode.textContent = data.i18n.tookover;
				}

				return drive( id, false );
			}

			if ( ! background ) {
				return drive( id, background );
			}

			// Polling has no work to do, so it must not hammer the server.
			return new Promise( function ( resolve ) {
				window.setTimeout( resolve, 3000 );
			} ).then( function () {
				return drive( id, background );
			} );
		} );
	}

	if ( startButton ) {
		startButton.addEventListener( 'click', function () {
			startButton.disabled = true;
			progress.hidden = false;
			showError( '' );
			render( 0, data.i18n.starting );

			post( 'start', {} )
				.then( function ( job ) {
					var mode = document.getElementById( 'sitecarry-mode' );

					currentJob = job.id;

					if ( mode ) {
						mode.textContent = job.background ? data.i18n.unattended : data.i18n.attended;
					}

					return drive( job.id, job.background );
				} )
				.then( finished )
				.catch( function ( error ) {
					showError( error.message );
					startButton.disabled = false;
				} );
		} );
	}

	/**
	 * Closes out a run, whichever way it ended.
	 *
	 * @param {Object} state Final progress payload.
	 */
	function finished( state ) {
		render( 100, 'cancelled' === state.status ? data.i18n.stopped : data.i18n.done );
		window.location.reload();
	}

	var stopButton = document.getElementById( 'sitecarry-stop' );

	if ( stopButton ) {
		stopButton.addEventListener( 'click', function () {
			if ( ! currentJob || ! window.confirm( data.i18n.stop ) ) {
				return;
			}

			stopButton.disabled = true;
			stopping = true;

			post( 'cancel', { id: currentJob } )
				.then( function ( result ) {
					status.textContent = result.message;

					// Long enough for a tick that is mid-step to notice the marker
					// and clear up, so the reloaded page shows the real state.
					window.setTimeout( function () {
						window.location.reload();
					}, 2500 );
				} )
				.catch( function ( error ) {
					showError( error.message );
					stopButton.disabled = false;
					stopping = false;
				} );
		} );
	}

	// A background backup outlives the page that started it, so re-attach to one
	// that is already running rather than pretending nothing is happening.
	if ( startButton && data.running ) {
		startButton.disabled = true;
		progress.hidden = false;
		currentJob = data.running;
		render( 0, data.i18n.starting );

		var mode = document.getElementById( 'sitecarry-mode' );

		if ( mode ) {
			mode.textContent = data.i18n.unattended;
		}

		drive( data.running, true )
			.then( finished )
			.catch( function ( error ) {
				showError( error.message );
				startButton.disabled = false;
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.sitecarry-delete' );

		if ( ! button ) {
			return;
		}

		// Naming what is about to go. "Delete this backup permanently?" is the same
		// sentence whether the row holds last night's copy or the only one that has
		// ever been proven to restore, and the answer is not the same.
		var describe = button.dataset.describe || '';
		var warning  = button.dataset.warning || '';
		var question = data.i18n.confirm + ( describe ? '\n\n' + describe : '' ) + ( warning ? '\n\n' + warning : '' );

		if ( ! window.confirm( question ) ) {
			return;
		}

		button.disabled = true;

		post( 'delete', { id: button.dataset.id } )
			.then( function () {
				var row = button.closest( '.sitecarry-package' );

				if ( row ) {
					row.remove();
				}
			} )
			.catch( function ( error ) {
				showError( error.message );
				button.disabled = false;
			} );
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.sitecarry-verify' );

		if ( ! button ) {
			return;
		}

		var cell = button.closest( '.sitecarry-package' );
		var result = cell ? cell.querySelector( '.sitecarry-verify-result' ) : null;

		if ( ! result ) {
			return;
		}

		button.disabled = true;
		result.hidden = false;
		result.className = 'sitecarry-verify-result';
		result.textContent = data.i18n.testing;

		post( 'verify', { id: button.dataset.id } )
			.then( function ( payload ) {
				result.className = 'sitecarry-verify-result is-good';
				result.textContent = payload.message;
			} )
			.catch( function ( error ) {
				result.className = 'sitecarry-verify-result is-bad';
				result.textContent = error.message;
			} )
			.then( function () {
				button.disabled = false;
			} );
	} );

	/*
	 * A rehearsal imports the whole database, so it cannot finish inside one
	 * request on any site worth backing up. The browser starts it once and then
	 * polls the same endpoint until it reports done, exactly as a backup does.
	 */
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.sitecarry-restore' );

		if ( ! button ) {
			return;
		}

		var id    = button.dataset.id;
		var panel = document.getElementById( 'sitecarry-restore-panel' );
		var step  = document.getElementById( 'sitecarry-restore-step' );
		var log   = document.getElementById( 'sitecarry-restore-log' );

		button.disabled = true;

		// Whatever would stop this is worth saying before the confirmation, not
		// after someone has agreed to replace their site.
		post( 'restore_check', { id: id } )
			.then( function ( check ) {
				if ( ! check.ok ) {
					button.disabled = false;
					showError( check.problems.join( ' ' ) );
					return;
				}

				var question = data.i18n.restore.replace( '%s', button.dataset.when );

				if ( check.download && check.download.size ) {
					question += '\n\n' + data.i18n.fetching
						.replace( '%1$s', check.download.size )
						.replace( '%2$s', check.download.where );
				}

				if ( ! window.confirm( question ) ) {
					button.disabled = false;
					return;
				}

				var safety = window.confirm( data.i18n.safety );

				panel.hidden = false;
				log.innerHTML = '';
				step.textContent = data.i18n.restoring;
				showError( '' );

				function drive( start ) {
					return post( 'restore', start ? { id: id, start: '1', safety: safety ? '1' : '' } : { id: id } )
						.then( function ( state ) {
							step.textContent = state.label;

							log.innerHTML = '';

							( state.log || [] ).forEach( function ( line ) {
								var item = document.createElement( 'li' );
								item.textContent = line;
								log.appendChild( item );
							} );

							if ( ! state.done ) {
								return drive( false );
							}

							step.textContent = data.i18n.restored;

							// The page itself came from the site that has just been
							// replaced, so nothing on it can be trusted any more.
							window.setTimeout( function () {
								window.location.reload();
							}, 1500 );
						} );
				}

				return drive( true );
			} )
			.catch( function ( error ) {
				button.disabled = false;
				step.textContent = '';
				showError( error.message );
			} );
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.sitecarry-rehearse' );

		if ( ! button ) {
			return;
		}

		var cell = button.closest( '.sitecarry-package' );
		var result = cell ? cell.querySelector( '.sitecarry-verify-result' ) : null;

		if ( ! result ) {
			return;
		}

		button.disabled = true;
		result.hidden = false;
		result.className = 'sitecarry-verify-result';
		result.textContent = data.i18n.rehearsing;

		function step( restart ) {
			var payload = { id: button.dataset.id };

			if ( restart ) {
				payload.restart = '1';
			}

			return post( 'rehearse', payload ).then( function ( response ) {
				if ( response.done ) {
					result.className = 'sitecarry-verify-result is-good';
					result.textContent = response.message;
					return;
				}

				result.textContent = response.message;

				return step( false );
			} );
		}

		step( true )
			.catch( function ( error ) {
				result.className = 'sitecarry-verify-result is-bad';
				result.textContent = error.message;
			} )
			.then( function () {
				button.disabled = false;
			} );
	} );

	/**
	 * Wires a "check it works" button to an action that reports pass or fail.
	 *
	 * @param {string} buttonId Button element id.
	 * @param {string} resultId Element the outcome is written into.
	 * @param {string} action   Action name, without the sitecarry_ prefix.
	 */
	function wireTest( buttonId, resultId, action ) {
		var button = document.getElementById( buttonId );
		var result = document.getElementById( resultId );

		if ( ! button || ! result ) {
			return;
		}

		button.addEventListener( 'click', function () {
			button.disabled = true;
			result.className = 'sitecarry-test-result';
			result.textContent = data.i18n.testing;

			post( action, {} )
				.then( function ( payload ) {
					result.className = 'sitecarry-test-result is-good';
					result.textContent = payload.message;
				} )
				.catch( function ( error ) {
					result.className = 'sitecarry-test-result is-bad';
					result.textContent = error.message;
				} )
				.then( function () {
					button.disabled = false;
				} );
		} );
	}

	// Only the chosen destination's fields are shown. They stay in the form either
	// way — hiding a field must not silently change what a save stores.
	var destination = document.querySelector( '[data-sitecarry-toggle]' );

	if ( destination ) {
		var showDestination = function () {
			var chosen = destination.value;

			Array.prototype.forEach.call(
				document.querySelectorAll( '.sitecarry-destination' ),
				function ( block ) {
					var applies = block.dataset.destination.split( ' ' );
					block.hidden = -1 === applies.indexOf( chosen );
				}
			);
		};

		destination.addEventListener( 'change', showDestination );
		showDestination();
	}

	// The row's More menu is a <details>, so it opens with no script at all. These
	// two behaviours are the polish on top: close it once an action inside it has
	// been taken, and close it when the click lands somewhere else.
	document.addEventListener( 'click', function ( event ) {
		var menu = event.target.closest( '.sitecarry-more[open]' );

		document.querySelectorAll( '.sitecarry-more[open]' ).forEach( function ( open ) {
			if ( open !== menu ) {
				open.open = false;
			}
		} );

		// An action inside the menu: let it run, then fold the menu away so the
		// result underneath is not hidden behind it.
		if ( menu && event.target.closest( '.sitecarry-more-menu' ) ) {
			menu.open = false;
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' !== event.key ) {
			return;
		}

		document.querySelectorAll( '.sitecarry-more[open]' ).forEach( function ( open ) {
			open.open = false;
		} );
	} );
	var forget = document.getElementById( 'sitecarry-forget' );

	if ( forget ) {
		forget.addEventListener( 'click', function () {
			if ( ! window.confirm( data.i18n.forget ) ) {
				return;
			}

			forget.disabled = true;

			post( 'clear_history', {} )
				.then( function () {
					window.location.reload();
				} )
				.catch( function ( error ) {
					showError( error.message );
					forget.disabled = false;
				} );
		} );
	}

	wireTest( 'sitecarry-test-storage', 'sitecarry-test-result', 'test_storage' );
	wireTest( 'sitecarry-test-notify', 'sitecarry-notify-result', 'test_notify' );

}() );
