<?php
defined('ABSPATH') || exit;

/**
 * Public status document, read from OUR API (never from the monitor directly: app-community#2056,
 * "screen -> our API -> monitor"). The source URL is a site setting; without it nothing is fetched.
 * Cached for 60 s; the last good reading is shown, flagged stale, when the source is unreachable.
 */
function co_status_document()
{
    $cached = get_transient('co_status');
    if (false !== $cached) {
        return $cached;
    }
    $source = apply_filters('co_status_source', co_status_source());
    $document = null;
    if ($source) {
        $response = wp_safe_remote_get($source, ['timeout' => 5]);
        if (!is_wp_error($response) && 200 === wp_remote_retrieve_response_code($response)) {
            $document = json_decode(wp_remote_retrieve_body($response), true);
        }
    }
    if (is_array($document) && isset($document['services'], $document['incidents'])) {
        update_option('co_status_last', $document, false);
    } else {
        $document = get_option('co_status_last', null);
        if (is_array($document)) {
            $document['stale'] = true;
        }
    }
    set_transient('co_status', $document, 60);

    return $document;
}
