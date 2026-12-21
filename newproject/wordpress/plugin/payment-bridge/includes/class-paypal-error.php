<?php
namespace OZPB;
defined('ABSPATH') || exit;

final class PayPalError extends \RuntimeException {
    public function __construct(
        public readonly string $category,
        public readonly string $phase,
        public readonly int $httpStatus=0,
        public readonly string $issue='',
        public readonly string $debugId='',
        public readonly int $retryAfter=0,
        public readonly bool $definitiveNoCreate=false
    ) {parent::__construct('PayPal '.$category.'（HTTP '.$httpStatus.'，'.$issue.'，追踪号 '.$debugId.'）；请等待系统核对原交易。');}
    public static function response(string $phase,int $code,array $body,int $retryAfter=0): self {
        $issue=sanitize_text_field($body['details'][0]['issue']??$body['error']??$body['name']??'INVALID_RESPONSE');
        $category='request';
        if($code===429)$category='rate_limit';
        elseif($code>=500 || $code===0 || ($code>=200 && $code<300))$category='transient';
        elseif($phase==='auth' && in_array($issue,['invalid_client','INVALID_CLIENT'],true))$category='credentials';
        elseif(in_array($issue,['PAYEE_ACCOUNT_RESTRICTED','PAYEE_ACCOUNT_LOCKED_OR_CLOSED','PAYEE_ACCOUNT_NOT_VERIFIED','PERMISSION_DENIED','NOT_AUTHORIZED'],true))$category='merchant';
        elseif(in_array($issue,['INSTRUMENT_DECLINED','PAYER_ACTION_REQUIRED','PAYER_ACCOUNT_RESTRICTED','TRANSACTION_REFUSED','ORDER_NOT_APPROVED'],true))$category='buyer';
        return new self($category,$phase,$code,$issue,sanitize_text_field($body['debug_id']??''),$retryAfter,$phase==='auth' && $category==='credentials');
    }
}
