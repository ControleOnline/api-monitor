<?php
defined('ABSPATH') || exit;

get_header();
echo '<main class="site-main co-status-page">';
while (have_posts()) {
    the_post();
    the_title('<h1>', '</h1>');
    // The page content holds the shortcode; render it even when the content was emptied.
    echo has_shortcode(get_the_content(), 'controleonline_status') ? apply_filters('the_content', get_the_content()) : co_status_render();
}
echo '</main>';
get_footer();
