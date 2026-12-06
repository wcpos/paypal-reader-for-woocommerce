<?php
/**
 * cancel_payment through admin-ajax against Free's real Order_Lock and Order_Meta_Store.
 */

namespace WCPOS\WooCommercePOS\PayPalReader\Tests\Integration;

use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;

class Test_Till_Handlers_Lock extends \WP_Ajax_UnitTestCase {
    /** @var array<int, array{0:Order_Lock,1:int}> */
    private $other_owners = [];

    public function tearDown(): void {
        foreach ($this->other_owners as [$lock, $order_id]) {
            $lock->release($order_id);
        }
        $this->other_owners = [];
        parent::tearDown();
    }

    public function test_cancel_runs_under_the_order_lock_and_releases_it(): void {
        $order_id = $this->pending_order();

        $response = $this->cancel($order_id);

        $this->assertTrue($response['success'], wp_json_encode($response));
        $this->assertSame('canceled', Order_Meta_Store::fresh($order_id)->get_meta('_prwc_payment_state'));
        $other = new Order_Lock();
        $this->assertTrue($other->acquire($order_id, 0), 'The order lock is released before the response.');
        $other->release($order_id);
    }

    public function test_cancel_is_refused_while_another_owner_holds_the_order_lock(): void {
        $order_id = $this->pending_order();
        $other = new Order_Lock();
        $this->assertTrue($other->acquire($order_id), 'Precondition: another owner holds the order lock.');
        $this->other_owners[] = [$other, $order_id];

        $response = $this->cancel($order_id);

        $this->assertFalse($response['success']);
        $this->assertSame('pending', Order_Meta_Store::fresh($order_id)->get_meta('_prwc_payment_state'));
    }

    private function pending_order(): int {
        $order = wc_create_order();
        $order->set_status('pending');
        $order->set_total('10.00');
        $order->update_meta_data('_prwc_payment_state', 'pending');
        $order->update_meta_data('_prwc_internal_trace_id', 'prwc-trace');
        $order->save();
        return $order->get_id();
    }

    private function cancel(int $order_id): array {
        $this->_setRole('administrator');
        $_POST = [
            'nonce' => wp_create_nonce('paypal_reader_nonce'),
            'order_id' => (string) $order_id,
            'order_key' => wc_get_order($order_id)->get_order_key(),
        ];
        try {
            $this->_handleAjax('paypal_reader_cancel_payment');
        } catch (\WPAjaxDieContinueException $e) {
            unset($e);
        }
        $response = json_decode($this->_last_response, true);
        $this->_last_response = '';
        return is_array($response) ? $response : ['success' => null, 'raw' => $this->_last_response];
    }
}
