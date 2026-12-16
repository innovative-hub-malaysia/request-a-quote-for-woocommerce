#!/usr/bin/env node
// RAQ 1.3.2 regression test, browser level: the real raq-frontend.js on a page served from a
// full-page cache with a nonce printed 36 hours ago.
//
//   node tests/cache-nonce-browser.mjs <wp-dir> <base-url>
//
// Needs a LOCAL site from tests/local-wp-setup.sh, served by `php -S`, plus wp-cli and Brave
// (headless; set BRAVE=/path/to/chromium-binary to use another Chromium). No npm packages: Node's
// built-in WebSocket speaks CDP. It adds to the list and SUBMITS quotes, so it refuses any URL that
// is not 127.0.0.1 / localhost.
//
// Scenarios:
//   A  cached page loads: raq_refresh 200, the page adopts its fresh nonce
//   B  Add to Quote: 200 on the first try, sent with the fresh nonce, badge 1, add_to_quote pushed
//   C  drawer form submit: 200, thank-you panel, one quote row, one generate_lead pushed
//   D  nonce goes stale while the page is open: one 403 raq_bad_nonce, one refresh, one retried
//      add that succeeds - two add requests, ONE line added
//   E  click before hydrate answers: the add waits for the fresh nonce instead of racing it
//   E2 the first refresh hangs: after ~5 s the add goes out with the printed nonce, gets 403, joins
//      the pending refresh and retries once
//   E3 uncached page, the refresh ANSWER is late: the add succeeds with the valid printed nonce
//      after ~5 s, and the late refresh (older state) does not repaint over it
//   G  the Quote Page summary still hydrates from raq_refresh
//   F  legacy WooCommerce (guest nonce changes when the session cookie is issued), fresh cookies:
//      add + submit still succeed
//
// What it does NOT prove: real WP Rocket / LiteSpeed (the cache is a stand-in that serves a stored
// copy before WordPress loads), reCAPTCHA (no keys on the test site), mail delivery, real GA4 or
// GTM (window.dataLayer is a plain array here, so only fireGA4()'s dataLayer branch runs - a site
// with a Measurement ID set takes the gtag() branch), or a mobile browser.

