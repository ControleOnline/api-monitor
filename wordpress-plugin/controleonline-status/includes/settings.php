<?php
defined('ABSPATH') || exit;

/** URL of the public status endpoint of our API (Settings > General). Empty = not configured. */
function co_status_source()
{
    return (string) get_option('co_status_source', '');
}

add_action('admin_init', function () {
    register_setting('general', 'co_status_source', ['type' => 'string', 'sanitize_callback' => function ($value) {
        delete_transient('co_status');

        return esc_url_raw(trim((string) $value), ['https']);
    }]);
    add_settings_field('co_status_source', __('Status page source', 'controleonline-status'), function () {
        printf('<input type="url" class="regular-text" name="co_status_source" value="%s" placeholder="https://">', esc_attr(co_status_source()));
        echo '<p class="description">' . esc_html__('Public status endpoint of the Controle Online API.', 'controleonline-status') . '</p>';
    }, 'general');
});
