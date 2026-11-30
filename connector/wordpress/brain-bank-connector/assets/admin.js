/* Brain Bank Connector: sends a family one part per request, and applies a change batch a page of products per request, so no request runs long. */
( function () {
	'use strict';

	var cfg = window.bbcAdmin;
	if ( ! cfg ) {
		return;
	}

	var busy = false;

	function format( text, values ) {
		var i = 0;
		return text.replace( /%(\d\$)?s/g, function ( match, pos ) {
			var index = pos ? parseInt( pos, 10 ) - 1 : i++;
			return values[ index ];
		} );
	}

	function step( data ) {
		var body = new FormData();
		body.append( 'action', 'bbc_step' );
		body.append( 'nonce', cfg.nonce );
		Object.keys( data ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );
		return fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.json().catch( function () {
					return { success: false, data: { retry: true, message: 'HTTP ' + response.status } };
				} );
			} )
			.catch( function ( error ) {
				return { success: false, data: { retry: true, message: String( error ) } };
			} );
	}

	function wait( seconds, text, show ) {
		return new Promise( function ( resolve ) {
			var left = seconds;
			show( format( text, [ left ] ) );
			var timer = setInterval( function () {
				left -= 1;
				if ( left <= 0 ) {
					clearInterval( timer );
					resolve();
				} else {
					show( format( text, [ left ] ) );
				}
			}, 1000 );
		} );
	}

	/*
	 * Runs one step, waiting and trying again up to 5 times when Brain Bank is
	 * busy, out of reach, or being updated after a deploy (it then says how long
	 * to wait: Retry-After, usually 30 seconds). Waits 5, 10, 20, 40, 60 seconds,
	 * or longer when Brain Bank asks for longer.
	 */
	function withRetry( data, show ) {
		var tries = 0;
		function attempt() {
			return step( data ).then( function ( result ) {
				if ( result.success || ! result.data || ! result.data.retry || tries >= 5 ) {
					return result;
				}
				tries += 1;
				var asked = parseInt( result.data.wait, 10 ) || 0;
				var seconds = Math.min( 120, Math.max( Math.min( 60, 5 * Math.pow( 2, tries - 1 ) ), asked ) );
				return wait( seconds, result.data.updating ? cfg.text.updating : cfg.text.waiting, show ).then( attempt );
			} );
		}
		return attempt();
	}

	function run( row, restart ) {
		var termId = row.getAttribute( 'data-term' );
		var state = row.querySelector( '.bbc-state' );
		var buttons = row.querySelectorAll( 'button' );
		var show = function ( text ) {
			state.textContent = text;
		};
		var stop = function ( message, failed ) {
			show( message || cfg.text.stopped );
			row.classList.toggle( 'is-failed', !! failed );
			busy = false;
			buttons.forEach( function ( b ) {
				b.disabled = false;
			} );
		};

		busy = true;
		row.classList.remove( 'is-failed', 'is-done' );
		buttons.forEach( function ( b ) {
			b.disabled = true;
		} );
		show( cfg.text.starting );

		function next( view, rounds ) {
			if ( view.status === 'complete' && view.files && view.files.status === 'sending' ) {
				show( format( cfg.text.files, [ view.files.done, view.files.products ] ) );
				return withRetry( { op: 'files', term_id: termId }, show ).then( function ( result ) {
					return result.success ? next( result.data, rounds ) : stop( result.data && result.data.message );
				} );
			}
			if ( view.status === 'complete' ) {
				row.classList.add( 'is-done' );
				var send = row.querySelector( '.bbc-send' );
				send.textContent = send.getAttribute( 'data-send-label' ) || send.textContent;
				var again = row.querySelector( '.bbc-restart' );
				if ( again ) {
					again.remove();
				}
				return stop( view.files && view.files.text ? view.message + ' ' + view.files.text : view.message, view.files && view.files.status === 'failed' );
			}
			if ( view.status === 'failed' ) {
				return stop( view.message, true );
			}
			if ( view.pending.length ) {
				var number = view.pending[ 0 ];
				show( format( cfg.text.progress, [ view.sent + 1, view.chunks ] ) );
				return withRetry( { op: 'chunk', term_id: termId, number: number }, show ).then( function ( result ) {
					return result.success ? next( result.data, rounds ) : stop( result.data && result.data.message );
				} );
			}
			if ( rounds > 3 ) {
				return stop( view.message );
			}
			show( cfg.text.finishing );
			return withRetry( { op: 'finish', term_id: termId }, show ).then( function ( result ) {
				return result.success ? next( result.data, rounds + 1 ) : stop( result.data && result.data.message );
			} );
		}

		withRetry( { op: 'start', term_id: termId, restart: restart ? 1 : 0 }, show ).then( function ( result ) {
			if ( ! result.success ) {
				return stop( result.data && result.data.message );
			}
			return next( result.data, 0 );
		} );
	}

	/*
	 * A change batch: start (or resume), then one page of products per request,
	 * the clean-up of a full batch, and the report to Brain Bank.
	 */
	function sync( button ) {
		var number = button.getAttribute( 'data-number' );
		var mode = button.getAttribute( 'data-mode' );
		var state = document.getElementById( 'bbc-sync-state' );
		var buttons = document.querySelectorAll( '.bbc-sync-run, .bbc-send, .bbc-restart' );
		var show = function ( text ) {
			state.textContent = text;
		};
		var stop = function ( message, failed ) {
			show( message || cfg.text.syncStopped );
			state.classList.toggle( 'bbc-bad', !! failed );
			busy = false;
			buttons.forEach( function ( b ) {
				b.disabled = false;
			} );
		};
		var after = function ( result ) {
			return result.success ? next( result.data ) : stop( result.data && result.data.message, true );
		};

		function next( view ) {
			if ( view.step === 'pages' ) {
				show( format( view.mode === 'undo' ? cfg.text.undoing : cfg.text.applying, [ view.done, view.total ] ) );
				return withRetry( { op: 'sync_page' }, show ).then( after );
			}
			if ( view.step === 'cleanup' ) {
				show( cfg.text.clearing );
				return withRetry( { op: 'sync_cleanup' }, show ).then( after );
			}
			if ( view.step === 'finish' ) {
				show( cfg.text.reporting );
				return withRetry( { op: 'sync_finish' }, show ).then( after );
			}
			busy = false;
			show( view.message );
			// The screen shows the new state of the batches.
			window.setTimeout( function () {
				window.location.reload();
			}, 2500 );
		}

		busy = true;
		state.classList.remove( 'bbc-bad' );
		buttons.forEach( function ( b ) {
			b.disabled = true;
		} );
		show( cfg.text.starting );
		withRetry( { op: 'sync_start', number: number, mode: mode }, show ).then( after );
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! target.closest || busy ) {
			return;
		}
		// Not named "run": a var of that name in this handler would hide run() below (0.5.0 bug: Send did nothing).
		var batchButton = target.closest( '.bbc-sync-run' );
		if ( batchButton ) {
			if ( batchButton.getAttribute( 'data-mode' ) !== 'undo' || window.confirm( format( cfg.text.confirmUndo, [ batchButton.getAttribute( 'data-number' ) ] ) ) ) {
				sync( batchButton );
			}
			return;
		}
		var row = target.closest( '.bbc-families tr[data-term]' );
		if ( ! row ) {
			return;
		}
		if ( target.closest( '.bbc-send' ) ) {
			run( row, false );
		} else if ( target.closest( '.bbc-restart' ) && window.confirm( cfg.text.restart ) ) {
			run( row, true );
		}
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( busy ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );
}() );
