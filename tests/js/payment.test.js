'use strict';

// Drives assets/js/payment.js (the order-pay reader panel) with a fake DOM, fetch and WebSocket.
// Run: node --test tests/js/

const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '../../assets/js/payment.js'), 'utf8');

function element() {
  return {
    textContent: '', disabled: false, innerHTML: '', scrollTop: 0, scrollHeight: 0, className: '', listeners: {},
    classList: { add() {}, remove() {} },
    addEventListener(type, fn) { this.listeners[type] = fn; },
    appendChild() {},
    querySelectorAll() { return []; },
  };
}

class FakeSocket {
  constructor(url, registry) { this.url = url; this.readyState = 0; this.sent = []; this.listeners = {}; registry.push(this); }
  addEventListener(type, fn) { this.listeners[type] = fn; }
  send(message) { this.sent.push(JSON.parse(message).messageType); }
  close() {
    if (this.readyState >= 2) return;
    this.readyState = 2;
    if (this.closeHeld) return;
    setTimeout(() => this.finishClose(), 0);
  }
  // Delay this socket's close event until finishClose(), as a slow closing handshake would.
  holdClose() { this.closeHeld = true; }
  finishClose() { this.readyState = 3; if (this.listeners.close) this.listeners.close(); }
  open() { this.readyState = 1; this.listeners.open(); }
  // The connection fails: the browser fires error on the socket.
  fail() { if (this.listeners.error) this.listeners.error(); }
  // The connection ends from the far side, with no payment result.
  drop() { this.readyState = 3; if (this.listeners.close) this.listeners.close(); }
  // A browser delivers no message to a socket that is closing or closed.
  receive(type, payload) { if (this.readyState === 1) this.listeners.message({ data: JSON.stringify({ messageType: type, messagePayload: payload }) }); }
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 5));

/**
 * Load the panel and wait for its reader list. `holdCancel` keeps the cancel request unanswered until released;
 * `logPost` makes the trace log post 'reject' or 'hang' forever.
 */
async function panel({ holdCancel = false, logPost = 'ok', traces = null, beacon = null, failCancel = false } = {}) {
  const nodes = { status: element(), readers: element(), log: element(), start: element(), cancel: element() };
  const root = {
    querySelector(selector) {
      return {
        '.paypal-reader-terminal__status': nodes.status,
        '.paypal-reader-terminal__readers': nodes.readers,
        '.paypal-reader-terminal__log': nodes.log,
        '.paypal-reader-terminal__start': nodes.start,
        '.paypal-reader-terminal__cancel': nodes.cancel,
      }[selector];
    },
  };
  const state = { posted: [], bodies: [], raw: [], beacons: [], windowListeners: {}, placeOrderClicks: 0, sockets: [], releaseCancel: null };
  const document = {
    querySelector(selector) {
      if (selector === '.paypal-reader-terminal') return root;
      if (selector === '#place_order') return { click() { state.placeOrderClicks++; } };
      return null;
    },
    createElement: () => element(),
  };
  const answers = {
    paypal_reader_get_readers: { mode: 'live', transport: 'zettle-ws', readers: [{ id: 'link-1', label: 'Front till' }] },
    paypal_reader_start_payment: { wsUrl: 'wss://reader.test/PATH-TICKET/s?ticket=secret-ticket', accessToken: 'secret-access-token', internalTraceId: 'trace', amount: 1000, currency: 'USD' },
    paypal_reader_cancel_payment: { state: 'canceled' },
    paypal_reader_confirm_payment: { state: 'completed' },
  };
  async function fetch(url, options) {
    const action = new URLSearchParams(options.body).get('action');
    state.posted.push(action);
    state.bodies.push(new URLSearchParams(options.body));
    state.raw.push({ action, body: options.body });
    if (action === 'paypal_reader_log' && logPost === 'reject') throw new Error('log post failed');
    if (action === 'paypal_reader_log' && logPost === 'hang') await new Promise(() => {});
    if (action === 'paypal_reader_cancel_payment' && holdCancel) {
      await new Promise((resolve) => { state.releaseCancel = resolve; });
    }
    if (action === 'paypal_reader_cancel_payment' && failCancel) {
      return { json: async () => ({ success: false, data: 'Cancel failed.' }) };
    }
    const data = action === 'paypal_reader_start_payment' && traces ? Object.assign({}, answers[action], { internalTraceId: traces.shift() }) : answers[action];
    return { json: async () => ({ success: true, data: data }) };
  }
  function WebSocket(url) { return new FakeSocket(url, state.sockets); }
  WebSocket.OPEN = 1;
  const context = {
    window: {
      paypalReaderData: { nonce: 'n', orderId: 21, orderKey: 'k', ajaxUrl: '/admin-ajax.php', amount: 1000, strings: {} },
      addEventListener(type, fn) { state.windowListeners[type] = fn; },
    },
    document, fetch, URLSearchParams, WebSocket,
    setTimeout: (fn) => setTimeout(fn, 0), setInterval, clearInterval, Date, JSON, Array, Object, String, Error, console,
  };
  if (beacon) {
    // `beacon` is what sendBeacon answers: 'accept' queues the post, 'refuse' returns false as over the quota.
    context.navigator = { sendBeacon(url, body) { state.beacons.push(body); return beacon === 'accept'; } };
  }
  vm.createContext(context);
  vm.runInContext(SOURCE, context);
  await settle();
  return { nodes, state };
}

