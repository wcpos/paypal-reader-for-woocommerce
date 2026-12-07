(function () {
  const config = window.paypalReaderData || null;
  const root = document.querySelector('.paypal-reader-terminal');

  if (!config || !root) {
    return;
  }

  const strings = config.strings || {};
  const statusNode = root.querySelector('.paypal-reader-terminal__status');
  const readersNode = root.querySelector('.paypal-reader-terminal__readers');
  const logNode = root.querySelector('.paypal-reader-terminal__log');
  const startButton = root.querySelector('.paypal-reader-terminal__start');
  const cancelButton = root.querySelector('.paypal-reader-terminal__cancel');

  let selectedReaderId = null;
  let transport = null;
  let pollTimer = null;
  let socket = null;
  let starts = 0; // incremented by every Start; a cancel answer is stale once a new start has happened

  // ---- Reader trace: socket events and AJAX failures, posted to the WooCommerce log ----
  // 20 entries of at most 2 KB stay under the 64 KB a keepalive fetch or beacon may carry; the server takes 20 per post.
  const TRACE_BATCH = 20;
  const TRACE_DETAIL_MAX = 2000;
  const SECRET_KEY = /token|secret|assertion|password|nonce|^authorization$|order_?key|api_?key|jwt/i;
  let trace = [];
  let traceId = '';

  function scrub(text) {
    return String(text)
      .replace(/Bearer\s+[\w.~+/-]+=*/gi, 'Bearer [redacted]')
      .replace(/eyJ[\w-]+\.[\w-]+\.[\w-]*/g, '[redacted]')
      .replace(/((?:wss?|https?):\/\/[^\s"'?#]+)[?#][^\s"']*/gi, '$1?[redacted]')
      .replace(/("?(?:[\w-]*(?:token|secret|assertion|password|nonce|order_?key|api_?key|jwt)[\w-]*|authorization)"?\s*[:=]\s*)("[^"]*"?|[^\s",&}]+)/gi, '$1"[redacted]"');
  }

  /** Secret keys lose their values at any depth; JSON text is redacted by key, other text is scrubbed. */
  function redact(value, depth) {
    depth = depth || 0;
    if (typeof value === 'string') {
      let parsed = null;
      try { parsed = JSON.parse(value); } catch (e) { /* not JSON */ }
      return parsed && typeof parsed === 'object' ? JSON.stringify(redact(parsed, depth + 1)) : scrub(value);
    }
    if (!value || typeof value !== 'object') return value;
    if (depth > 12) return '[too deep]';
    const clean = Array.isArray(value) ? [] : {};
    Object.keys(value).forEach((key) => {
      clean[key] = SECRET_KEY.test(key) ? '[redacted]' : redact(value[key], depth + 1);
    });
    return clean;
  }

  function record(event, detail) {
    try {
      let text = redact(detail === undefined ? '' : detail);
      if (typeof text !== 'string') text = JSON.stringify(text);
      trace.push({ at: new Date().toISOString(), event: event, detail: text.slice(0, TRACE_DETAIL_MAX) });
      if (trace.length >= TRACE_BATCH) flushTrace();
    } catch (e) { /* logging never breaks a payment */ }
  }

  /** Fire-and-forget: never awaited by the payment flow, every failure swallowed. */
  function flushTrace(beacon) {
    try {
      if (!trace.length) return;
      const body = params('paypal_reader_log', { internal_trace_id: traceId, entries: JSON.stringify(trace.splice(0, TRACE_BATCH)) });
      if (beacon && typeof navigator !== 'undefined' && navigator.sendBeacon && navigator.sendBeacon(config.ajaxUrl, body)) return;
      const headers = { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' };
      Promise.resolve(fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: headers, body: body.toString() })).catch(() => {});
    } catch (e) { /* logging never breaks a payment */ }
  }

  function log(message) {
    if (!logNode) return;
    logNode.textContent += `[${new Date().toLocaleTimeString()}] ${message}\n`;
    logNode.scrollTop = logNode.scrollHeight;
  }

  function setStatus(message) {
    if (statusNode) {
      statusNode.textContent = message;
    }
    log(message);
  }

  function params(action, extra) {
    return new URLSearchParams(Object.assign({
      action: action,
      nonce: config.nonce,
      order_id: String(config.orderId),
      order_key: config.orderKey,
      cashier_token: config.cashierToken || '',
    }, extra || {}));
  }

  function request(action, extra) {
    return post(action, extra).catch((error) => {
      record('ajax_failed', { action: action, error: error && error.message });
      throw error;
    });
  }

  async function post(action, extra) {
    const body = params(action, extra);

    const response = await fetch(config.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(),
    });

    let payload;
    try {
      payload = await response.json();
    } catch (e) {
      throw new Error('Invalid server response.');
    }
    if (!payload || !payload.success) {
      const msg = payload && typeof payload.data === 'string'
        ? payload.data
        : (payload && payload.data && payload.data.message) || 'Request failed.';
      throw new Error(msg);
    }
    return payload.data;
  }

  function renderReaders(readers) {
    if (!readersNode) return;
    readersNode.innerHTML = '';

    if (!readers.length) {
      const empty = document.createElement('p');
      empty.className = 'paypal-reader-terminal__empty';
      empty.textContent = strings.noReaders || 'No readers paired yet.';
      readersNode.appendChild(empty);
      if (startButton) startButton.disabled = true;
      return;
    }

    readers.forEach((reader, index) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'button paypal-reader-terminal__reader';
      button.textContent = reader.label + (reader.status ? ` (${reader.status})` : '');
      button.addEventListener('click', () => {
        selectedReaderId = reader.id;
        Array.from(readersNode.querySelectorAll('button')).forEach((node) => node.classList.remove('is-selected'));
        button.classList.add('is-selected');
        setStatus(`Selected ${reader.label}`);
      });

      if (index === 0) {
        selectedReaderId = reader.id;
        button.classList.add('is-selected');
      }
      readersNode.appendChild(button);
    });
  }

  async function loadReaders() {
    setStatus(strings.loadingReaders || 'Loading readers…');
    const data = await request('paypal_reader_get_readers', {});
    transport = data.transport || 'mock';
    renderReaders(data.readers || []);
    setStatus(`Mode: ${data.mode}. Ready to start payment.`);
  }

  function submitCheckout() {
    const placeOrder = document.querySelector('#place_order');
    if (placeOrder) {
      placeOrder.click();
    }
  }

  function resetButtons() {
    if (startButton) startButton.disabled = false;
    if (cancelButton) cancelButton.disabled = true;
  }

  // ---- Mock transport (CI only) ---------------------------------------
  async function checkMockPaymentStatus() {
    const status = await request('paypal_reader_check_payment_status', {});
    const progress = status.current_progress || status.state;
    setStatus(`Payment status: ${progress}`);

    if (status.state === 'completed') {
      clearInterval(pollTimer);
      pollTimer = null;
      resetButtons();
      setStatus(strings.paymentComplete || 'Payment complete. Submitting order…');
      setTimeout(submitCheckout, 400);
    } else if (status.state === 'canceled') {
      clearInterval(pollTimer);
      pollTimer = null;
      resetButtons();
      setStatus(strings.paymentCanceled || 'Payment canceled.');
    }
  }

  async function startMockPayment() {
    const started = await request('paypal_reader_start_payment', {
      reader_id: selectedReaderId,
      amount: String(config.amount),
    });
    if (started.cashierToken) config.cashierToken = started.cashierToken;
    setStatus(`Started attempt ${started.attempt_id}`);

    clearInterval(pollTimer);
    pollTimer = setInterval(() => {
      checkMockPaymentStatus().catch((error) => setStatus(error.message));
    }, 1000);
  }

  // ---- Zettle WebSocket transport -------------------------------------
  function closeSocket() {
    if (socket) {
      try { socket.close(); } catch (e) { /* noop */ }
      socket = null;
    }
  }

  function sendSocket(message) {
    if (!socket || socket.readyState !== WebSocket.OPEN) {
      record('ws_send_skipped', message.messageType);
      return;
    }
    record('ws_sent', message);
    socket.send(JSON.stringify(message));
  }

  async function confirmPayment(result, internalTraceId) {
    try {
      await request('paypal_reader_confirm_payment', {
        result: JSON.stringify(result),
        internal_trace_id: internalTraceId || '',
      });
      setStatus(strings.paymentComplete || 'Payment complete. Submitting order…');
      setTimeout(submitCheckout, 400);
    } catch (error) {
      setStatus(error.message || strings.paymentFailed || 'Payment failed.');
      resetButtons();
    }
    flushTrace();
  }

  function openZettleSocket(session) {
    closeSocket();
    setStatus(strings.connectingReader || 'Connecting to reader…');

    traceId = session.internalTraceId || '';
    // Scheme and host only: the session ticket may sit anywhere in the WebSocket URL.
    let wsHost = '';
    try {
      const parts = /^([a-z][\w+.-]*:\/\/)(?:[^/?#@]*@)?([^/?#]*)/i.exec(String(session.wsUrl));
      wsHost = parts ? parts[1] + parts[2] : '';
    } catch (e) { /* logging never breaks a payment */ }
    record('ws_connect', { host: wsHost, linkId: session.linkId, amount: session.amount, currency: session.currency });
    const ws = new WebSocket(session.wsUrl);
    socket = ws;

    socket.addEventListener('open', () => {
      record('ws_open');
      // Query the reader state; PAYMENT_REQUEST should only be sent once
      // the reader reports READY.
      sendSocket({ messageType: 'STATUS_REQUEST' });
    });

    socket.addEventListener('error', () => {
      record('ws_error', { readyState: ws.readyState });
      flushTrace();
      setStatus(strings.paymentFailed || 'Payment failed.');
      resetButtons();
    });

    socket.addEventListener('close', (event) => {
      const closed = event || {};
      record('ws_close', { code: closed.code, reason: closed.reason, wasClean: closed.wasClean, current: socket === ws });
      flushTrace();
      // A late close of an earlier socket must not clear the current one.
      if (socket === ws) socket = null;
    });

    socket.addEventListener('message', (event) => {
      record('ws_received', event.data);
      let message;
      try {
        message = JSON.parse(event.data);
      } catch (e) {
        log('Unparseable message: ' + event.data);
        return;
      }

      const type = message.messageType || message.type || '';
      const payload = message.messagePayload || message.payload || message;

      switch (type) {
        case 'STATUS_RESPONSE': {
          const state = payload.readerState || payload.state || '';
          log(`Reader state: ${state}`);
          if (state === 'READY' || state === 'IDLE') {
            setStatus(strings.readerReady || 'Reader ready. Requesting payment…');
            sendSocket({
              messageType: 'PAYMENT_REQUEST',
              messagePayload: {
                accessToken: session.accessToken,
                expiresAt: session.expiresAt,
                internalTraceId: session.internalTraceId,
                amount: String(session.amount),
                currency: session.currency,
                tippingType: session.tippingType || 'NONE',
              },
            });
          }
          break;
        }

        case 'PAYMENT_PROGRESS':
        case 'PAYMENT_IN_PROGRESS':
        case 'PRESENT_CARD':
        case 'PROCESSING':
        case 'SIGNATURE_REQUIRED': {
          const stage = payload.progressName || payload.stage || type;
          setStatus(`${strings.paymentInProgress || 'Payment in progress…'} (${stage})`);
          break;
        }

        case 'PAYMENT_RESULT_RESPONSE':
        case 'PAYMENT_RESULT': {
          closeSocket();
          if (cancelButton) cancelButton.disabled = true;
          const resultStatus = payload.resultStatus || payload.status || '';
          if (resultStatus === 'COMPLETED') {
            confirmPayment(payload, session.internalTraceId);
          } else if (resultStatus === 'CANCELLED' || resultStatus === 'CANCELED') {
            setStatus(strings.paymentCanceled || 'Payment canceled.');
            resetButtons();
          } else {
            const reason = payload.failureReason || payload.reason || resultStatus || 'unknown';
            setStatus(`${strings.paymentFailed || 'Payment failed.'} (${reason})`);
            resetButtons();
          }
          flushTrace();
          break;
        }

        case 'ERROR':
        case 'ERROR_RESPONSE': {
          const reason = payload.reason || payload.message || 'error';
          setStatus(`${strings.paymentFailed || 'Payment failed.'} (${reason})`);
          closeSocket();
          resetButtons();
          flushTrace();
          break;
        }

        default:
          record('ws_unknown_type', type);
          log(`Message: ${type}`);
      }
    });
  }

  async function startZettlePayment() {
    const session = await request('paypal_reader_start_payment', {
      reader_id: selectedReaderId,
      amount: String(config.amount),
    });
    if (session.cashierToken) config.cashierToken = session.cashierToken;
    openZettleSocket(session);
  }

  // ---- Button wiring ---------------------------------------------------
  if (startButton) {
    startButton.addEventListener('click', async () => {
      try {
        if (!selectedReaderId) {
          throw new Error(strings.selectReader || 'Select a reader first.');
        }
        starts++;
        record('start', { reader: selectedReaderId, transport: transport });
        startButton.disabled = true;
        if (cancelButton) cancelButton.disabled = false;

        if (transport === 'zettle-ws') {
          await startZettlePayment();
        } else {
          await startMockPayment();
        }
      } catch (error) {
        resetButtons();
        setStatus(error.message);
      }
    });
  }

  if (cancelButton) {
    cancelButton.addEventListener('click', async () => {
      record('cancel', { socketOpen: !!(socket && socket.readyState === WebSocket.OPEN) });
      try {
        if (transport === 'zettle-ws' && socket && socket.readyState === WebSocket.OPEN) {
          sendSocket({ messageType: 'CANCEL_PAYMENT_REQUEST' });
        }
        const startsAtCancel = starts;

        const result = await request('paypal_reader_cancel_payment', {});
        // A new payment was started since this cancel was sent: the answer is not about it.
        if (starts !== startsAtCancel) return;
        setStatus(result.cancel_behavior ? `Cancel result: ${result.cancel_behavior}` : (strings.paymentCanceled || 'Payment canceled.'));

        if ((result.state || 'canceled') === 'canceled') {
          clearInterval(pollTimer);
          pollTimer = null;
          closeSocket();
          resetButtons();
        }
      } catch (error) {
        setStatus(error.message);
      } finally {
        flushTrace();
      }
    });
  }

  try {
    if (typeof window.addEventListener === 'function') window.addEventListener('pagehide', () => flushTrace(true));
  } catch (e) { /* logging never breaks a payment */ }

  loadReaders().catch((error) => setStatus(error.message));
}());
