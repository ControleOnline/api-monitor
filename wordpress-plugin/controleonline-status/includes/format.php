<?php
defined('ABSPATH') || exit;

/** Translated label per status key sent by the API. */
function co_status_labels()
{
    return [
        'ok' => __('Operational', 'controleonline-status'),
        'degradado' => __('Degraded performance', 'controleonline-status'),
        'fora' => __('Down', 'controleonline-status'),
        'desconhecido' => __('No information', 'controleonline-status'),
    ];
}

/** Headline of the overall status card. */
function co_status_headlines()
{
    return [
        'ok' => __('All services are running normally', 'controleonline-status'),
        'degradado' => __('Some services are unstable', 'controleonline-status'),
        'fora' => __('Some services are down', 'controleonline-status'),
        'desconhecido' => __('No information about the services right now', 'controleonline-status'),
    ];
}

function co_status_key($status)
{
    return isset(co_status_labels()[$status]) ? $status : 'desconhecido';
}

function co_status_date($iso)
{
    /* translators: date format, see https://www.php.net/manual/datetime.format.php */
    return esc_html(wp_date(__('m/d/Y', 'controleonline-status'), strtotime($iso)));
}

function co_status_hour($iso)
{
    /* translators: time format, see https://www.php.net/manual/datetime.format.php */
    return esc_html(wp_date(__('H:i', 'controleonline-status'), strtotime($iso)));
}

/** Status text with a shape marker (circle/triangle/square), so color is never the only signal. */
function co_status_badge($status)
{
    return sprintf(
        '<span class="co-status__state co-status--%1$s"><span class="co-status__shape" aria-hidden="true"></span>%2$s</span>',
        esc_attr($status),
        esc_html(co_status_labels()[$status])
    );
}

function co_status_uptime(array $service)
{
    if (null === ($service['uptime_percent'] ?? null)) {
        return esc_html__('No measurement', 'controleonline-status');
    }

    return sprintf(
        /* translators: 1: uptime percentage, 2: number of days measured */
        esc_html__('%1$s%% in the last %2$d days', 'controleonline-status'),
        esc_html(number_format_i18n($service['uptime_percent'], 2)),
        (int) $service['uptime_days']
    );
}