async function startAndRequestPayment(nodes, state) {
  await nodes.start.listeners.click();
  await settle();
  const socket = state.sockets[state.sockets.length - 1];
  socket.open();
  socket.receive('STATUS_RESPONSE', { readerState: 'READY' });
  await settle();
  return socket;
}

test('a COMPLETED result is confirmed and the order is submitted', async () => {
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);
  assert.deepEqual(socket.sent, ['STATUS_REQUEST', 'PAYMENT_REQUEST']);

  socket.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'COMPLETED', resultPayload: {} });
  await settle();
  await settle();

  assert.ok(state.posted.includes('paypal_reader_confirm_payment'));
  assert.equal(state.placeOrderClicks, 1);
});

test('a cancel sends CANCEL_PAYMENT_REQUEST and closes its own socket', async () => {
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);

  await nodes.cancel.listeners.click();
  await settle();

  assert.deepEqual(socket.sent, ['STATUS_REQUEST', 'PAYMENT_REQUEST', 'CANCEL_PAYMENT_REQUEST']);
  assert.equal(socket.readyState, 3);
  assert.equal(nodes.start.disabled, false, 'Start is offered again.');
});

test('a cancel while the socket is connecting sends no payment request', async () => {
  const { nodes, state } = await panel();
  await nodes.start.listeners.click();
  await settle();
  const socket = state.sockets[0];

  await nodes.cancel.listeners.click();
  await settle();
  socket.open();
  socket.receive('STATUS_RESPONSE', { readerState: 'READY' });
  await settle();

  assert.deepEqual(socket.sent, []);
});

test('a new start after a cancel requests a payment on a new socket', async () => {
  const { nodes, state } = await panel();
  const first = await startAndRequestPayment(nodes, state);
  await nodes.cancel.listeners.click();
  await settle();

  const second = await startAndRequestPayment(nodes, state);

  assert.equal(first.readyState, 3);
  assert.deepEqual(second.sent, ['STATUS_REQUEST', 'PAYMENT_REQUEST']);
});

test('a slow cancel answer does not close the next payment\'s socket', async () => {
  const { nodes, state } = await panel({ holdCancel: true });
  const first = await startAndRequestPayment(nodes, state);
  const cancelling = nodes.cancel.listeners.click();
  await settle();
  // The reader answers the cancel before the server does, and the cashier starts again.
  first.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'CANCELED' });
  await settle();
  await nodes.start.listeners.click();
  await settle();
  const second = state.sockets[1];
  second.open();
  await settle();

  state.releaseCancel();
  await cancelling;
  await settle();
  second.receive('STATUS_RESPONSE', { readerState: 'READY' });
  await settle();

  assert.equal(second.readyState, 1, 'The old cancel answer must not close the new socket.');
  assert.deepEqual(second.sent, ['STATUS_REQUEST', 'PAYMENT_REQUEST']);
  assert.equal(nodes.start.disabled, true, 'Start stays disabled while the new payment runs.');
});

test('a cancel answer after the socket dropped with no result offers Start again', async () => {
  const { nodes, state } = await panel({ holdCancel: true });
  const socket = await startAndRequestPayment(nodes, state);
  const cancelling = nodes.cancel.listeners.click();
  await settle();
  socket.drop();
  await settle();

  state.releaseCancel();
  await cancelling;
  await settle();

  assert.equal(nodes.start.disabled, false, 'Start must be offered again.');
  assert.equal(nodes.cancel.disabled, true);
});

