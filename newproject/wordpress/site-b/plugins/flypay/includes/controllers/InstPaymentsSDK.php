<?php

class InstPaymentsSDK
{
    public function api_v1_payment($post_data, $secret, $environment)
    {
        $ENV = array('DEV' => 'https://camelpay-dev.kamelnet.com', 'TEST' => 'https://camelpay-test.kamelnet.com', 'PROD' => 'https://payapi.inflyway.com');

        $post_params = $post_data;
        $requestPath = $ENV[$environment] . '/paycenter/api/order/payment/create';

        $post_params['__requestPath'] = $environment . ' | '. $requestPath;
        $post_params['hash'] = $this->sign($post_data, $secret, null);
        $authorization = $this->auth($post_params, $secret);
        $post_params = $this->formatArray($post_params);


        return $this->send_post($requestPath, json_encode($post_params), $authorization);
    }

    // 生成验签所需hash值
    public function sign($data, $api_key, $callback_keys)
    {
        $hash_src = '';
        $hash_key = array('amount', 'currency', 'invoice_id', 'merchant_id', 'status', 'trans_order_id');

        // 按 key 名进行顺序排序
        sort($hash_key);
        foreach ($hash_key as $key) {
            //! 这里支付那边给了float类型，但是生成hash的时候需要string，此处float——>string且保留2位小数
            if (!isset($data[$key])) { continue; }
            if (is_float($data[$key])) {
                $hash_src .= number_format($data[$key], 4, '.', '');
            } else {
                $hash_src .= $data[$key];
            }
        }
        // 密钥放最前面
        $hash_src = $api_key . $hash_src;
        // sha256 算法
        $hash = hash('sha256', $hash_src);

        return strtoupper($hash);
    }

    private function auth($post_data, $apiSecret)
    {
        $str =  $post_data['merchant_id'] . ':' . $apiSecret;

        return 'Basic ' . base64_encode($str);
    }

    // POST 请求
    private function send_post($url, $post_data, $authorization)
    {
        $curl = curl_init($url);
        $headers = array(
            "Content-Type: application/json; charset=utf-8",
            "Accept: application/json",
            "User-Agent: Mozilla/5.0 (X11; Linux i686; rv:1.7.5) Gecko/20241108 Firefox/100.8",
            "Authorization:" . $authorization,
        );

        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 30);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, ($post_data));
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true); // 将curl_exec()获取的信息以文件流的形式返回，而不是直接输出。
        curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);

        $responseText = curl_exec($curl);
        curl_close($curl);

        if (!$responseText) {
            wc_add_notice('An exception occurred in the payment order creation service.', 'error');
            return false;
        }

        return $responseText;
    }

    // 数组扁平化
    public function formatArray($array)
    {
        if (is_array($array)) {
            // 对数组升序排序
            ksort($array);
            foreach ($array as $key => $value) {
                if (is_array($value)) {
                    $array[$key] = $this->formatArray($value);
                }
            }
        }

        return $array;
    }
}
