# PayPal Reader for WooCommerce

PayPal Reader integration for WooCommerce / WCPOS.

## Requirements

- WooCommerce
- WCPOS Pro 2.0.9 or newer. Without it the plugin registers no gateway and shows an admin notice.

## Setup

1. Install and activate the plugin in WordPress with WooCommerce and WCPOS Pro.
2. Go to `WooCommerce > Settings > Payments > PayPal Reader`.
3. Enable the gateway and enter your Zettle **Client ID** and **Assertion** (JWT) from the Zettle Developer Portal.
4. Save, then scroll to **Paired readers** at the bottom of the settings screen.

## Pairing a reader

1. On the PayPal Reader device, open `Settings → Link with a developer` to show the pairing code.
2. In **Paired readers → Pair a new reader**, enter the code and (optionally) a human-readable name.
3. Click **Pair reader**. The reader appears in the paired list and is ready to take payments.
4. Use **Unpair** to remove a reader you no longer want to use.

## Taking a payment

1. Go to an order-pay checkout URL (e.g. `?pay_for_order=true&key=…`).
2. Select a paired reader.
3. Click **Start reader payment**. The browser opens a WebSocket session to the reader and streams payment progress.
4. Tap/insert the card on the reader. When the reader reports `COMPLETED`, the server verifies the amount against the order total, records the Zettle `CARD_PAYMENT_UUID`, and the order is placed automatically.
5. **Cancel payment** sends a cancel request to the reader over the same WebSocket.

There is no test mode or Zettle sandbox: the plugin always talks to Zettle's production endpoints, so every reader payment charges the card.

### CI / automated testing (mock reader)

For CI runs and automated tests where no physical or test reader is available, add the following to `wp-config.php` to activate the in-memory mock reader:

```php
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'PRWC_USE_MOCK_READER', true );
define( 'PRWC_MOCK_CANCEL_BEHAVIOR', 'canceled' ); // or 'too_late'
```

The constant is honoured only when `WP_ENVIRONMENT_TYPE` is not `production` (WordPress treats an unset value as `production`), and no filter can switch the mock on. While it is on, every WooCommerce admin sees a warning on every admin page.

The mock path is intentionally hidden from the admin UI and is never for merchants.

## Tests

- `php tests/run.php`: the plain PHP harness (no WordPress).
- `phpunit.xml.dist`: integration tests under wp-env with WooCommerce and WCPOS Pro checked out at `../woocommerce-pos-pro`; CI runs them through the shared `extension-conformance` workflow.

## Build an installable zip

```bash
./scripts/build-plugin-zip.sh
```

This writes both:
- `dist/paypal-reader-for-woocommerce-<version>.zip`
- `dist/paypal-reader-for-woocommerce.zip`

## Notes

- Live payments go directly to Zettle's Reader Connect API (`reader-connect.zettle.com/v1/integrator`) over REST + WebSocket. The PHP side brokers pairing, opens the session, and confirms the final result; the browser drives the WebSocket.
- OAuth tokens are cached in a WP transient keyed by the configured client ID (TTL = Zettle `expires_in` minus a 30s grace window).
- The plugin never trusts the browser's reported amount: `confirm_payment` rejects results whose amount does not match the order total.
