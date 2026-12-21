<?php
use OzStore\Tracking as Tracking;
defined('ABSPATH') || exit;

$email = strtolower(Tracking\field('email'));
$action = Tracking\field('tracking_action');
$result = [];
if (!function_exists('wc_get_orders')) {
    $result['error'] = __('Order tracking is temporarily unavailable.', 'ozkamagra');
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!wp_verify_nonce(Tracking\field('tracking_nonce'), 'oz_track_order') || !in_array($action, ['send', 'resend', 'verify'], true)) {
        $result['error'] = __('Please reload the page and try again.', 'ozkamagra');
    } elseif (!is_email($email)) {
        $result['error'] = __('Enter a valid checkout email address.', 'ozkamagra');
    } else {
        $result = Tracking\process_code($email, $action, Tracking\field('code'));
    }
}
$verify = !empty($result['sent']) || (in_array($action, ['verify', 'resend'], true) && is_email($email));
$sk = oz_use_sk_chrome();
$sk ? get_template_part('template-parts/sk', 'shell-open') : get_header();
?>
<main id="content" class="oz-track">
    <div class="oz-track-wrap">
        <header class="oz-track-heading">
            <h1><?php esc_html_e('Track Your Order', 'ozkamagra'); ?></h1>
            <?php if (!empty($result['verified'])) : ?>
                <a href="<?php echo esc_url(get_permalink()); ?>"><?php esc_html_e('Use another email', 'ozkamagra'); ?></a>
            <?php endif; ?>
        </header>

        <?php if (!empty($result['error'])) : ?>
            <p class="oz-track-error" role="alert"><?php echo esc_html($result['error']); ?></p>
        <?php endif; ?>

        <?php if (!empty($result['verified'])) : ?>
            <h2><?php esc_html_e('Orders from the last 30 days', 'ozkamagra'); ?></h2>
            <?php $orders = Tracking\recent_orders($email); ?>
            <?php if (!$orders) : ?>
                <p class="oz-track-card"><?php esc_html_e('No orders were found for this email in the last 30 days.', 'ozkamagra'); ?></p>
            <?php endif; ?>
            <div class="oz-track-orders">
                <?php foreach ($orders as $order) :
                    $shipment = (array) $order->get_meta('_oz_a_shipment');
                    $status = $order->get_status();
                    $tracking_url = function_exists('OzStore\OrderDetail\tracking_url')
                        ? \OzStore\OrderDetail\tracking_url($order, $shipment) : ($shipment['url'] ?? '');
                    ?>
                    <article class="oz-track-card">
                        <header class="oz-track-order-head">
                            <div>
                                <h3><?php echo esc_html(sprintf(__('Order #%s', 'ozkamagra'), $order->get_order_number())); ?></h3>
                                <p><?php echo esc_html(wc_format_datetime($order->get_date_created())); ?></p>
                            </div>
                            <span class="oz-track-status" data-status="<?php echo esc_attr($status); ?>"><?php echo esc_html(wc_get_order_status_name($status)); ?></span>
                        </header>
                        <div class="oz-track-shipment">
                            <?php if (!empty($shipment['number'])) : ?>
                                <dl>
                                    <?php if (!empty($shipment['carrier'])) : ?>
                                        <div><dt><?php esc_html_e('Carrier', 'ozkamagra'); ?></dt><dd><?php echo esc_html($shipment['carrier']); ?></dd></div>
                                    <?php endif; ?>
                                    <div><dt><?php esc_html_e('Tracking number', 'ozkamagra'); ?></dt><dd><?php echo esc_html($shipment['number']); ?></dd></div>
                                </dl>
                                <?php if ($tracking_url) : ?>
                                    <a class="oz-track-button" href="<?php echo esc_url($tracking_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Track package', 'ozkamagra'); ?></a>
                                <?php endif; ?>
                            <?php else : ?>
                                <p><?php esc_html_e('Tracking details are not available yet.', 'ozkamagra'); ?></p>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php else : ?>
            <div class="oz-track-card oz-track-entry">
                <?php if ($verify) : ?>
                    <p><?php echo esc_html(sprintf(__('Enter the 6-digit code sent to %s. It expires in 10 minutes.', 'ozkamagra'), $email)); ?></p>
                <?php else : ?>
                    <p><?php esc_html_e('Use your checkout email to see your orders from the last 30 days.', 'ozkamagra'); ?></p>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(get_permalink()); ?>">
                    <?php wp_nonce_field('oz_track_order', 'tracking_nonce', false); ?>
                    <?php if ($verify) : ?>
                        <input type="hidden" name="email" value="<?php echo esc_attr($email); ?>">
                        <label for="tracking-code"><?php esc_html_e('Verification code', 'ozkamagra'); ?></label>
                        <input id="tracking-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required>
                        <button class="oz-track-button" name="tracking_action" value="verify"><?php esc_html_e('View my orders', 'ozkamagra'); ?></button>
                        <div class="oz-track-alternatives">
                            <button name="tracking_action" value="resend" formnovalidate><?php esc_html_e('Resend code', 'ozkamagra'); ?></button>
                            <a href="<?php echo esc_url(get_permalink()); ?>"><?php esc_html_e('Use another email', 'ozkamagra'); ?></a>
                        </div>
                    <?php else : ?>
                        <label for="tracking-email"><?php esc_html_e('Checkout email', 'ozkamagra'); ?></label>
                        <input id="tracking-email" type="email" name="email" value="<?php echo esc_attr($email); ?>" autocomplete="email" required>
                        <button class="oz-track-button" name="tracking_action" value="send"><?php esc_html_e('Send verification code', 'ozkamagra'); ?></button>
                    <?php endif; ?>
                </form>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php $sk ? get_template_part('template-parts/sk', 'shell-close') : get_footer(); ?>
