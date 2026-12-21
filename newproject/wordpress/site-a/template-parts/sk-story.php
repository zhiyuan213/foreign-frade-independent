<?php
defined('ABSPATH') || exit;
$brand = oz_smoke_display_brand();
?>
<section class="sk-story" id="story" aria-label="<?php echo esc_attr__('Our story', 'ozkamagra'); ?>">
<div class="sk-wrap sk-story-inner">
<h2><?php esc_html_e('Our Australian store story', 'ozkamagra'); ?></h2>
<div class="sk-story-body">
<p><?php echo esc_html($brand); ?> is an online-only service for adult customers in Australia. We list cigarette cartons and tobacco with clear AUD pricing, discreet packaging and tracked local dispatch.</p>
<p class="sk-story-note"><?php esc_html_e('No walk-in sales. Support is online during published hours. Smoking harms your health. 18+ only.', 'ozkamagra'); ?></p>
<a class="sk-cta" href="<?php echo esc_url(home_url('/contact/')); ?>"><?php esc_html_e('Contact support', 'ozkamagra'); ?></a>
</div>
</div>
</section>
