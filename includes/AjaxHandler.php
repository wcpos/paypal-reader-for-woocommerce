<?php

declare(strict_types=1);

namespace WCPOS\WooCommercePOS\PayPalReader;

use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\PayPalReader\Services\AttemptStore;
use WCPOS\WooCommercePOS\PayPalReader\Services\MockReaderService;
use WCPOS\WooCommercePOS\PayPalReader\Services\PaymentWorkflowService;
use WCPOS\WooCommercePOS\PayPalReader\Services\ReaderLinksService;
use WCPOS\WooCommercePOS\PayPalReader\Services\ReaderSessionService;
use WCPOS\WooCommercePOS\PayPalReader\Services\ZettleApiClient;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;

class AjaxHandler {
    private const CONFIRM_WINDOW = 900; // 15 minutes; front desk ruling, 5 Dec 2026.

    public function __construct() {
        if (!function_exists('add_action')) {
            return;
        }

        // Checkout-side endpoints (available to guest customers on the
        // order-pay page with a valid order_key).
        add_action('wp_ajax_paypal_reader_get_readers',           [$this, 'get_readers']);
        add_action('wp_ajax_nopriv_paypal_reader_get_readers',    [$this, 'get_readers']);
        add_action('wp_ajax_paypal_reader_start_payment',         [$this, 'start_payment']);
        add_action('wp_ajax_nopriv_paypal_reader_start_payment',  [$this, 'start_payment']);
        add_action('wp_ajax_paypal_reader_confirm_payment',       [$this, 'confirm_payment']);
        add_action('wp_ajax_nopriv_paypal_reader_confirm_payment',[$this, 'confirm_payment']);
        add_action('wp_ajax_paypal_reader_cancel_payment',        [$this, 'cancel_payment']);
        add_action('wp_ajax_nopriv_paypal_reader_cancel_payment', [$this, 'cancel_payment']);
        add_action('wp_ajax_paypal_reader_check_payment_status',  [$this, 'check_payment_status']);
        add_action('wp_ajax_nopriv_paypal_reader_check_payment_status', [$this, 'check_payment_status']);

        // Admin-only endpoints (reader pairing, lives on the gateway
        // settings screen).
        add_action('wp_ajax_paypal_reader_pair_reader',   [$this, 'pair_reader']);
        add_action('wp_ajax_paypal_reader_unpair_reader', [$this, 'unpair_reader']);
    }

    public function get_readers(): void {
        if (!$this->verify_nonce('paypal_reader_nonce')) {
            return;
        }

        $order = $this->get_order_from_request();
        if (!$order || !$this->can_access_order($order) || $this->cashier_user($order) === 0) {
            wp_send_json_error(__('Invalid order access.', 'paypal-reader-for-woocommerce'));
            return;
        }

        $mode = Settings::get_mode();

        if ($mode === 'mock') {
            $service = new MockReaderService(Settings::get_gateway_settings());
            wp_send_json_success([
                'mode'      => 'mock',
                'transport' => 'mock',
                'readers'   => $service->get_readers(),
            ]);
            return;
        }

        try {
            $links = $this->reader_links_service()->list_links();
        } catch (\Throwable $e) {
            wp_send_json_error([
                'message' => $e->getMessage(),
                'mode'    => $mode,
            ]);
            return;
        }

        $readers = array_map(static function (array $link): array {
            return [
                'id'     => $link['linkId'],
                'linkId' => $link['linkId'],
                'label'  => $link['label'],
                'status' => 'ready',
            ];
        }, $links);

        wp_send_json_success([
            'mode'      => $mode,
            'transport' => 'zettle-ws',
            'readers'   => $readers,
        ]);
    }

