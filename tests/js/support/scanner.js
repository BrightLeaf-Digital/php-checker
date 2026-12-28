'use strict';

/*
 * Loads the scanner's admin script into a jsdom page with WordPress' jQuery. Requests wait until
 * the test answers them, and timers run only when the test fires them.
 */
const fs = require('node:fs');
const path = require('node:path');

const pluginRoot = path.resolve(__dirname, '../../..');
const source = fs.readFileSync(
	path.join(pluginRoot, 'assets/js/brightleaf-digital-php-checker-admin.js'),
	'utf8'
);

/**
 * jsdom comes from the GravityOps core checkout beside wp-content, whose own suite (and so the
 * release gate) already needs it, instead of a second node_modules here.
 *
 * @return {Object} The jsdom module.
 */
function loadJsdom() {
	const candidates = [
		process.env.JSDOM_MODULE,
		'jsdom',
		path.resolve(pluginRoot, '../../../gravityops/node_modules/jsdom'),
	].filter(Boolean);
	for (const candidate of candidates) {
		try {
			return require(candidate);
		} catch (error) {
			if (error.code !== 'MODULE_NOT_FOUND') {
				throw error;
			}
		}
	}
	throw new Error(
		'jsdom not found. Run "npm ci" in the gravityops checkout, or set JSDOM_MODULE to its path.'
	);
}

/**
 * The jQuery the script gets in wp-admin: the one of the WordPress around this plugin.
 *
 * @return {string} Source code.
 */
function loadJquery() {
	const wordpress =
		process.env.GOPCS_TEST_WP_DIR || path.resolve(pluginRoot, '../../..');
	const file = path.join(wordpress, 'wp-includes/js/jquery/jquery.js');
	if (!fs.existsSync(file)) {
		throw new Error(
			`${file} not found. Set GOPCS_TEST_WP_DIR to a WordPress root.`
		);
	}
	return fs.readFileSync(file, 'utf8');
}

const { JSDOM, VirtualConsole } = loadJsdom();
const jquery = loadJquery();

const PREFIX = 'brightleaf_digital_php_checker_';
const FORM = `
	<form id="brightleaf-digital-php-checker-form">
		<input type="hidden" name="${PREFIX}nonce" value="page-nonce">
		<input type="checkbox" name="${PREFIX}plugins[]" value="alpha" checked>
		<input type="checkbox" name="${PREFIX}plugins[]" value="beta">
		<button type="submit">Run scan</button>
	</form>
	<div id="brightleaf-digital-php-checker-results"></div>`;

/**
 * @param {string} body Page markup; the scan form by default.
 * @return {Object} Page helpers.
 */
function loadScanner(body = FORM) {
	const errors = [];
	const virtualConsole = new VirtualConsole();
	// The message only: a failed comparison prints an error object with all it holds, even a whole window.
	virtualConsole.on('jsdomError', (error) => errors.push(error.message));
	const { window } = new JSDOM(
		`<!DOCTYPE html><html><body>${body}</body></html>`,
		{
			url: 'https://example.test/wp-admin/tools.php?page=php-compat-delta',
			runScripts: 'outside-only',
			virtualConsole,
		}
	);
	const { document } = window;
	window.eval(jquery);
	const $ = window.jQuery;
	// Run ready callbacks and request callbacks at once, not on a timer.
	$.fn.ready = function (callback) {
		callback.call(document, $);
		return this;
	};

	const requests = [];
	$.post = (url, body_) => {
		const callbacks = { done: [], fail: [], always: [] };
		const request = {
			url,
			data: new URLSearchParams(body_),
			action: new URLSearchParams(body_)
				.get('action')
				.replace(PREFIX, ''),
			answered: false,
			succeed(response) {
				request.answered = true;
				callbacks.done.forEach((callback) => callback(response));
				callbacks.always.forEach((callback) => callback());
			},
			fail(status = 0) {
				request.answered = true;
				callbacks.fail.forEach((callback) => callback({ status }));
				callbacks.always.forEach((callback) => callback());
			},
		};
		requests.push(request);
		const promise = {};
		for (const name of Object.keys(callbacks)) {
			promise[name] = (callback) => {
				callbacks[name].push(callback);
				return promise;
			};
		}
		return promise;
	};

	const timers = new Map();
	let lastTimer = 0;
	window.setTimeout = (callback, delay) => {
		timers.set(++lastTimer, { callback, delay });
		return lastTimer;
	};
	window.clearTimeout = (id) => timers.delete(id);

	window.brightleafDigitalPhpCheckerAjax = {
		ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
		pollInterval: 1000,
	};
	window.eval(source);

	const page = {
		window,
		document,
		requests,
		errors,
		timers,
		results: () =>
			document.getElementById('brightleaf-digital-php-checker-results'),
		sent: (action) =>
			requests.filter((request) => request.action === action),
		// The request still waiting for an answer.
		pending(action) {
			const waiting = page
				.sent(action)
				.filter((request) => !request.answered);
			if (waiting.length !== 1) {
				throw new Error(
					`${waiting.length} "${action}" requests are waiting`
				);
			}
			return waiting[0];
		},
		// Runs the only timer and returns its delay.
		tick() {
			if (timers.size !== 1) {
				throw new Error(`${timers.size} timers are set`);
			}
			const [[id, timer]] = timers;
			timers.delete(id);
			timer.callback();
			return timer.delay;
		},
		submit() {
			document.querySelector('form').dispatchEvent(
				new window.Event('submit', {
					bubbles: true,
					cancelable: true,
				})
			);
		},
		start(id = 'job-1') {
			page.submit();
			page.pending('scan_start').succeed({
				success: true,
				data: { job_id: id },
			});
		},
		status(data) {
			page.pending('scan_status').succeed({ success: true, data });
		},
		click: (id) => document.getElementById(id).click(),
	};
	return page;
}

module.exports = { PREFIX, loadScanner };
