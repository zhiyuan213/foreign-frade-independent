<?php
defined('ABSPATH') || exit;
$reviews = array(
    array(
        'nomorals',
        'Customer review',
        'Same active feel as the tablet, but the jelly kicks in faster for me. Lasts around four hours. Skip a heavy meal beforehand — food really dulls it.',
        '336289136.webp',
    ),
    array(
        'nlst89',
        'Customer review',
        'Tried it and I’d recommend it. About 30 minutes to kick in, then 2–3 hours when I’m in the mood. I did get a headache, but the result was solid — like Viagra, at a much better price.',
        '92723548.webp',
    ),
    array(
        'Jari72',
        'Customer review',
        'Kamagra Oral Jelly works fine for me. Simple as that.',
        '170350446.webp',
    ),
    array(
        'Derek R.',
        'Customer review',
        'I prefer the Oral Jelly over tablets. Quicker than Viagra for me, no side effects, and a strong result when I need it.',
        '346366592.webp',
    ),
    array(
        'Longanlon',
        'Customer review',
        'That stuff works.',
        '540109512.webp',
    ),
    array(
        'Chris W.',
        'Customer review',
        'I’d tried Viagra, Cialis and Levitra with average results. A mate put me onto Oral Jelly — not rock hard, but clearly better than the other options I’d used.',
        '336288586.webp',
    ),
    array(
        'Marcus L.',
        'Customer review',
        'Tried the jelly for faster onset. The chemical taste lingered for hours, and it still took about 20 minutes — same as pills for me. Switched back to tablets.',
        '246737544.webp',
    ),
    array(
        'ajmanidijot',
        'Customer review',
        'Tried the jelly several times with no effect on performance. Also got bad diarrhea each time — maybe I’m sensitive to something in it.',
        '839974612.webp',
    ),
    array(
        'Lerato',
        'Customer review',
        'The gel worked during sexual stimulation and helped me maintain the erection. Facial warmth and a blocked nose lasted for about an hour.',
        '42123797.webp',
    ),
    array(
        'Eric D.',
        'Customer review',
        'Got a mixed flavour pack. All work well.',
        '158330232.webp',
    ),
    array(
        'Jason M.',
        'Customer review',
        'Faster onset than tablets for me, about 20 minutes.',
        '871728194.webp',
    ),
    array(
        'Bobby Shaffer',
        'Customer review',
        'I was pleasantly surprised by how quickly Kamagra Oral Jelly works. Its convenient and doesnt require water. The flavors really make taking it more enjoyable.',
        '753104050.webp',
    ),
    array(
        'R., 57',
        'Customer review',
        'It helped firmness, but I learned I can’t rush it.',
        '155057974.webp',
    ),
);
?>
<section id="community-experiences" class="oz-community" aria-labelledby="oz-community-title" hidden>
  <div class="container">
    <div class="oz-community-heading">
      <div>
        <span class="eyebrow"><?php esc_html_e('CUSTOMER REVIEWS', 'ozkamagra'); ?></span>
        <h2 id="oz-community-title"><?php esc_html_e('What users say', 'ozkamagra'); ?></h2>
      </div>
      <p><?php esc_html_e('Real feedback from people who’ve used', 'ozkamagra'); ?><br><?php esc_html_e('Kamagra Oral Jelly — including the mixed takes.', 'ozkamagra'); ?></p>
    </div>
    <div class="oz-community-controls">
      <div>
        <button type="button" class="oz-community-prev" aria-label="<?php echo esc_attr__('Previous reviews', 'ozkamagra'); ?>" aria-controls="oz-community-track" disabled>←</button>
        <button type="button" class="oz-community-next" aria-label="<?php echo esc_attr__('Next reviews', 'ozkamagra'); ?>" aria-controls="oz-community-track">→</button>
      </div>
    </div>
    <div id="oz-community-track" class="oz-community-track" tabindex="0" aria-label="<?php echo esc_attr__('Customer reviews', 'ozkamagra'); ?>">
      <?php foreach ($reviews as $review) : ?>
      <figure class="oz-community-card">
        <span class="oz-community-quote" aria-hidden="true">“</span>
        <blockquote><p><?php echo esc_html($review[2]); ?></p></blockquote>
        <figcaption>
          <?php if ($review[3]) : ?>
            <img class="oz-community-avatar" src="<?php echo esc_url(get_template_directory_uri() . '/assets/images/review-avatars/' . $review[3]); ?>" width="44" height="44" alt="" loading="lazy">
          <?php else : ?>
            <span class="oz-community-avatar oz-community-initials" aria-hidden="true"><?php echo esc_html($review[4]); ?></span>
          <?php endif; ?>
          <div class="oz-community-author">
            <strong><?php echo esc_html($review[0]); ?></strong>
            <span><?php echo esc_html($review[1]); ?></span>
          </div>
        </figcaption>
      </figure>
      <?php endforeach; ?>
    </div>
    <p class="oz-community-note"><?php esc_html_e('Individual results vary. These are personal experiences, not medical advice or a guarantee of outcomes.', 'ozkamagra'); ?></p>
  </div>
</section>