test('a reader result before the cancel answer, with no new start, ends as on main', async () => {
  const { nodes, state } = await panel({ holdCancel: true });
  const socket = await startAndRequestPayment(nodes, state);
  const cancelling = nodes.cancel.listeners.click();
  await settle();
  socket.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'CANCELED' });
  await settle();

  state.releaseCancel();
  await cancelling;
  await settle();

  // Recorded from origin/main's payment.js: the answer re-sets the status and the buttons.
  assert.equal(nodes.start.disabled, false);
  assert.equal(nodes.cancel.disabled, true);
  assert.equal(nodes.status.textContent, 'Payment canceled.');
  assert.equal(socket.readyState, 3);
});

test('an old socket\'s late close event does not take the new payment\'s socket', async () => {
  const { nodes, state } = await panel();
  const first = await startAndRequestPayment(nodes, state);
  first.holdClose();
  first.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'CANCELED' });
  await settle();
  await nodes.start.listeners.click();
  await settle();
  const second = state.sockets[1];
  second.open();
  await settle();

  first.finishClose();
  second.receive('STATUS_RESPONSE', { readerState: 'READY' });
  await settle();

  assert.deepEqual(second.sent, ['STATUS_REQUEST', 'PAYMENT_REQUEST']);
});

test('current behaviour: a COMPLETED result after the cancel was answered is not confirmed', async () => {
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);
  await nodes.cancel.listeners.click();
  await settle();

  // The answered cancel closed the socket, so a COMPLETED the reader sends afterwards is not delivered.
  socket.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'COMPLETED', resultPayload: {} });
  await settle();
  await settle();

  assert.equal(socket.readyState, 3);
  assert.equal(state.posted.includes('paypal_reader_confirm_payment'), false);
  assert.equal(state.placeOrderClicks, 0);
  assert.equal(nodes.start.disabled, false);
});

/** Every trace entry the panel posted to the log endpoint, in order. */
function traceEntries(state) {
  return state.bodies
    .filter((body) => body.get('action') === 'paypal_reader_log')
    .flatMap((body) => JSON.parse(body.get('entries')));
}

test('a payment attempt posts its reader trace, sent and received messages included, secrets redacted', async () => {
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);
  socket.receive('SOMETHING_NEW', { accessToken: 'secret-from-reader', detail: 'unknown shape' });
  socket.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'COMPLETED', resultPayload: { CARD_PAYMENT_UUID: 'u-1' } });
  await settle();
  await settle();

  const logPosts = state.bodies.filter((body) => body.get('action') === 'paypal_reader_log');
  assert.ok(logPosts.length >= 1, 'The trace is posted.');
  for (const body of logPosts) {
    const socketEvents = JSON.parse(body.get('entries')).some((entry) => entry.event.startsWith('ws_'));
    // Start is recorded before the session exists, so it carries no trace id.
    assert.equal(body.get('internal_trace_id'), socketEvents ? 'trace' : '');
    assert.equal(body.get('nonce'), 'n', 'The log post carries the till guard fields.');
    assert.equal(body.get('order_key'), 'k');
  }
  const entries = traceEntries(state);
  const events = entries.map((entry) => entry.event);
  for (const event of ['start', 'ws_connect', 'ws_open', 'ws_sent', 'ws_received', 'ws_unknown_type', 'ws_close']) {
    assert.ok(events.includes(event), `${event} is traced: ${events.join(', ')}`);
  }
  const text = JSON.stringify(entries);
  for (const sent of ['STATUS_REQUEST', 'PAYMENT_REQUEST', 'STATUS_RESPONSE', 'SOMETHING_NEW', 'unknown shape', 'u-1', 'wss://reader.test']) {
    assert.ok(text.includes(sent), `${sent} is in the trace`);
  }
  for (const secret of ['secret-access-token', 'secret-ticket', 'secret-from-reader']) {
    assert.ok(!text.includes(secret), `${secret} must be redacted`);
  }
  assert.equal(state.placeOrderClicks, 1);
});

