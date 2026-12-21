<?php
defined('ABSPATH') || exit;
get_template_part('template-parts/sk', 'footer');
if (oz_is_sk_page()) {
    get_template_part('template-parts/sk', 'age-gate');
}
wp_footer();
?>
</body>
</html>
