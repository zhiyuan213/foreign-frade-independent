<?php
defined('ABSPATH') || exit;

if (function_exists('oz_use_sk_chrome') && oz_use_sk_chrome()) {
    get_template_part('template-parts/sk', 'shell-open');
    ?>
<main id="content" class="sk-main sk-content">
<div class="sk-wrap sk-content-page">
<?php if (have_posts()) : while (have_posts()) : the_post(); ?>
<article <?php post_class('sk-article'); ?>>
<h1><?php the_title(); ?></h1>
<?php the_content(); ?>
</article>
<?php endwhile; else : ?>
<article class="sk-article">
<h1><?php esc_html_e('Page not found', 'ozkamagra'); ?></h1>
<p><a class="sk-cta" href="<?php echo esc_url(home_url('/sk/')); ?>"><?php esc_html_e('Back to shop', 'ozkamagra'); ?></a></p>
</article>
<?php endif; ?>
</div>
</main>
    <?php
    get_template_part('template-parts/sk', 'shell-close');
    return;
}

get_header();
?>
<main id="content" class="container commerce-content">
<?php if (have_posts()) : while (have_posts()) : the_post(); ?>
<article <?php post_class('content-page'); ?>>
<h1><?php the_title(); ?></h1>
<?php the_content(); ?></article>
<?php endwhile; else : ?><h1><?php esc_html_e('Page not found', 'ozkamagra'); ?></h1><p><a class="btn btn-dark" href="<?php echo esc_url(home_url('/')); ?>"><?php esc_html_e('Back to shop', 'ozkamagra'); ?></a></p><?php endif; ?>
</main><?php get_footer(); ?>