test('the trace names the WebSocket scheme and host only, never a ticket in its path or query', async () => {
  const { nodes, state } = await panel();
  await startAndRequestPayment(nodes, state);
  await nodes.cancel.listeners.click();
  await settle();

  const connect = traceEntries(state).find((entry) => entry.event === 'ws_connect');
  assert.ok(connect, 'The connect is traced.');
  assert.equal(JSON.parse(connect.detail).host, 'wss://reader.test');
  const text = JSON.stringify(traceEntries(state));
  assert.ok(!text.includes('PATH-TICKET'), 'A ticket in the URL path must not be traced.');
  assert.ok(!text.includes('secret-ticket'), 'A ticket in the URL query must not be traced.');
});

test('a failing or hanging log post does not change the payment outcome', async () => {
  for (const logPost of ['reject', 'hang']) {
    const { nodes, state } = await panel({ logPost });
    const socket = await startAndRequestPayment(nodes, state);
    assert.deepEqual(socket.sent, ['STATUS_REQUEST', 'PAYMENT_REQUEST']);
    socket.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'COMPLETED', resultPayload: {} });
    await settle();
    await settle();

    assert.ok(state.posted.includes('paypal_reader_log'), `${logPost}: the trace post was attempted`);
    assert.ok(state.posted.includes('paypal_reader_confirm_payment'), `${logPost}: the result is confirmed`);
    assert.equal(state.placeOrderClicks, 1, `${logPost}: the order is submitted`);
  }
});

test('a cancel posts the trace with the socket close', async () => {
  const { nodes, state } = await panel();
  await startAndRequestPayment(nodes, state);
  await nodes.cancel.listeners.click();
  await settle();

  const events = traceEntries(state).map((entry) => entry.event);
  assert.ok(events.includes('cancel'), events.join(', '));
  assert.ok(events.includes('ws_close'), events.join(', '));
});

test('an old socket\'s late close is posted under its own attempt\'s trace id', async () => {
  const { nodes, state } = await panel({ traces: ['trace-1', 'trace-2'] });
  const first = await startAndRequestPayment(nodes, state);
  first.holdClose();
  first.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'CANCELED' });
  await settle();
  await nodes.start.listeners.click();
  await settle();
  const second = state.sockets[1];
  second.open();
  await settle();

  first.finishClose();
  second.receive('STATUS_RESPONSE', { readerState: 'READY' });
  await settle();

  const posts = state.bodies.filter((body) => body.get('action') === 'paypal_reader_log');
  const tracesOf = (match) => posts
    .filter((body) => JSON.parse(body.get('entries')).some(match))
    .map((body) => body.get('internal_trace_id'));
  assert.deepEqual(tracesOf((entry) => entry.event === 'ws_close' && JSON.parse(entry.detail).current === false), ['trace-1']);
  assert.deepEqual(tracesOf((entry) => entry.event === 'ws_open'), ['trace-1', 'trace-2']);
  assert.deepEqual(second.sent, ['STATUS_REQUEST', 'PAYMENT_REQUEST']);
});

test('every trace post stays under the byte limit and no entry is lost', async () => {
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);
  const stage = '\u4e2d'.repeat(1800);
  for (let i = 0; i < 20; i++) socket.receive('PAYMENT_PROGRESS', { progressName: stage, step: i });
  socket.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'COMPLETED', resultPayload: {} });
  await settle();
  await settle();

  const logs = state.raw.filter((post) => post.action === 'paypal_reader_log');
  for (const post of logs) assert.ok(post.body.length <= 60000, `A trace post of ${post.body.length} bytes is over the limit.`);
  const steps = traceEntries(state)
    .filter((entry) => entry.event === 'ws_received' && entry.detail.includes('PAYMENT_PROGRESS'))
    .map((entry) => JSON.parse(entry.detail).messagePayload.step);
  assert.deepEqual(steps, Array.from({ length: 20 }, (_, i) => i));
  assert.equal(state.placeOrderClicks, 1);
});

test('pagehide sends the buffered trace as a form-encoded beacon', async () => {
  const { nodes, state } = await panel({ beacon: 'accept' });
  await startAndRequestPayment(nodes, state);
  state.windowListeners.pagehide();

  // One beacon per trace id: Start (recorded before the session) has none, the socket events have the session's.
  assert.deepEqual(state.beacons.map((body) => body.get('internal_trace_id')), ['', 'trace']);
  for (const body of state.beacons) {
    assert.ok(body instanceof URLSearchParams, 'A URLSearchParams beacon is sent as application/x-www-form-urlencoded.');
    assert.equal(body.get('action'), 'paypal_reader_log');
  }
  const events = state.beacons.flatMap((body) => JSON.parse(body.get('entries'))).map((entry) => entry.event);
  for (const event of ['start', 'ws_connect', 'ws_open', 'ws_sent', 'ws_received']) assert.ok(events.includes(event), events.join(', '));
  assert.equal(state.posted.includes('paypal_reader_log'), false, 'An accepted beacon is not posted again.');
});

