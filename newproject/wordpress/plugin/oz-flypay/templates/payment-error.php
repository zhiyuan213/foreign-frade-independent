<?php
/**
 * FlyPay 入口失败页（无效链接 / 无法拉起收银台）。
 * 变量：$message (string), $order_url (string), $status (int), $title (string)
 */
defined( 'ABSPATH' ) || exit;
$message   = isset( $message ) ? (string) $message : __( 'We could not confirm this payment. Please check your order or contact the store before paying again.', 'ozfly' );
$order_url = isset( $order_url ) ? (string) $order_url : '';
$status    = isset( $status ) ? (int) $status : 409;
$title     = isset( $title ) ? (string) $title : __( 'Payment unavailable', 'ozfly' );
status_header( $status );
nocache_headers();
header( 'Referrer-Policy: no-referrer' );
header( 'X-Robots-Tag: noindex, nofollow' );
header( 'X-Frame-Options: DENY' );
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo esc_html( $title ); ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Fraunces:opsz,wght@9..144,560;9..144,650&family=Outfit:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
:root{
  --ink:#132018;
  --muted:#4d5f55;
  --line:#c9d4cc;
  --paper:#f3f6f2;
  --panel:#fcfdfb;
  --accent:#1f6b4a;
  --accent-ink:#fff;
  --warn:#7a3b18;
  --warn-bg:#f7ebe1;
  --warn-line:#e3c4a8;
}
*{box-sizing:border-box}
body{
  margin:0;
  min-height:100vh;
  color:var(--ink);
  font:400 16px/1.55 Outfit,ui-sans-serif,sans-serif;
  background:
    radial-gradient(900px 420px at 12% -10%,#dce8df 0%,transparent 55%),
    radial-gradient(700px 380px at 100% 0%,#e8efe4 0%,transparent 50%),
    linear-gradient(180deg,#eef3ee 0%,var(--paper) 48%,#e7eee8 100%);
}
main{
  width:calc(100% - 32px);
  max-width:440px;
  margin:0 auto;
  padding:clamp(28px,8vh,72px) 0 40px;
}
.panel{
  padding:28px 26px 24px;
  background:var(--panel);
  border:1px solid var(--line);
  border-radius:4px 4px 18px 18px;
  border-top:3px solid var(--accent);
}
.kicker{
  margin:0 0 10px;
  color:var(--muted);
  font-size:13px;
  font-weight:500;
  letter-spacing:.02em;
}
h1{
  margin:0 0 12px;
  font:650 clamp(1.65rem,4vw,2rem)/1.2 Fraunces,Georgia,serif;
  letter-spacing:-.02em;
}
.lead{
  margin:0 0 18px;
  color:var(--muted);
  font-size:15px;
}
.alert{
  margin:0 0 22px;
  padding:14px 14px 14px 16px;
  background:var(--warn-bg);
  border:1px solid var(--warn-line);
  border-left:3px solid var(--warn);
  border-radius:10px;
  color:var(--warn);
  font-size:14px;
  overflow-wrap:anywhere;
}
.actions{display:grid;gap:10px}
.btn{
  display:flex;
  align-items:center;
  justify-content:center;
  gap:8px;
  min-height:48px;
  padding:12px 16px;
  border-radius:10px;
  border:1px solid transparent;
  text-decoration:none;
  font:600 15px/1.2 Outfit,ui-sans-serif,sans-serif;
  cursor:pointer;
}
.btn-primary{background:var(--accent);color:var(--accent-ink)}
.btn-primary:hover{background:#18563c}
.btn-secondary{background:transparent;color:var(--ink);border-color:var(--line)}
.btn-secondary:hover{background:#eef3ee}
.btn:focus-visible{outline:3px solid #3d9a70;outline-offset:3px}
.note{
  margin:18px 0 0;
  text-align:center;
  color:var(--muted);
  font-size:12px;
}
@media(max-width:400px){
  .panel{padding:22px 18px}
}
@media(prefers-reduced-motion:reduce){
  *{scroll-behavior:auto}
}
</style>
</head>
<body>
<main>
  <section class="panel" aria-labelledby="ozfly-error-heading">
    <p class="kicker"><?php esc_html_e( 'Secure checkout', 'ozfly' ); ?></p>
    <h1 id="ozfly-error-heading"><?php echo esc_html( $title ); ?></h1>
    <p class="lead"><?php esc_html_e( 'The payment session could not be opened. You can go back and try again from your order.', 'ozfly' ); ?></p>
    <p class="alert" role="alert"><?php echo esc_html( $message ); ?></p>
    <div class="actions">
      <button type="button" class="btn btn-primary" id="ozfly-back">
        <?php esc_html_e( 'Back to previous page', 'ozfly' ); ?>
      </button>
      <?php if ( $order_url !== '' ) : ?>
      <a class="btn btn-secondary" href="<?php echo esc_url( $order_url ); ?>">
        <?php esc_html_e( 'Return to your order', 'ozfly' ); ?>
      </a>
      <?php endif; ?>
    </div>
    <p class="note"><?php esc_html_e( 'If you have already paid, please do not pay again.', 'ozfly' ); ?></p>
  </section>
</main>
<script>
(function () {
  var btn = document.getElementById('ozfly-back');
  if (!btn) return;
  var fallback = <?php echo wp_json_encode( $order_url !== '' ? $order_url : '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
  btn.addEventListener('click', function () {
    if (window.history.length > 1) {
      window.history.back();
      return;
    }
    if (fallback) {
      window.location.href = fallback;
      return;
    }
    window.location.href = <?php echo wp_json_encode( home_url( '/' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
  });
})();
</script>
</body>
</html>
