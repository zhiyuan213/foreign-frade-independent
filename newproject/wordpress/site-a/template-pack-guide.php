<?php
/**
 * Template Name: OZKAMAGRA — First visit pack guide
 * Template Post Type: page
 */
defined('ABSPATH') || exit;
$asset = esc_url(get_template_directory_uri() . '/assets/');
$shop = esc_url(home_url('/#product'));
$steps = [
 ['What’s in one box?', 'A standard box contains seven individual sachets. For flavour details, check the name printed on each sachet.', 'guide-lips-reference.png'],
 ['Which product am I looking at?', 'Read the full name on the carton. Kamagra Oral Jelly, Super Kamagra Oral Jelly and Lovegra Oral Jelly have separate listings. Check the label with a pharmacist before choosing.', 'seven-flavours-warm-wood.webp'],
 ['How many sachets will I receive?', 'Count all the boxes, including any extra box shown in the offer. Here’s how the seven-sachet packs add up.', 'count'],
 ['How is the price per box calculated?', 'Divide the displayed pack price by the total number of boxes you receive. For example, A$210 for four boxes works out to A$52.50 each. This example excludes shipping.', 'price'],
 ['What should I check at checkout?', 'Confirm the product name, box count and delivery address. Check the shipping charge and final total in Australian dollars before placing your order.', 'gallery-stock-perf-800.webp']
];
?>
<!doctype html><html <?php language_attributes(); ?>><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
<style>
@font-face{font-family:Guide;src:url('<?php echo $asset; ?>fonts/bricolage-grotesque.ttf');font-display:swap}
body.og{margin:0;background:#fffaf2;color:#253b32;font:18px/1.5 Guide,Arial,sans-serif}
.og *{box-sizing:border-box}
.og :is(h1,h2,p,figure){margin:0;color:inherit;font:inherit}
.og a{color:inherit;text-decoration:none}
.og .wrap{width:min(1120px,90%);margin:auto}
.og nav,.og footer,.og .end{display:flex;justify-content:space-between;align-items:center;gap:18px;padding:22px 0}
.og .guide-header{background:#102a22;color:white}
.og .guide-header nav{padding:14px 0;gap:12px;font:600 15px Arial,sans-serif}
.og .guide-header .logo{display:block;flex:0 0 auto}
.og .guide-shop{display:inline-flex;align-items:center;gap:8px;min-height:44px;white-space:nowrap}
.og .guide-shop:hover{text-decoration:underline;text-underline-offset:5px}
.og nav a:focus-visible{outline:2px solid white;outline-offset:3px}
@media(max-width:560px){
.og .guide-header nav{padding:11px 0;font-size:14px}
.og .guide-header .logo{min-width:0;width:min(53vw,205px)}
}
.og section{display:grid;grid-template-columns:1fr 1fr;align-items:center;gap:6%;padding:56px 0}
.og .tag{font:bold 12px Arial;letter-spacing:2px;text-transform:uppercase;color:#a34325}
.og h1,.og h2{font:normal clamp(46px,5.4vw,78px)/1 Georgia;letter-spacing:-.05em;margin:19px 0}
.og h2{font-size:clamp(34px,3.4vw,48px)}
.og p{max-width:48ch;color:#495b53}
.og .cta{display:inline-flex;align-items:center;justify-content:center;gap:24px;padding:15px 25px;border-radius:40px;background:#23463a;color:white;font-weight:700;margin-top:26px}
.og .cta:hover{background:#933f23}
.og img,.og figure{width:100%;display:block;border-radius:22px;aspect-ratio:1.55;object-fit:contain;background:white}

.og #question-1 img{aspect-ratio:1;max-width:440px;justify-self:center;background:transparent}
.og #question-2 img{aspect-ratio:1.5;object-fit:cover}
.og section,.og footer{border-top:1px solid #253b3230}
.og section:nth-of-type(odd)>div{order:2}
.og figure{display:flex;align-items:center;justify-content:center;flex-direction:column;background:#f8e3ce;color:#833b21;font:32px Georgia}
.og figure span{display:flex;justify-content:space-between;width:80%;padding:12px 0;border-bottom:1px solid #833b2130;font:600 21px Guide,Arial}
.og figure strong{font:normal clamp(46px,5vw,76px) Georgia;letter-spacing:-.05em}
.og .end{background:#23463a;color:white;padding:32px;border-radius:22px}
.og .end .cta{margin:0;background:#fffaf2;color:#23463a}
.og footer{margin-top:36px;font-size:14px}
@media(max-width:740px){
.og section{grid-template-columns:100%;gap:24px;padding:32px 0}
.og section:nth-of-type(odd)>div{order:0}

.og .end,.og footer{flex-direction:column;align-items:start}
.og figure span{font-size:17px}
.og .cta{width:100%}

}
.og .heroGuide{position:relative;isolation:isolate;overflow:hidden;border-radius:24px;margin:18px 0;background:#211a15;color:#fffaf2;padding:5%}
.og .heroGuide img,.og .heroGuide:before{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;object-position:right center;z-index:-2;border-radius:0}
.og .heroGuide:before{content:"";z-index:-1;background:linear-gradient(90deg,#160e0aee,#271407ad 37%,transparent 78%)}
.og .heroGuide .tag{color:#ffe1bc;text-shadow:0 1px 4px #24150a}
.og .heroGuide h1{font:700 clamp(64px,8.6vw,114px)/.91 Guide,Arial;letter-spacing:-.065em;margin:22px 0 28px}
.og .heroGuide h1 span{color:#ffb07c;font:italic 1.06em/.93 Georgia;letter-spacing:-.065em}
.og .heroGuide p{color:inherit;max-width:32ch}
.og .heroGuide .cta{background:#ffbd8f;color:#2e1b10}
.og .heroGuide .cta:hover{background:white}
@media(max-width:740px){
.og .heroGuide{margin:12px 0;padding:49vw 6% 24px}
.og .heroGuide img{height:69vw;object-position:right top}
.og .heroGuide:before{background:linear-gradient(transparent 26%,#211a15 68vw);height:70vw}
.og .heroGuide h1{font-size:14.5vw;margin:14px 0 20px}
.og .heroGuide p{font-size:16px}
.og .heroGuide .cta{margin-top:18px}
}
</style></head>
<body <?php body_class('og'); ?>><?php wp_body_open(); ?>
<header class="site-header guide-header">
<nav class="wrap" aria-label="Pack guide">
<a class="logo" href="<?php echo esc_url(home_url('/')); ?>" aria-label="OZKAMAGRA home"><span class="logo-mark">OZKAMAGRA</span><span class="logo-sub">Harder, Longer, Faster.</span></a>
<a class="guide-shop" href="<?php echo $shop; ?>">View products
<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 13 13 3M4 3h9v9"/></svg>
</a>
</nav>
</header>
<div class="wrap">
<main id="content">
<div class="heroGuide"><div><div class="tag">What do you want?</div>
<h1>Harder.<br>Stronger.<br><span>Longer.</span></h1>
<p>What’s in one small sachet? Get to know oral jelly before you choose a pack.</p>
<a class="cta" href="#question-1">Explore the sachet ↓</a></div>
<img src="<?php echo $asset; ?>images/guide-couple.jpg" alt="A couple sharing a laugh" fetchpriority="high"></div>
<?php foreach ($steps as $i => [$heading,$copy,$visual]) : ?>
<section id="question-<?php echo $i+1; ?>"><div><div class="tag">0<?php echo $i+1; ?> / 05</div>
<h2><?php echo esc_html($heading); ?></h2><p><?php echo esc_html($copy); ?></p></div>
<?php if ($visual === 'count') : ?>
<figure><span>1 box <b>7 sachets</b></span><span>2 boxes <b>14 sachets</b></span><span>3 + 1 free <b>28 sachets</b></span></figure>
<?php elseif ($visual === 'price') : ?>
<figure><small>A$210 ÷ 4</small><strong>A$52.50</strong><small>per box</small></figure>
<?php else : ?><img loading="lazy" alt="" src="<?php echo $asset . 'images/' . esc_attr($visual); ?>" />
<?php endif; ?></section>
<?php endforeach; ?>
<div class="end"><h2>Compare current prices</h2><a class="cta" href="<?php echo $shop; ?>">View pack options →</a></div>
</main><footer><p>For adults only. Speak with a doctor or pharmacist about suitability before use.</p><a href="<?php echo esc_url(home_url('/contact/')); ?>">Contact OZKAMAGRA ↗</a></footer>
</div><?php wp_footer(); ?></body></html>
