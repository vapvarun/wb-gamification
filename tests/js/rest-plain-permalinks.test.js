/**
 * Plain permalinks (card 10570384195): the REST base is ".../?rest_route=/wb-gamification/v1/", so a
 * path that carries its own query ("/members?search=x") must not add a second "?". Before 1.7.1 the
 * admin Members list, the Award points member search and the Streak history all failed this way.
 *
 * Run: npm run test:js
 */
const { test } = require( 'node:test' );
const assert = require( 'node:assert' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { JSDOM } = require( 'jsdom' );

const read = ( f ) => fs.readFileSync( path.join( __dirname, '../../assets/js', f ), 'utf8' );

function windowWith( file ) {
	const w = new JSDOM( '<!doctype html><body></body>', { runScripts: 'outside-only' } ).window;
	const urls = [];
	w.fetch = ( url ) => {
		urls.push( url );
		return Promise.resolve( { ok: true, status: 200, headers: { get: () => 'application/json' }, json: () => Promise.resolve( {} ), text: () => Promise.resolve( '{}' ) } );
	};
	w.eval( read( file ) );
	return { w, urls };
}

const PLAIN = 'http://example.test/?rest_route=/wb-gamification/v1/';
const PRETTY = 'http://example.test/wp-json/wb-gamification/v1/';

test( 'admin apiFetch keeps one "?" on Plain permalinks', async () => {
	const { w, urls } = windowWith( 'admin-rest-utils.js' );
	await w.wbGamAdminRest.apiFetch( 'GET', '/members?per_page=10&search=jo', null, { restUrl: PLAIN, nonce: 'n' } );
	assert.strictEqual( urls[ 0 ], 'http://example.test/?rest_route=/wb-gamification/v1/members&per_page=10&search=jo&_locale=user' );
} );

test( 'admin apiFetch on pretty permalinks is unchanged', async () => {
	const { w, urls } = windowWith( 'admin-rest-utils.js' );
	await w.wbGamAdminRest.apiFetch( 'GET', '/levels', null, { restUrl: PRETTY, nonce: 'n' } );
	assert.strictEqual( urls[ 0 ], 'http://example.test/wp-json/wb-gamification/v1/levels?_locale=user' );
} );

test( 'front-end wbGam.rest keeps one "?" on Plain permalinks', async () => {
	const { w, urls } = windowWith( 'rest.js' );
	await w.wbGam.rest( PLAIN + 'leaderboard?period=week', { nonce: 'n' } );
	assert.strictEqual( urls[ 0 ], 'http://example.test/?rest_route=/wb-gamification/v1/leaderboard&period=week' );
} );
