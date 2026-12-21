<?php
defined('ABSPATH') || exit;

if (function_exists('oz_use_sk_chrome') && oz_use_sk_chrome()) {
    get_template_part('template-parts/sk', 'shell-open');
    ?>
<main id="content" class="sk-main sk-content">
<div class="sk-wrap sk-content-page sk-woo">
<?php woocommerce_content(); ?>
</div>
</main>
    <?php
    get_template_part('template-parts/sk', 'shell-close');
    return;
}

get_header();
?>
<main id="content" class="container commerce-content"><?php woocommerce_content(); ?></main>
<?php get_footer(); ?>
