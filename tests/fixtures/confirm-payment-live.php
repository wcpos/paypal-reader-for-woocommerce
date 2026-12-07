<?php
/**
 * Calls AjaxHandler::confirm_payment or cancel_payment in live mode for order 21, in its own PHP process.
 * Usage: php confirm-payment-live.php <caller>
 * Prints the response status, order changes, notes and claim as JSON.
 */

declare(strict_types=1);

namespace {
    $GLOBALS['prwc_caller'] = (string) ($argv[1] ?? '');
    $GLOBALS['prwc_json'] = null;
    $GLOBALS['prwc_saved'] = false;
    $GLOBALS['prwc_meta_updates'] = [];
    $GLOBALS['prwc_notes'] = [];
    $GLOBALS['prwc_add_option_called'] = false;
    $GLOBALS['prwc_logs'] = [];

    $wpdb = new class {
        public $options = 'wp_options';
        public $store = [];
        public function prepare($query, ...$args) { return [$query, $args]; }
        public function query($prepared) {
            [$query, $args] = $prepared;
            if (strpos($query, 'INSERT IGNORE') !== 0) {
                throw new \RuntimeException('Expected INSERT IGNORE');
            }
            if ($GLOBALS['prwc_caller'] === 'claim_db_error') {
                return false;
            }
            if (isset($this->store[$args[0]])) {
                return 0;
            }
            $this->store[$args[0]] = $args[1];
            return 1;
        }
        public function get_var($prepared) { return $this->store[$prepared[1][0]] ?? null; }
    };
    $claim_name = 'prwc_card_payment_' . sha1('u-1');
    if ($GLOBALS['prwc_caller'] === 'claimed_elsewhere') {
        $wpdb->store[$claim_name] = '22';
    } elseif ($GLOBALS['prwc_caller'] === 'claimed_same') {
        $wpdb->store[$claim_name] = '21';
    }

    class WP_Error {
        public function get_error_message(): string { return 'error'; }
    }
    class WP_User {
        public $ID;
        public function __construct(int $id) { $this->ID = $id; }
    }
    class PrwcConfirmOrder {
        private $id;
        private $meta = [
            '_prwc_payment_state' => 'pending',
            '_prwc_internal_trace_id' => 'prwc-21-TRACE',
            '_prwc_started_amount' => '1000',
        ];
        public function __construct(int $id) {
            $this->id = $id;
            $this->meta['_prwc_started_at'] = (string) (time() - 60);
            if ($GLOBALS['prwc_caller'] === 'no_start') {
                $this->meta['_prwc_payment_state'] = '';
                unset($this->meta['_prwc_internal_trace_id']);
            } elseif ($GLOBALS['prwc_caller'] === 'canceled_then_completed') {
                $this->meta['_prwc_payment_state'] = 'canceled';
            } elseif (in_array($GLOBALS['prwc_caller'], ['replayed', 'cancel_after_completed'], true)) {
                $this->meta['_prwc_payment_state'] = 'completed';
            } elseif ($GLOBALS['prwc_caller'] === 'no_trace_both') {
                unset($this->meta['_prwc_internal_trace_id']);
            } elseif ($GLOBALS['prwc_caller'] === 'stale') {
                $this->meta['_prwc_started_at'] = (string) (time() - 901);
            } elseif ($GLOBALS['prwc_caller'] === 'no_started_at') {
                unset($this->meta['_prwc_started_at']);
            }
        }
        public function get_id(): int { return $this->id; }
        public function get_order_key(): string { return 'wc_order_key' . $this->id; }
        public function get_total(): string { return $GLOBALS['prwc_caller'] === 'total_changed' ? '12.00' : '10.00'; }
        public function is_paid(): bool { return $GLOBALS['prwc_caller'] === 'paid'; }
        public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
        public function update_meta_data($key, $value): void {
            $GLOBALS['prwc_meta_updates'][] = [$key, $value];
            $this->meta[$key] = $value;
        }
        public function add_order_note($note): void { $GLOBALS['prwc_notes'][] = $note; }
        public function save(): void { $GLOBALS['prwc_saved'] = true; }
    }
    class PrwcStop extends \Exception {}
    class PrwcLogCapture {
        public function __call($level, $args) { $GLOBALS['prwc_logs'][] = $level . ' ' . $args[0]; }
    }
    function wc_get_logger() { return new PrwcLogCapture(); }

    function __($text, $domain = null) { return $text; }
    function add_action(...$args): void {}
    function add_option(...$args): bool { $GLOBALS['prwc_add_option_called'] = true; return true; }
    function absint($value): int { return abs((int) $value); }
    function check_ajax_referer(...$args) { return 1; }
    function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
    function sanitize_text_field($value): string { return trim((string) $value); }
    function current_user_can(...$args): bool { return false; }
    function get_current_user_id(): int {
        return ['cookie_cashier' => 7, 'cookie_stranger' => 9][$GLOBALS['prwc_caller']] ?? 0;
    }
    function get_user_by($field, $value) { return (int) $value > 0 ? new WP_User((int) $value) : false; }
    function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
    function wp_salt($scheme = 'auth'): string { return 'fixture-salt-' . $scheme; }
    function wc_get_order($id) { return in_array((int) $id, [21, 22], true) ? new PrwcConfirmOrder((int) $id) : false; }
    function get_option($name, $default = false) {
        return $name === 'woocommerce_paypal_reader_for_woocommerce_settings' ? ['enabled' => 'yes', 'test_mode' => 'no'] : $default;
    }
    function wp_send_json_success($data = null) { $GLOBALS['prwc_json'] = ['success' => true, 'data' => $data]; throw new PrwcStop(); }
    function wp_send_json_error($data = null) { $GLOBALS['prwc_json'] = ['success' => false, 'data' => $data]; throw new PrwcStop(); }
}

