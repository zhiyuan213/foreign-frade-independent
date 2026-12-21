<?php
/** Verified order access is required by Source::resultPage before rendering. */
namespace OZPB;
defined('ABSPATH') || exit;
/** 轮询间隔（秒）：到账后由该地址检测并自动跳转订单详情。 */
$poll = 3;
$sdLogo = function_exists('sd_brand_url') ? sd_brand_url('reverse-caps') : '';
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="refresh" content="<?php echo (int) $poll; ?>;url=<?php echo esc_attr($retry); ?>">
<title><?php esc_html_e('Confirming payment', 'ozpb'); ?> — <?php echo esc_html(get_bloginfo('name')); ?></title>
<?php if ($sdLogo) : ?>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;min-height:100svh;display:grid;place-items:center;padding:20px 14px;background:#f7f4ec;color:#0b1d3a;font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
main{width:100%;max-width:482px;min-width:0}
.brand{margin:0;background:#0b1d3a;border-radius:20px 20px 0 0;padding:20px;border-bottom:3px solid #edc36d}
.brand img{display:block;width:min(188px,85%);height:auto;margin:auto}
.card{padding:clamp(18px,5vw,30px);background:white;text-align:center;border:1px solid #e5dfd3;border-top:0;border-radius:0 0 20px 20px;box-shadow:0 12px 32px #0b1d3a0c}
.status{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:12px;font-size:15px;font-weight:650;color:#0b1d3a;margin:2px 0 0}
.spinner{flex:none;width:56px;height:56px;border:5px solid #efe4c8;border-top-color:#c49323;border-right-color:#9a7018;border-radius:50%;box-shadow:0 0 0 8px #f8f1de;animation:turn 1s linear infinite !important}
@keyframes turn{to{transform:rotate(1turn)}}
h1{font:600 clamp(21px,5.7vw,28px)/1.18 Georgia,serif;margin:12px 0 8px;letter-spacing:-.025em;text-wrap:balance}
.intro{margin:0 auto;color:#515c6e;font-size:14px;max-width:40ch;text-wrap:pretty}
.summary{background:#f8f6f0;border:1px solid #ebe5d8;border-radius:12px;margin:20px 0 16px;padding:0 16px;font-variant-numeric:tabular-nums}
.summary div{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;padding:10px 0;gap:2px 10px}
.summary div+div{border-top:1px solid #e5dfd3}
dt{color:#525d70;font-size:13px}
dd{margin:0 0 0 auto;font-weight:650;overflow-wrap:anywhere}
.summary div+div dd{font-size:19px;font-weight:750}
small{font-size:12px;color:#525d70}
.notice{margin:0 0 16px;font-size:13px;font-weight:550;color:#754e09;text-wrap:balance}
.actions{display:grid;gap:8px}
.button{display:grid;place-items:center;min-height:46px;padding:9px 12px;border-radius:10px;background:#0b1d3a;color:white;font-weight:700;text-decoration:none}
.button:hover{background:#20395b}
.secondary{background:white;color:#0b1d3a;border:1px solid #ddd6c8}
.secondary:hover{background:#f7f4ec}
a:focus-visible{outline:3px solid #c18b20;outline-offset:2px}
.footnote{text-align:center;font-size:12px;color:#626b7b;margin:14px 0 0}
@media(max-width:420px),(max-height:680px){
 body{padding:10px 12px}
 .brand{padding:14px}.brand img{width:156px}
 .card{padding:18px 15px}
 .summary{margin:14px 0 12px;padding:0 12px}
 .summary div{padding:8px 0}
 .intro{font-size:13px}
 .notice{margin-bottom:12px}
 .spinner{width:48px;height:48px}
}
</style>
<?php else : ?>
<style>
*{box-sizing:border-box}body{margin:0;background:#f8f5f1;color:#173c30;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;font-size:15px;line-height:1.6}main{width:calc(100% - 32px);max-width:480px;margin:clamp(24px,7vh,64px) auto;padding-bottom:24px}.brand{margin:0 0 16px;text-align:center;font-size:18px;font-weight:750;letter-spacing:.04em}.card{padding:28px;background:#fff;border:1px solid #dce5df;border-radius:16px;box-shadow:0 8px 30px #173c3008}.status{display:flex;flex-direction:column;align-items:center;gap:12px;margin:0 0 16px;color:#173c30;font-size:15px;font-weight:650}.spinner{width:56px;height:56px;flex:none;border:5px solid #dce5df;border-top-color:#28634c;border-right-color:#1d4a38;border-radius:50%;box-shadow:0 0 0 8px #eef4f0;animation:spin 1s linear infinite !important}h1{margin:0 0 10px;font-size:26px;line-height:1.3;letter-spacing:-.03em}.intro{margin:0;color:#53635b}.summary{margin:20px 0;padding:14px 16px;background:#f6f8f6;border:1px solid #e4eae5;border-radius:10px}.summary div{display:flex;align-items:baseline;justify-content:space-between;gap:16px}.summary div+div{margin-top:8px}dt{flex-shrink:0;color:#607068;font-size:13px}dd{margin:0;text-align:right;font-size:15px;font-weight:650;overflow-wrap:anywhere}.notice{margin:0 0 18px;padding-left:12px;border-left:3px solid #d6b56e;color:#65542f;font-size:14px}.actions{display:grid;gap:10px}.button{display:flex;align-items:center;justify-content:center;min-height:46px;padding:10px 14px;border:1px solid #173c30;border-radius:8px;background:#173c30;color:#fff;text-align:center;text-decoration:none;font-size:15px;font-weight:650}.button:hover{background:#24543f}.button.secondary{background:#fff;color:#173c30;border-color:#d4dfd8}.button.secondary:hover{background:#f3f6f3}a:focus-visible{outline:3px solid #1278b0;outline-offset:3px}.footnote{margin:16px 0 0;text-align:center;color:#69776f;font-size:12px}@keyframes spin{to{transform:rotate(360deg)}}@media(max-width:400px){.card{padding:22px 18px}h1{font-size:24px}}
</style>
<?php endif; ?>
</head>
<body>
<main>
<?php if ($sdLogo) : ?>
<p class="brand"><img src="<?php echo esc_url($sdLogo); ?>" alt="SmokoDirect" width="984" height="220" referrerpolicy="no-referrer"></p>
<?php else : ?>
<p class="brand"><?php echo esc_html(get_bloginfo('name')); ?></p>
<?php endif; ?>
<section class="card" aria-labelledby="payment-heading">
<p class="status"><span class="spinner" aria-hidden="true"></span><span><?php esc_html_e('Waiting for payment confirmation', 'ozpb'); ?></span></p>
<h1 id="payment-heading"><?php esc_html_e('Confirming your payment', 'ozpb'); ?></h1>
<p class="intro"><?php printf( esc_html__( 'We check your payment every %d seconds. Once confirmed, you will be redirected to your order automatically.', 'ozpb' ), (int) $poll ); ?></p>
<dl class="summary">
<div><dt><?php esc_html_e('Order number', 'ozpb'); ?></dt><dd>#<?php echo esc_html($order->get_order_number()); ?></dd></div>
<div><dt><?php esc_html_e('Order total', 'ozpb'); ?></dt><dd><?php echo wp_kses_post($order->get_formatted_order_total()); ?> <small><?php echo esc_html($order->get_currency()); ?></small></dd></div>
</dl>
<p class="notice"><?php esc_html_e('If you have already paid, please do not pay again.', 'ozpb'); ?></p>
<div class="actions">
<a class="button" href="<?php echo esc_url($retry); ?>"><?php esc_html_e('Check payment status', 'ozpb'); ?></a>
<a class="button secondary" href="<?php echo esc_url($order->get_checkout_payment_url()); ?>"><?php esc_html_e('Return to your order', 'ozpb'); ?></a>
</div>
</section>
<p class="footnote"><?php esc_html_e('Payment is confirmed only after verification.', 'ozpb'); ?></p>
</main>
</body>
</html>
