<?php

use Inst\Gateways\Inst_Gateway;
use Inst\Gateways\Inst_Mastercard_Gateway;
use Inst\Gateways\Inst_Visa_Gateway;

class InstPaymentController
{
    private function bulidReturnUrl($orderId, $orderKey, $url)
    {
        // 检查并替换 ORDER_ID
        if (strpos($url, '{ORDER_ID}') !== false) {
            $url = str_replace('{ORDER_ID}', $orderId, $url);
        }

        // 检查并替换 ORDER_KEY
        if (strpos($url, '{ORDER_KEY}') !== false) {
            $url = str_replace('{ORDER_KEY}', $orderKey, $url);
        }

        return $url;
    }

    public function payment($gateway)
    {
        $orderId = (int)WC()->session->get('camelpay_order');
        // 获取订单详细信息
        $order = wc_get_order($orderId);

        if (empty($order)) {
            throw new Exception('Order not found: ' . $orderId);
        }

        if ($order->get_meta('_ozpb_receiver') === 'yes' || $order->get_created_via() === 'ozpb') {
            throw new Exception('FlyPay requires a direct store order.');
        }
        do_action('ah_flypay_checkout_pending', $order);
        $sdk = new InstPaymentsSDK();
        $url = trim($gateway->domain . '', '/');
        $key = $gateway->api_key . '';
        $environment = $gateway->environment . '';
        $secret = $gateway->api_secret . '';
        $return_url = $this->bulidReturnUrl($orderId, $order->get_order_key(), $gateway->return_url . '' ) ;
        $tick_time = $gateway->tick_time;
        $merchantId = $gateway->merchant_id . '';
        $webhook_enum = array("camelpay_visa_mastercard_webhook",  "camelpay_visa_webhook");
        $pay_style = array("P00001", "P00002", "P00003"); // P00001-visa&mastercard P00002-GLOBAL P00003-FlyPay

        $goods = array(); // 示例：https://rudrastyh.com/woocommerce/order-items.html#order_items_get https://rudrastyh.com/woocommerce/order-items.html#order_items_get

        foreach ($order->get_items() as $item_id => $item) {
            $product = $item->get_product();

            $info =  array(
                'product_id'    => $item->get_product_id(),
                'variation_id'  => $item->get_variation_id(),
                'name'          => $item->get_name(),
                'quantity'      => $item->get_quantity(),
                'subtotal'      => (float) $item->get_subtotal(),
                'price'         => (float) $order->get_item_subtotal($item)
            );
            array_push($goods, $info);
        }



        // 获取账单详情
        $billing = array(
            'first_name'    => $order->get_billing_first_name(),
            'last_name'     => $order->get_billing_last_name(),
            'country'       => $order->get_billing_country(),
            'city'          => $order->get_billing_city(),
            'zipcode'       => $order->get_billing_postcode(),
            'address_line'  => $order->get_billing_address_1() . $order->get_billing_address_2(),
            'company'       => $order->get_billing_company(),
            'state'         => $order->get_billing_state(),
            'email'         => $order->get_billing_email(),
            'phone'         => $order->get_billing_phone(),
        );

        // 获取订单物流详情
        $shipping = array(
            'first_name'    => $order->get_shipping_first_name() ?: $order->get_billing_first_name(),
            'last_name'     => $order->get_shipping_last_name() ?: $order->get_billing_last_name(),
            'country'       => $order->get_shipping_country() ?: $order->get_billing_country(),
            'state'         => $order->get_shipping_state() ?: $order->get_billing_state(),
            'city'          => $order->get_shipping_city() ?: $order->get_billing_city(),
            'address_line'  => $order->get_shipping_address_1() . $order->get_shipping_address_2() ?: $order->get_billing_address_1() . $order->get_billing_address_2(),
            'zipcode'       => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
            'email'         => $order->get_billing_email() ,
            'phone'         => $order->get_shipping_phone() ?: $order->get_billing_phone(),
        );

        $network = (int)WC()->session->get('camelpay_network');
        $invoice_id = $order->get_meta('_flypay_invoice');
        if (!$invoice_id) {
            $invoice_id = $merchantId . '_' . gmdate('YmdHis', $order->get_date_created()->getTimestamp()) . '_' . $orderId;
            $order->update_meta_data('_flypay_invoice', $invoice_id);
            $order->save();
        }

        // 支付单接口数据
        $post_data = array(
            'merchant_id'     => $merchantId,
            'remark'          => 'WMMS002', // 此标志用于告知后端，用那种方式同步订单状态
            'invoice_id'      => $invoice_id,
            'order_no'        => $orderId,
            'currency'        => $order->get_currency(),
            'amount'          => $order->get_total(),
            'buyer_email'     => $order->get_billing_email(),
            'notify_url'      => $url . '/wc-api/' . $webhook_enum[$network],
            'return_url'      => $return_url,
            'additional_data' => [ 'tick_time' => ($tick_time === '-1') ? null : $tick_time ],
            'billing'         => $billing,
            'shipping'        => $shipping,
            'goods'           => $goods,
            'payStyleIds'     => json_encode(array($pay_style[$network])),
            'source'          => 'S002',
            'payment_method'  => $order->get_payment_method() // 获取付款方式 ID
        );

        $result = $sdk->api_v1_payment($post_data, $secret, $environment);
        $result = json_decode($result, true);


        if ((string) ($result['code'] ?? '') === '2000' && !empty($result['success']) && !empty($result['data']['payment_order_url'])) {
            $locale = get_locale();
            // 给客户的一些备注（用false代替true使其变为私有）
            $order->add_order_note('Payment is processing on ' . $result['data']['payment_order_url'], true);


            // 清空购物车
            WC()->cart->empty_cart();

            $payment_url = $result['data']['payment_order_url'] . '&lang='. $locale;

            // 重定向，根据配置决定跳转到receipt_page(iframe)还是inst支付页面
            if ($gateway->iframe === 'yes') {
                $order->update_meta_data('inst_url', $payment_url);
                $order->save_meta_data();

                // 返回成功信息，并跳转到感谢购买页面
                return array(
                    'result'        => 'success',
                    'redirect'      => $order->get_checkout_payment_url(true),
                    'payment_url'   => $payment_url,
                );
            } else {
                return array(
                    'result'    => 'success',
                    'redirect'  => $payment_url,
                );
            }
        } else if ((string) ($result['code'] ?? '') === '117008') {
            wc_add_notice('Transaction already exist. Please check in order-view page.', 'error');
            return array(
                'result' => 'error',
            );
        } else {
            wc_add_notice($result['message'] .' | ' . $invoice_id . ' | CODE: '. $result['code'], 'error');
            return array(
                'result' => 'error',
            );
        }
    }

