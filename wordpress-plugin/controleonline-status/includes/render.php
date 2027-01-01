<?php
defined('ABSPATH') || exit;

function co_status_error()
{
    return '<div class="co-status"><div class="co-status__card co-status__error" role="alert">'
        . '<span class="co-status__icon" aria-hidden="true">?</span>'
        . '<p class="co-status__headline">' . esc_html__('Unable to check the status right now.', 'controleonline-status') . '</p>'
        . '<p class="co-status__detail">' . esc_html__('Please try again in a few minutes.', 'controleonline-status') . '</p>'
        . '<a class="co-status__retry" href="' . esc_url(add_query_arg([])) . '">' . esc_html__('Try again', 'controleonline-status') . '</a>'
        . '</div></div>';
}

function co_status_render()
{
    wp_enqueue_style('controleonline-status');
    $document = co_status_document();
    if (!is_array($document)) {
        return co_status_error();
    }
    $services = $document['services'];
    $generated = $document['generated_at'] ?? null;
    $html = '<div class="co-status">';
    if (!empty($document['stale']) && $generated) {
        $html .= co_status_stale_notice($generated);
    }
    if ($services) {
        $html .= co_status_summary(co_status_key($document['status'] ?? null), $services);
    }
    $html .= co_status_services($services);
    $html .= '<h2 class="co-status__title">' . esc_html__('Recent incidents', 'controleonline-status') . '</h2>';
    $html .= co_status_incidents($document['incidents']);
    if ($generated) {
        $html .= '<p class="co-status__reading">' . sprintf(
            /* translators: 1: date, 2: time of the reading */
            esc_html__('Updated on %1$s at %2$s', 'controleonline-status'),
            co_status_date($generated),
            co_status_hour($generated)
        ) . '</p>';
    }

    return $html . '</div>';
}