import { execFileSync, spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdtempSync, readdirSync, rmSync, unlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [wpDir, baseArg] = process.argv.slice(2);
if (!wpDir || !baseArg) {
	console.error('usage: node tests/cache-nonce-browser.mjs <wp-dir> <base-url>');
	process.exit(2);
}
const BASE = baseArg.replace(/\/$/, '');
if (!/^http:\/\/(127\.0\.0\.1|localhost):\d+$/.test(BASE)) {
	console.error(`refusing: ${BASE} is not a local URL - this test submits quotes`);
	process.exit(2);
}
const BRAVE = process.env.BRAVE || '/Applications/Brave Browser.app/Contents/MacOS/Brave Browser';
const PAGE_PATH = '/product/raq-test-product/';

let pass = 0;
let fail = 0;
const ok = (m) => { pass++; console.log(`  PASS  ${m}`); };
const no = (m) => { fail++; console.log(`  FAIL  ${m}`); };
const check = (m, got, want) => (got === want ? ok(`${m} (${got})`) : no(`${m}: expected ${JSON.stringify(want)}, got ${JSON.stringify(got)}`));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const wp = (...args) => execFileSync('wp', [`--path=${wpDir}`, ...args], {
	encoding: 'utf8',
	env: { ...process.env, WP_CLI_PHP_ARGS: process.env.WP_CLI_PHP_ARGS || '-d memory_limit=1024M' },
	stdio: ['ignore', 'pipe', 'ignore'],
}).trim();
const wpEval = (code) => wp('eval', code);
const quoteCount = () => parseInt(wp('post', 'list', '--post_type=raq_quote', '--post_status=any', '--format=count'), 10);

// ---- the stale cached copy (same construction as tests/cache-nonce-test.sh) ----
const cacheDir = join(wpDir, 'wp-content', 'raq-test-cache');
for (const f of readdirSync(cacheDir)) if (f.endsWith('.html')) unlinkSync(join(cacheDir, f));
const fresh = await (await fetch(BASE + PAGE_PATH)).text();
const printed = (fresh.match(/"nonce":"([a-f0-9]+)"/) || [])[1];
const STALE = wpEval('wp_set_current_user(0); echo substr( wp_hash( ( wp_nonce_tick("raq_nonce") - 3 ) . "|raq_nonce|0|", "nonce" ), -12, 10 );');
writeFileSync(join(cacheDir, createHash('md5').update(PAGE_PATH).digest('hex') + '.html'), fresh.replace(`"nonce":"${printed}"`, `"nonce":"${STALE}"`));
wpEval(`delete_transient( 'raq_rate_' . md5( '127.0.0.1' ) );`);

// ---- a minimal CDP client ----
const port = 9300 + Math.floor(Math.random() * 500);
const profile = mkdtempSync(join(tmpdir(), 'raq-cdp-'));
const brave = spawn(BRAVE, [
	'--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
	'--disable-features=MacAppCodeSignClone', `--remote-debugging-port=${port}`,
	`--user-data-dir=${profile}`, '--window-size=1280,900', 'about:blank',
], { stdio: 'ignore' });

let ws;
let seq = 0;
const pending = new Map();
const listeners = [];
const send = (method, params = {}) => new Promise((resolve, reject) => {
	const id = ++seq;
	pending.set(id, { resolve, reject });
	ws.send(JSON.stringify({ id, method, params }));
});
const evaluate = async (expression) => {
	const r = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
	if (r.exceptionDetails) throw new Error(`page threw: ${r.exceptionDetails.text}`);
	return r.result.value;
};

// Every admin-ajax call the page makes: { id, action, nonce, status, body }.
let log = [];
const byId = new Map();
function parsePost(data = '') {
	const pick = (k) => {
		const u = new RegExp(`(?:^|&)${k}=([^&]*)`).exec(data);
		if (u) return decodeURIComponent(u[1].replace(/\+/g, ' '));
		const m = new RegExp(`name="${k}"\\r\\n\\r\\n([^\\r]*)`).exec(data);
		return m ? m[1] : '';
	};
	return { action: pick('action'), nonce: pick('nonce') };
}

async function waitFor(fn, ms = 10000, what = 'condition') {
	const end = Date.now() + ms;
	while (Date.now() < end) {
		const v = await fn();
		if (v) return v;
		await sleep(100);
	}
	throw new Error(`timed out waiting for ${what}`);
}
const calls = (action) => log.filter((c) => c.action === `raq_${action}`);
// "Answered" = the response body has been read (or could not be), not just the status line.
const answered = (action, n = 1, ms = 10000) => waitFor(() => calls(action).filter((c) => c.done).length >= n, ms, `${n} answered raq_${action}`);

async function open(path) {
	log = [];
	await send('Page.navigate', { url: BASE + path });
	await waitFor(() => evaluate('document.readyState === "complete" && !!window.raqData'), 15000, 'page load');
}

let docHeaders = {};
try {
	await waitFor(async () => {
		try {
			const list = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
			const page = list.find((t) => t.type === 'page');
			if (!page) return false;
			ws = new WebSocket(page.webSocketDebuggerUrl);
			await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
			return true;
		} catch (e) {
			return false;
		}
	}, 20000, 'Brave to start');

	ws.onmessage = async (ev) => {
		const msg = JSON.parse(ev.data);
		if (msg.id && pending.has(msg.id)) {
			const p = pending.get(msg.id);
			pending.delete(msg.id);
			msg.error ? p.reject(new Error(msg.error.message)) : p.resolve(msg.result);
			return;
		}
		const { method, params } = msg;
		if (method === 'Network.requestWillBeSent' && params.request.url.includes('admin-ajax.php')) {
			let data = params.request.postData || '';
			if (!data && params.request.hasPostData) {
				try { data = (await send('Network.getRequestPostData', { requestId: params.requestId })).postData; } catch (e) { /* multipart may be unavailable */ }
			}
			const c = { id: params.requestId, ...parsePost(data), status: 0, body: null, done: false, t: Date.now() };
			byId.set(params.requestId, c);
			log.push(c);
		}
		if (method === 'Network.responseReceived') {
			if (params.type === 'Document') docHeaders = params.response.headers;
			const c = byId.get(params.requestId);
			if (c) c.status = params.response.status;
		}
		if (method === 'Network.loadingFinished') {
			const c = byId.get(params.requestId);
			if (c) {
				try { c.body = JSON.parse((await send('Network.getResponseBody', { requestId: params.requestId })).body); } catch (e) { c.body = null; }
				c.done = true;
			}
		}
		if (method === 'Network.loadingFailed') {
			const c = byId.get(params.requestId);
			if (c) c.done = true;
		}
		for (const l of listeners) l(method, params);
	};

	await send('Network.enable');
	await send('Page.enable');
	await send('Runtime.enable');
	// Stand-in for GTM's dataLayer, so fireGA4() has somewhere to push.
	await send('Page.addScriptToEvaluateOnNewDocument', { source: 'window.dataLayer = window.dataLayer || [];' });

	const q0 = quoteCount();

	console.log('== A. Cached page with a stale nonce');
	await open(PAGE_PATH);
	const hdr = Object.fromEntries(Object.entries(docHeaders).map(([k, v]) => [k.toLowerCase(), v]));
	check('document served from the cache', hdr['x-raq-test-cache'], 'hit');
	check('printed raqData.nonce is the stale one', await evaluate(`document.documentElement.outerHTML.includes('"nonce":"${STALE}"')`), true);
	await answered('refresh');
	check('raq_refresh -> 200', calls('refresh')[0].status, 200);
	const adopted = await evaluate('window.raqData.nonce');
	check('page adopted a fresh nonce', adopted !== STALE && /^[a-f0-9]{10}$/.test(adopted), true);

	console.log('== B. Add to Quote');
	await evaluate('document.querySelector(".raq-add-to-quote").click()');
	await answered('add');
	check('raq_add -> 200 on the first try', calls('add')[0].status, 200);
	check('  sent with the fresh nonce, not the printed one', calls('add')[0].nonce !== STALE && calls('add')[0].nonce !== '', true);
	check('  only one add request', calls('add').length, 1);
	await waitFor(() => evaluate('document.querySelector(".raq-fab .raq-count").textContent.trim() === "1"'), 5000, 'badge 1');
	ok('badge shows 1');
	check('  add_to_quote pushed', await evaluate('window.dataLayer.filter(e => e && e.event === "add_to_quote").length'), 1);

	console.log('== C. Submit the drawer form');
	await evaluate(`(() => {
		const f = document.querySelector('.raq-drawer .raq-quote-form-full');
		const set = (n, v) => { const el = f.querySelector('[name="' + n + '"]'); el.value = v; el.dispatchEvent(new Event('input', { bubbles: true })); };
		set('name', 'RAQ Browser Test'); set('email', 'raq-browser-${Date.now()}@example.test'); set('phone', '123456789');
		f.querySelector('.raq-submit').click();
	})()`);
	await answered('submit');
	check('raq_submit -> 200', calls('submit')[0].status, 200);
	check('  success in the answer', !!(calls('submit')[0].body && calls('submit')[0].body.success), true);
	await waitFor(() => evaluate('!!document.querySelector(".raq-drawer .raq-thankyou")'), 5000, 'thank-you panel');
	ok('thank-you panel shown');
	check('  generate_lead pushed once', await evaluate('window.dataLayer.filter(e => e && e.event === "generate_lead").length'), 1);
	check('  one quote row written', quoteCount(), q0 + 1);

	console.log('== D. Nonce goes stale while the page is open');
	await open(PAGE_PATH);
	await answered('refresh');
	log = [];
	await evaluate('window.raqData.nonce = "deadbeef00"');
	await evaluate('document.querySelector(".raq-add-to-quote").click()');
	await answered('add', 2);
	await sleep(500);
	const adds = calls('add');
	check('two add requests (first + one retry)', adds.length, 2);
	check('  first: 403 raq_bad_nonce', `${adds[0].status} ${adds[0].body && adds[0].body.data && adds[0].body.data.code}`, '403 raq_bad_nonce');
	check('  one refresh in between', calls('refresh').length, 1);
	check('  retry: 200 with a different nonce', `${adds[1].status} ${adds[1].nonce !== 'deadbeef00'}`, '200 true');
	await waitFor(() => evaluate('document.querySelector(".raq-fab .raq-count").textContent.trim() === "1"'), 5000, 'badge 1 after retry');
	ok('badge shows 1 - added once, not twice');

	console.log('== E. Click before hydrate answers');
	await send('Fetch.enable', { patterns: [{ urlPattern: '*admin-ajax.php*', requestStage: 'Request' }] });
	let held = null;
	let pausedAdds = 0;
	const onPause = (method, params) => {
		if (method !== 'Fetch.requestPaused') return;
		const { action } = parsePost(params.request.postData || '');
		if (action === 'raq_refresh' && !held) { held = params.requestId; return; }
		if (action === 'raq_add') pausedAdds++;
		send('Fetch.continueRequest', { requestId: params.requestId }).catch(() => {});
	};
	listeners.push(onPause);
	log = [];
	await send('Page.navigate', { url: BASE + PAGE_PATH });
	await waitFor(() => held, 15000, 'the held refresh');
	await waitFor(() => evaluate('!!document.querySelector(".raq-add-to-quote") && !!window.raqData'), 10000, 'button');
	await evaluate('document.querySelector(".raq-add-to-quote").click()');
	await sleep(1500);
	check('no add sent while the refresh is pending', pausedAdds, 0);
	await send('Fetch.continueRequest', { requestId: held });
	await answered('refresh');
	await answered('add');
	check('then add -> 200', calls('add')[0].status, 200);
	const refreshNonce = calls('refresh')[0].body && calls('refresh')[0].body.data && calls('refresh')[0].body.data.nonce;
	check('  sent with the nonce the refresh returned', calls('add')[0].nonce, refreshNonce);
	const countAfterE = calls('add')[0].body && calls('add')[0].body.data && calls('add')[0].body.data.count;
	listeners.splice(listeners.indexOf(onPause), 1);
	await send('Fetch.disable');

	console.log('== E2. First refresh hangs past the 5 s wait');
	await send('Fetch.enable', { patterns: [{ urlPattern: '*admin-ajax.php*', requestStage: 'Request' }] });
	let held2 = null;
	const onPause2 = (method, params) => {
		if (method !== 'Fetch.requestPaused') return;
		const { action } = parsePost(params.request.postData || '');
		if (action === 'raq_refresh' && !held2) { held2 = params.requestId; return; }
		send('Fetch.continueRequest', { requestId: params.requestId }).catch(() => {});
	};
	listeners.push(onPause2);
	log = [];
	await send('Page.navigate', { url: BASE + PAGE_PATH });
	await waitFor(() => held2, 15000, 'the held refresh');
	await waitFor(() => evaluate('!!document.querySelector(".raq-add-to-quote") && !!window.raqData'), 10000, 'button');
	const clickedAt = Date.now();
	await evaluate('document.querySelector(".raq-add-to-quote").click()');
	await answered('add', 1, 12000);
	const firstAdd = calls('add')[0];
	const waited = firstAdd.t - clickedAt;
	check('add went out after the ~5 s wait, not before', waited >= 4500 && waited < 9000, true);
	check('  with the printed (stale) nonce -> 403 raq_bad_nonce', `${firstAdd.nonce === STALE} ${firstAdd.status} ${firstAdd.body && firstAdd.body.data && firstAdd.body.data.code}`, 'true 403 raq_bad_nonce');
	await sleep(500);
	check('  no second refresh: the retry joins the pending one', calls('refresh').length, 1);
	check('  no retry before that refresh answers', calls('add').length, 1);
	await send('Fetch.continueRequest', { requestId: held2 });
	await answered('add', 2);
	const retry = calls('add')[1];
	check('retry -> 200', retry.status, 200);
	check('  sent with the nonce the refresh returned', retry.nonce, calls('refresh')[0].body && calls('refresh')[0].body.data && calls('refresh')[0].body.data.nonce);
	check('  added exactly once', retry.body && retry.body.data && retry.body.data.count, countAfterE + 1);
	await waitFor(() => evaluate(`document.querySelector(".raq-fab .raq-count").textContent.trim() === "${countAfterE + 1}"`), 5000, 'badge after the retry');
	ok('badge shows the retried add\'s count');
	listeners.splice(listeners.indexOf(onPause2), 1);
	await send('Fetch.disable');

	console.log('== E3. Uncached page, the refresh answer arrives after the add');
	// The server answers the refresh first (old count); the browser holds that answer until the add
	// has answered (new count). Without the guard in hydrate(), the late answer would repaint the
	// badge back to the old count.
	await send('Fetch.enable', { patterns: [{ urlPattern: '*admin-ajax.php*', requestStage: 'Response' }] });
	let held3 = null;
	const onPause3 = (method, params) => {
		if (method !== 'Fetch.requestPaused') return;
		const { action } = parsePost(params.request.postData || '');
		if (action === 'raq_refresh' && !held3) { held3 = params.requestId; return; }
		send('Fetch.continueRequest', { requestId: params.requestId }).catch(() => {});
	};
	listeners.push(onPause3);
	log = [];
	await send('Page.navigate', { url: `${BASE}${PAGE_PATH}?raq_e3=${Date.now()}` });
	await waitFor(() => held3, 15000, 'the held refresh answer');
	await waitFor(() => evaluate('!!document.querySelector(".raq-add-to-quote") && !!window.raqData'), 10000, 'button');
	check('page is a fresh render (printed nonce is not the stale one)', await evaluate(`!document.documentElement.outerHTML.includes('"nonce":"${STALE}"')`), true);
	await evaluate('document.querySelector(".raq-add-to-quote").click()');
	await answered('add', 1, 12000);
	const e3add = calls('add')[0];
	check('add -> 200 with the printed nonce after the wait', e3add.status, 200);
	const e3count = e3add.body && e3add.body.data && e3add.body.data.count;
	check('  added exactly once', e3count, countAfterE + 2);
	await send('Fetch.continueRequest', { requestId: held3 });
	await answered('refresh');
	const lateCount = calls('refresh')[0].body && calls('refresh')[0].body.data && calls('refresh')[0].body.data.count;
	check('late refresh carried the older count (the guard has something to guard)', lateCount, countAfterE + 1);
	await sleep(400);
	check('badge keeps the add\'s count after the late refresh lands', await evaluate('document.querySelector(".raq-fab .raq-count").textContent.trim()'), String(e3count));
	listeners.splice(listeners.indexOf(onPause3), 1);
	await send('Fetch.disable');

	console.log('== G. Quote Page summary hydrates');
	await open('/request-a-quote/');
	await answered('refresh');
	await waitFor(() => evaluate('(document.querySelector("[data-raq-summary]") || {}).textContent.includes("RAQ Test Product")'), 5000, 'summary rows');
	ok('summary lists the product from the visitor\'s list');

	console.log('== F. Legacy WooCommerce guest nonce, fresh cookies');
	wpEval("update_option( 'raq_test_legacy_wc_nonce', 1 );");
	await send('Network.clearBrowserCookies');
	await open(PAGE_PATH);
	await answered('refresh');
	await evaluate('document.querySelector(".raq-add-to-quote").click()');
	await answered('add');
	check('raq_add -> 200', calls('add')[0].status, 200);
	await evaluate(`(() => {
		const f = document.querySelector('.raq-drawer .raq-quote-form-full');
		const set = (n, v) => { const el = f.querySelector('[name="' + n + '"]'); el.value = v; };
		set('name', 'RAQ Browser Legacy'); set('email', 'raq-browser-legacy-${Date.now()}@example.test'); set('phone', '123456789');
		f.querySelector('.raq-submit').click();
	})()`);
	await answered('submit');
	const subs = calls('submit');
	check('raq_submit -> 200 (final attempt)', subs[subs.length - 1].status, 200);
	check('  first attempt already 200 (nonce adopted from the add answer)', subs[0].status, 200);
	check('  one more quote row', quoteCount(), q0 + 2);
} catch (e) {
	no(`aborted: ${e.message}`);
} finally {
	try { wpEval("delete_option( 'raq_test_legacy_wc_nonce' );"); } catch (e) { /* best effort */ }
	try { ws && ws.close(); } catch (e) { /* closing */ }
	brave.kill('SIGTERM');
	await new Promise((r) => { brave.once('exit', r); setTimeout(r, 3000); });
	// Brave's helper processes can still write into the profile just after the main process exits:
	// remove it, wait, and remove again so no profile is left behind.
	rmSync(profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 300 });
	await sleep(1500);
	rmSync(profile, { recursive: true, force: true, maxRetries: 10, retryDelay: 300 });
}

console.log(`\npassed ${pass}, failed ${fail}`);
process.exit(fail === 0 ? 0 : 1);
