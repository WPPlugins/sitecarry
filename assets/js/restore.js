/**
 * The Restore tab: get a package onto this server, prove it, restore it.
 *
 * Three ways in (upload in pieces, a migration link, a package already here), one
 * way through: key, review, restore. Nothing from the server is ever written as
 * markup; it is all textContent.
 */
( function () {
	'use strict';

	var cfg  = window.sitecarryRestore;
	var data = window.sitecarryData;

	if ( ! cfg || ! data || ! document.getElementById( 'scy-card' ) ) {
		return;
	}

	var t = cfg.i18n;

	/**
	 * @param {string} id Element id without the scy- prefix.
	 * @return {HTMLElement} The element.
	 */
	function $( id ) {
		return document.getElementById( 'scy-' + id );
	}

	/**
	 * Fills %s and %1$s style placeholders.
	 *
	 * @param {string} text Template.
	 * @return {string} Filled in.
	 */
	function fmt( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var next = 0;

		return text.replace( /%(?:(\d)\$)?s/g, function ( match, position ) {
			return String( args[ position ? position - 1 : next++ ] );
		} );
	}

	/**
	 * @param {number} bytes Size in bytes.
	 * @return {string} A size a person can read.
	 */
	function bytesLabel( bytes ) {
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
	 * @param {number} number A count.
	 * @return {string} With thousands separators.
	 */
	function count( number ) {
		return Number( number ).toLocaleString();
	}

	/**
	 * @param {string} tag  Element name.
	 * @param {string} cls  Class names.
	 * @param {string} text Text content.
	 * @return {HTMLElement} The new element.
	 */
	function el( tag, cls, text ) {
		var node = document.createElement( tag );

		if ( cls ) {
			node.className = cls;
		}

		if ( text ) {
			node.textContent = text;
		}

		return node;
	}

	function delay( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	/* ------------------------------------------------------------------
	 * Talking to the server
	 * --------------------------------------------------------------- */

	/**
	 * @param {FormData} body What to send.
	 * @return {Promise<Object>} The data the server answered with.
	 */
	function request( body ) {
		return fetch( data.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( response ) {
			return response.text().then( function ( text ) {
				var json = null;

				try {
					json = JSON.parse( text );
				} catch ( e ) {
					json = null;
				}

				if ( ! json ) {
					var lost = new Error( t.network );

					lost.network = true;
					throw lost;
				}

				if ( ! json.success ) {
					var refused = new Error( ( json.data && json.data.message ) || t.network );

					refused.data = json.data || {};
					throw refused;
				}

				return json.data;
			} );
		}, function () {
			var lost = new Error( t.network );

			lost.network = true;
			throw lost;
		} );
	}

	/**
	 * @param {string} action Action name without the sitecarry_ prefix.
	 * @param {Object} fields What to send.
	 * @return {Promise<Object>} The data the server answered with.
	 */
	function post( action, fields ) {
		var body = new FormData();

		body.append( 'action', 'sitecarry_' + action );
		body.append( 'nonce', data.nonce );

		Object.keys( fields || {} ).forEach( function ( name ) {
			body.append( name, fields[ name ] );
		} );

		return request( body );
	}

	/* ------------------------------------------------------------------
	 * Panes
	 * --------------------------------------------------------------- */

	var panes = [ 's1', 'xfer', 's2', 'run', 'done' ];
	var S     = { pkg: null, info: null, key: '', link: '', linkKey: '', import: false, ticket: '', loginUrl: cfg.loginUrl, safety: true };

	/**
	 * @param {string} name Pane to show.
	 * @param {number} step 0 package, 1 key, 2 restore, 3 all done.
	 */
	function show( name, step ) {
		panes.forEach( function ( pane ) {
			$( pane ).hidden = pane !== name;
		} );

		// "Nothing is changed until you confirm" stops being true once it has begun.
		$( 'warn' ).hidden = 'run' === name || 'done' === name;

		Array.prototype.forEach.call( $( 'steps' ).children, function ( item, index ) {
			item.className = index < step ? 'is-done' : ( index === step ? 'is-current' : '' );
		} );
	}

	/* ------------------------------------------------------------------
	 * Step 1: the source
	 * --------------------------------------------------------------- */

	var sources = [ 'upload', 'link', 'server' ];

	function chooseSource( name ) {
		sources.forEach( function ( source ) {
			$( 'src-' + source ).hidden = source !== name;
		} );

		if ( 'server' === name ) {
			scan();
		}
	}

	Array.prototype.forEach.call( document.querySelectorAll( 'input[name="scy-source"]' ), function ( radio ) {
		radio.addEventListener( 'change', function () {
			chooseSource( radio.value );
		} );
	} );

	/* ---- a transfer in progress ---- */

	var xfer = { cancelled: false, paused: false, resume: null, began: 0, sent: 0 };

	function xferOpen( title, name, size, canPause ) {
		xfer = { cancelled: false, paused: false, resume: null, began: Date.now(), sent: 0 };

		$( 'xfer-title' ).textContent = title;
		$( 'xfer-name' ).textContent = name;
		$( 'xfer-size' ).textContent = bytesLabel( size );
		$( 'xfer-fill' ).style.width = '0%';
		$( 'xfer-stat' ).textContent = '';
		$( 'xfer-error' ).hidden = true;
		$( 'xfer-note' ).textContent = t.resumeNote;
		$( 'xfer-pause' ).hidden = ! canPause;
		$( 'xfer-pause' ).textContent = t.pause;
		show( 'xfer', 0 );
	}

	function xferPaint( have, total, startedAt ) {
		var percent = Math.min( 100, Math.floor( have / total * 100 ) );
		var seconds = ( Date.now() - xfer.began ) / 1000;
		var rate    = seconds > 1 && xfer.sent > 0 ? xfer.sent / seconds : 0;
		var left    = rate > 0 ? Math.max( 1, Math.round( ( total - have ) / rate ) ) : 0;

		$( 'xfer-fill' ).style.width = percent + '%';
		$( 'xfer-stat' ).textContent = percent + '% · ' + bytesLabel( have ) + ' ' + t.of + ' ' + bytesLabel( total ) + ( left ? ' · ' + left + ' s' : '' );
	}

	function xferFailed( error ) {
		if ( error && error.cancelled ) {
			return;
		}

		$( 'xfer-error' ).hidden = false;
		$( 'xfer-error' ).querySelector( 'span' ).textContent = error.message;
	}

	$( 'xfer-pause' ).addEventListener( 'click', function () {
		xfer.paused = ! xfer.paused;
		$( 'xfer-pause' ).textContent = xfer.paused ? t.resume : t.pause;

		if ( ! xfer.paused && xfer.resume ) {
			xfer.resume();
			xfer.resume = null;
		}
	} );

	$( 'xfer-cancel' ).addEventListener( 'click', function () {
		xfer.cancelled = true;

		if ( xfer.resume ) {
			xfer.resume();
		}

		show( 's1', 0 );
	} );

	/**
	 * @return {Promise} Settles when a paused transfer is resumed.
	 */
	function whenResumed() {
		return new Promise( function ( resolve ) {
			xfer.resume = resolve;
		} );
	}

	function cancelled() {
		var error = new Error( t.cancelled );

		error.cancelled = true;

		return error;
	}

	/* ---- upload, in pieces ---- */

	function cyrb53( text, seed ) {
		var h1 = 0xdeadbeef ^ seed;
		var h2 = 0x41c6ce57 ^ seed;

		for ( var i = 0, ch; i < text.length; i++ ) {
			ch = text.charCodeAt( i );
			h1 = Math.imul( h1 ^ ch, 2654435761 );
			h2 = Math.imul( h2 ^ ch, 1597334677 );
		}

		h1 = Math.imul( h1 ^ ( h1 >>> 16 ), 2246822507 ) ^ Math.imul( h2 ^ ( h2 >>> 13 ), 3266489909 );
		h2 = Math.imul( h2 ^ ( h2 >>> 16 ), 2246822507 ) ^ Math.imul( h1 ^ ( h1 >>> 13 ), 3266489909 );

		return 4294967296 * ( 2097151 & h2 ) + ( h1 >>> 0 );
	}

	function hex16( number ) {
		var text = number.toString( 16 );

		while ( text.length < 16 ) {
			text = '0' + text;
		}

		return text.slice( -16 );
	}

	/**
	 * The same file gets the same name every time, which is what lets a dropped upload
	 * carry on from where it stopped when the person chooses the file again.
	 *
	 * @param {File} file The file.
	 * @return {string} 32 hex characters.
	 */
	function uploadName( file ) {
		var text = file.name + '|' + file.size + '|' + file.lastModified;

		return hex16( cyrb53( text, 1 ) ) + hex16( cyrb53( text, 2 ) );
	}

	/**
	 * @param {File}   file    The archive.
	 * @param {string} name    Upload name.
	 * @param {number} have    Bytes the server holds.
	 * @param {number} retries Failures in a row.
	 * @return {Promise} Settles when every byte is there.
	 */
	function sendFrom( file, name, have, retries ) {
		if ( xfer.cancelled ) {
			return Promise.reject( cancelled() );
		}

		if ( have >= file.size ) {
			return Promise.resolve();
		}

		if ( xfer.paused ) {
			return whenResumed().then( function () {
				return sendFrom( file, name, have, retries );
			} );
		}

		var body = new FormData();

		body.append( 'action', 'sitecarry_import_chunk' );
		body.append( 'nonce', data.nonce );
		body.append( 'upload', name );
		body.append( 'offset', have );
		body.append( 'total', file.size );
		body.append( 'chunk', file.slice( have, Math.min( have + cfg.piece, file.size ) ), 'piece' );

		return request( body ).then( function ( reply ) {
			xfer.sent += reply.have - have;
			xferPaint( reply.have, file.size );

			return sendFrom( file, name, reply.have, 0 );
		}, function ( error ) {
			if ( retries >= 3 ) {
				throw error;
			}

			// The server says how much it has; carry on from there.
			if ( error.data && 'number' === typeof error.data.have ) {
				return sendFrom( file, name, error.data.have, retries + 1 );
			}

			if ( error.network ) {
				return delay( 1500 * ( retries + 1 ) ).then( function () {
					return post( 'import_chunk', { upload: name, probe: '1' } );
				} ).then( function ( reply ) {
					return sendFrom( file, name, reply.have, retries + 1 );
				} );
			}

			throw error;
		} );
	}

	/**
	 * @param {File} file What was chosen or dropped.
	 */
	function startUpload( file ) {
		var name = uploadName( file );

		if ( ! /\.zip$/i.test( file.name ) ) {
			xferOpen( t.uploading, file.name, file.size, true );
			xferFailed( new Error( t.notZip ) );

			return;
		}

		xferOpen( t.uploading, file.name, file.size, true );

		post( 'import_chunk', { upload: name, probe: '1' } ).then( function ( reply ) {
			xferPaint( reply.have, file.size );

			return sendFrom( file, name, reply.have, 0 );
		} ).then( function () {
			$( 'xfer-stat' ).textContent = t.checking;

			return post( 'import_finish', { upload: name, total: file.size, name: file.name } );
		} ).then( toKey ).catch( xferFailed );
	}

	$( 'file' ).addEventListener( 'change', function () {
		if ( this.files && this.files[ 0 ] ) {
			startUpload( this.files[ 0 ] );
			this.value = '';
		}
	} );

	[ 'dragenter', 'dragover' ].forEach( function ( type ) {
		$( 'drop' ).addEventListener( type, function ( event ) {
			event.preventDefault();
			$( 'drop' ).classList.add( 'is-over' );
		} );
	} );

	[ 'dragleave', 'drop' ].forEach( function ( type ) {
		$( 'drop' ).addEventListener( type, function ( event ) {
			event.preventDefault();
			$( 'drop' ).classList.remove( 'is-over' );
		} );
	} );

	$( 'drop' ).addEventListener( 'drop', function ( event ) {
		if ( event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files[ 0 ] ) {
			startUpload( event.dataTransfer.files[ 0 ] );
		}
	} );

	/* ---- a migration link ---- */

	var linkInfo = null;

	function linkError( message ) {
		$( 'link-error' ).hidden = ! message;
		$( 'link-error' ).querySelector( 'span' ).textContent = message || '';
	}

	function linkReset() {
		linkInfo = null;
		$( 'link-found' ).hidden = true;
		$( 'link-go' ).hidden = true;
		linkError( '' );
	}

	$( 'link' ).addEventListener( 'input', linkReset );
	$( 'link-key' ).addEventListener( 'input', linkReset );

	$( 'link-check' ).addEventListener( 'click', function () {
		var button = this;

		linkReset();
		button.disabled = true;

		post( 'import_link_check', { url: $( 'link' ).value.trim(), key: $( 'link-key' ).value.trim() } ).then( function ( info ) {
			linkInfo = info;

			var found = $( 'link-found' );

			found.querySelector( 'strong' ).textContent = fmt( t.linkWorks, info.site );
			found.querySelectorAll( 'span > span' )[ 0 ].textContent = fmt( t.linkFacts, count( info.files ), info.size, info.created );
			found.hidden = false;
			$( 'link-go' ).hidden = false;
		} ).catch( function ( error ) {
			linkError( error.message );
		} ).then( function () {
			button.disabled = false;
		} );
	} );

	function linkLoop( url, key ) {
		if ( xfer.cancelled ) {
			return Promise.reject( cancelled() );
		}

		if ( xfer.paused ) {
			return whenResumed().then( function () {
				return linkLoop( url, key );
			} );
		}

		return post( 'import_link_fetch', { url: url, key: key } ).then( function ( reply ) {
			if ( reply.done ) {
				return reply.package;
			}

			xfer.sent = reply.have;
			xferPaint( reply.have, reply.total );

			return linkLoop( url, key );
		}, function ( error ) {
			// A dropped connection is not the end of the download: it is kept in pieces.
			if ( error.network ) {
				return delay( 2000 ).then( function () {
					return linkLoop( url, key );
				} );
			}

			throw error;
		} );
	}

	$( 'link-go' ).addEventListener( 'click', function () {
		var url = $( 'link' ).value.trim();
		var key = $( 'link-key' ).value.trim();

		if ( ! linkInfo ) {
			return;
		}

		S.key = key;
		xferOpen( t.downloading, linkInfo.id + '_archive.zip', linkInfo.bytes, true );

		linkLoop( url, key ).then( function ( pkg ) {
			$( 'xfer-stat' ).textContent = t.checking;

			return toKey( pkg );
		} ).catch( xferFailed );
	} );

	/* ---- a package already here ---- */

	function scan() {
		$( 'scan-note' ).textContent = '';

		post( 'import_scan', {} ).then( function ( reply ) {
			var list = $( 'packages' );

			list.textContent = '';

			reply.packages.forEach( function ( pkg ) {
				var item = el( 'li' );
				var text = el( 'div' );

				text.appendChild( el( 'strong', '', pkg.when ) );
				text.appendChild( el( 'span', '', count( pkg.files ) + ' ' + t.filesWord + ' · ' + pkg.size + ' · ' + ( pkg.elsewhere ? pkg.from : t.fromHere ) ) );
				item.appendChild( text );

				var use = el( 'button', 'sitecarry-btn sitecarry-btn-primary', t.useThis );

				use.type = 'button';
				use.addEventListener( 'click', function () {
					toKey( pkg );
				} );
				item.appendChild( use );
				list.appendChild( item );
			} );

			$( 'scan-note' ).textContent = reply.packages.length ? reply.notes.join( ' ' ) : t.noneFound + ' ' + reply.notes.join( ' ' );
		} ).catch( function ( error ) {
			$( 'scan-note' ).textContent = error.message;
		} );
	}

	$( 'scan' ).addEventListener( 'click', scan );

	/* ------------------------------------------------------------------
	 * Step 2: the key, and what this site says about the package
	 * --------------------------------------------------------------- */

	var inspecting = 0;

	function toKey( pkg ) {
		S.pkg  = pkg;
		S.info = null;

		$( 'pkg-when' ).textContent = fmt( t.packageOf, pkg.when );
		$( 'pkg-name' ).textContent = pkg.name;
		$( 'pkg-from' ).textContent = pkg.from;
		$( 'pkg-files' ).textContent = count( pkg.files );
		$( 'pkg-size' ).textContent = pkg.size;
		$( 'pkg-wp' ).textContent = pkg.wp + ( pkg.php ? ' · PHP ' + pkg.php : '' );
		$( 'key' ).value = S.key;
		$( 'review' ).disabled = true;
		$( 'checks' ).textContent = '';

		keyPill( '', t.keyUnchecked );
		show( 's2', 1 );
		inspect();
	}

	function keyPill( tone, text ) {
		var pill = $( 'key-state' );

		pill.className = 'sitecarry-pill' + ( tone ? ' is-' + tone : '' );
		pill.textContent = text;
	}

	function check( tone, title, detail ) {
		var item = el( 'li', 'is-' + tone );
		var mark = el( 'i' );
		var body = el( 'span', '', title );

		mark.textContent = 'bad' === tone ? '!' : ( 'info' === tone ? 'i' : '✓' );

		if ( detail ) {
			body.appendChild( el( 'small', '', detail ) );
		}

		item.appendChild( mark );
		item.appendChild( body );

		return item;
	}

	function inspect() {
		var ticket = ++inspecting;
		var key    = $( 'key' ).value.trim();

		post( 'import_inspect', { id: S.pkg.id, key: key } ).then( function ( info ) {
			if ( ticket !== inspecting ) {
				return;
			}

			S.info = info;
			S.key  = key;

			var list = $( 'checks' );

			list.textContent = '';

			if ( info.problems.length ) {
				info.problems.forEach( function ( problem ) {
					list.appendChild( check( 'bad', problem ) );
				} );
			} else {
				list.appendChild( check( 'good', t.roomOk, info.free ? fmt( t.roomDetail, info.free, info.needed ) : '' ) );
				list.appendChild( check( 'good', t.renameOk, t.renameDetail ) );
				list.appendChild( check( 'good', t.writeOk ) );
			}

			list.appendChild( check( 'info', fmt( t.versions, info.wp || '?', info.php || '?', info.here.wp, info.here.php ) ) );

			// MySQL 8 onto MariaDB and the other way round: said before the import.
			if ( info.collations && info.collations.length ) {
				list.appendChild( check(
					'good',
					fmt( t.collations, info.db_from || '?', info.db_here || '?' ),
					info.collations.map( function ( c ) {
						return c.from + ' → ' + c.to;
					} ).join( ' · ' )
				) );
			}
			list.appendChild( check( 'info', info.elsewhere ? fmt( t.elsewhere, info.from, info.here.host ) : t.sameSite, info.elsewhere ? t.elsewhereNote : '' ) );

			if ( 'ok' === info.key ) {
				keyPill( 'good', t.keyOk );
			} else if ( 'on_file' === info.key ) {
				keyPill( 'good', t.keyOnFile );
			} else if ( 'wrong' === info.key ) {
				keyPill( 'bad', t.keyWrong );
			} else {
				keyPill( '', t.keyUnchecked );
			}

			$( 'review' ).disabled = !! info.problems.length || ( 'ok' !== info.key && 'on_file' !== info.key );
		} ).catch( function ( error ) {
			if ( ticket === inspecting ) {
				keyPill( 'bad', error.message );
				$( 'review' ).disabled = true;
			}
		} );
	}

	var keyTimer = 0;

	$( 'key' ).addEventListener( 'input', function () {
		window.clearTimeout( keyTimer );
		$( 'review' ).disabled = true;

		keyTimer = window.setTimeout( inspect, 450 );
	} );

	$( 'back' ).addEventListener( 'click', function () {
		show( 's1', 0 );
	} );

	/* ------------------------------------------------------------------
	 * Review, then restore
	 * --------------------------------------------------------------- */

	var dialog = $( 'dialog' );

	$( 'review' ).addEventListener( 'click', function () {
		var info = S.info;

		$( 'dialog-title' ).textContent = fmt( t.reviewTitle, S.pkg.when );
		$( 'dialog-loss' ).textContent = fmt( t.reviewLoss, info.here.host );
		$( 'addr-from' ).textContent = info.from;
		$( 'addr-to' ).textContent = info.here.host;
		$( 'dialog-addresses' ).hidden = ! info.elsewhere;
		$( 'dialog-signout' ).hidden = ! info.elsewhere;
		$( 'safety' ).checked = true;
		dialog.showModal();
	} );

	$( 'dialog-cancel' ).addEventListener( 'click', function () {
		dialog.close();
	} );

	$( 'dialog-go' ).addEventListener( 'click', function () {
		S.safety = $( 'safety' ).checked;
		dialog.close();
		startRestore();
	} );

	/* ---- the run ---- */

	var rows = [];

	function runRows( safety, elsewhere ) {
		var list = [
			{ key: 'safety', label: t.stepSafety, on: safety },
			{ key: 'database', label: t.stepDatabase, on: true },
			{ key: 'replace', label: t.stepReplace, on: elsewhere },
			{ key: 'swap', label: t.stepSwap, on: true },
			{ key: 'files', label: t.stepFiles, on: true },
			{ key: 'finish', label: t.stepFinish, on: true }
		].filter( function ( row ) {
			return row.on;
		} );

		var holder = $( 'run-list' );

		holder.textContent = '';

		list.forEach( function ( row ) {
			row.node = el( 'li', 'is-todo' );
			row.mark = el( 'i' );
			row.name = el( 'b', '', row.label );
			row.note = el( 'em' );
			row.node.appendChild( row.mark );
			row.node.appendChild( row.name );
			row.node.appendChild( row.note );
			holder.appendChild( row.node );
		} );

		return list;
	}

	function runOpen( safety, elsewhere ) {
		rows = runRows( safety, elsewhere );
		$( 'run-fail' ).hidden = true;
		$( 'run-reload' ).hidden = true;
		$( 'run-resume' ).hidden = true;
		$( 'run-label' ).textContent = t.running;
		$( 'run-step' ).textContent = '';
		$( 'run-count' ).textContent = '';
		$( 'run-bar' ).classList.add( 'is-indeterminate' );
		$( 'run-fill' ).style.width = '';
		show( 'run', 2 );
	}

	function runPaint( state ) {
		var at = -1;

		rows.forEach( function ( row, index ) {
			if ( row.key === state.step ) {
				at = index;
			}
		} );

		// A step the engine skipped (no safety backup, nothing to rewrite) is not in
		// the list at all, so the position is among the rows that exist.
		rows.forEach( function ( row, index ) {
			var status = state.done ? 'done' : ( index < at ? 'done' : ( index === at ? 'current' : 'todo' ) );

			row.node.className = 'is-' + status;
			row.mark.textContent = 'done' === status ? '✓' : '';
			row.note.textContent = '';
		} );

		if ( ! state.done && at > -1 ) {
			rows[ at ].note.textContent = '';
			$( 'run-label' ).textContent = rows[ at ].label;
			$( 'run-step' ).textContent = fmt( t.stepOf, at + 1, rows.length );
		}

		var percent = null;
		var detail  = '';

		if ( 'files' === state.step && state.entries > 0 ) {
			percent = Math.floor( state.entry / state.entries * 100 );
			detail  = fmt( t.filesOf, count( state.entry ), count( state.entries ) );
		} else if ( 'replace' === state.step && state.tables > 0 ) {
			percent = Math.floor( state.table / state.tables * 100 );
			detail  = fmt( t.tablesOf, count( state.table ), count( state.tables ) );
		}

		$( 'run-bar' ).classList.toggle( 'is-indeterminate', null === percent && ! state.done );
		$( 'run-fill' ).style.width = state.done ? '100%' : ( null === percent ? '' : percent + '%' );
		$( 'run-count' ).textContent = state.done ? '' : detail;

		rows.forEach( function ( row ) {
			if ( 'safety' === row.key && row.node.className === 'is-done' ) {
				row.note.textContent = t.keptTwoDays;
			}
		} );
	}

	/**
	 * One slice of the restore, tried again on a dropped connection: every slice
	 * carries on from where the last one stopped, so asking twice costs nothing.
	 *
	 * @param {number} tries Failures in a row.
	 * @return {Promise<Object>} What the server reported.
	 */
	function tick( tries ) {
		var action = S.import ? 'import_tick' : 'restore';
		var fields = S.import ? { id: S.pkg.id, ticket: S.ticket } : { id: S.pkg.id };

		return post( action, fields ).catch( function ( error ) {
			if ( error.network && tries < 4 ) {
				return delay( 2000 * ( tries + 1 ) ).then( function () {
					return tick( tries + 1 );
				} );
			}

			throw error;
		} );
	}

	function drive() {
		return tick( 0 ).then( function ( state ) {
			runPaint( state );

			if ( ! state.done ) {
				return drive();
			}

			return finished( state );
		} );
	}

	function remember() {
		try {
			window.sessionStorage.setItem( 'sitecarryImport', JSON.stringify( { id: S.pkg.id, ticket: S.ticket, loginUrl: S.loginUrl, safety: S.safety, when: S.pkg.when } ) );
		} catch ( e ) {
			// Private windows can refuse storage; the restore does not depend on it.
		}
	}

	function forget() {
		try {
			window.sessionStorage.removeItem( 'sitecarryImport' );
		} catch ( e ) {
			// Nothing was kept.
		}
	}

	function startRestore() {
		runOpen( S.safety, !! S.info.elsewhere );

		post( 'import_start', { id: S.pkg.id, key: S.key, safety: S.safety ? '1' : '' } ).then( function ( reply ) {
			S.import   = !! reply.import;
			S.ticket   = reply.ticket;
			S.loginUrl = reply.loginUrl || cfg.loginUrl;

			if ( S.import ) {
				remember();
			}

			return drive();
		} ).catch( runStopped );
	}

	function finished( state ) {
		forget();

		var stats = $( 'done-stats' );

		stats.textContent = '';

		[
			[ count( state.files ), t.statFiles ],
			[ state.import ? count( state.rows ) : '—', t.statRows ],
			[ S.safety ? t.twoDays : '—', t.statSafety ]
		].forEach( function ( pair ) {
			var box = el( 'div' );

			box.appendChild( el( 'b', '', pair[ 0 ] ) );
			box.appendChild( el( 'span', '', pair[ 1 ] ) );
			stats.appendChild( box );
		} );

		$( 'done-lede' ).textContent = fmt( t.nowHolds, S.info ? S.info.here.host : cfg.host, S.pkg.when );
		$( 'done-signout' ).hidden = ! S.import;
		$( 'done-login' ).href = S.loginUrl;
		$( 'done-login' ).hidden = ! S.import;
		show( 'done', 3 );

		if ( ! S.import ) {
			window.setTimeout( function () {
				window.location.reload();
			}, 1800 );
		}
	}

	function runStopped( error ) {
		var info = error.data;

		rows.forEach( function ( row ) {
			if ( row.node.className === 'is-current' ) {
				row.node.className = 'is-failed';
				row.mark.textContent = '!';
			}
		} );

		$( 'run-bar' ).classList.remove( 'is-indeterminate' );
		$( 'run-fail' ).hidden = false;
		$( 'run-fail' ).querySelector( 'span' ).textContent = error.message + ' ' + (
			info && 'undefined' !== typeof info.swapped ? ( info.swapped ? t.stoppedSwapped : t.stoppedClean ) : t.lostContact
		);
		$( 'run-reload' ).hidden = false;
		$( 'run-resume' ).hidden = ! ( info && 'undefined' !== typeof info.swapped );

		if ( info ) {
			forget();
		}
	}

	$( 'run-reload' ).addEventListener( 'click', function () {
		window.location.reload();
	} );

	/**
	 * Carries a restore that stopped on from where it stopped.
	 *
	 * @param {string} id   Package id.
	 * @param {string} when When the package was made.
	 */
	function carryOn( id, when ) {
		$( 'stopped' ).hidden = true;
		$( 'run-resume' ).hidden = true;

		post( 'import_resume', { id: id } ).then( function ( reply ) {
			S.pkg      = { id: id, when: when || ( S.pkg ? S.pkg.when : '' ) };
			S.import   = !! reply.import;
			S.ticket   = reply.ticket;
			S.loginUrl = reply.loginUrl || cfg.loginUrl;
			S.safety   = !! reply.safety;

			if ( S.import ) {
				remember();
			}

			runOpen( S.safety, S.import );

			return drive();
		} ).catch( runStopped );
	}

	$( 'run-resume' ).addEventListener( 'click', function () {
		carryOn( S.pkg.id, S.pkg.when );
	} );

	$( 'stopped-resume' ).addEventListener( 'click', function () {
		carryOn( cfg.stopped.id, cfg.stopped.when );
	} );

	/**
	 * A restore that stopped is offered first, before anything else on the page.
	 */
	function showStopped() {
		var stopped = cfg.stopped;

		if ( ! stopped || ! stopped.id ) {
			return;
		}

		$( 'stopped-title' ).textContent = fmt( t.stoppedTitle, stopped.when );
		$( 'stopped-text' ).textContent = ( stopped.error ? stopped.error + ' ' : '' ) + ( stopped.swapped ? t.stoppedSwapped : t.stoppedClean );
		$( 'stopped' ).hidden = false;
	}

	/* ------------------------------------------------------------------
	 * A restore that was already running when this page opened
	 * --------------------------------------------------------------- */

	( function resume() {
		var saved = null;

		try {
			saved = JSON.parse( window.sessionStorage.getItem( 'sitecarryImport' ) || 'null' );
		} catch ( e ) {
			saved = null;
		}

		if ( ! cfg.running ) {
			forget();
			showStopped();

			return;
		}

		S.pkg  = { id: cfg.running, when: saved ? saved.when : '' };
		S.info = null;

		if ( saved && saved.id === cfg.running ) {
			S.import   = true;
			S.ticket   = saved.ticket;
			S.loginUrl = saved.loginUrl;
			S.safety   = saved.safety;
		}

		runOpen( S.safety, S.import );
		drive().catch( runStopped );
	}() );
}() );
