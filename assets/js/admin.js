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
					var failure = new Error( ( json && json.data && json.data.message ) || data.i18n.failed );

					// A restore that stopped says whether the database had already
					// been swapped, and that changes what the screen must tell you.
					failure.data = json && json.data ? json.data : null;

					throw failure;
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

	var destDialog = document.getElementById( 'sitecarry-dest-dialog' );

	/**
	 * Starts a backup.
	 *
	 * @param {boolean} localOnly Keep this one on this server, not sent to storage.
	 */
	function startBackup( localOnly ) {
		startButton.disabled = true;
		progress.hidden = false;
		showError( '' );
		render( 0, data.i18n.starting );

		post( 'start', localOnly ? { local_only: '1' } : {} )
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
	}

	if ( startButton ) {
		// With storage set up, a manual backup first asks where it should go. Without
		// storage there is only one answer, so it starts straight away.
		startButton.addEventListener( 'click', function () {
			if ( destDialog ) {
				destDialog.querySelector( 'input[value="remote"]' ).checked = true;
				destDialog.showModal();
				return;
			}

			startBackup( false );
		} );
	}

	if ( destDialog ) {
		document.getElementById( 'sitecarry-dest-cancel' ).addEventListener( 'click', function () {
			destDialog.close();
		} );

		document.getElementById( 'sitecarry-dest-go' ).addEventListener( 'click', function () {
			var choice = destDialog.querySelector( 'input[name="sitecarry-dest"]:checked' );

			destDialog.close();
			startBackup( !! choice && 'local' === choice.value );
		} );
	}

	/*
	 * "Send to Google Drive" on a package kept on this server: one slice of the
	 * upload per request, driven from this tab, then the list is reloaded.
	 */
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.sitecarry-send' );

		if ( ! button ) {
			return;
		}

		var item = button.closest( '.sitecarry-package' );
		var note = item ? item.querySelector( '.sitecarry-verify-result' ) : null;
		var more = button.closest( 'details' );
		var first = true;

		if ( more ) {
			more.open = false;
		}

		button.disabled = true;

		function say( text, bad ) {
			if ( note ) {
				note.hidden = false;
				note.textContent = text;
				note.classList.toggle( 'is-bad', !! bad );
			}
		}

		function next() {
			post( 'send', { id: button.dataset.id, restart: first ? '1' : '0' } )
				.then( function ( r ) {
					first = false;

					if ( r.done ) {
						window.location.reload();
						return;
					}

					say( data.i18n.sending.replace( '%1$s', button.dataset.to ).replace( '%2$s', String( r.percent ) ).replace( '%%', '%' ) );
					next();
				} )
				.catch( function ( error ) {
					button.disabled = false;
					say( error.message, true );
				} );
		}

		say( data.i18n.sending.replace( '%1$s', button.dataset.to ).replace( '%2$s', '0' ).replace( '%%', '%' ) );
		next();
	} );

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
	 * Restoring. A confirmation in a real dialog, then a screen of its own that follows
	 * the job step by step. The server does a slice per request, so the browser keeps
	 * asking until it says it is done — and asks again on the next visit if the tab was
	 * closed, which is what makes "it picks up where it stopped" true.
	 */
	var dialog     = document.getElementById( 'sitecarry-restore-dialog' );
	var browse     = document.getElementById( 'sitecarry-browse' );
	var panel      = document.getElementById( 'sitecarry-restore-panel' );
	var stepOrder  = [ 'download', 'safety', 'database', 'swap', 'files', 'finish' ];
	var stepItems  = panel ? Array.prototype.slice.call( panel.querySelectorAll( '#sitecarry-stepper li' ) ) : [];
	var restoreEls = {};

	[ 'step', 'bytes', 'bar', 'fill', 'log', 'fail', 'fail-text', 'reload', 'badge', 'from' ].forEach( function ( name ) {
		restoreEls[ name ] = document.getElementById( 'sitecarry-restore-' + name );
	} );

	var skipBefore = 0;
	var firstSeen  = false;

	/**
	 * @param {number} bytes Size in bytes.
	 * @return {string} A size a person can read.
	 */
	function formatBytes( bytes ) {
		var units = [ 'KB', 'MB', 'GB', 'TB' ];
		var unit  = -1;

		if ( bytes < 1024 ) {
			return bytes + ' B';
		}

		do {
			bytes /= 1024;
			unit++;
		} while ( bytes >= 1024 && unit < units.length - 1 );

		return bytes.toFixed( bytes < 100 ? 1 : 0 ) + ' ' + units[ unit ];
	}

	/**
	 * Draws one progress payload onto the restore screen.
	 *
	 * @param {Object} state What the server reported.
	 */
	function paintRestore( state ) {
		var done = 'done' === state.step;
		var at   = done ? stepOrder.length : stepOrder.indexOf( state.step );

		// Steps before the first one seen were never going to run — no download when
		// the archive is on the server, no safety backup when it was declined.
		if ( ! firstSeen && at > -1 ) {
			skipBefore = at < stepOrder.length ? at : 0;
			firstSeen  = true;
		}

		stepItems.forEach( function ( item, index ) {
			var cls = '';

			if ( index < skipBefore ) {
				cls = 'is-skip';
			} else if ( index < at ) {
				cls = 'is-done';
			} else if ( index === at ) {
				cls = 'is-current';
			}

			item.className = cls;

			if ( 'is-skip' === cls ) {
				item.title = data.i18n.skipped;
			} else {
				item.removeAttribute( 'title' );
			}
		} );

		restoreEls.step.textContent = done ? data.i18n.restored : state.label;

		// Only a download has a size to count against. Everything else is shown as
		// moving, which is honest: the steps after it do not know their own length.
		var counting = 'download' === state.step && state.total > 0;

		restoreEls.bytes.textContent = counting ? formatBytes( state.fetched ) + ' ' + data.i18n.of + ' ' + formatBytes( state.total ) : '';
		restoreEls.bar.classList.toggle( 'is-indeterminate', ! counting && ! done );
		restoreEls.fill.style.width = done ? '100%' : ( counting ? Math.min( 100, Math.round( state.fetched / state.total * 100 ) ) + '%' : '' );

		restoreEls.log.innerHTML = '';

		( state.log || [] ).forEach( function ( line ) {
			var item = document.createElement( 'li' );

			item.textContent = line;
			restoreEls.log.appendChild( item );
		} );

		panel.querySelector( '.sitecarry-before-swap' ).hidden = !! state.swapped;
		panel.querySelector( '.sitecarry-after-swap' ).hidden = ! state.swapped;
	}

	/**
	 * Shows the restore screen in place of the list.
	 *
	 * @param {string} when When the package was taken, or an empty string.
	 */
	function openRestoreScreen( when ) {
		browse.hidden = true;
		panel.hidden = false;
		restoreEls.fail.hidden = true;
		restoreEls.reload.hidden = true;
		restoreEls.from.textContent = when ? data.i18n.restoreFrom.replace( '%s', when ) : '';
		restoreEls.step.textContent = data.i18n.restoring;
		restoreEls.badge.className = 'sitecarry-state is-warn';
		restoreEls.badge.textContent = data.i18n.leaveOpen;
		firstSeen = false;

		if ( startButton ) {
			startButton.disabled = true;
		}

		window.scrollTo( 0, 0 );
	}

	/**
	 * Follows a restore to the end.
	 *
	 * @param {string}  id     Package id.
	 * @param {boolean} start  Whether this call begins it.
	 * @param {boolean} safety Whether to take a safety backup first.
	 * @return {Promise} Settles when it finishes or stops.
	 */
	function driveRestore( id, start, safety ) {
		var body = start ? { id: id, start: '1', safety: safety ? '1' : '' } : { id: id };

		return post( 'restore', body ).then( function ( state ) {
			paintRestore( state );

			if ( ! state.done ) {
				return driveRestore( id, false, false );
			}

			restoreEls.badge.className = 'sitecarry-state is-ok';
			restoreEls.badge.textContent = data.i18n.restored;

			// The page itself came from the site that has just been replaced, so
			// nothing on it can be trusted any more.
			window.setTimeout( function () {
				window.location.reload();
			}, 1500 );
		} );
	}

	/**
	 * @param {Error} error What stopped the restore; `data` is set when the server said so.
	 */
	function restoreStopped( error ) {
		var info = error.data;

		stepItems.forEach( function ( item ) {
			if ( 'is-current' === item.className ) {
				item.className = 'is-failed';
			}
		} );

		restoreEls.bar.classList.remove( 'is-indeterminate' );
		restoreEls.badge.className = 'sitecarry-state is-warn';
		restoreEls.badge.textContent = data.i18n.restoreStopped;
		restoreEls.fail.hidden = false;

		// Saying the site is untouched is only true when the server said where it
		// stopped. A dropped connection says nothing, and must not claim it.
		restoreEls['fail-text'].textContent = error.message + ' ' + (
			info ? ( info.swapped ? data.i18n.failedSwapped : data.i18n.failedClean ) : data.i18n.restoreLost
		);

		restoreEls.reload.hidden = false;
	}

	if ( panel ) {
		restoreEls.reload.addEventListener( 'click', function () {
			window.location.reload();
		} );

		// A restore left running by a tab that was closed.
		if ( data.restoring ) {
			openRestoreScreen( '' );

			driveRestore( data.restoring, false, false ).catch( restoreStopped );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.sitecarry-restore' );

		if ( ! button || ! dialog ) {
			return;
		}

		var id   = button.dataset.id;
		var when = button.dataset.when;

		button.disabled = true;

		// Whatever would stop this is worth saying before the confirmation, not
		// after someone has agreed to replace their site.
		post( 'restore_check', { id: id } )
			.then( function ( check ) {
				button.disabled = false;

				if ( ! check.ok ) {
					showError( check.problems.join( ' ' ) );
					return;
				}

				showError( '' );

				var fetchBox = document.getElementById( 'sitecarry-dialog-fetch' );

				document.getElementById( 'sitecarry-dialog-title' ).textContent = data.i18n.restoreTitle.replace( '%s', when );
				document.getElementById( 'sitecarry-dialog-loss' ).textContent = data.i18n.restoreLoss.replace( '%s', when );
				document.getElementById( 'sitecarry-restore-safety' ).checked = true;

				// Said before anyone agrees: fetching the package first takes minutes
				// longer and uses bandwidth.
				fetchBox.hidden = ! ( check.download && check.download.size );

				if ( ! fetchBox.hidden ) {
					fetchBox.querySelector( 'span' ).textContent = data.i18n.fetching
						.replace( '%1$s', check.download.size )
						.replace( '%2$s', check.download.where );
				}

				dialog.dataset.id = id;
				dialog.dataset.when = when;
				dialog.showModal();
			} )
			.catch( function ( error ) {
				button.disabled = false;
				showError( error.message );
			} );
	} );

	if ( dialog ) {
		document.getElementById( 'sitecarry-restore-cancel' ).addEventListener( 'click', function () {
			dialog.close();
		} );

		document.getElementById( 'sitecarry-restore-go' ).addEventListener( 'click', function () {
			var safety = document.getElementById( 'sitecarry-restore-safety' ).checked;

			dialog.close();
			openRestoreScreen( dialog.dataset.when );

			driveRestore( dialog.dataset.id, true, safety ).catch( restoreStopped );
		} );
	}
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
					showSteps( result, payload, true );
				} )
				.catch( function ( error ) {
					result.className = 'sitecarry-test-result is-bad';
					result.textContent = error.message;
					showSteps( result, error.data || {}, false );
				} )
				.then( function () {
					button.disabled = false;
				} );
		} );
	}

	/**
	 * Lists what a storage test did, step by step, under its one-line result.
	 *
	 * Built with textContent only: an error can quote whatever the server said.
	 *
	 * @param {Element} result  The one-line result.
	 * @param {Object}  payload steps [{label, ok, ms}], error, advice.
	 * @param {boolean} passed  Whether the test passed.
	 */
	function showSteps( result, payload, passed ) {
		var old = result.parentNode.querySelector( '.sitecarry-test-steps' );

		if ( old ) {
			old.parentNode.removeChild( old );
		}

		if ( ! payload || ! payload.steps || ! payload.steps.length ) {
			return;
		}

		var box  = document.createElement( 'div' );
		var list = document.createElement( 'ul' );

		box.className  = 'sitecarry-test-steps';
		list.className = 'sitecarry-checks';

		payload.steps.forEach( function ( step ) {
			var item = document.createElement( 'li' );
			var time = document.createElement( 'span' );

			item.className = step.ok ? 'is-good' : 'is-bad';
			item.appendChild( document.createTextNode( step.label ) );

			if ( step.ok ) {
				time.textContent = ( step.ms / 1000 ).toFixed( 1 ) + ' s';
				item.appendChild( time );
			}

			list.appendChild( item );
		} );

		box.appendChild( list );

		if ( ! passed && payload.error ) {
			var said = document.createElement( 'p' );

			said.className   = 'sitecarry-test-said';
			said.textContent = payload.error;
			box.appendChild( said );
		}

		if ( ! passed && payload.advice ) {
			var fix    = document.createElement( 'p' );
			var strong = document.createElement( 'strong' );

			fix.className      = 'sitecarry-test-fix';
			strong.textContent = data.i18n.howToFix + ' ';
			fix.appendChild( strong );
			fix.appendChild( document.createTextNode( payload.advice ) );
			box.appendChild( fix );
		}

		result.parentNode.insertBefore( box, result.nextSibling );
	}

	// Only the chosen destination's fields are shown. They stay in the form either
	// way — hiding a field must not silently change what a save stores.
	var destinations = document.querySelectorAll( '[data-sitecarry-toggle]' );

	if ( destinations.length ) {
		var showDestination = function () {
			var chosen = '';

			Array.prototype.forEach.call( destinations, function ( radio ) {
				if ( radio.checked ) {
					chosen = radio.value;
				}
			} );

			Array.prototype.forEach.call(
				document.querySelectorAll( '.sitecarry-destination' ),
				function ( block ) {
					var applies = block.dataset.destination.split( ' ' );
					block.hidden = -1 === applies.indexOf( chosen );
				}
			);
		};

		Array.prototype.forEach.call( destinations, function ( radio ) {
			radio.addEventListener( 'change', showDestination );
		} );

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
	/*
	 * Migration links. A dialog that asks how long the link should last, makes it, and
	 * shows the link and the key to copy. The key is the package's restore passphrase,
	 * which is shown here once more on purpose: it is what the other installer asks for.
	 */
	var pullDialog = document.getElementById( 'sitecarry-pull-dialog' );

	function pullStep( made ) {
		document.getElementById( 'sitecarry-pull-form' ).hidden = made;
		document.getElementById( 'sitecarry-pull-result' ).hidden = ! made;
		document.getElementById( 'sitecarry-pull-go' ).hidden = made;
		document.getElementById( 'sitecarry-pull-cancel' ).hidden = made;
		document.getElementById( 'sitecarry-pull-revoke' ).hidden = ! made;
		document.getElementById( 'sitecarry-pull-done' ).hidden = ! made;
	}

	if ( pullDialog ) {
		var pullHash = '';

		document.addEventListener( 'click', function ( event ) {
			var opener = event.target.closest( '.sitecarry-pull-create' );

			if ( ! opener ) {
				return;
			}

			pullDialog.dataset.id = opener.dataset.id;
			document.getElementById( 'sitecarry-pull-title' ).textContent = data.i18n.pullTitle.replace( '%s', opener.dataset.when );
			document.getElementById( 'sitecarry-pull-error' ).hidden = true;
			pullStep( false );
			pullDialog.showModal();
		} );

		document.getElementById( 'sitecarry-pull-cancel' ).addEventListener( 'click', function () {
			pullDialog.close();
		} );

		document.getElementById( 'sitecarry-pull-go' ).addEventListener( 'click', function () {
			var go = this;
			var life = pullDialog.querySelector( 'input[name="sitecarry-pull-life"]:checked' );
			var failed = document.getElementById( 'sitecarry-pull-error' );

			go.disabled = true;
			failed.hidden = true;

			post( 'pull_create', { id: pullDialog.dataset.id, lifetime: life ? life.value : '24h' } )
				.then( function ( link ) {
					pullHash = link.hash;
					document.getElementById( 'sitecarry-pull-url' ).value = link.url;
					document.getElementById( 'sitecarry-pull-key' ).value = link.key;
					document.getElementById( 'sitecarry-pull-expires' ).textContent = link.expires;
					pullStep( true );
				} )
				.catch( function ( error ) {
					failed.querySelector( 'span' ).textContent = error.message;
					failed.hidden = false;
				} )
				.then( function () {
					go.disabled = false;
				} );
		} );

		pullDialog.addEventListener( 'click', function ( event ) {
			var copy = event.target.closest( '[data-copy]' );

			if ( ! copy ) {
				return;
			}

			var field = document.getElementById( copy.dataset.copy );

			field.select();

			( navigator.clipboard ? navigator.clipboard.writeText( field.value ) : Promise.reject() )
				.catch( function () {
					document.execCommand( 'copy' );
				} )
				.then( function () {
					copy.textContent = data.i18n.copied;

					window.setTimeout( function () {
						copy.textContent = data.i18n.copy;
					}, 1500 );
				} );
		} );

		document.getElementById( 'sitecarry-pull-revoke' ).addEventListener( 'click', function () {
			post( 'pull_revoke', { hash: pullHash } ).then( function () {
				window.location.reload();
			} ).catch( function ( error ) {
				showError( error.message );
			} );
		} );

		document.getElementById( 'sitecarry-pull-done' ).addEventListener( 'click', function () {
			window.location.reload();
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		var revoke = event.target.closest( '.sitecarry-pull-revoke' );

		if ( ! revoke ) {
			return;
		}

		revoke.disabled = true;

		post( 'pull_revoke', { hash: revoke.dataset.hash } )
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( error ) {
				showError( error.message );
				revoke.disabled = false;
			} );
	} );
	// The review card only asks, and accepts any answer. It is hidden as soon as it is
	// answered; the "Leave a review" link also opens WordPress.org in its own tab.
	document.addEventListener( 'click', function ( event ) {
		var answer = event.target.closest( '[data-review]' );

		if ( ! answer ) {
			return;
		}

		post( 'review', { choice: answer.dataset.review } )
			.then( function () {
				var card = document.getElementById( 'sitecarry-review' );

				if ( card ) {
					card.hidden = true;
				}
			} )
			.catch( function () {} );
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
