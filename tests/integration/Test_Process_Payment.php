<?php
/**
 * Gateway::process_payment against real WooCommerce, Free's Order_Lock and Pro's wcpos_pro_complete_order().
 */

namespace WCPOS\WooCommercePOS\PayPalReader\Tests\Integration;

use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\PayPalReader\Gateway;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;

class Test_Process_Payment extends \WP_UnitTestCase {
    /** @var int */
    private $completions = 0;

    /** @var array<int, array{0:Order_Lock,1:int}> */
    private $other_owners = [];

    public function setUp(): void {
        parent::setUp();
        add_action('woocommerce_payment_complete', [$this, 'count_completion']);
        if (null === WC()->session) {
            WC()->session = new \WC_Session_Handler();
            WC()->session->init();
        }
        wc_clear_notices();
    }

    public function tearDown(): void {
        foreach ($this->other_owners as [$lock, $order_id]) {
            $lock->release($order_id);
        }
        $this->other_owners = [];
        remove_action('woocommerce_payment_complete', [$this, 'count_completion']);
        wc_clear_notices();
        parent::tearDown();
    }

    public function count_completion(): void {
        ++$this->completions;
    }

    public function test_gate_passes_on_this_pro(): void {
        $this->assertTrue(class_exists(Gateway::class), 'The plugin loaded past its Pro 2.0.9 gate.');
        $this->assertTrue(has_filter('woocommerce_payment_gateways', [Gateway::class, 'register_gateway']) !== false);
    }

    public function test_confirmed_charge_completes_once(): void {
        $order_id = $this->order('completed')->get_id();

        $first = (new Gateway())->process_payment($order_id);
        $second = (new Gateway())->process_payment($order_id);

        $this->assertSame('success', $first['result']);
        $this->assertSame('success', $second['result']);
        $this->assertSame(1, $this->completions);
        $stored = Order_Meta_Store::fresh($order_id);
        $this->assertTrue($stored->is_paid());
        $this->assertSame('u-1', $stored->get_transaction_id());
    }

    public function test_order_paid_behind_a_primed_cache_is_not_completed_again(): void {
        global $wpdb;
        $order_id = $this->order('completed')->get_id();
        $this->assertFalse(wc_get_order($order_id)->is_paid(), 'Precondition: this request caches the order unpaid.');
        $s = Order_Meta_Store::schema();
        $wpdb->query($wpdb->prepare("UPDATE {$s['orders']} SET {$s['status']} = 'wc-processing' WHERE {$s['id']} = %d", $order_id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $this->assertFalse(wc_get_order($order_id)->is_paid(), 'Precondition: wc_get_order() still returns the cached unpaid copy.');

        $result = (new Gateway())->process_payment($order_id);

        $this->assertSame('success', $result['result']);
        $this->assertSame(0, $this->completions, 'payment_complete() must not run again on an order paid in storage.');
    }

    public function test_held_order_lock_fails_with_try_again_and_completes_nothing(): void {
        $order_id = $this->order('completed')->get_id();
        $other = new Order_Lock();
        $this->assertTrue($other->acquire($order_id), 'Precondition: another owner holds the order lock.');
        $this->other_owners[] = [$other, $order_id];

        $result = (new Gateway())->process_payment($order_id);

        $this->assertSame('failure', $result['result']);
        $this->assertSame(0, $this->completions);
        $this->assertSame(['Another request is updating this order. Try placing it again in a moment.'], $this->error_notices());
        $this->assertFalse(Order_Meta_Store::fresh($order_id)->is_paid());
    }

    public function test_unconfirmed_attempt_fails_with_notice_and_completes_nothing(): void {
        $order_id = $this->order('pending')->get_id();

        $result = (new Gateway())->process_payment($order_id);

        $this->assertSame('failure', $result['result']);
        $this->assertSame(0, $this->completions);
        $this->assertSame(['Complete the PayPal Reader payment before placing the order.'], $this->error_notices());
        $this->assertFalse(Order_Meta_Store::fresh($order_id)->is_paid());
    }

    private function order(string $state): \WC_Order {
        $order = wc_create_order();
        $order->set_status('pending');
        $order->set_currency('USD');
        $order->set_total('10.00');
        $order->set_payment_method('paypal_reader_for_woocommerce');
        $order->set_payment_method_title('PayPal Reader');
        $order->update_meta_data('_prwc_payment_state', $state);
        $order->update_meta_data('_prwc_card_payment_uuid', 'u-1');
        $order->save();
        return $order;
    }

    /** @return string[] */
    private function error_notices(): array {
        return array_map(static function ($notice) {
            return is_array($notice) ? (string) $notice['notice'] : (string) $notice;
        }, wc_get_notices('error'));
    }
}
