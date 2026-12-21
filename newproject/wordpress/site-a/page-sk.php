<?php
/**
 * OZKAMA entry — modules aligned with sparksmoke.co.uk.
 */
defined('ABSPATH') || exit;
get_template_part('template-parts/sk', 'shell-open');
?>
<main id="content" class="sk-main">
<?php get_template_part('template-parts/sk', 'hero'); ?>
<?php get_template_part('template-parts/sk', 'goods'); ?>
<?php get_template_part('template-parts/sk', 'reviews'); ?>
<?php get_template_part('template-parts/sk', 'dispatches'); ?>
<?php get_template_part('template-parts/sk', 'guides'); ?>
<?php get_template_part('template-parts/sk', 'story'); ?>
<?php get_template_part('template-parts/sk', 'trust'); ?>
</main>
<?php get_template_part('template-parts/sk', 'shell-close'); ?>
