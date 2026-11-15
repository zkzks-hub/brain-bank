/**
 * The website chat box (Brain Bank Connector). Plain JavaScript, no library.
 *
 * Talks to this site's own relay (/wp-json/brain-bank/v1/advisor/) only.
 * Everything Brain Bank says is put on the page as text, never as HTML.
 * The conversation is kept in sessionStorage, so it carries on from page to
 * page in the same tab and is gone when the tab is closed.
 *
 * Analytics: events go to the site's dataLayer (Google Tag Manager):
 * advisor_open, advisor_start, advisor_message, advisor_handoff_offered,
 * advisor_product_click, advisor_handoff_click, advisor_enquiry_sent and
 * advisor_fallback. They carry the conversation reference (advisor_ref),
 * never the visitor's words.
 */
( function () {
	'use strict';

	var C = window.bbcAdvisor;
	if ( ! C || ! window.fetch || ! window.JSON ) {
		return;
	}
	var T = C.text || {};
	var KEY = 'bbcAdvisor';
	var BRIEF = 'bbcAdvisorBrief';
	/** A conversation is over after two quiet hours (Brain Bank's rule); a brief is offered for one hour. */
	var IDLE = 2 * 3600 * 1000;
	var BRIEF_LIFE = 3600 * 1000;
	var FORMS = '.elementor-form, .wpcf7-form, .wpforms-form, .gform_wrapper form, form[data-bbc-enquiry]';

	/* ------------------------------------------------------------------
	 * Small helpers
	 * ---------------------------------------------------------------- */

	var store = {
		get: function ( k ) {
			try {
				return JSON.parse( window.sessionStorage.getItem( k ) );
			} catch ( e ) {
				return null;
			}
		},
		set: function ( k, v ) {
			try {
				window.sessionStorage.setItem( k, JSON.stringify( v ) );
			} catch ( e ) {}
		},
		del: function ( k ) {
			try {
				window.sessionStorage.removeItem( k );
			} catch ( e ) {}
		}
	};

	function fmt( text ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		return String( text || '' ).replace( /%(\d)\$s|%s/g, function ( m, n ) {
			return String( n ? args[ n - 1 ] : args.shift() );
		} );
	}

	/** An element with attributes and children; strings become text nodes. */
	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( k ) {
			var v = attrs[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k === 'text' ) {
				node.textContent = v;
			} else if ( k.indexOf( 'on' ) === 0 ) {
				node.addEventListener( k.slice( 2 ), v );
			} else {
				node.setAttribute( k, v === true ? '' : String( v ) );
			}
		} );
		( children || [] ).forEach( function ( c ) {
			if ( c !== null && c !== undefined && c !== false ) {
				node.appendChild( typeof c === 'string' ? document.createTextNode( c ) : c );
			}
		} );
		return node;
	}

	function svg( paths ) {
		var ns = 'http://www.w3.org/2000/svg';
		var s = document.createElementNS( ns, 'svg' );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'aria-hidden', 'true' );
		s.setAttribute( 'focusable', 'false' );
		s.setAttribute( 'class', 'bbc-a-icon' );
		paths.forEach( function ( d ) {
			var p = document.createElementNS( ns, 'path' );
			p.setAttribute( 'd', d );
			s.appendChild( p );
		} );
		return s;
	}

	var ICON = {
		chat: [ 'M4.5 5h15v10.5H10L5.5 19.5v-4h-1z', 'M8.5 9h7M8.5 12h4.5' ],
		close: [ 'M6 6l12 12M18 6 6 18' ],
		send: [ 'M4 12 20 4l-4 16-4-6.5z', 'M12 13.5 20 4' ],
		up: [ 'M7 11v9H4v-9z', 'M7 11l4-7c1.5 0 2.5 1 2.2 2.6L12.6 10H19a1.5 1.5 0 0 1 1.5 1.8l-1.4 6.6A2 2 0 0 1 17.1 20H7' ],
		down: [ 'M7 13V4H4v9z', 'M7 13l4 7c1.5 0 2.5-1 2.2-2.6L12.6 14H19a1.5 1.5 0 0 0 1.5-1.8l-1.4-6.6A2 2 0 0 0 17.1 4H7' ],
		team: [ 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM3 20a6 6 0 0 1 12 0', 'M16 4.5a3.5 3.5 0 0 1 0 6.5M18 14.5a6 6 0 0 1 3 5.5' ]
	};

	function track( event, extra ) {
		var data = { event: event };
		if ( state && state.ref ) {
			data.advisor_ref = state.ref;
		}
		Object.keys( extra || {} ).forEach( function ( k ) {
			data[ k ] = extra[ k ];
		} );
		window.dataLayer = window.dataLayer || [];
		window.dataLayer.push( data );
	}

	/** The visitor's page, without query and fragment. */
	function page() {
		return window.location.origin + window.location.pathname;
	}

	function sleep( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	/** One call to the relay: resolves {status, data, retry}; never rejects. Status 0 = out of reach, -1 = too slow. */
	function call( action, body, timeout ) {
		var ctrl = window.AbortController ? new window.AbortController() : null;
		var timer = ctrl ? window.setTimeout( function () {
			ctrl.abort();
		}, timeout ) : 0;
		return window.fetch( C.api + action, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify( body || {} ),
			signal: ctrl ? ctrl.signal : undefined
		} ).then( function ( r ) {
			return r.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				return { status: r.status, data: data || {}, retry: parseInt( r.headers.get( 'Retry-After' ), 10 ) || 0 };
			} );
		}, function ( e ) {
			return { status: e && e.name === 'AbortError' ? -1 : 0, data: {}, retry: 0 };
		} ).then( function ( result ) {
			window.clearTimeout( timer );
			return result;
		} );
	}

	/* ------------------------------------------------------------------
	 * State
	 * ---------------------------------------------------------------- */

	var state = store.get( KEY );
	if ( ! state || state.v !== 1 || ! state.lastAt || Date.now() - state.lastAt > IDLE ) {
		state = { v: 1, items: [], lastAt: Date.now() };
	}

	function save() {
		state.lastAt = Date.now();
		// The last 30 lines are enough to carry on; the rest stays in Brain Bank.
		state.items = state.items.slice( -30 );
		store.set( KEY, state );
	}

	/* ------------------------------------------------------------------
	 * The enquiry form: fill in the brief, carry the conversation
	 * ---------------------------------------------------------------- */

	function findForm() {
		var form = null;
		try {
			form = document.querySelector( C.form || FORMS );
		} catch ( e ) {
			form = document.querySelector( FORMS );
		}
		return form && form.tagName !== 'FORM' ? form.querySelector( 'form' ) : form;
	}

	function messageField( form ) {
		var field = null;
		if ( C.field ) {
			try {
				field = document.querySelector( C.field );
			} catch ( e ) {}
		}
		return field || form.querySelector( 'textarea[name*="message" i]' ) || form.querySelector( 'textarea' );
	}

	/** Put the brief in the form; true when the form was found. */
	function fillForm( pending ) {
		var form = findForm();
		if ( ! form ) {
			return false;
		}
		var hidden = form.querySelector( 'input[name="' + C.hidden + '"]' );
		if ( ! hidden ) {
			hidden = el( 'input', { type: 'hidden', name: C.hidden } );
			form.appendChild( hidden );
		}
		hidden.value = pending.conversation || '';
		var field = messageField( form );
		if ( field && pending.brief && field.value.indexOf( pending.brief ) === -1 ) {
			field.value = pending.brief + ( field.value ? '\n\n' + field.value : '' );
			field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		}
		if ( ! form.querySelector( '.bbc-a-notice' ) ) {
			form.insertBefore( el( 'p', { class: 'bbc-a-notice', role: 'status', text: T.prefilled } ), form.firstChild );
		}
		form.addEventListener( 'submit', function () {
			var p = store.get( BRIEF );
			if ( p ) {
				p.submitted = true;
				store.set( BRIEF, p );
			}
		} );
		form.scrollIntoView( { block: 'start', behavior: reduced() ? 'auto' : 'smooth' } );
		var first = Array.prototype.filter.call( form.querySelectorAll( 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]), textarea' ), function ( i ) {
			return ! i.value && i.offsetParent !== null;
		} )[ 0 ];
		window.setTimeout( function () {
			( first || field || form ).focus( { preventScroll: true } );
		}, reduced() ? 0 : 400 );
		return true;
	}

	function reduced() {
		return window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
	}

	function enquirySent() {
		var p = store.get( BRIEF );
		if ( p ) {
			track( 'advisor_enquiry_sent', { advisor_ref: p.ref || state.ref || undefined } );
			store.del( BRIEF );
		}
	}

	function watchForms() {
		document.addEventListener( 'wpcf7mailsent', enquirySent );
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'submit_success', '.elementor-form', enquirySent );
			window.jQuery( document ).on( 'wpformsAjaxSubmitSuccess', enquirySent );
			window.jQuery( document ).on( 'gform_confirmation_loaded', enquirySent );
		}
	}

	/** On any page: a brief waits for the form (the visitor came from the chat). */
	function pendingBrief() {
		var p = store.get( BRIEF );
		if ( ! p ) {
			return;
		}
		if ( p.submitted || ! p.at || Date.now() - p.at > BRIEF_LIFE ) {
			// A form sent the classic way reloads the page: the enquiry is done.
			if ( p.submitted ) {
				track( 'advisor_enquiry_sent', { advisor_ref: p.ref || undefined } );
			}
			store.del( BRIEF );
			return;
		}
		if ( fillForm( p ) ) {
			return;
		}
		// Page builders and pop-ups may add the form late: watch for ten seconds.
		var until = Date.now() + 10000;
		var observer = window.MutationObserver ? new window.MutationObserver( function () {
			if ( fillForm( p ) || Date.now() > until ) {
				observer.disconnect();
			}
		} ) : null;
		if ( observer ) {
			observer.observe( document.body, { childList: true, subtree: true } );
			window.setTimeout( function () {
				observer.disconnect();
			}, 10000 );
		}
	}

	watchForms();
	pendingBrief();

	if ( ! C.launcher ) {
		return;
	}

	/* ------------------------------------------------------------------
	 * The panel
	 * ---------------------------------------------------------------- */

	var busy = false;
	var opened = false;
	var root = el( 'div', { class: 'bbc-advisor bbc-a-' + ( C.side === 'left' ? 'left' : 'right' ) } );
	var launcher = el( 'button', { type: 'button', class: 'bbc-a-launcher', 'aria-expanded': 'false', 'aria-controls': 'bbc-a-panel', onclick: toggle }, [ svg( ICON.chat ), el( 'span', { text: T.label } ) ] );
	var log = el( 'div', { class: 'bbc-a-log', role: 'log', 'aria-live': 'polite', 'aria-relevant': 'additions', 'aria-labelledby': 'bbc-a-title', tabindex: '0' } );
	var input = el( 'textarea', { id: 'bbc-a-q', class: 'bbc-a-input', rows: '2', maxlength: String( C.max ), placeholder: T.placeholder, 'aria-describedby': 'bbc-a-keys bbc-a-count', enterkeyhint: 'send', autocomplete: 'off' } );
	var count = el( 'span', { id: 'bbc-a-count', class: 'bbc-a-count' } );
	var sendBtn = el( 'button', { type: 'submit', class: 'bbc-a-send' }, [ svg( ICON.send ), el( 'span', { class: 'bbc-a-sr', text: T.send } ) ] );
	var form = el( 'form', { class: 'bbc-a-form', novalidate: true, onsubmit: onSubmit }, [
		el( 'label', { for: 'bbc-a-q', class: 'bbc-a-sr', text: T.question } ),
		el( 'div', { class: 'bbc-a-row' }, [ input, sendBtn ] ),
		el( 'p', { class: 'bbc-a-meta' }, [ el( 'span', { id: 'bbc-a-keys', class: 'bbc-a-keys', text: T.keys } ), count ] )
	] );
	var panel = el( 'section', { id: 'bbc-a-panel', class: 'bbc-a-panel', role: 'dialog', 'aria-labelledby': 'bbc-a-title', 'aria-describedby': 'bbc-a-sub', hidden: true }, [
		el( 'div', { class: 'bbc-a-head' }, [
			el( 'div', {}, [
				el( 'h2', { id: 'bbc-a-title', class: 'bbc-a-title', text: T.title } ),
				el( 'p', { id: 'bbc-a-sub', class: 'bbc-a-sub', text: T.subtitle } )
			] ),
			el( 'button', { type: 'button', class: 'bbc-a-close', onclick: close }, [ svg( ICON.close ), el( 'span', { class: 'bbc-a-sr', text: T.close } ) ] )
		] ),
		log,
		form
	] );
	root.appendChild( panel );
	root.appendChild( launcher );
	document.body.appendChild( root );

	input.addEventListener( 'input', updateCount );
	input.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Enter' && ! e.shiftKey && ! e.isComposing ) {
			e.preventDefault();
			onSubmit( e );
		}
	} );
	panel.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			e.preventDefault();
			close();
		} else if ( e.key === 'Tab' && small() ) {
			trap( e );
		}
	} );

	function small() {
		return window.matchMedia && window.matchMedia( '(max-width: 600px)' ).matches;
	}

	/** On a phone the panel covers the page: keep the focus inside it. */
	function trap( e ) {
		var items = Array.prototype.filter.call( panel.querySelectorAll( 'a[href], button:not([disabled]), textarea:not([disabled]), summary, [tabindex="0"]' ), function ( n ) {
			return n.offsetParent !== null;
		} );
		if ( ! items.length ) {
			return;
		}
		var first = items[ 0 ];
		var last = items[ items.length - 1 ];
		if ( e.shiftKey && document.activeElement === first ) {
			e.preventDefault();
			last.focus();
		} else if ( ! e.shiftKey && document.activeElement === last ) {
			e.preventDefault();
			first.focus();
		}
	}

	function updateCount() {
		var n = input.value.length;
		count.textContent = fmt( T.count, n, C.max );
		count.className = 'bbc-a-count' + ( n > C.max - 50 ? ' is-near' : '' );
	}

	function toggle() {
		if ( panel.hidden ) {
			open();
		} else {
			close();
		}
	}

	function open() {
		panel.hidden = false;
		launcher.setAttribute( 'aria-expanded', 'true' );
		root.classList.add( 'is-open' );
		document.documentElement.classList.add( 'bbc-a-open' );
		state.open = true;
		save();
		if ( ! opened ) {
			opened = true;
			render();
			track( 'advisor_open' );
		}
		focusStart();
	}

	function close() {
		panel.hidden = true;
		launcher.setAttribute( 'aria-expanded', 'false' );
		root.classList.remove( 'is-open' );
		document.documentElement.classList.remove( 'bbc-a-open' );
		state.open = false;
		save();
		launcher.focus();
	}

	function focusStart() {
		var start = log.querySelector( '.bbc-a-start' );
		( start || ( input.disabled ? log : input ) ).focus();
	}

	/* ------------------------------------------------------------------
	 * Lines in the log
	 * ---------------------------------------------------------------- */

	function render() {
		log.textContent = '';
		if ( ! state.conversation ) {
			log.appendChild( consentLine() );
		} else if ( state.topics && state.topics.length ) {
			log.appendChild( el( 'p', { class: 'bbc-a-info', text: fmt( T.topics, state.topics.join( ', ' ) ) } ) );
		}
		state.items.forEach( function ( item ) {
			log.appendChild( line( item, false ) );
		} );
		setInput();
		updateCount();
		log.scrollTop = log.scrollHeight;
	}

	function setInput() {
		var off = ! state.conversation || busy || state.full;
		input.disabled = off;
		sendBtn.disabled = off;
		form.hidden = ! state.conversation;
	}

	function consentLine() {
		var start = el( 'button', { type: 'button', class: 'bbc-a-btn bbc-a-start', onclick: begin, text: T.start } );
		return el( 'div', { class: 'bbc-a-consent' }, [
			el( 'p', { text: T.consent } ),
			C.privacyUrl ? el( 'p', {}, [ el( 'a', { href: C.privacyUrl, text: T.privacy } ) ] ) : null,
			el( 'p', { class: 'bbc-a-actions' }, [ start, C.enquiryUrl ? el( 'a', { class: 'bbc-a-link', href: C.enquiryUrl, onclick: function () {
				track( 'advisor_fallback', { advisor_reason: 'declined' } );
			}, text: T.contact } ) : null ] )
		] );
	}

	/** A line in the log; kept for the next page only while a conversation runs. */
	function add( item ) {
		if ( state.conversation ) {
			state.items.push( item );
			save();
		}
		var node = line( item, true );
		log.appendChild( node );
		log.scrollTop = log.scrollHeight;
		return node;
	}

	function line( item ) {
		if ( item.q ) {
			return el( 'div', { class: 'bbc-a-msg bbc-a-mine' }, [ el( 'span', { class: 'bbc-a-sr', text: T.you + ' ' } ), item.q ] );
		}
		if ( item.a ) {
			return answer( item.a, item );
		}
		return info( item.info, item.contact, item.reason );
	}

	/** A note with the way to the enquiry form, for every case the chat cannot help. */
	function info( text, contact ) {
		return el( 'div', { class: 'bbc-a-msg bbc-a-theirs bbc-a-fallback' }, [
			el( 'p', { text: text } ),
			contact && C.enquiryUrl ? el( 'p', {}, [ el( 'a', { class: 'bbc-a-btn bbc-a-secondary', href: C.enquiryUrl }, [ svg( ICON.team ), T.contact ] ) ] ) : null
		] );
	}

	function answer( a, item ) {
		var box = el( 'div', { class: 'bbc-a-msg bbc-a-theirs' }, [ el( 'span', { class: 'bbc-a-sr', text: T.we + ' ' } ) ] );
		( a.answer || [] ).forEach( function ( s ) {
			var p = el( 'p', {}, [ s.text ] );
			( s.sources || [] ).forEach( function ( n ) {
				p.appendChild( document.createTextNode( ' ' ) );
				p.appendChild( el( 'sup', { class: 'bbc-a-cite' }, [ el( 'span', { 'aria-hidden': 'true', text: '[' + n + ']' } ), el( 'span', { class: 'bbc-a-sr', text: '(' + fmt( T.source, n ) + ')' } ) ] ) );
			} );
			box.appendChild( p );
		} );
		if ( a.clarify ) {
			box.appendChild( el( 'p', { class: 'bbc-a-clarify', text: a.clarify } ) );
		}
		if ( a.say ) {
			box.appendChild( el( 'p', { text: a.say } ) );
		}
		if ( a.products && a.products.length ) {
			box.appendChild( el( 'p', { class: 'bbc-a-label', text: T.products } ) );
			box.appendChild( el( 'ul', { class: 'bbc-a-products' }, a.products.map( function ( p ) {
				var label = p.title + ( p.code ? ' (' + p.code + ')' : '' );
				return el( 'li', {}, [ p.url ? el( 'a', { href: p.url, onclick: function () {
					state.reopen = true;
					save();
					track( 'advisor_product_click', { advisor_product: p.code || p.title } );
				}, text: label } ) : label ] );
			} ) ) );
		}
		if ( a.sources && a.sources.length ) {
			box.appendChild( el( 'details', { class: 'bbc-a-sources' }, [
				el( 'summary', { text: T.sources } ),
				el( 'ol', {}, a.sources.map( function ( s ) {
					return el( 'li', { value: String( s.n ) }, [ s.product + ': ' + s.attribute + ': ' + s.value ] );
				} ) )
			] ) );
		}
		if ( a.note ) {
			box.appendChild( el( 'p', { class: 'bbc-a-note', text: a.note } ) );
		}
		if ( a.answer && a.answer.length && a.turn ) {
			box.appendChild( feedback( a, item ) );
		}
		if ( a.handoff && a.handoff.offered ) {
			box.appendChild( el( 'div', { class: 'bbc-a-handoff' }, [
				el( 'p', { text: a.handoff.say } ),
				C.enquiryUrl ? el( 'p', {}, [ el( 'button', { type: 'button', class: 'bbc-a-btn', onclick: handoff }, [ svg( ICON.team ), T.handoff ] ) ] ) : null
			] ) );
		}
		if ( a.turns_left > 0 && a.turns_left <= 2 && a.status !== 'limited' ) {
			box.appendChild( el( 'p', { class: 'bbc-a-left', text: a.turns_left === 1 ? T.oneLeft : fmt( T.left, a.turns_left ) } ) );
		}
		return box;
	}

	function feedback( a, item ) {
		var wrap = el( 'div', { class: 'bbc-a-rate', role: 'group', 'aria-label': T.helpful } );
		var said = el( 'span', { class: 'bbc-a-thanks', role: 'status' } );
		var buttons = {};
		[ 'up', 'down' ].forEach( function ( r ) {
			buttons[ r ] = el( 'button', { type: 'button', class: 'bbc-a-thumb', 'aria-pressed': item.rating === r ? 'true' : 'false', onclick: function () {
				var next = item.rating === r ? null : r;
				item.rating = next;
				save();
				buttons.up.setAttribute( 'aria-pressed', next === 'up' ? 'true' : 'false' );
				buttons.down.setAttribute( 'aria-pressed', next === 'down' ? 'true' : 'false' );
				said.textContent = next ? T.thanks : '';
				call( 'feedback', { conversation: state.conversation, turn: a.turn, rating: next }, 10000 );
			} }, [ svg( ICON[ r ] ), el( 'span', { class: 'bbc-a-sr', text: r === 'up' ? T.yes : T.no } ) ] );
		} );
		wrap.appendChild( el( 'span', { 'aria-hidden': 'true', text: T.helpful } ) );
		wrap.appendChild( buttons.up );
		wrap.appendChild( buttons.down );
		wrap.appendChild( said );
		return wrap;
	}

	function waitingLine() {
		return el( 'div', { class: 'bbc-a-msg bbc-a-theirs bbc-a-waiting' }, [ el( 'span', { class: 'bbc-a-dots', 'aria-hidden': 'true' }, [ el( 'i' ), el( 'i' ), el( 'i' ) ] ), T.waiting ] );
	}

	function fallback( reason, text ) {
		state.full = state.full || reason === 'off' || reason === 'limited';
		add( { info: text || T.down, contact: true, reason: reason } );
		track( 'advisor_fallback', { advisor_reason: reason } );
		setInput();
	}

	/* ------------------------------------------------------------------
	 * Talking to the relay
	 * ---------------------------------------------------------------- */

	/** Accept the consent line: start a conversation. */
	function begin( e ) {
		var btn = e && e.currentTarget;
		if ( btn ) {
			btn.disabled = true;
			btn.textContent = T.starting;
		}
		return start().then( function ( ok ) {
			if ( ok ) {
				track( 'advisor_start' );
				render();
				input.focus();
			} else if ( btn ) {
				btn.remove();
			}
			return ok;
		} );
	}

	function start() {
		return call( 'start', { consent: true, page: page() }, 12000 ).then( function ( r ) {
			if ( r.status === 201 && r.data.conversation ) {
				state.conversation = r.data.conversation;
				state.ref = r.data.ref || '';
				state.startedAt = Date.now();
				state.topics = r.data.topics && r.data.topics.length ? r.data.topics : C.topics || [];
				state.full = false;
				save();
				return true;
			}
			var reason = r.data.error === 'advisor_off' ? 'off' : ( r.data.error === 'limited' ? 'limited' : ( r.status === -1 ? 'slow' : 'down' ) );
			fallback( reason, reason === 'slow' ? T.slow : T.down );
			return false;
		} );
	}

	function onSubmit( e ) {
		if ( e ) {
			e.preventDefault();
		}
		var q = input.value.replace( /\s+/g, ' ' ).trim();
		if ( busy || state.full || ! state.conversation ) {
			return;
		}
		if ( q.length < C.min || q.length > C.max ) {
			add( { info: fmt( T.length, C.min, C.max ) } );
			return;
		}
		input.value = '';
		updateCount();
		add( { q: q } );
		ask( q, 0 );
	}

	function ask( q, attempt ) {
		busy = true;
		setInput();
		var waiting = log.appendChild( waitingLine() );
		log.scrollTop = log.scrollHeight;
		// A person reads the consent line first: Brain Bank refuses a first question within two seconds.
		var gap = state.startedAt ? C.firstGap - ( Date.now() - state.startedAt ) : 0;
		sleep( Math.max( 0, gap ) ).then( function () {
			return call( 'message', { conversation: state.conversation, question: q, page: page() }, C.timeout );
		} ).then( function ( r ) {
			waiting.remove();
			busy = false;
			var err = r.data.error;
			if ( r.status === 200 && r.data.status ) {
				state.startedAt = 0;
				state.full = r.data.status === 'limited' || r.data.turns_left === 0;
				add( { a: r.data } );
				track( 'advisor_message', { advisor_status: r.data.status } );
				if ( r.data.handoff && r.data.handoff.offered ) {
					track( 'advisor_handoff_offered', { advisor_reason: r.data.handoff.reason } );
				}
			} else if ( ( err === 'ended' || err === 'not_found' ) && attempt === 0 ) {
				// The conversation is over (two quiet hours) or the cookie is gone: a new one, same question.
				state.conversation = '';
				start().then( function ( ok ) {
					if ( ok ) {
						ask( q, 1 );
					}
				} );
				return;
			} else if ( ( err === 'busy' || err === 'too_fast' ) && attempt === 0 ) {
				sleep( Math.min( 5, Math.max( 1, r.retry ) ) * 1000 ).then( function () {
					ask( q, 1 );
				} );
				return;
			} else if ( err === 'rate_limited' ) {
				add( { info: T.wait } );
			} else if ( err === 'question' ) {
				add( { info: fmt( T.length, C.min, C.max ) } );
			} else if ( r.status === -1 ) {
				fallback( 'slow', T.slow );
			} else if ( err === 'advisor_off' || err === 'limited' ) {
				fallback( err === 'limited' ? 'limited' : 'off', T.down );
			} else {
				fallback( 'down', T.down );
			}
			setInput();
			if ( ! input.disabled ) {
				input.focus();
			}
		} );
	}

	/** "Send my questions to our team": the brief goes into the site's own enquiry form. */
	function handoff( e ) {
		var btn = e.currentTarget;
		btn.disabled = true;
		btn.lastChild.textContent = T.preparing;
		track( 'advisor_handoff_click' );
		call( 'brief', { conversation: state.conversation }, 10000 ).then( function ( r ) {
			var pending = { conversation: state.conversation, ref: state.ref, brief: r.status === 200 ? r.data.brief || '' : '', at: Date.now() };
			store.set( BRIEF, pending );
			if ( C.enquiryPage && fillForm( pending ) ) {
				close();
				return;
			}
			window.location.assign( C.enquiryUrl );
		} );
	}

	// Carry on: the panel opens again after a product link from the chat.
	if ( state.reopen ) {
		state.reopen = false;
		save();
		open();
	}
}() );
