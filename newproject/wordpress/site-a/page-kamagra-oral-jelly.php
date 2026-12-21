<?php
/** Kamagra Oral Jelly information page. */
defined('ABSPATH') || exit;
get_header();
$images = get_template_directory_uri() . '/assets/images/';
$oz_guide_product = sanitize_key(wp_unslash($_GET['guide'] ?? 'kamagra'));
if (!in_array($oz_guide_product, ['kamagra', 'super', 'lovegra'], true)) $oz_guide_product = 'kamagra';
?>
<style>
.oz-info{max-width:1080px;padding:28px 20px 50px;margin:auto;color:#26343b}.oz-info a{color:#176276}.oz-info-hero{display:grid;grid-template-columns:1fr 1fr;gap:32px;align-items:center;margin:16px 0 32px}.oz-info-hero img,.oz-info-photo img{width:100%;height:auto;display:block;border-radius:12px;background:#f4f6f6}.oz-info h1{font-size:clamp(2rem,4vw,3.4rem);line-height:1.08;margin:8px 0 14px}.oz-info h2{font-size:1.55rem;margin:30px 0 10px}.oz-info h3{font-size:1.15rem;margin:18px 0 6px}.oz-info p,.oz-info li{line-height:1.6}.oz-info-kicker{font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#176276;font-size:.8rem}.oz-info-facts{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin:16px 0}.oz-info-facts div{background:#f2f6f5;padding:12px;border-radius:8px}.oz-info-facts strong{display:block}.oz-info-body{max-width:760px;margin:auto}.oz-info-photo{margin:24px 0;display:grid;grid-template-columns:180px 1fr;gap:20px;align-items:center;background:#f4f7f6;border-radius:12px;padding:16px}.oz-info-photo-images{display:block}.oz-info-warning{background:#fff5e8;border-left:4px solid #b96e22;padding:14px 18px;margin:18px 0}.oz-info-cta{display:inline-block;background:#175e70;color:white!important;padding:13px 21px;border-radius:6px;text-decoration:none;font-weight:700}.oz-info details{border-bottom:1px solid #dce5e4;padding:12px 0}.oz-info summary{font-weight:700;cursor:pointer}.oz-info-note{font-size:.88rem;color:#5a686c;margin-top:28px}@media(max-width:700px){.oz-info-hero{grid-template-columns:1fr;gap:14px;margin-bottom:24px}.oz-info-hero img{max-width:500px}.oz-info{padding:20px 16px 40px}.oz-info h2{font-size:1.35rem;margin:25px 0 8px}.oz-info-facts{grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;font-size:.8rem}.oz-info-facts div{padding:9px}.oz-info-photo{grid-template-columns:110px 1fr;gap:12px;padding:12px}.oz-info-photo h3{margin:0 0 5px}.oz-info-photo p{margin:0;font-size:.9rem}.oz-info-photo img{max-width:110px}}

body:has(.oz-info) { padding-bottom:calc(76px + env(safe-area-inset-bottom, 0px)); }
.oz-info-floating-action { position:fixed; z-index:45; left:0; right:0; bottom:0; display:flex; justify-content:center; padding:10px 16px calc(10px + env(safe-area-inset-bottom, 0px)); background:rgba(255,255,255,.97); border-top:1px solid #dce5e4; box-shadow:0 -4px 16px rgba(0,0,0,.08); }
.oz-info-floating-action .oz-info-cta { display:flex; align-items:center; justify-content:center; min-height:48px; width:min(100%, 360px); box-sizing:border-box; text-align:center; }
.oz-review-controls{display:flex;align-items:center;justify-content:flex-end;gap:10px;margin:0 0 10px;color:#58696a;font-size:.85rem}.oz-review-controls button{width:40px;height:40px;border:1px solid #c8d8d5;border-radius:50%;background:#fff;color:#176276;font-size:1.5rem;cursor:pointer}.oz-info-review-list{display:flex;gap:12px;overflow-x:auto;scroll-snap-type:x mandatory;overscroll-behavior-x:contain;padding:0 0 10px}.oz-info-review-list article{flex:0 0 calc((100% - 12px)/2);box-sizing:border-box;scroll-snap-align:start;border:1px solid #dce5e4;border-radius:10px;padding:16px;background:#f8faf9}.oz-info-review-list p{margin:0 0 12px}.oz-info-review-list strong,.oz-info-review-list small{display:block}.oz-info-review-list small{color:#58696a;margin-top:4px}@media(max-width:700px){.oz-info-review-list article{flex-basis:88%;padding:14px}.oz-review-controls{justify-content:space-between}}
.oz-info-external-reviews{margin:32px 0;padding:22px;border-radius:14px;background:#f1f6f4}.oz-info-external-reviews h2{margin:0 0 5px}.oz-review-intro{margin:0 0 12px;color:#536763;font-size:.9rem}.oz-review-controls{margin-bottom:12px}.oz-review-controls button{background:#fff;border-color:#c5d6d1;transition:background .15s}.oz-review-controls button:hover{background:#e4efeb}.oz-review-controls button:focus-visible,.oz-info-review-list:focus-visible{outline:3px solid #176276;outline-offset:3px}.oz-info-review-list article{background:#fff;border-color:#d8e5e1;min-height:152px;display:flex;flex-direction:column}.oz-info-review-list article p{flex:1}.oz-info-review-list article strong{color:#174d43}.oz-info-review-list article small{font-size:.8rem}.oz-info-external-reviews>p:last-child{margin:10px 0 0;color:#58696a;line-height:1.5}@media(max-width:700px){.oz-info-external-reviews{margin:26px 0;padding:16px}.oz-info-external-reviews h2{margin:0 0 5px}.oz-info-external-reviews .oz-review-intro{font-size:.86rem;margin:0 0 10px}.oz-info-review-list article{min-height:145px}}
.oz-info-external-reviews{margin:24px 0;padding:16px}.oz-review-intro{margin:0 0 6px}.oz-review-controls{margin:0 0 6px}.oz-review-controls button{width:36px;height:36px}.oz-info-review-list{padding-bottom:0;scrollbar-width:none;-ms-overflow-style:none}.oz-info-review-list::-webkit-scrollbar{display:none}.oz-info-review-list article{min-height:125px;padding:12px 14px}.oz-info-review-list p{margin:0 0 8px}.oz-info-external-reviews>p:last-child{margin-top:7px}@media(max-width:700px){.oz-info-external-reviews{margin:22px 0;padding:14px}.oz-info-review-list article{min-height:125px;padding:12px}.oz-info-external-reviews .oz-review-intro{margin:0 0 5px}}
.oz-review-controls button{display:inline-flex;align-items:center;justify-content:center;flex:0 0 36px;padding:0;line-height:1;font:600 20px/1 Arial,sans-serif;background:#174f46;color:#fff;border-color:#174f46}.oz-review-controls button:hover{background:#246e60;border-color:#246e60}.oz-review-controls button span{display:block;line-height:1}.oz-review-stars{color:#ad7519;letter-spacing:2px;font:600 16px/1.1 Arial,sans-serif;margin-bottom:9px}.oz-review-star-empty{color:#d2dbd7}.oz-info-review-list article{min-height:145px}@media(max-width:700px){.oz-info-review-list article{min-height:145px}}
@media (min-width:701px) {
  .oz-info { padding-top:18px; }
  .oz-info > p:first-child { margin:0 0 8px; font-size:.88rem; }
  .oz-info-hero { grid-template-columns:minmax(0, 1fr) 300px; gap:32px; max-width:900px; margin:8px auto 20px; }
  .oz-info-hero > div { max-width:520px; }
  .oz-info-hero p { margin:0 0 16px; }
  .oz-info-hero img { width:100%; max-height:250px; object-fit:contain; }
  .oz-info-facts { margin-top:0; }
}

@media (max-width:700px) {
  body:has(.oz-info) .site-header .header-inner { display:flex; flex-wrap:wrap; gap:10px 16px; padding-top:12px; padding-bottom:12px; }
  body:has(.oz-info) .site-header .commerce-nav { display:flex; flex-wrap:wrap; gap:8px 18px; width:100%; }
  body:has(.oz-info) .site-header .commerce-nav a { display:inline-flex; align-items:center; min-height:40px; }
  .oz-info { padding:18px 18px 48px; overflow-wrap:break-word; }
  .oz-info > p:first-child { font-size:.83rem; margin:0 0 12px; }
  .oz-info-hero { gap:16px; margin:0 0 22px; }
  .oz-info h1 { font-size:clamp(2rem,9vw,2.7rem); margin:8px 0 12px; }
  .oz-info-hero p { margin:0 0 16px; }
  .oz-info-hero img { max-height:260px; width:100%; object-fit:contain; }
  .oz-info-cta { min-height:44px; display:inline-flex; align-items:center; justify-content:center; }
  .oz-info-facts { grid-template-columns:1fr; gap:0; font-size:.9rem; border-radius:10px; overflow:hidden; background:#f2f6f5; }
  .oz-info-facts div { display:grid; grid-template-columns:minmax(110px, 38%) 1fr; gap:10px; padding:10px 12px; border-radius:0; }
  .oz-info-facts div + div { border-top:1px solid #dce5e4; }
  .oz-info h2 { line-height:1.25; margin:28px 0 10px; }
  .oz-info p,.oz-info li { font-size:1rem; line-height:1.65; }
  .oz-info-body > p { margin:0 0 14px; }
  .oz-info ul { padding-left:1.3rem; }
  .oz-info li + li { margin-top:7px; }
  .oz-info-photo { grid-template-columns:1fr; gap:14px; padding:16px; }
  .oz-info-photo-images { width:min(180px, 65%); margin:auto; }
  .oz-info-photo img { max-width:none; }
  .oz-info-photo h3 { margin:0 0 8px; }
  .oz-info-photo p { font-size:.95rem; margin:0 0 8px; }
  .oz-info-photo p:last-child { margin-bottom:0; }
  .oz-info-warning { padding:14px 16px; line-height:1.6; }
  .oz-info details { padding:0; }
  .oz-info summary { min-height:48px; padding:14px 4px; line-height:1.4; }
  .oz-info details p { margin:0 4px 14px; }
  .oz-info-note { overflow-wrap:anywhere; }
}
.oz-guide-tabs{display:flex;gap:8px;overflow-x:auto;padding:2px 0 10px;margin:0 0 18px;scrollbar-width:thin}.oz-guide-tabs a{flex:0 0 auto;padding:10px 14px;border:1px solid #d0dfdb;border-radius:8px;color:#26584f;text-decoration:none;font-weight:700;font-size:.9rem;white-space:nowrap}.oz-guide-tabs a[aria-current="page"]{background:#175e70;border-color:#175e70;color:#fff}.oz-guide-tabs a:focus-visible{outline:3px solid #8cbcb0;outline-offset:2px}.oz-guide-intro{max-width:760px;margin:20px auto 26px}.oz-guide-intro h1{margin:8px 0 12px}@media(max-width:700px){.oz-guide-tabs{margin-bottom:14px;gap:6px}.oz-guide-tabs a{font-size:.85rem;padding:10px 12px}.oz-guide-intro{margin:12px auto 22px}}

.oz-guide-tabs{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));overflow:visible;gap:8px}
.oz-guide-tabs a{min-width:0;display:flex;align-items:center;justify-content:center;gap:8px;white-space:normal;line-height:1.2;padding:8px}
.oz-guide-tabs img{display:block;width:48px;height:64px;object-fit:contain;flex:none}
.oz-guide-tabs a:first-child img{transform:scale(1.3)}
@media(max-width:700px){.oz-guide-tabs{gap:6px}.oz-guide-tabs a{flex-direction:column;text-align:center;font-size:.78rem;padding:7px 4px;gap:3px}.oz-guide-tabs img{width:43px;height:57px}.oz-guide-tabs span{overflow-wrap:anywhere}}
</style>
<main id="content" class="oz-info">
<p><a href="<?php echo esc_url(home_url('/')); ?>">Home</a> / Kamagra Oral Jelly</p>
<nav class="oz-guide-tabs" aria-label="Product guides">
<?php foreach (['kamagra' => 'Kamagra Oral Jelly', 'super' => 'Super Kamagra Oral Jelly', 'lovegra' => 'Lovegra Oral Jelly'] as $key => $label) : ?>
<a href="<?php echo esc_url(add_query_arg('guide', $key, home_url('/kamagra-oral-jelly/'))); ?>" <?php if ($oz_guide_product === $key) echo 'aria-current="page"'; ?>><img src="<?php echo esc_url(get_template_directory_uri() . "/assets/images/product-variants/" . $key . "-box-transparent.png"); ?>" alt="" width="60" height="78"><span><?php echo esc_html($label); ?></span></a>
<?php endforeach; ?>
</nav>
<?php if ($oz_guide_product !== 'kamagra') : ?>
<?php require get_template_directory() . '/template-parts/jelly-guide-additional.php'; ?>
</main>
<?php else : ?>
<section class="oz-info-hero">
<div><span class="oz-info-kicker">Product information</span><h1>Kamagra Oral Jelly</h1><p>Learn about the oral jelly format, sildenafil, and the questions to discuss with a healthcare professional before considering treatment for erectile dysfunction.</p></div>
<img src="<?php echo esc_url($images . 'kamagra-pack-perf-800.webp'); ?>" alt="Kamagra Oral Jelly product packaging" width="800" loading="eager">
</section>
<div class="oz-info-body">
<div class="oz-info-facts"><div><strong>Active ingredient</strong>Sildenafil citrate</div><div><strong>Format</strong>Oral jelly sachets</div><div><strong>Use</strong>Erectile dysfunction</div></div>
<h2>What is Kamagra Oral Jelly?</h2>
<p>Kamagra Oral Jelly is an oral jelly labelled as containing sildenafil citrate, an ingredient used to treat erectile dysfunction (ED). ED means having difficulty getting or maintaining an erection sufficient for sexual activity. Its causes can be physical, psychological or both; persistent symptoms are worth discussing with a healthcare professional because they may be associated with conditions such as diabetes or heart disease.</p>
<p>The jelly is supplied in individual sachets, offering a different format from a tablet. Check the actual packaging for its ingredients and strength. A sachet labelled 100 mg is not necessarily an appropriate starting dose for everyone.</p>
<div class="oz-info-photo"><div class="oz-info-photo-images"><img src="<?php echo esc_url($images . 'kamagra-seven-flavours.jpg'); ?>" alt="Illustration of seven Kamagra Oral Jelly flavour sachets" width="1000" height="1000" loading="lazy"></div><div><h3>Individual sachets in seven flavours</h3><p>The illustrated pack shows blackcurrant, vanilla, orange, pineapple, banana, strawberry and butterscotch. Flavours and packaging can vary; check the label on your pack.</p><p><small>Image edited for illustration; refer to the actual packaging for product information.</small></p></div></div>
<h2>Manufacturer, packaging and authenticity</h2>
<p>The product is listed as an Ajanta Pharma brand. Verify the actual manufacturer, active ingredient strength, excipients, batch number, expiry date and applicable approvals against the original packaging and traceable manufacturer documentation. A company manufacturing jelly products does not, by itself, establish the regulatory status or quality of an individual sachet.</p>
<p>Check that the packaging is intact and the printed batch information can be traced. Do not use damaged, expired or unlabelled medicine. Store it according to the original label and out of children’s reach.</p>
<h2>How sildenafil works</h2>
<p>Sildenafil is a phosphodiesterase type 5 (PDE5) inhibitor. During sexual stimulation, it helps blood vessels in the penis relax and increases blood flow, helping an erection develop. It does not create sexual desire, treat premature ejaculation or protect against sexually transmitted infections.</p>
<p>Sildenafil is commonly taken around an hour before sexual activity, though timing and response vary by person and formulation. Effects can last several hours; an erection should not remain continuous. A heavy or high-fat meal may delay the effect. Follow your healthcare professional’s directions for your specific medicine.</p>
<h2>Before using sildenafil</h2>
<div class="oz-info-warning"><strong>Do not take sildenafil with nitrates</strong> used for chest pain, recreational nitrites (“poppers”) or riociguat. These combinations can cause a dangerous drop in blood pressure.</div>
<p>Tell your healthcare professional about all medicines and supplements you use, including alpha-blockers, blood pressure medicines, antifungals, antibiotics, HIV medicines and other ED treatments. Discuss heart disease, a recent heart attack or stroke, blood pressure problems, liver or kidney disease, eye conditions, allergies and any other health concerns. Alcohol can increase dizziness and make erections more difficult.</p>
<h2>Using oral jelly</h2>
<ul><li>Use only the dose recommended by your prescriber and follow the package instructions. Do not share your medicine.</li><li>Do not take more than one dose within 24 hours or take an extra dose if it does not work as expected.</li><li>Do not combine sildenafil with other ED medicines unless a healthcare professional specifically advises it.</li></ul>
<p>If you think you have taken too much, seek medical advice promptly. In Australia, call the Poisons Information Centre on <a href="tel:131126">13 11 26</a>; for severe symptoms, call <a href="tel:000">000</a>.</p>
<h2>Possible side effects</h2>
<p>Common effects can include headache, flushing, indigestion, a blocked nose, dizziness, nausea or temporary changes in vision. Speak with a doctor or pharmacist if symptoms are troublesome or persist. Do not drive or operate machinery while dizzy or experiencing blurred vision.</p>
<div class="oz-info-warning"><strong>Seek urgent medical help</strong> for chest pain, a severe allergic reaction, sudden loss of vision or hearing, or an erection lasting more than four hours. Tell emergency clinicians that you have taken sildenafil.</div>
<section class="oz-info-external-reviews" aria-labelledby="external-reviews-heading">
<h2 id="external-reviews-heading">Community reviews</h2>
<p class="oz-review-intro">Community feedback</p>
<div class="oz-review-controls"><button type="button" data-review-move="-1" aria-label="Previous reviews"><span aria-hidden="true">←</span></button><span>Scroll to explore reviews</span><button type="button" data-review-move="1" aria-label="Next reviews"><span aria-hidden="true">→</span></button></div>
<div class="oz-info-review-list" tabindex="0" aria-label="Community review summaries">
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Described the jelly as easy to use and mentioned its flavours.</p><strong>W. T.</strong><small>3 February 2025</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Highlighted the discreet packaging and ease of use.</p><strong>H.</strong><small>7 January 2025</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Commented positively on the flavours and reported a quick response.</p><strong>N. G.</strong><small>16 August 2024</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="5 out of 5 stars"><span aria-hidden="true">★★★★★<span class="oz-review-star-empty"></span></span></div><p>Found the format easier to take than tablets and liked the taste.</p><strong>D. H.</strong><small>7 June 2025</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="5 out of 5 stars"><span aria-hidden="true">★★★★★<span class="oz-review-star-empty"></span></span></div><p>Reported a positive experience and said he would order again.</p><strong>J.</strong><small>21 December 2021</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Shared a positive personal experience and reported no side effects.</p><strong>R.</strong><small>31 December 2021</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="5 out of 5 stars"><span aria-hidden="true">★★★★★<span class="oz-review-star-empty"></span></span></div><p>Described being surprised by his experience with the product.</p><strong>J.</strong><small>1 January 2022</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="5 out of 5 stars"><span aria-hidden="true">★★★★★<span class="oz-review-star-empty"></span></span></div><p>Said previous orders arrived quickly.</p><strong>R. M.</strong><small>8 January 2022</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="5 out of 5 stars"><span aria-hidden="true">★★★★★<span class="oz-review-star-empty"></span></span></div><p>Described ordering as easy and delivery as quicker than expected.</p><strong>K. M.</strong><small>9 January 2022</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="5 out of 5 stars"><span aria-hidden="true">★★★★★<span class="oz-review-star-empty"></span></span></div><p>Described the jelly as easy to use and reported a positive experience.</p><strong>W.</strong><small>25 May 2024</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Said the support team helped with his questions.</p><strong>M.</strong><small>20 June 2024</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Commented positively on the flavour and personal experience.</p><strong>H.</strong><small>13 August 2024</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Reported a positive experience across multiple orders.</p><strong>A. C.</strong><small>25 October 2024</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="5 out of 5 stars"><span aria-hidden="true">★★★★★<span class="oz-review-star-empty"></span></span></div><p>Mentioned discreet packaging and a straightforward ordering process.</p><strong>L. R.</strong><small>11 April 2025</small></article>
<article class="oz-review-card"><div class="oz-review-stars" aria-label="4 out of 5 stars"><span aria-hidden="true">★★★★<span class="oz-review-star-empty">★</span></span></div><p>Commented on discreet packaging and delivery to Australia.</p><strong>J. R.</strong><small>2 June 2025</small></article>
</div><p><small>Individual experiences vary. Reviews are personal opinions and do not establish how quickly a medicine works or whether it is suitable for you.</small></p>
</section>
<script>document.querySelectorAll('.oz-review-controls [data-review-move]').forEach(function(button){button.addEventListener('click',function(){var list=document.querySelector('.oz-info-review-list');var card=list.querySelector('.oz-review-card');if(card){list.scrollBy({left:Number(button.dataset.reviewMove)*(card.getBoundingClientRect().width+12),behavior:'smooth'});}});});</script>
<h2>Frequently asked questions</h2>
<details><summary>What other ingredients does the jelly contain?</summary><p>Inactive ingredients, including flavourings and sweeteners, may vary by product and batch. Check the original packaging for the complete ingredient list, especially if you have allergies or dietary concerns. If the information is missing or unclear, ask a pharmacist before use. Do not use it if you are allergic to sildenafil or another listed ingredient.</p></details>
<details><summary>Does oral jelly work faster than a tablet?</summary><p>Some descriptions claim that oral jelly works faster than tablets or enters the bloodstream immediately. These claims have not been established for this product. The jelly format may be easier to swallow, but its form alone does not establish a faster onset. Response varies, so follow your healthcare professional’s advice.</p></details>
<details><summary>What if the medicine does not work?</summary><p>Do not take another dose that day. A healthcare professional can review your timing, dose, health and medicines and discuss other treatment options.</p></details>
<details><summary>How is it different from Super Kamagra?</summary><p>Some products marketed as Super Kamagra contain sildenafil and dapoxetine, which have different uses and interactions. Formulations vary, so check the label and consult a healthcare professional; do not assume the products are interchangeable.</p></details>
<p class="oz-info-note">General information only; it is not a substitute for individual medical advice. Sources: <a href="https://www.nhs.uk/medicines/sildenafil-viagra/">NHS: sildenafil</a>, <a href="https://pubmed.ncbi.nlm.nih.gov/24786013/">sildenafil formulation study</a> and <a href="https://www.tga.gov.au/safety/safety-monitoring-and-information/safety-alerts/sexual-enhancement-supplements-found-contain-undeclared-prescription-medicines">TGA: safety information</a>.</p>
</div></main>
<div class="oz-info-floating-action"><a class="oz-info-cta" href="<?php echo esc_url(home_url('/#product')); ?>">View product packs</a></div>
<?php endif; ?>
<?php get_footer(); ?>
