// The admin screen's buttons, run in Node with a small stand-in for the page
// (no browser needed). Checks that Send, Start again and the change batch
// buttons each start their first request. 0.5.0 shipped with Send doing
// nothing: a variable in the click handler hid the function it calls.
//
//   node connector/wordpress/tests/admin-js.mjs
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const file = fileURLToPath( new URL( '../brain-bank-connector/assets/admin.js', import.meta.url ) );
const source = readFileSync( file, 'utf8' );
let failures = 0;
const check = ( ok, label ) => {
	console.log( ( ok ? 'ok   ' : 'FAIL ' ) + label );
	if ( ! ok ) failures++;
};

function element( attrs = {}, classes = [] ) {
	const el = {
		attrs: { ...attrs },
		classes: new Set( classes ),
		textContent: '',
		disabled: false,
		children: {},
		getAttribute: ( name ) => ( name in el.attrs ? el.attrs[ name ] : null ),
		classList: {
			add: ( ...c ) => c.forEach( ( x ) => el.classes.add( x ) ),
			remove: ( ...c ) => c.forEach( ( x ) => el.classes.delete( x ) ),
			toggle: ( c, on ) => ( on ? el.classes.add( c ) : el.classes.delete( c ) ),
		},
		querySelector: ( sel ) => el.children[ sel ] || null,
		querySelectorAll: ( sel ) => el.children[ sel + '[]' ] || [],
		remove: () => {},
	};
	return el;
}

function page() {
	const sent = [];
	const handlers = {};
	const syncState = element();
	const ctx = {
		window: {
			bbcAdmin: { nonce: 'n', ajaxUrl: '/wp-admin/admin-ajax.php', text: { starting: 'Starting', stopped: 'Stopped', syncStopped: 'Stopped', restart: 'Again?', confirmUndo: 'Undo %s?' } },
			confirm: () => true,
			addEventListener: () => {},
			setTimeout: () => {},
			location: { reload: () => {} },
		},
		document: {
			addEventListener: ( type, fn ) => ( handlers[ type ] = fn ),
			getElementById: ( id ) => ( 'bbc-sync-state' === id ? syncState : null ),
			querySelectorAll: () => [],
		},
		FormData: class {
			constructor() { this.data = {}; }
			append( k, v ) { this.data[ k ] = String( v ); }
		},
		// Never answers: only the first request of each button matters here.
		fetch: ( url, options ) => { sent.push( options.body.data ); return new Promise( () => {} ); },
		setInterval, clearInterval, Promise, parseInt, Math, String, Object,
	};
	vm.createContext( ctx );
	vm.runInContext( source, ctx, { filename: 'admin.js' } );
	return { sent, click: handlers.click };
}

function family( button ) {
	const row = element( { 'data-term': '27424' } );
	row.children[ '.bbc-state' ] = element();
	row.children[ 'button[]' ] = [ element(), element() ];
	const target = element();
	target.closest = ( sel ) => ( {
		'.bbc-sync-run': null,
		'.bbc-families tr[data-term]': row,
		'.bbc-send': 'send' === button ? target : null,
		'.bbc-restart': 'restart' === button ? target : null,
	}[ sel ] ?? null );
	return target;
}

function batch( mode ) {
	const button = element( { 'data-number': '3', 'data-mode': mode } );
	const target = element();
	target.closest = ( sel ) => ( '.bbc-sync-run' === sel ? button : null );
	return target;
}

const cases = [
	[ 'Send starts the family', () => family( 'send' ), { op: 'start', term_id: '27424', restart: '0' } ],
	[ 'Start again restarts the family', () => family( 'restart' ), { op: 'start', term_id: '27424', restart: '1' } ],
	[ 'Apply starts the change batch', () => batch( 'apply' ), { op: 'sync_start', number: '3', mode: 'apply' } ],
	[ 'Undo starts undoing the change batch', () => batch( 'undo' ), { op: 'sync_start', number: '3', mode: 'undo' } ],
];

for ( const [ label, make, want ] of cases ) {
	const { sent, click } = page();
	let error = null;
	try {
		click( { target: make() } );
	} catch ( e ) {
		error = e;
	}
	const first = sent[ 0 ] || {};
	const ok = ! error && 1 === sent.length && 'bbc_step' === first.action && Object.entries( want ).every( ( [ k, v ] ) => first[ k ] === v );
	check( ok, label + ( error ? ' (threw: ' + error.message + ')' : '' ) );
}

process.exit( failures ? 1 : 0 );
