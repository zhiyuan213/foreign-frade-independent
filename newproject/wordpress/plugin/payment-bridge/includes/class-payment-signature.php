<?php
namespace OZPB;
defined('ABSPATH') || exit;

/**
 * 支付回跳/收银台 URL 的 HMAC-SHA256 签名（参数 ozpb_sig）。
 *
 * A 站、B 站与 RRS 网关共用同一密钥（wp-config 常量 OZPB_PAYMENT_RETURN_SECRET，
 * 或后台「回跳签名密钥」，或 wp option update ozpb_payment_return_secret）。
 * 规范串必须与 RequestRoutingService-go/internal/guard 的 paymentReturn 完全一致：
 *
 *   pay|{token}
 *   return|{order_id}|{state}
 *   fly|{bridge_id}|{token}
 *
 * 未配置密钥时 args() 原样返回，保持旧部署的「仅形态校验」行为；
 * 部署顺序应为：先给 A/B 配置密钥（新链接带签名，旧 RRS 忽略该参数），
 * 再给 RRS 配置同一密钥并开始强制校验。
 */
final class PaymentSignature {
    const CONSTANT = 'OZPB_PAYMENT_RETURN_SECRET';

    public static function secret(): string {
        if (defined(self::CONSTANT)) {
            return trim((string) constant(self::CONSTANT));
        }
        $secret = trim((string) Settings::get('return_secret', ''));
        if ($secret === '') {
            // 便于部署脚本：wp option update ozpb_payment_return_secret '<value>'
            $secret = trim((string) get_option('ozpb_payment_return_secret', ''));
        }
        return $secret;
    }

    public static function sign(string $canonical): string {
        return hash_hmac('sha256', $canonical, self::secret());
    }

    /** 为 query 参数追加 ozpb_sig；未配置密钥时不做任何事。 */
    public static function args(array $args, string $canonical): array {
        if (self::secret() === '') {
            return $args;
        }
        $args['ozpb_sig'] = self::sign($canonical);
        return $args;
    }

    public static function payArgs(string $token): array {
        return self::args(['ozpb_pay' => $token], 'pay|' . $token);
    }

    public static function returnArgs(int $orderId, string $state): array {
        return self::args(['ozpb_return' => $orderId, 'ozpb_state' => $state], 'return|' . $orderId . '|' . $state);
    }

    public static function flyArgs(int $bridgeId, string $token): array {
        return self::args(['ozpb_fly' => $bridgeId, 'token' => $token], 'fly|' . $bridgeId . '|' . $token);
    }
}
