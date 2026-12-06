<?php
/**
 * Calls Gateway::process_payment for order 21, in its own PHP process. wc_get_order() returns this
 * request's copy; the stored order is a separate copy, read only by wcpos_pro_complete_order(), which
 * is stubbed with Pro's order of steps: lock, storage read, paid check, prepare, payment_complete.
 *
 * Usage: php process-payment.php <caller>
 *   completed              storage: confirmed charge u-1, unpaid
 *   stale_paid             this request's copy is unpaid; storage: paid by another request
 *   busy                   another owner holds the order lock
 *   not_confirmed          storage: attempt pending
 *   storage_not_confirmed  this request's copy says confirmed; storage: canceled
 * Prints {"result":string,"completions":int,"notices":array,"transaction_id":string,"args":array|null} as JSON.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['prwc_caller'] = (string) ($argv[1] ?? '');
$GLOBALS['prwc_completions'] = 0;
$GLOBALS['prwc_notices'] = [];
$GLOBALS['prwc_complete_args'] = null;

class WC_Payment_Gateway {
    public $id = '';
    public $form_fields = [];
    public $method_title = '';
    public $method_description = '';
    public $has_fields = false;
    public $title = '';
    public $description = '';
    public function init_settings(): void {}
    public function get_option($key, $default = null) { return $default; }
    public function get_title() { return $this->title; }
    public function get_return_url($order = null) { return 'https://shop.test/order-received/21/'; }
}
class WP_Error {
    private $message;
    public function __construct($code = '', $message = '') { $this->message = (string) $message; }
    public function get_error_message(): string { return $this->message; }
}
class PrwcPayOrder {
    private $paid;
    private $state;
    public $transaction_id = '';
    public function __construct(bool $paid, string $state) { $this->paid = $paid; $this->state = $state; }
    public function get_id(): int { return 21; }
    public function is_paid(): bool { return $this->paid; }
    public function get_meta($key, $single = true) {
        return ['_prwc_payment_state' => $this->state, '_prwc_card_payment_uuid' => 'u-1'][$key] ?? '';
    }
    public function set_transaction_id($id): void { $this->transaction_id = (string) $id; }
    public function payment_complete($transaction_id = '') {
        $GLOBALS['prwc_completions']++;
        if ($transaction_id !== '' && $transaction_id !== null) { $this->transaction_id = (string) $transaction_id; }
        $this->paid = true;
        return true;
    }
    public function save(): void {}
}

$caller = $GLOBALS['prwc_caller'];
$GLOBALS['prwc_request_copy'] = new PrwcPayOrder(false, $caller === 'not_confirmed' ? 'pending' : 'completed');
$GLOBALS['prwc_stored'] = new PrwcPayOrder($caller === 'stale_paid', [
    'not_confirmed' => 'pending',
    'storage_not_confirmed' => 'canceled',
][$caller] ?? 'completed');

function __($text, $domain = null) { return $text; }
function add_action(...$args): void {}
function add_filter(...$args): void {}
function get_option($name, $default = false) { return $default; }
function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
function wc_add_notice($message, $type = 'success'): void { $GLOBALS['prwc_notices'][] = [$type, $message]; }
function wc_get_order($id) { return (int) $id === 21 ? $GLOBALS['prwc_request_copy'] : false; }
function wcpos_pro_complete_order(int $order_id, string $gateway_id, string $title, string $transaction_id, ?callable $prepare = null) {
    $GLOBALS['prwc_complete_args'] = [$order_id, $gateway_id, $title, $transaction_id];
    if ($GLOBALS['prwc_caller'] === 'busy') {
        return 'busy';
    }
    $fresh = $GLOBALS['prwc_stored'];
    if ($fresh->is_paid()) {
        return 'already_paid';
    }
    if ($prepare !== null) {
        $prepared = $prepare($fresh);
        if (is_wp_error($prepared)) {
            $fresh->save();
            return $prepared;
        }
    }
    $fresh->payment_complete($transaction_id);
    return 'completed';
}

require __DIR__ . '/../../paypal-reader-for-woocommerce.php';

$gateway = new \WCPOS\WooCommercePOS\PayPalReader\Gateway();
$result = $gateway->process_payment(21);

echo json_encode([
    'result' => $result['result'] ?? null,
    'completions' => $GLOBALS['prwc_completions'],
    'notices' => $GLOBALS['prwc_notices'],
    'transaction_id' => $GLOBALS['prwc_stored']->transaction_id,
    'args' => $GLOBALS['prwc_complete_args'],
]);