    public function start_payment(): void {
        if (!$this->verify_nonce('paypal_reader_nonce')) {
            return;
        }

        $order = $this->get_order_from_request();
        $cashier_id = ($order && $this->can_access_order($order)) ? $this->cashier_user($order) : 0;
        if ($cashier_id === 0) {
            wp_send_json_error(__('Invalid order access.', 'paypal-reader-for-woocommerce'));
            return;
        }

        if ($order->is_paid() || (string) $order->get_meta('_prwc_payment_state') === 'completed') {
            wp_send_json_error(__('This order already has a confirmed reader payment. Place the order instead of charging again.', 'paypal-reader-for-woocommerce'));
            return;
        }

        $reader_id = isset($_POST['reader_id']) ? sanitize_text_field(wp_unslash($_POST['reader_id'])) : '';
        $amount = (int) round(((float) $order->get_total()) * 100);
        $currency = $order->get_currency();
        $mode = Settings::get_mode();

        if ($mode === 'mock') {
            $attempt = $this->mock_workflow_service()->start_payment([
                'order_id'  => $order->get_id(),
                'amount'    => $amount,
                'currency'  => $currency,
                'reader_id' => $reader_id !== '' ? $reader_id : 'mock-reader-1',
            ]);

            $order->update_meta_data('_prwc_attempt_id', $attempt['attempt_id']);
            $order->update_meta_data('_prwc_reader_id', $reader_id);
            $order->update_meta_data('_prwc_payment_state', 'pending');
            $order->update_meta_data('_prwc_started_amount', $amount);
            $order->update_meta_data('_prwc_started_at', time());
            $order->save();
            $order->add_order_note(sprintf('PayPal Reader: started mock payment attempt %s on %s', $attempt['attempt_id'], $reader_id));

            wp_send_json_success(array_merge($attempt, ['transport' => 'mock', 'cashierToken' => CashierGate::mint($order, $cashier_id)]));
            return;
        }

        if ($reader_id === '') {
            wp_send_json_error(__('Select a reader before starting the payment.', 'paypal-reader-for-woocommerce'));
            return;
        }

        try {
            $channel_id = 'prwc-' . $order->get_id() . '-' . wp_generate_password(6, false, false);
            $session = $this->reader_session_service()->open_session($reader_id, $channel_id);
        } catch (\Throwable $e) {
            wp_send_json_error($e->getMessage());
            return;
        }

        $internal_trace_id = 'prwc-' . $order->get_id() . '-' . wp_generate_password(12, false, false);

        // A confirm can land while open_session waits: decide again on the stored order, under the lock.
        $this->send_locked((int) $order->get_id(), static function ($order) use ($reader_id, $internal_trace_id, $amount, $currency, $cashier_id, $channel_id, $session): array {
            if ($order->is_paid() || (string) $order->get_meta('_prwc_payment_state') === 'completed') {
                return [false, __('This order already has a confirmed reader payment. Place the order instead of charging again.', 'paypal-reader-for-woocommerce')];
            }
            $order->update_meta_data('_prwc_reader_id', $reader_id);
            $order->update_meta_data('_prwc_internal_trace_id', $internal_trace_id);
            $order->update_meta_data('_prwc_payment_state', 'pending');
            $order->update_meta_data('_prwc_started_amount', $amount);
            $order->update_meta_data('_prwc_started_at', time());
            $order->save();
            $order->add_order_note(sprintf('PayPal Reader: started live payment on reader %s (trace %s)', $reader_id, $internal_trace_id));

            return [true, [
                'transport'       => 'zettle-ws',
                'cashierToken'    => CashierGate::mint($order, $cashier_id),
                'wsUrl'           => $session['location'],
                'linkId'          => $reader_id,
                'channelId'       => $channel_id,
                'accessToken'     => $session['accessToken'],
                'expiresAt'       => $session['expiresAt'],
                'internalTraceId' => $internal_trace_id,
                'amount'          => $amount,
                'currency'        => $currency,
                'tippingType'     => 'NONE',
            ]];
        });
    }

    private function cashier_user($order): int {
        if (isset($_POST['cashier_token']) && is_string($_POST['cashier_token']) && $_POST['cashier_token'] !== '') {
            return CashierGate::verified_user(sanitize_text_field(wp_unslash($_POST['cashier_token'])), $order);
        }
        $user_id = get_current_user_id();
        return $user_id > 0 && CashierGate::user_may_take_payment($user_id, $order) ? $user_id : 0;
    }

    public function confirm_payment(): void {
        if (!$this->verify_nonce('paypal_reader_nonce')) {
            return;
        }

        $order = $this->get_order_from_request();
        if (!$order || !$this->can_access_order($order) || $this->cashier_user($order) === 0) {
            wp_send_json_error(__('Invalid order access.', 'paypal-reader-for-woocommerce'));
            return;
        }

        // Refused by a held lock, a COMPLETED result is not recorded: the cashier must not charge again.
        $result = isset($_POST['result']) && is_string($_POST['result']) ? json_decode(wp_unslash($_POST['result']), true) : null;
        $completed = is_array($result) && ($result['resultStatus'] ?? '') === 'COMPLETED';
        $this->send_locked((int) $order->get_id(), function ($order): array {
            return $this->confirm_attempt($order);
        }, $completed ? $this->charged_message() : '');
    }

