<?php
defined('ABSPATH') || exit;
$wa = oz_sanitize_whatsapp_number(get_theme_mod('oz_whatsapp_number', ''));
$email = sanitize_email(get_theme_mod('oz_contact_email', get_option('admin_email')));

?>
<div class="contact-dock dock-foldable" aria-label="<?php echo esc_attr__('Contact support', 'ozkamagra'); ?>">
<button type="button" class="dock-toggle" aria-label="Hide quick actions" title="Hide quick actions" aria-expanded="true"
    onclick="const dock=this.parentElement; const closed=dock.classList.toggle('dock-collapsed'); this.setAttribute('aria-expanded', String(!closed)); this.title=closed?'Show quick actions':'Hide quick actions'; this.setAttribute('aria-label',this.title); if(closed) dock.querySelector('details[open]')?.removeAttribute('open');"></button>
<div class="contact-icons">
<?php if ($wa) : ?>
<a class="contact-icon wa" href="<?php echo esc_url('https://wa.me/' . $wa); ?>" target="_blank" rel="noopener noreferrer" aria-label="<?php echo esc_attr__('Chat on WhatsApp', 'ozkamagra'); ?>" title="<?php echo esc_attr__('Chat on WhatsApp', 'ozkamagra'); ?>"></a>
<?php endif; ?>
<?php if ($email) : ?>
<details class="dock-email">
<summary class="contact-icon mail" aria-label="Contact support" title="Contact support"></summary>
<section class="contact-panel" aria-label="Contact support">
<header class="contact-head">
<div><strong>Contact support</strong><span>OZKAMAGRA</span></div>
<button type="button" aria-label="Close contact panel" onclick="this.closest('details').querySelector('summary').click()">×</button>
</header>
<div class="contact-thread">
<p>Questions about a pack or your order? Email our team. Please include your order number if you have one.</p>
<a class="btn btn-dark" href="<?php echo esc_url('mailto:' . $email); ?>">Email support</a>
<p><?php echo esc_html($email); ?></p>
</div></section>
</details>
<?php endif; ?>
<a class="contact-icon dock-top" href="#" aria-label="Back to top" title="Back to top">↑</a>
</div>
</div>
