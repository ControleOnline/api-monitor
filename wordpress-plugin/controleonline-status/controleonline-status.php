<?php
/**
 * Plugin Name: Controle Online Status
 * Description: Status/SLA page of the Controle Online services: shortcode [controleonline_status] and a /status page.
 * Version: 1.2.0
 * Requires PHP: 7.4
 * Text Domain: controleonline-status
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;

const CO_STATUS_TEMPLATE = 'controleonline-status-template.php';
const CO_STATUS_VERSION = '1.2.0';

require_once __DIR__ . '/includes/document.php';
require_once __DIR__ . '/includes/format.php';
require_once __DIR__ . '/includes/parts.php';
require_once __DIR__ . '/includes/render.php';
require_once __DIR__ . '/includes/settings.php';

add_action('init', function () {
    load_plugin_textdomain('controleonline-status', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// Colors live in the stylesheet as theme tokens (light and dark); no inline color in the markup.
add_action('wp_enqueue_scripts', function () {
    wp_register_style('controleonline-status', plugins_url('assets/controleonline-status.css', __FILE__), [], CO_STATUS_VERSION);
});

add_shortcode('controleonline_status', 'co_status_render');

add_filter('theme_page_templates', function ($templates) {
    $templates[CO_STATUS_TEMPLATE] = __('Controle Online Status', 'controleonline-status');

    return $templates;
});

add_filter('template_include', function ($template) {
    return is_page() && CO_STATUS_TEMPLATE === get_page_template_slug() ? __DIR__ . '/' . CO_STATUS_TEMPLATE : $template;
});

/** Creates the /status page on activation when the site has none. */
register_activation_hook(__FILE__, function () {
    if (!get_page_by_path('status')) {
        wp_insert_post([
            'post_type' => 'page',
            'post_status' => 'publish',
            'post_name' => 'status',
            'post_title' => __('Service status', 'controleonline-status'),
            'post_content' => '[controleonline_status]',
            'page_template' => '',
            'meta_input' => ['_wp_page_template' => CO_STATUS_TEMPLATE],
        ]);
    }
});