    public function webhook()
    {

        http_response_code(200);
        header('Content-Type: application/json');

        $gateway = new Inst_Gateway;
        $enabled = $gateway->api_webhook;
        if ($enabled === 'no') {
            echo json_encode([
                'code' => 1,
                'msg'  => 'REFUSE',
            ]);
            die;
        }

        $this->webhook_internal();
    }

    public function webhook_visa_master()
    {

        http_response_code(200);
        header('Content-Type: application/json');

        $gateway = new Inst_Mastercard_Gateway;
        $enabled = $gateway->api_webhook;
        if ($enabled === 'no') {
            echo json_encode([
                'code' => 1,
                'msg'  => 'REFUSE',
            ]);
            die;
        }

        $this->webhook_internal($gateway);
    }

    private function webhook_internal($gateway)
    {
        http_response_code(200);
        header('Content-Type: application/json');
        // TODO 验签
        $tmpData = strval(file_get_contents("php://input")); // 读取POST的参数并转为字符串
        $dataArray = json_decode($tmpData, true);
        $secret = (string) $gateway->api_secret;
        $signature = $_SERVER['HTTP_HASH_SIGN'] ?? '';
        $required = ['amount','currency','invoice_id','merchant_id','status','trans_order_id','order_no'];
        if ($secret === '' || !is_array($dataArray) || array_diff($required, array_keys($dataArray))) {
            wp_send_json(['code'=>4, 'msg'=>'Incomplete notification'], 400);
        }
        foreach ($required as $field) {
            if (!is_scalar($dataArray[$field]) || (string)$dataArray[$field] === '') {
                wp_send_json(['code'=>4, 'msg'=>'Invalid notification'], 400);
            }
        }
        $expected = (new InstPaymentsSDK())->sign($dataArray, $secret, null);
        if (!hash_equals($expected, $signature)) {
            wp_send_json(['code'=>3, 'msg'=>'Invalid signature'], 403);
        }
        $order = wc_get_order(absint($dataArray['order_no']));
        if (!$order || $order->get_payment_method() !== $gateway->id
            || $order->get_meta('_flypay_invoice') !== $dataArray['invoice_id']
            || $gateway->merchant_id !== $dataArray['merchant_id']
            || $order->get_currency() !== $dataArray['currency']
            || !is_numeric($dataArray['amount']) || (float)$order->get_total() !== (float)$dataArray['amount']) {
            wp_send_json(['code'=>4, 'msg'=>'Order mismatch'], 409);
        }
        if ((string)$dataArray['status'] === '01' && !$order->is_paid()) {
            $order->payment_complete((string)$dataArray['trans_order_id']);
        }
        wp_send_json(['code'=>0, 'msg'=>'SUCCESS']);
    }
}