    /** Decide a posted reader result on the stored order, under the order lock. Returns [success, data]. */
    private function confirm_attempt($order): array {
        $posted_trace = isset($_POST['internal_trace_id']) && is_string($_POST['internal_trace_id'])
            ? sanitize_text_field(wp_unslash($_POST['internal_trace_id'])) : '';
        $stored_trace = (string) $order->get_meta('_prwc_internal_trace_id');
        // A cancel request is not final: a COMPLETED result for the same trace can still arrive after it.
        if ($order->is_paid() || !in_array($order->get_meta('_prwc_payment_state'), ['pending', 'canceled'], true)
            || $stored_trace === '' || !hash_equals($stored_trace, $posted_trace)) {
            return [false, __('No payment is waiting for confirmation.', 'paypal-reader-for-woocommerce')];
        }

        $raw = isset($_POST['result']) ? wp_unslash($_POST['result']) : '';
        if (!is_string($raw) || $raw === '') {
            return [false, __('Missing payment result payload.', 'paypal-reader-for-woocommerce')];
        }
        $result = json_decode($raw, true);
        if (!is_array($result)) {
            return [false, __('Payment result payload was not valid JSON.', 'paypal-reader-for-woocommerce')];
        }

        $status = (string) ($result['resultStatus'] ?? '');
        $payload = is_array($result['resultPayload'] ?? null) ? $result['resultPayload'] : [];

        if ($status !== 'COMPLETED') {
            $order->update_meta_data('_prwc_payment_state', 'failed');
            $order->save();
            $order->add_order_note('PayPal Reader: payment did not complete (status: ' . ($status ?: 'unknown') . ').');
            return [false, __('Payment did not complete.', 'paypal-reader-for-woocommerce')];
        }

        $charged_message = $this->charged_message();
        $reported_uuid = $payload['CARD_PAYMENT_UUID'] ?? $payload['cardPaymentUUID'] ?? '';
        $card_payment_uuid = is_string($reported_uuid) ? $reported_uuid : '';

        // Verify the amount Zettle reported matches the order total. The
        // order is server-authoritative; the browser is not trusted.
        $expected_amount = (int) round(((float) $order->get_total()) * 100);
        $reported_amount = (int) ($payload['amount'] ?? 0);
        if ($reported_amount !== $expected_amount || (int) $order->get_meta('_prwc_started_amount') !== $expected_amount) {
            $order->update_meta_data('_prwc_payment_state', 'amount_mismatch');
            $order->save();
            $order->add_order_note(sprintf(
                'PayPal Reader: the reader reported card payment %s as charged, but its amount %d does not match the order total %d; not marked paid.',
                $card_payment_uuid !== '' ? $card_payment_uuid : 'n/a',
                $reported_amount,
                $expected_amount
            ));
            return [false, $charged_message];
        }

        $started_at = (int) $order->get_meta('_prwc_started_at');
        if ($started_at <= 0 || time() - $started_at > self::CONFIRM_WINDOW) {
            $order->update_meta_data('_prwc_payment_state', 'expired');
            $order->save();
            $order->add_order_note(sprintf('PayPal Reader: the reader reported card payment %s as charged, but the attempt is older than 15 minutes; not marked paid.', $card_payment_uuid !== '' ? $card_payment_uuid : 'n/a'));
            return [false, $charged_message];
        }

        if ($card_payment_uuid === '' || strlen($card_payment_uuid) > 128) {
            $order->update_meta_data('_prwc_payment_state', 'missing_payment_id');
            $order->save();
            $order->add_order_note('PayPal Reader: the reader reported the card as charged but gave no usable card payment id; not marked paid. Check the payment in Zettle.');
            return [false, $charged_message];
        }

        $holder = $this->claim_card_payment($card_payment_uuid, (int) $order->get_id());
        if ($holder === 0) {
            $order->add_order_note(sprintf('PayPal Reader: the reader reported card payment %s as charged, but it could not be recorded; not marked paid.', $card_payment_uuid));
            return [false, $charged_message];
        }
        if ($holder !== (int) $order->get_id()) {
            $order->update_meta_data('_prwc_payment_state', 'duplicate_payment');
            $order->save();
            $order->add_order_note(sprintf('PayPal Reader: the reader reported card payment %s as charged, but it is already recorded on order #%d; not marked paid.', $card_payment_uuid, $holder));
            return [false, $charged_message];
        }

        $tracking_id = (string) ($payload['trackingId'] ?? '');

        $order->update_meta_data('_prwc_payment_state', 'completed');
        $order->update_meta_data('_prwc_card_payment_uuid', $card_payment_uuid);
        $order->update_meta_data('_prwc_tracking_id', $tracking_id);
        $order->update_meta_data('_prwc_verification', 'till_confirmed');
        $order->save();
        $order->add_order_note('PayPal Reader payment confirmed at the till. Not verified with PayPal.');

        return [true, [
            'state' => 'completed',
            'card_payment_uuid' => $card_payment_uuid,
        ]];
    }