test('a refused beacon posts the buffered trace through fetch', async () => {
  const { nodes, state } = await panel({ beacon: 'refuse' });
  await startAndRequestPayment(nodes, state);
  state.windowListeners.pagehide();
  await settle();

  assert.equal(state.beacons.length, 2, 'Each trace id\'s beacon was tried first.');
  const events = traceEntries(state).map((entry) => entry.event);
  for (const event of ['start', 'ws_connect', 'ws_open', 'ws_sent', 'ws_received']) assert.ok(events.includes(event), events.join(', '));
});

test('no credential survives in free-text secret pairs a reader sends', async () => {
  const cases = [
    ['access_token: abc client_secret: private-credential', ['abc', 'private-credential']],
    ['Authorization: Basic dXNlcjpwYXNz', ['dXNlcjpwYXNz']],
    ['authorization=Basic dXNlcjpwYXNz', ['dXNlcjpwYXNz']],
    ['authorization=Bearer abc.def', ['abc.def']],
    ['token=abc&secret=def', ['abc', 'def']],
    ['{"note":"password: hunter2 next"}', ['hunter2']],
  ];
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);
  for (const [text] of cases) socket.listeners.message({ data: text });
  socket.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'COMPLETED', resultPayload: {} });
  await settle();
  await settle();

  // Received: STATUS_RESPONSE, then the cases in order, then the result.
  const received = traceEntries(state).filter((entry) => entry.event === 'ws_received').slice(1, 1 + cases.length);
  assert.equal(received.length, cases.length);
  cases.forEach(([text, credentials], i) => {
    for (const credential of credentials) assert.ok(!received[i].detail.includes(credential), `${text} -> ${received[i].detail}`);
  });
});

test('a cancel that fails after a new start is traced under the cancelled attempt', async () => {
  const { nodes, state } = await panel({ holdCancel: true, failCancel: true, traces: ['trace-1', 'trace-2'] });
  const first = await startAndRequestPayment(nodes, state);
  const cancelling = nodes.cancel.listeners.click();
  await settle();
  first.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'CANCELED' });
  await settle();
  await nodes.start.listeners.click();
  await settle();
  state.sockets[1].open();
  await settle();

  state.releaseCancel();
  await cancelling;
  await settle();

  const failedUnder = state.bodies
    .filter((body) => body.get('action') === 'paypal_reader_log')
    .filter((body) => JSON.parse(body.get('entries')).some((entry) => entry.event === 'ajax_failed'))
    .map((body) => body.get('internal_trace_id'));
  assert.deepEqual(failedUnder, ['trace-1']);
});

const CONNECTION_LOST = 'Connection to the reader was lost. The card may still be charged: check the reader before you start again.';

test('a socket error says the connection was lost and the card may still be charged', async () => {
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);
  socket.fail();
  await settle();

  assert.equal(nodes.status.textContent, CONNECTION_LOST);
  assert.equal(nodes.start.disabled, false, 'The buttons are reset as before.');
  assert.equal(nodes.cancel.disabled, true);
});

test('an ERROR_RESPONSE from the reader still shows the failure with its reason', async () => {
  const { nodes, state } = await panel();
  const socket = await startAndRequestPayment(nodes, state);
  socket.receive('ERROR_RESPONSE', { reason: 'READER_BUSY' });
  await settle();

  assert.equal(nodes.status.textContent, 'Payment failed. (READER_BUSY)');
});

test('a late error from an old socket leaves the new attempt\'s status and buttons alone', async () => {
  const { nodes, state } = await panel();
  const first = await startAndRequestPayment(nodes, state);
  first.holdClose();
  first.receive('PAYMENT_RESULT_RESPONSE', { resultStatus: 'CANCELED' });
  await settle();
  const second = await startAndRequestPayment(nodes, state);
  const status = nodes.status.textContent;

  first.fail();
  await settle();

  assert.equal(nodes.status.textContent, status);
  assert.equal(nodes.start.disabled, true, 'Start stays disabled while the new payment runs.');
  assert.equal(nodes.cancel.disabled, false);
  assert.equal(second.readyState, 1);
});
