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
  // The connection ends from the far side, with no payment result.
  drop() { this.readyState = 3; if (this.listeners.close) this.listeners.close(); }
  // A browser delivers no message to a socket that is closing or closed.
  receive(type, payload) { if (this.readyState === 1) this.listeners.message({ data: JSON.stringify({ messageType: type, messagePayload: payload }) }); }
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 5));

/** Load the panel and wait for its reader list. `holdCancel` keeps the cancel request unanswered until released. */
async function panel({ holdCancel = false } = {}) {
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
  const state = { posted: [], placeOrderClicks: 0, sockets: [], releaseCancel: null };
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
    paypal_reader_start_payment: { wsUrl: 'wss://reader.test/s', accessToken: 't', internalTraceId: 'trace', amount: 1000, currency: 'USD' },
    paypal_reader_cancel_payment: { state: 'canceled' },
    paypal_reader_confirm_payment: { state: 'completed' },
  };
  async function fetch(url, options) {
    const action = new URLSearchParams(options.body).get('action');
    state.posted.push(action);
    if (action === 'paypal_reader_cancel_payment' && holdCancel) {
      await new Promise((resolve) => { state.releaseCancel = resolve; });
    }
    return { json: async () => ({ success: true, data: answers[action] }) };
  }
  function WebSocket(url) { return new FakeSocket(url, state.sockets); }
  WebSocket.OPEN = 1;
  const context = {
    window: { paypalReaderData: { nonce: 'n', orderId: 21, orderKey: 'k', ajaxUrl: '/admin-ajax.php', amount: 1000, strings: {} } },
    document, fetch, URLSearchParams, WebSocket,
    setTimeout: (fn) => setTimeout(fn, 0), setInterval, clearInterval, Date, JSON, Array, Object, String, Error, console,
  };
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
