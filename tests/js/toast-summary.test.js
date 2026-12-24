/**
 * toast.js: awards that land together become ONE summary toast (TOASTS.md). Runs the real file in
 * jsdom with a stand-in wbGam.toast that records what it was asked to draw.
 *
 * Run: npm run test:js
 */
const { test } = require( 'node:test' );
const assert = require( 'node:assert' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { JSDOM } = require( 'jsdom' );

const SRC = fs.readFileSync( path.join( __dirname, '../../assets/js/toast.js' ), 'utf8' );

function page( i18n = {} ) {
	const w = new JSDOM( '<!doctype html><body></body>', { runScripts: 'outside-only' } ).window;
	let now = 0;
	let seq = 0;
	const timers = new Map();
	w.setTimeout = ( fn, ms ) => ( timers.set( ++seq, { fn, at: now + ( ms || 0 ) } ), seq );
	w.clearTimeout = ( id ) => timers.delete( id );
	const tick = ( ms ) => {
		now += ms;
		for ( const [ id, t ] of [ ...timers ] ) {
			if ( t.at <= now ) {
				timers.delete( id );
				t.fn();
			}
		}
	};
	const drawn = [];
	w.wbGamToast = { restUrl: '/', nonce: 'n', i18n };
	w.wbGam = {
		rest: () => Promise.resolve( { ok: true, data: [] } ),
		toast( o ) {
			const call = { o, updates: [] };
			drawn.push( call );
			return { gone: false, update: ( n ) => call.updates.push( n ) };
		},
	};
	let feed = null;
	w.wbGamRealtime = { subscribe: ( k, fn ) => ( feed = fn ) };
	w.eval( SRC );
	return { tick, drawn, send: ( list ) => feed( list ) };
}

let id = 0;
const pts = ( n, detail ) => ( { _id: ++id, type: 'points', points: n, message: '+' + n + ' Points', unit_many: 'Points', detail } );

test( 'a post, a streak day and a badge within a second are one toast', () => {
	const p = page();
	p.send( [ pts( 10, 'Publish a blog post' ), pts( 5, '5-day streak' ) ] );
	p.tick( 400 );
	p.send( [ { _id: ++id, type: 'badge', message: 'New badge', detail: 'Conversation Starter', name: 'Conversation Starter', image: '/b.png' } ] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn.length, 1, 'one toast, not three' );
	const o = p.drawn[ 0 ].o;
	assert.strictEqual( o.title, '+{count} Points and a new badge' );
	assert.deepStrictEqual( JSON.parse( JSON.stringify( o.count ) ), { from: 0, to: 15 } );
	assert.strictEqual( o.body, 'Publish a blog post, 5-day streak, Conversation Starter' );
	assert.strictEqual( o.icon, '/b.png', 'the badge picture is the icon' );
	assert.strictEqual( o.key, 'wbgam-awards' );
} );

test( 'repeats of one action add up', () => {
	const p = page();
	p.send( [ pts( 2, 'Leave a comment' ), pts( 2, 'Leave a comment' ), pts( 2, 'Leave a comment' ) ] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn[ 0 ].o.body, 'Leave a comment ×3' );
	assert.deepStrictEqual( JSON.parse( JSON.stringify( p.drawn[ 0 ].o.count ) ), { from: 0, to: 6 } );
} );

test( 'two currencies are never added together', () => {
	const p = page();
	const coins = ( n ) => ( { _id: ++id, type: 'points', points: n, message: '+' + n + ' Coins', unit_many: 'Coins', unit_one: 'Coin' } );
	p.send( [ coins( 1000 ), { ...pts( 30, 'Leave a comment' ), locale: 'en-US' }, pts( 5, 'Leave a comment' ) ] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn[ 0 ].o.title, '+{count} Coins, +35 Points' );
	assert.strictEqual( p.drawn[ 0 ].o.count.to, 1000 );
} );

test( 'a later award updates the summary on screen and counts on from its total', () => {
	const p = page();
	p.send( [ pts( 5, 'Leave a comment' ) ] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn[ 0 ].o.title, '+5 Points', 'one award keeps the server wording' );
	p.send( [ pts( 3, 'Leave a comment' ) ] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn.length, 1 );
	assert.deepStrictEqual( JSON.parse( JSON.stringify( p.drawn[ 0 ].updates[ 0 ].count ) ), { from: 5, to: 8 } );
} );

test( 'first points: welcome title, site line and the progress button', () => {
	const p = page();
	p.send( [ pts( 10, 'Join the site' ), { _id: ++id, type: 'welcome', message: 'Welcome aboard!', detail: 'Your first points.', url: '/gamification/', url_label: 'See progress' } ] );
	p.tick( 1500 );
	const o = p.drawn[ 0 ].o;
	assert.strictEqual( o.title, '+10 Points', 'short enough for one line next to the button' );
	assert.strictEqual( o.body, 'Welcome aboard! Your first points.' );
	assert.strictEqual( o.hrefLabel, 'See progress' );
} );

test( 'the welcome toast still names the badges earned with the first points', () => {
	const p = page();
	p.send( [
		pts( 10, 'Join the site' ),
		{ _id: ++id, type: 'welcome', message: 'Welcome aboard!', detail: 'Your first points.', url: '/gamification/', url_label: 'See progress' },
		{ _id: ++id, type: 'badge', message: 'New badge', detail: 'Newcomer', name: 'Newcomer' },
		{ _id: ++id, type: 'badge', message: 'New badge', detail: 'First Login', name: 'First Login' },
	] );
	p.tick( 1500 );
	const o = p.drawn[ 0 ].o;
	assert.strictEqual( p.drawn.length, 1 );
	assert.strictEqual( o.title, '+10 Points and 2 new badges', 'the badges are not dropped on a welcome (card 10572469088)' );
	assert.strictEqual( o.body, 'Welcome aboard! Your first points. Newcomer, First Login', 'the welcome body names the badges, as readme.txt says (card 10575002071)' );
} );

test( 'the welcome toast without badges keeps the plain welcome line', () => {
	const p = page();
	p.send( [
		pts( 10, 'Join the site' ),
		{ _id: ++id, type: 'welcome', message: 'Welcome aboard!', detail: 'Your first points.', url: '/gamification/', url_label: 'See progress' },
	] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn[ 0 ].o.body, 'Welcome aboard! Your first points.' );
} );

test( 'a level-up is not a toast, and approvals are not merged', () => {
	const p = page();
	p.send( [ { _id: ++id, type: 'level_up', message: 'Level 3' }, { _id: ++id, type: 'submission', outcome: 'approved', message: 'Submission approved', detail: 'Run 5k' } ] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn.length, 1 );
	assert.strictEqual( p.drawn[ 0 ].o.title, 'Submission approved' );
	assert.strictEqual( p.drawn[ 0 ].o.body, 'Run 5k' );
} );

test( 'a streak bonus adds to the total and the streak is named once, not shown as a popup', () => {
	const p = page();
	p.send( [
		pts( 10, 'Publish a blog post' ),
		{ _id: ++id, type: 'points', points: 5, action: 'streak_milestone', message: '+5 Points', unit_many: 'Points', detail: 'Streak bonus' },
		{ _id: ++id, type: 'streak_milestone', message: '5-day streak!' },
	] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn.length, 1 );
	assert.deepStrictEqual( JSON.parse( JSON.stringify( p.drawn[ 0 ].o.count ) ), { from: 0, to: 15 }, 'the toast agrees with the ledger' );
	assert.strictEqual( p.drawn[ 0 ].o.body, 'Publish a blog post, 5-day streak!' );
} );

test( 'the join phrase comes from the server table in the recipient language, by count', () => {
	const de = [ '', 'und ein neues Abzeichen', 'und 2 neue Abzeichen', 'und 3 neue Abzeichen' ];
	const p = page( { andBadges: de } );
	p.send( [ { ...pts( 6000, 'Manuelle Auszeichnung' ), unit_many: 'Punkte', locale: 'de-DE' }, { ...pts( 5, 'x' ), unit_many: 'Punkte' }, { _id: ++id, type: 'badge', message: 'x', name: 'Champion' } ] );
	p.tick( 1500 );
	assert.strictEqual( p.drawn[ 0 ].o.title, '+{count} Punkte und ein neues Abzeichen' );
	const q = page( { andBadges: de } );
	q.send( [ pts( 5, 'a' ), pts( 5, 'b' ), { _id: ++id, type: 'badge', name: 'A' }, { _id: ++id, type: 'badge', name: 'B' } ] );
	q.tick( 1500 );
	assert.strictEqual( q.drawn[ 0 ].o.title, '+{count} Points und 2 neue Abzeichen' );
} );

test( 'the count carries the site\'s singular and plural names so the frame reading 1 says "Point"', () => {
	const p = page();
	p.send( [ { ...pts( 3, 'x' ), unit_one: 'Point' }, { ...pts( 2, 'y' ), unit_one: 'Point' } ] );
	p.tick( 1600 );
	const count = JSON.parse( JSON.stringify( p.drawn[ 0 ].o.count ) );
	assert.strictEqual( count.unitOne, 'Point' );
	assert.strictEqual( count.unitMany, 'Points' );
} );