    /**
     * Mock-mode polling endpoint. In live mode the browser drives payment
     * status over the WebSocket directly and calls confirm_payment when done,
     * so this endpoint only runs for CI.
     */
    public function check_payment_status(): void {
        if (!$this->verify_nonce('paypal_reader_nonce')) {
            return;
        }

        $order = $this->get_order_from_request();
        if (!$order || !$this->can_access_order($order) || $this->cashier_user($order) === 0) {
            wp_send_json_error(__('Invalid order access.', 'paypal-reader-for-woocommerce'));
            return;
        }

        if (Settings::get_mode() !== 'mock') {
            wp_send_json_error(__('Polling is only available in mock mode; live payments stream status over WebSocket.', 'paypal-reader-for-woocommerce'));
            return;
        }

        $status = $this->mock_workflow_service()->get_payment_status($order->get_id(), 1);
        $state = (string) ($status['state'] ?? 'idle');

        if ($state === 'completed') {
            $result = $status['result'] ?? [];
            $transaction_id = (string) ($result['resultPayload']['CARD_PAYMENT_UUID'] ?? '');
            $order->update_meta_data('_prwc_payment_state', 'completed');
            $order->update_meta_data('_prwc_card_payment_uuid', $transaction_id);
            $order->update_meta_data('_prwc_tracking_id', (string) ($result['resultPayload']['trackingId'] ?? ''));
            $order->save();
        } elseif ($state === 'canceled') {
            $order->update_meta_data('_prwc_payment_state', 'canceled');
            $order->save();
        }

        wp_send_json_success($status);
    }

    public function cancel_payment(): void {
        if (!$this->verify_nonce('paypal_reader_nonce')) {
            return;
        }

        $order = $this->get_order_from_request();
        if (!$order || !$this->can_access_order($order) || $this->cashier_user($order) === 0) {
            wp_send_json_error(__('Invalid order access.', 'paypal-reader-for-woocommerce'));
            return;
        }

        if (Settings::get_mode() === 'mock') {
            $result = $this->mock_workflow_service()->cancel_payment($order->get_id());
            if (($result['state'] ?? '') === 'canceled') {
                $order->update_meta_data('_prwc_payment_state', 'canceled');
                $order->save();
            }
            wp_send_json_success($result);
            return;
        }

        // In live mode the browser sent CANCEL_PAYMENT_REQUEST over the
        // WebSocket directly; PHP just records the outcome.
        $this->send_locked((int) $order->get_id(), static function ($order): array {
            if ($order->get_meta('_prwc_payment_state') !== 'pending') {
                return [false, __('This payment is already confirmed or finished; it was not cancelled.', 'paypal-reader-for-woocommerce')];
            }
            $order->update_meta_data('_prwc_payment_state', 'canceled');
            $order->save();
            $order->add_order_note('PayPal Reader: payment canceled by merchant request.');
            return [true, ['state' => 'canceled']];
        });
    }

