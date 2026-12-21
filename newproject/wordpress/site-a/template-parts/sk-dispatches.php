<?php
defined('ABSPATH') || exit;

// Captions match destination suburbs printed on each Express Post label photo.
$dispatch_shots = array(
    'd01.jpg' => 'Bundamba QLD',
    'd02.jpg' => 'Nambour QLD',
    'd03.jpg' => 'Russell Island QLD',
    'd04.jpg' => 'Parkearka QLD',
    'd05.jpg' => 'Broken Hill NSW',
    'd06.jpg' => 'Leonora WA',
    'd07.jpg' => 'Fumina South VIC',
    'd08.jpg' => 'Fairy Meadow NSW',
    'd09.jpg' => 'Wagin WA',
);

$dir = trailingslashit(get_template_directory()) . 'assets/images/dispatches';
$uri = trailingslashit(get_template_directory_uri()) . 'assets/images/dispatches';
$items = array();
foreach ($dispatch_shots as $file => $place) {
    $abs = $dir . '/' . $file;
    if (!is_readable($abs)) {
        continue;
    }
    $items[] = array(
        'src' => $uri . '/' . rawurlencode($file) . '?v=' . rawurlencode((string) filemtime($abs)),
        'place' => $place,
    );
}
if (!$items) {
    foreach ($dispatch_shots as $place) {
        $items[] = array('src' => '', 'place' => $place);
    }
}
?>
<section class="sk-dispatches" aria-label="<?php echo esc_attr__('Recent Australian dispatches', 'ozkamagra'); ?>">
<div class="sk-wrap">
<div class="sk-dispatches-head">
<div>
<p class="sk-eyebrow"><?php esc_html_e('Real orders, privacy protected', 'ozkamagra'); ?></p>
<h2><?php esc_html_e('Recent Australian dispatches', 'ozkamagra'); ?></h2>
<p class="sk-lede"><?php esc_html_e('Recent orders prepared for tracked delivery across Australia. Personal details are masked.', 'ozkamagra'); ?></p>
</div>
<div class="sk-dispatch-controls">
<button type="button" class="sk-dispatch-nav" data-dispatch-prev aria-label="<?php echo esc_attr__('Previous dispatches', 'ozkamagra'); ?>"><?php esc_html_e('‹', 'ozkamagra'); ?></button>
<button type="button" class="sk-dispatch-nav" data-dispatch-next aria-label="<?php echo esc_attr__('Next dispatches', 'ozkamagra'); ?>"><?php esc_html_e('›', 'ozkamagra'); ?></button>
</div>
</div>
<div class="sk-dispatch-track" data-dispatch-track>
<?php foreach ($items as $item) : ?>
<figure class="sk-dispatch-card">
<?php if ($item['src']) : ?>
<a class="sk-dispatch-zoom" href="<?php echo esc_url($item['src']); ?>" data-dispatch-zoom aria-label="<?php echo esc_attr('Enlarge dispatch photo: ' . $item['place']); ?>">
<img class="sk-dispatch-art" src="<?php echo esc_url($item['src']); ?>" alt="<?php echo esc_attr($item['place']); ?>" loading="lazy">
<span class="sk-dispatch-zoom-hint" aria-hidden="true"><?php esc_html_e('View photo ↗', 'ozkamagra'); ?></span>
</a>
<?php else : ?>
<span class="sk-dispatch-art" aria-hidden="true"></span>
<?php endif; ?>
<figcaption><?php echo esc_html($item['place']); ?></figcaption>
</figure>
<?php endforeach; ?>
</div>
</div>
<dialog class="sk-dispatch-lightbox" aria-label="<?php echo esc_attr__('Dispatch photo viewer', 'ozkamagra'); ?>" data-dispatch-lightbox>
<button type="button" class="sk-dispatch-close" data-dispatch-close aria-label="<?php echo esc_attr__('Close photo', 'ozkamagra'); ?>"><?php esc_html_e('×', 'ozkamagra'); ?></button>
<figure><img data-dispatch-full alt=""><figcaption data-dispatch-caption></figcaption></figure>
</dialog>
</section>
