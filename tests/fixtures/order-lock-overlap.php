<?php
/**
 * Calls start_payment, confirm_payment or cancel_payment (live mode) for order 21 while another request's write
 * lands in storage between this request's first read and its write. wc_get_order() returns this request's copy,
 * read once at the start; Order_Meta_Store::fresh() reads storage; save() writes to storage.
 *
 * Usage: php order-lock-overlap.php <caller>
 *   start_confirm_lands_during_session  start B reads `canceled`; confirm for trace A saves `completed` while
 *                                       start B waits in open_session
 *   cancel_after_confirm_landed         cancel read `pending`; storage already holds confirm's `completed`
 *   confirm_after_cancel_landed         confirm read `pending`; storage already holds cancel's `canceled`
 *   start_locked | confirm_locked | cancel_locked   another request holds the order lock
 * Prints {"success":bool,"storage":array,"acquired":int,"held_at_send":int|null,"error":mixed,"has_access_token":bool} as JSON.
 */

declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');

    $GLOBALS['prwc_caller'] = (string) ($argv[1] ?? '');
    $GLOBALS['prwc_json'] = null;
    $caller = $GLOBALS['prwc_caller'];
    $request_state = [
        'start_confirm_lands_during_session' => 'canceled',
        'start_locked' => 'canceled',
    ][$caller] ?? 'pending';
    $storage_state = [
        'start_confirm_lands_during_session' => 'canceled',
        'start_locked' => 'canceled',
        'cancel_after_confirm_landed' => 'completed',
        'confirm_after_cancel_landed' => 'canceled',
    ][$caller] ?? 'pending';
    $base = [
        '_prwc_internal_trace_id' => 'prwc-21-TRACE',
        '_prwc_started_amount' => '1000',
        '_prwc_started_at' => (string) (time() - 60),
    ];
    $GLOBALS['prwc_request_meta'] = $base + ['_prwc_payment_state' => $request_state];
    $GLOBALS['prwc_storage'] = $base + ['_prwc_payment_state' => $storage_state];
    if ($storage_state === 'completed') {
        $GLOBALS['prwc_storage']['_prwc_card_payment_uuid'] = 'u-A';
    }

    class WP_Error {
        public function get_error_message(): string { return 'error'; }
    }
    class WP_User {
        public $ID;
        public function __construct(int $id) { $this->ID = $id; }
    }
    class PrwcLockOrder {
        private $meta;
        public function __construct(array $meta) { $this->meta = $meta; }
        public function get_id(): int { return 21; }
        public function get_order_key(): string { return 'wc_order_key21'; }
        public function get_total(): string { return '10.00'; }
        public function get_currency(): string { return 'USD'; }
        public function is_paid(): bool { return false; }
        public function get_meta($key, $single = true) { return $this->meta[$key] ?? ''; }
        public function update_meta_data($key, $value): void { $this->meta[$key] = $value; }
        public function add_order_note($note): void {}
        public function save(): void { $GLOBALS['prwc_storage'] = $this->meta; }
    }
    class PrwcStop extends \Exception {}

    $wpdb = new class {
        public $options = 'wp_options';
        public function prepare($query, ...$args) { return [$query, $args]; }
        public function query($prepared) { return 1; }
        public function get_var($prepared) { return null; }
    };

    function __($text, $domain = null) { return $text; }
    function add_action(...$args): void {}
    function absint($value): int { return abs((int) $value); }
    function check_ajax_referer(...$args) { return 1; }
    function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
    function sanitize_text_field($value): string { return trim((string) $value); }
    function current_user_can(...$args): bool { return false; }
    function get_current_user_id(): int { return 0; }
    function get_user_by($field, $value) { return (int) $value > 0 ? new WP_User((int) $value) : false; }
    function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
    function wp_salt($scheme = 'auth'): string { return 'fixture-salt-' . $scheme; }
    function wc_get_order($id) { return (int) $id === 21 ? new PrwcLockOrder($GLOBALS['prwc_request_meta']) : false; }
    function get_option($name, $default = false) {
        return $name === 'woocommerce_paypal_reader_for_woocommerce_settings'
            ? ['enabled' => 'yes', 'client_id' => 'client-1', 'assertion' => 'assertion-1'] : $default;
    }
    function get_transient($key) { return 'MERCHANT-SECRET-TOKEN'; }
    function set_transient(...$args): bool { return true; }
    function delete_transient(...$args): bool { return true; }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_remote_request($url, $args = []) {
        if ($GLOBALS['prwc_caller'] === 'start_confirm_lands_during_session') {
            // Confirm for trace A lands while start B waits for its reader session.
            $GLOBALS['prwc_storage']['_prwc_payment_state'] = 'completed';
            $GLOBALS['prwc_storage']['_prwc_card_payment_uuid'] = 'u-A';
        }
        return ['code' => 201, 'body' => json_encode(['location' => 'wss://reader.example.test/s/1'])];
    }
    function wp_remote_retrieve_response_code($response) { return $response['code']; }
    function wp_remote_retrieve_body($response) { return $response['body']; }
    function wp_generate_password($length = 12, $special = true, $extra = false): string { return str_repeat('b', $length); }
    // A real send exits, so a lock still held here would never be released: record the count at send time.
    function wp_send_json_success($data = null) { $GLOBALS['prwc_json'] = ['success' => true, 'data' => $data, 'held' => \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$held]; throw new PrwcStop(); }
    function wp_send_json_error($data = null) { $GLOBALS['prwc_json'] = ['success' => false, 'data' => $data, 'held' => \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$held]; throw new PrwcStop(); }
}

