<?php
/**
 * Calls AjaxHandler::get_readers (live mode) or the mock check_payment_status poll for order 21,
 * in its own PHP process.
 *
 * Usage: php get-readers.php <caller>
 *   key_only          get_readers with order key + nonce, no cashier token, no logged-in user
 *   valid_token       get_readers plus a cashier payment token minted for user 7 on order 21
 *   poll_key_only     mock mode; check_payment_status with order key + nonce only, for a mock attempt that has completed
 *   poll_valid_token  mock mode; the same poll plus a valid cashier payment token
 * Prints {"success":bool,"readers":array,"zettle_called":bool,"saved":bool,"completed":bool} as JSON.
 */

declare(strict_types=1);

namespace {
    $GLOBALS['prwc_caller'] = (string) ($argv[1] ?? '');
    $GLOBALS['prwc_json'] = null;
    $GLOBALS['prwc_saved'] = false;
    $GLOBALS['prwc_meta_updates'] = [];
    $GLOBALS['prwc_zettle_called'] = false;

    if (strpos($GLOBALS['prwc_caller'], 'poll_') === 0) {
        define('PRWC_USE_MOCK_READER', true);
    }

    class WP_Error {
        public function get_error_message(): string { return 'error'; }
    }
    class WP_User {
        public $ID;
        public function __construct(int $id) { $this->ID = $id; }
    }
    class PrwcReadersOrder {
        private $id;
        public function __construct(int $id) { $this->id = $id; }
        public function get_id(): int { return $this->id; }
        public function get_order_key(): string { return 'wc_order_key' . $this->id; }
        public function update_meta_data($key, $value): void { $GLOBALS['prwc_meta_updates'][] = [$key, $value]; }
        public function add_order_note($note): void {}
        public function save(): void { $GLOBALS['prwc_saved'] = true; }
    }
    class PrwcStop extends \Exception {}

    function __($text, $domain = null) { return $text; }
    function add_action(...$args): void {}
    function apply_filters($hook, $value, ...$args) { return $value; }
    function absint($value): int { return abs((int) $value); }
    function check_ajax_referer(...$args) { return 1; }
    function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
    function sanitize_text_field($value): string { return trim((string) $value); }
    function current_user_can(...$args): bool { return false; }
    function get_current_user_id(): int { return 0; }
    function get_user_by($field, $value) { return (int) $value > 0 ? new WP_User((int) $value) : false; }
    function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
    function wp_salt($scheme = 'auth'): string { return 'fixture-salt-' . $scheme; }
    function wp_get_environment_type(): string { return 'local'; }
    function wc_get_order($id) { return in_array((int) $id, [21, 22], true) ? new PrwcReadersOrder((int) $id) : false; }
    function get_option($name, $default = false) {
        if ($name === 'woocommerce_paypal_reader_for_woocommerce_settings') {
            return ['enabled' => 'yes', 'client_id' => 'client-1', 'assertion' => 'assertion-1'];
        }
        if ($name === 'prwc_mock_attempts') {
            return [21 => [
                'attempt_id' => 'mock-attempt-1',
                'order_id'   => 21,
                'state'      => 'completed',
                'result'     => ['resultStatus' => 'COMPLETED', 'resultPayload' => ['CARD_PAYMENT_UUID' => 'mock-card-payment-uuid', 'trackingId' => 't-1']],
            ]];
        }
        return $default;
    }
    function update_option(...$args): bool { return true; }
    function get_transient($key) { return 'MERCHANT-SECRET-TOKEN'; }
    function set_transient(...$args): bool { return true; }
    function delete_transient(...$args): bool { return true; }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_remote_request($url, $args = []) {
        $GLOBALS['prwc_zettle_called'] = true;
        return ['code' => 200, 'body' => json_encode(['links' => [['linkId' => 'link-1', 'tags' => ['deviceName' => 'Front till']]]])];
    }
    function wp_remote_retrieve_response_code($response) { return $response['code']; }
    function wp_remote_retrieve_body($response) { return $response['body']; }
    function wp_send_json_success($data = null) { $GLOBALS['prwc_json'] = ['success' => true, 'data' => $data]; throw new PrwcStop(); }
    function wp_send_json_error($data = null) { $GLOBALS['prwc_json'] = ['success' => false, 'data' => $data]; throw new PrwcStop(); }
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
}

namespace {
    define('ABSPATH', __DIR__ . '/');
    require __DIR__ . '/../../paypal-reader-for-woocommerce.php';

    use WCPOS\WooCommercePOS\PayPalReader\AjaxHandler;
    use WCPOS\WooCommercePOS\PayPalReader\CashierGate;

    $caller = $GLOBALS['prwc_caller'];
    $_POST = [
        'nonce'     => 'nonce-1',
        'order_id'  => '21',
        'order_key' => 'wc_order_key21',
    ];
    if (in_array($caller, ['valid_token', 'poll_valid_token'], true)) {
        $_POST['cashier_token'] = CashierGate::mint(new PrwcReadersOrder(21), 7);
    }

    try {
        if (strpos($caller, 'poll_') === 0) {
            (new AjaxHandler())->check_payment_status();
        } else {
            (new AjaxHandler())->get_readers();
        }
    } catch (PrwcStop $stop) {
    }

    $json = $GLOBALS['prwc_json'];
    echo json_encode([
        'success'       => is_array($json) && $json['success'] === true,
        'readers'       => is_array($json) && $json['success'] === true ? ($json['data']['readers'] ?? []) : [],
        'zettle_called' => $GLOBALS['prwc_zettle_called'],
        'saved'         => $GLOBALS['prwc_saved'],
        'completed'     => in_array(['_prwc_payment_state', 'completed'], $GLOBALS['prwc_meta_updates'], true),
    ]);
}