namespace WCPOS\WooCommercePOS\Payments\Contract {
    class Order_Lock {
        public static function instance(): self { return new self(); }
        public function acquire(int $order_id, int $wait_seconds = 5): bool { return true; }
        public function release(int $order_id): void {}
    }
}

namespace WCPOS\WooCommercePOS\Services {
    class Order_Meta_Store {
        public static function fresh(int $id) { return wc_get_order($id) ?: null; }
    }
    class Auth {
        public static function instance(): self { return new self(); }
        public function validate_token($token = '', $token_type = 'access') { return new \WP_Error(); }
    }
    class Cashier {
        public static function instance(): self { return new self(); }
        public function can_open_pos(\WP_User $user): bool { return true; }
    }
    class Permission_Rules {
        public static function verdict(string $collection, string $context, int $object_id = 0, int $actor_id = 0, string $lane = 'v2', array $params = []) {
            return $collection === 'orders' && $context === 'edit' && $actor_id === 7;
        }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    require __DIR__ . '/../../paypal-reader-for-woocommerce.php';

    use WCPOS\WooCommercePOS\PayPalReader\AjaxHandler;
    use WCPOS\WooCommercePOS\PayPalReader\CashierGate;

    $caller = $GLOBALS['prwc_caller'];
    $_POST = [
        'nonce' => 'nonce-1',
        'order_id' => '21',
        'order_key' => 'wc_order_key21',
        'internal_trace_id' => 'prwc-21-TRACE',
        'result' => json_encode([
            'resultStatus' => $caller === 'lowercase_completed' ? 'completed' : 'COMPLETED',
            'resultPayload' => [
                'amount' => $caller === 'total_changed' ? 1200 : ($caller === 'reported_mismatch' ? 900 : 1000),
                'CARD_PAYMENT_UUID' => $caller === 'empty_uuid' ? '' : ($caller === 'array_uuid' ? ['x'] : 'u-1'),
            ],
        ]),
    ];
    // WordPress slashes $_POST; the handler unslashes it.
    if ($caller === 'log_valid' || $caller === 'log_key_only') {
        $_POST['entries'] = addslashes((string) json_encode([
            ['at' => '2026-12-07T10:00:00.000Z', 'event' => 'ws_sent', 'detail' => ['messageType' => 'PAYMENT_REQUEST', 'messagePayload' => ['accessToken' => 'SECRET-SENT', 'amount' => '1000']]],
            ['at' => '2026-12-07T10:00:01.000Z', 'event' => 'ws_received', 'detail' => json_encode(['messageType' => 'PAYMENT_RESULT_RESPONSE', 'messagePayload' => ['resultStatus' => 'COMPLETED', 'deep' => ['accessToken' => 'SECRET-RAW'], 'resultPayload' => ['CARD_PAYMENT_UUID' => 'u-1']]])],
            ['at' => "2026-12-07T10:00:02.000Z\nFAKE", 'event' => "ws_close\norder=99 forged", 'detail' => ['code' => 1006, 'reason' => '', 'wasClean' => false]],
        ]));
    } elseif ($caller === 'log_flood') {
        $_POST['entries'] = addslashes((string) json_encode(array_fill(0, 60, ['at' => 'x', 'event' => 'ws_received', 'detail' => str_repeat('y', 20000)])));
    }
    if (!in_array($caller, ['key_only', 'cookie_cashier', 'cancel_key_only', 'log_key_only'], true)) {
        $_POST['cashier_token'] = CashierGate::mint(
            new PrwcConfirmOrder($caller === 'other_order_token' ? 22 : 21),
            7,
            $caller === 'expired_token' ? time() - 1000 : null
        );
    }
    if ($caller === 'wrong_trace') {
        $_POST['internal_trace_id'] = 'prwc-21-OTHER';
    } elseif ($caller === 'no_trace_posted') {
        unset($_POST['internal_trace_id']);
    } elseif ($caller === 'no_trace_both') {
        $_POST['internal_trace_id'] = '';
    }

    try {
        if (strpos($caller, 'log_') === 0) {
            (new AjaxHandler())->log_trace();
        } elseif (strpos($caller, 'cancel_') === 0) {
            (new AjaxHandler())->cancel_payment();
        } else {
            (new AjaxHandler())->confirm_payment();
        }
    } catch (PrwcStop $stop) {
    }

    $json = $GLOBALS['prwc_json'];
    $writes = array_column($GLOBALS['prwc_meta_updates'], 1, 0);
    echo json_encode([
        'success' => is_array($json) && $json['success'] === true,
        'error' => is_array($json) && $json['success'] === false ? $json['data'] : null,
        'saved' => $GLOBALS['prwc_saved'],
        'completed' => in_array(['_prwc_payment_state', 'completed'], $GLOBALS['prwc_meta_updates'], true),
        'canceled' => in_array(['_prwc_payment_state', 'canceled'], $GLOBALS['prwc_meta_updates'], true),
        'state' => $writes['_prwc_payment_state'] ?? null,
        'verification' => $writes['_prwc_verification'] ?? null,
        'notes' => $GLOBALS['prwc_notes'],
        'claim' => $wpdb->store[$claim_name] ?? null,
        'add_option_called' => $GLOBALS['prwc_add_option_called'],
        'logs' => $GLOBALS['prwc_logs'],
    ]);
}
