'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { PREFIX, loadScanner } = require('./support/scanner');

const RUNNING = { status: 'running', progress: 50, message: 'Processed 1 / 2' };

test('nothing is set up on a page without the form', () => {
	const page = loadScanner('<p>Other page</p>');
	assert.deepEqual(page.errors, []);
	assert.equal(page.requests.length, 0);
});

test('every request carries the form fields and the nonce', () => {
	const page = loadScanner();
	page.start();
	page.click('blpc-pause');
	page.pending('scan_toggle_pause').succeed({ success: true });
	page.click('blpc-stop');
	assert.deepEqual(
		page.requests.map((request) => request.action),
		['scan_start', 'scan_status', 'scan_toggle_pause', 'scan_cancel']
	);
	for (const request of page.requests) {
		assert.equal(
			request.url,
			'https://example.test/wp-admin/admin-ajax.php'
		);
		assert.equal(request.data.get(`${PREFIX}nonce`), 'page-nonce');
		assert.deepEqual(request.data.getAll(`${PREFIX}plugins[]`), ['alpha']);
	}
	for (const request of page.requests.slice(1)) {
		assert.equal(request.data.get('job_id'), 'job-1');
	}
	assert.equal(page.sent('scan_status')[0].data.get('tick'), '1');
});

test('polls run one at a time until the report arrives', () => {
	const page = loadScanner();
	page.start();
	assert.equal(page.timers.size, 0);
	page.status(RUNNING);
	assert.match(page.results().textContent, /running \(50%\)\. Processed/);
	assert.equal(page.tick(), 1000);
	page.status({ status: 'done', html: '<h2>Report</h2>' });
	assert.equal(page.results().innerHTML, '<h2>Report</h2>');
	assert.equal(page.timers.size, 0);
	assert.equal(page.document.getElementById('blpc-controls'), null);
});

test('messages are shown as text', () => {
	const page = loadScanner();
	const bad = '<img src=x onerror=alert(1)>';
	page.submit();
	page.pending('scan_start').succeed({
		success: false,
		data: { message: bad },
	});
	assert.equal(page.results().querySelector('img'), null);
	assert.ok(page.results().textContent.includes(bad));

	page.start();
	page.status({ status: bad, message: bad });
	assert.equal(page.results().querySelector('img'), null);
	page.tick();
	page.status({ status: 'error', message: bad });
	assert.equal(page.results().querySelector('img'), null);
	assert.ok(page.results().textContent.includes(bad));
	assert.equal(page.timers.size, 0);
});

test('a refused status request ends the scan', () => {
	const page = loadScanner();
	page.start();
	page.pending('scan_status').succeed({
		success: false,
		data: { message: 'Job not found or expired.' },
	});
	assert.match(page.results().textContent, /Job not found or expired/);
	assert.equal(page.timers.size, 0);
	assert.equal(page.document.getElementById('blpc-controls'), null);
});

test('a scan that cannot start says so', () => {
	const page = loadScanner();
	page.submit();
	page.pending('scan_start').fail();
	assert.match(page.results().textContent, /AJAX request failed/);
	assert.equal(page.sent('scan_status').length, 0);
});

test('failed polls are retried, then given up after ten in a row', () => {
	const page = loadScanner();
	page.start();
	page.status(RUNNING);
	page.tick();
	page.pending('scan_status').fail(504);
	assert.equal(page.document.getElementById('blpc-poll-warning'), null);
	page.tick();
	page.pending('scan_status').fail(504);
	assert.match(
		page.document.getElementById('blpc-poll-warning').textContent,
		/HTTP 504.*2 of 10/
	);

	// One answer starts the count again.
	page.tick();
	page.status(RUNNING);
	for (let failure = 1; failure <= 10; failure++) {
		page.tick();
		page.pending('scan_status').fail(500);
	}
	assert.match(page.results().textContent, /stopped responding \(HTTP 500\)/);
	assert.equal(page.timers.size, 0);
	assert.equal(page.document.getElementById('blpc-controls'), null);
});

test('pause asks for a status at once and offers to resume', () => {
	const page = loadScanner();
	page.start();
	page.click('blpc-pause');
	const pause = page.document.getElementById('blpc-pause');
	assert.equal(pause.disabled, true);
	page.pending('scan_toggle_pause').succeed({
		success: true,
		data: { status: 'paused' },
	});
	assert.equal(pause.disabled, false);
	assert.equal(pause.textContent, 'Resume');

	// The poll already on its way is not doubled; the next one follows without the usual wait.
	assert.equal(page.sent('scan_status').length, 1);
	page.status({ status: 'paused', progress: 0 });
	assert.equal(page.tick(), 0);
	page.click('blpc-pause');
	page.pending('scan_toggle_pause').succeed({
		success: true,
		data: { status: 'running' },
	});
	assert.equal(pause.textContent, 'Pause');
});

test('stop keeps polling until the server has stopped', () => {
	const page = loadScanner();
	page.start();
	page.click('blpc-stop');
	const stop = page.document.getElementById('blpc-stop');
	assert.equal(stop.disabled, true);
	page.pending('scan_cancel').succeed({ success: true });
	page.status({ status: 'cancelling' });
	assert.equal(stop.disabled, true);
	assert.equal(page.tick(), 0);
	page.status({ status: 'cancelled', html: '<p>Stopped</p>' });
	assert.equal(page.results().innerHTML, '<p>Stopped</p>');
	assert.equal(page.timers.size, 0);
});

test('an answer for a replaced scan is ignored', () => {
	const page = loadScanner();
	page.start('old');
	page.start('new');
	page.status({ status: 'done', html: 'old report' });
	assert.doesNotMatch(page.results().textContent, /old report/);
	assert.equal(page.tick(), 0);
	assert.equal(page.pending('scan_status').data.get('job_id'), 'new');
});