    /**
     * Run $decide on the stored order under Free's order lock, then send its [success, data] answer once the lock
     * is released: wp_send_json_*() exits, so it must never run while the lock is held.
     */
    private function send_locked(int $order_id, callable $decide, string $busy_message = ''): void {
        $lock = Order_Lock::instance();
        if (!$lock->acquire($order_id)) {
            wp_send_json_error($busy_message !== '' ? $busy_message : __('Another request is updating this order. Try again in a moment.', 'paypal-reader-for-woocommerce'));
            return;
        }
        try {
            $order = Order_Meta_Store::fresh($order_id);
            [$success, $data] = $order ? $decide($order) : [false, __('Invalid order access.', 'paypal-reader-for-woocommerce')];
        } finally {
            $lock->release($order_id);
        }
        $success ? wp_send_json_success($data) : wp_send_json_error($data);
    }

    public function pair_reader(): void {
        if (!$this->verify_admin()) {
            return;
        }

        $code = isset($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '';
        $name = isset($_POST['device_name']) ? sanitize_text_field(wp_unslash($_POST['device_name'])) : '';

        if ($code === '') {
            wp_send_json_error(__('Enter the pairing code from the reader screen.', 'paypal-reader-for-woocommerce'));
            return;
        }

        try {
            $link = $this->reader_links_service()->claim($code, $name);
        } catch (\Throwable $e) {
            wp_send_json_error($e->getMessage());
            return;
        }

        wp_send_json_success($link);
    }

    public function unpair_reader(): void {
        if (!$this->verify_admin()) {
            return;
        }

        $link_id = isset($_POST['link_id']) ? sanitize_text_field(wp_unslash($_POST['link_id'])) : '';
        if ($link_id === '') {
            wp_send_json_error(__('Missing linkId.', 'paypal-reader-for-woocommerce'));
            return;
        }

        try {
            $this->reader_links_service()->delete($link_id);
        } catch (\Throwable $e) {
            wp_send_json_error($e->getMessage());
            return;
        }

        wp_send_json_success(['linkId' => $link_id]);
    }

    private function charged_message(): string {
        return __('The reader charged the card, but this order was not marked paid. Do not charge the card again: check the payment in Zettle and refund it there if needed.', 'paypal-reader-for-woocommerce');
    }

    /** add_option() can overwrite a racing claim; INSERT IGNORE preserves the first order. */
    private function claim_card_payment(string $uuid, int $order_id): int {
        global $wpdb;
        $name = 'prwc_card_payment_' . sha1($uuid);
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            (string) $order_id
        ));
        if ($inserted === 1) {
            return $order_id;
        }
        return (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
    }

    private function reader_links_service(): ReaderLinksService {
        return new ReaderLinksService($this->require_zettle_client());
    }

    private function reader_session_service(): ReaderSessionService {
        return new ReaderSessionService($this->require_zettle_client());
    }

    private function require_zettle_client(): ZettleApiClient {
        $client = ZettleApiClient::from_settings();
        if (!$client) {
            throw new \RuntimeException(__('Zettle credentials are not configured. Add your client ID and assertion in the gateway settings.', 'paypal-reader-for-woocommerce'));
        }
        return $client;
    }

    private function mock_workflow_service(): PaymentWorkflowService {
        return new PaymentWorkflowService(new MockReaderService(Settings::get_gateway_settings()), new AttemptStore());
    }

    private function verify_nonce(string $action): bool {
        if (!function_exists('check_ajax_referer')) {
            return true;
        }

        if (false === check_ajax_referer($action, 'nonce', false)) {
            wp_send_json_error(__('Invalid request.', 'paypal-reader-for-woocommerce'));
            return false;
        }

        return true;
    }

    private function verify_admin(): bool {
        if (!function_exists('check_ajax_referer') || !function_exists('current_user_can')) {
            return true;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(__('You do not have permission to manage readers.', 'paypal-reader-for-woocommerce'));
            return false;
        }

        if (false === check_ajax_referer('paypal_reader_admin_nonce', 'nonce', false)) {
            wp_send_json_error(__('Invalid request.', 'paypal-reader-for-woocommerce'));
            return false;
        }

        return true;
    }

    private function get_order_from_request() {
        if (!function_exists('wc_get_order')) {
            return null;
        }

        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        if ($order_id <= 0) {
            return null;
        }

        return wc_get_order($order_id);
    }

    private function can_access_order($order): bool {
        if (function_exists('current_user_can') && current_user_can('manage_woocommerce')) {
            return true;
        }

        $provided_order_key = isset($_POST['order_key']) ? sanitize_text_field(wp_unslash($_POST['order_key'])) : '';
        return $provided_order_key !== '' && $provided_order_key === $order->get_order_key();
    }
}
