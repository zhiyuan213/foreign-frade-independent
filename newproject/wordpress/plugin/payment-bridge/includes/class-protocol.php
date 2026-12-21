<?php
namespace OZPB;

/** Pure protocol helpers. All wire amounts are integer minor units, never floats. */
final class Protocol {
    public const CURRENCIES = ['AUD', 'USD', 'EUR', 'GBP', 'CAD', 'NZD'];

    public static function minor($amount): int {
        if (!is_string($amount) || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $amount)) {
            throw new \InvalidArgumentException('金额必须是非负两位小数金额。');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount), 2, '');
        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function decimal(int $minor): string {
        if ($minor < 0) throw new \InvalidArgumentException('不支持负数金额。');
        return intdiv($minor, 100) . '.' . str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function validate(array $p): void {
        if (empty($p['source']) || !is_string($p['source']) || !preg_match('/^[a-z0-9_-]{1,40}$/D', $p['source']) ||
            !isset($p['order_id']) || !is_int($p['order_id']) || $p['order_id'] < 1 ||
            !in_array($p['currency'] ?? '', self::CURRENCIES, true)) {
            throw new \InvalidArgumentException('来源、订单号或币种无效。');
        }
        if (!isset($p['total']) || !is_int($p['total']) || $p['total'] < 1 || $p['total'] > 99999999999) {
            throw new \InvalidArgumentException('支付总额无效。');
        }
        if (empty($p['items']) || !is_array($p['items']) || count($p['items']) > 80) throw new \InvalidArgumentException('商品明细无效。');
        $sum = 0;
        foreach (['items', 'shipping', 'fees'] as $group) {
            if (!isset($p[$group]) || !is_array($p[$group])) throw new \InvalidArgumentException('缺少费用明细。');
            foreach ($p[$group] as $line) {
                if (!is_array($line)) throw new \InvalidArgumentException('费用明细无效。');
                foreach (['total', 'tax'] as $key) {
                    if (!isset($line[$key]) || !is_int($line[$key]) || $line[$key] < 0 || $line[$key] > 99999999999) throw new \InvalidArgumentException('金额字段无效。');
                }
                if (empty($line['name']) || !is_string($line['name']) || strlen($line['name']) > 1000) throw new \InvalidArgumentException('明细名称无效。');
                if ($group === 'items' && (!is_int($line['product_id'] ?? null) || $line['product_id'] < 1 ||
                    !is_int($line['variation_id'] ?? null) || $line['variation_id'] < 0 ||
                    !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 10000 ||
                    !is_int($line['subtotal'] ?? null) || $line['subtotal'] < $line['total'])) {
                    throw new \InvalidArgumentException('商品或数量无效。');
                }
                if(isset($line['subtotal_tax']) && (!is_int($line['subtotal_tax']) || $line['subtotal_tax']<$line['tax']))throw new \InvalidArgumentException('商品折前税额无效。');
                $sum += $line['total'] + $line['tax'];
            }
        }
        if (count($p['items']) + count($p['fees']) > 100 || $sum !== $p['total']) throw new \InvalidArgumentException('订单明细与总额不一致。');
        foreach (['billing', 'shipping_address'] as $key) {
            if (!isset($p[$key]) || !is_array($p[$key])) throw new \InvalidArgumentException('地址数据无效。');
            foreach ($p[$key] as $value) if (!is_string($value) || strlen($value) > 500) throw new \InvalidArgumentException('地址字段无效。');
        }
    }

    public static function sign(string $method, string $path, string $body, int $time, string $nonce, string $secret): string {
        return hash_hmac('sha256', strtoupper($method) . "\n" . $path . "\n" . $time . "\n" . $nonce . "\n" . hash('sha256', $body), $secret);
    }

    public static function verify(string $method, string $path, string $body, int $time, string $nonce, string $signature, string $secret, int $now): bool {
        return strlen($secret) >= 32 && abs($now - $time) <= 300 &&
            preg_match('/^[a-f0-9]{32,64}$/D', $nonce) && preg_match('/^[a-f0-9]{64}$/D', $signature) &&
            hash_equals(self::sign($method, $path, $body, $time, $nonce, $secret), $signature);
    }

    public static function purchaseUnit(array $p, string $reference, string $merchant): array {
        self::validate($p);
        $items = []; $itemTotal = 0; $tax = 0; $shipping = 0;
        foreach (['items', 'fees'] as $group) foreach ($p[$group] as $line) {
            $items[] = ['name' => self::short($line['name'], 127), 'quantity' => '1',
                'description' => $group === 'items' ? 'Actual quantity: ' . $line['quantity'] : 'Order fee',
                'unit_amount' => ['currency_code' => $p['currency'], 'value' => self::decimal($line['total'])]];
            $itemTotal += $line['total']; $tax += $line['tax'];
        }
        foreach ($p['shipping'] as $line) { $shipping += $line['total']; $tax += $line['tax']; }
        return ['reference_id' => $reference, 'custom_id' => $reference, 'invoice_id' => $reference,
            'payee' => ['merchant_id' => $merchant], 'items' => $items,
            'amount' => ['currency_code' => $p['currency'], 'value' => self::decimal($p['total']),
                'breakdown' => ['item_total' => ['currency_code' => $p['currency'], 'value' => self::decimal($itemTotal)],
                    'shipping' => ['currency_code' => $p['currency'], 'value' => self::decimal($shipping)],
                    'tax_total' => ['currency_code' => $p['currency'], 'value' => self::decimal($tax)]]]];
    }

    private static function short(string $value, int $max): string {
        return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
    }
}