namespace WCPOS\WooCommercePOS\Payments\Contract {
    class Order_Lock {
        public static $acquired = 0;
        public static $held = 0;
        public static function instance(): self { return new self(); }
        public function acquire(int $order_id, int $wait_seconds = 5): bool {
            if (substr($GLOBALS['prwc_caller'], -7) === '_locked') {
                return false;
            }
            self::$acquired++;
            self::$held++;
            return true;
        }
        public function release(int $order_id): void { self::$held--; }
    }
}

namespace WCPOS\WooCommercePOS\Services {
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
    class Order_Meta_Store {
        public static function fresh(int $id) { return $id === 21 ? new \PrwcLockOrder($GLOBALS['prwc_storage']) : null; }
    }
}

namespace {
    require __DIR__ . '/../../paypal-reader-for-woocommerce.php';

    use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
    use WCPOS\WooCommercePOS\PayPalReader\AjaxHandler;
    use WCPOS\WooCommercePOS\PayPalReader\CashierGate;

    $_POST = [
        'nonce' => 'nonce-1',
        'order_id' => '21',
        'order_key' => 'wc_order_key21',
        'reader_id' => 'link-1',
        'internal_trace_id' => 'prwc-21-TRACE',
        'result' => json_encode(['resultStatus' => 'COMPLETED', 'resultPayload' => ['amount' => 1000, 'CARD_PAYMENT_UUID' => 'u-1']]),
        'cashier_token' => CashierGate::mint(new PrwcLockOrder([]), 7),
    ];

    try {
        if (strpos($caller, 'start_') === 0) {
            (new AjaxHandler())->start_payment();
        } elseif (strpos($caller, 'cancel_') === 0) {
            (new AjaxHandler())->cancel_payment();
        } else {
            (new AjaxHandler())->confirm_payment();
        }
    } catch (PrwcStop $stop) {
    }

    $json = $GLOBALS['prwc_json'];
    echo json_encode([
        'success' => is_array($json) && $json['success'] === true,
        'storage' => $GLOBALS['prwc_storage'],
        'acquired' => Order_Lock::$acquired,
        'held_at_send' => $json['held'] ?? null,
        'error' => is_array($json) && $json['success'] === false ? $json['data'] : null,
        'has_access_token' => strpos((string) json_encode($json), 'MERCHANT-SECRET-TOKEN') !== false,
    ]);
}
