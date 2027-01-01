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

function co_status_time($iso)
{
    /* translators: date and time format of the readings, see https://www.php.net/manual/datetime.format.php */
    return $iso ? esc_html(wp_date(__('m/d/Y H:i', 'controleonline-status'), strtotime($iso))) : '-';
}

function co_status_key($status, array $labels)
{
    return isset($labels[$status]) ? $status : 'desconhecido';
}

function co_status_render()
{
    wp_enqueue_style('controleonline-status');
    $labels = co_status_labels();
    $document = co_status_document();
    if (!is_array($document)) {
        return '<p class="co-status co-status--empty">' . esc_html__('Unable to check the status right now.', 'controleonline-status') . '</p>';
    }
    $status = co_status_key($document['status'] ?? null, $labels);
    $html = '<div class="co-status">';
    $html .= sprintf('<p class="co-status__summary co-status--%s"><strong>%s</strong></p>', esc_attr($status), esc_html($labels[$status]));
    $html .= '<table class="co-status__table"><thead><tr>';
    $html .= '<th>' . esc_html__('Service', 'controleonline-status') . '</th>';
    $html .= '<th>' . esc_html__('Status', 'controleonline-status') . '</th>';
    $html .= '<th>' . esc_html__('Uptime', 'controleonline-status') . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($document['services'] as $service) {
        $state = co_status_key($service['status'] ?? null, $labels);
        $uptime = null === $service['uptime_percent'] ? '-' : sprintf(
            /* translators: 1: uptime percentage, 2: number of days measured */
            __('%1$s%% (%2$d d)', 'controleonline-status'),
            number_format_i18n($service['uptime_percent'], 2),
            (int) $service['uptime_days']
        );
        $html .= sprintf('<tr><td>%s</td><td class="co-status--%s">%s</td><td>%s</td></tr>', esc_html($service['name']), esc_attr($state), esc_html($labels[$state]), esc_html($uptime));
    }
    $html .= '</tbody></table>';
    $html .= '<h3 class="co-status__title">' . esc_html__('Recent incidents', 'controleonline-status') . '</h3>';
    $html .= co_status_incidents($document['incidents']);
    $reading = sprintf(
        /* translators: %s: date and time of the last reading */
        esc_html__('Last reading: %s', 'controleonline-status'),
        co_status_time($document['generated_at'] ?? null)
    );
    if (!empty($document['stale'])) {
        $reading .= ' ' . esc_html__('(outdated)', 'controleonline-status');
    }

    return $html . '<p class="co-status__reading"><small>' . $reading . '</small></p></div>';
}

function co_status_incidents(array $incidents)
{
    if (!$incidents) {
        return '<p>' . esc_html__('No incidents recorded.', 'controleonline-status') . '</p>';
    }
    $html = '<ul class="co-status__incidents">';
    foreach ($incidents as $incident) {
        $minutes = max(1, (int) round($incident['duration_seconds'] / 60));
        $html .= '<li>' . ($incident['ended_at'] ? sprintf(
            /* translators: 1: service name, 2: start time, 3: end time, 4: duration in minutes */
            esc_html__('%1$s: %2$s until %3$s (%4$d min)', 'controleonline-status'),
            esc_html($incident['service']),
            co_status_time($incident['started_at']),
            co_status_time($incident['ended_at']),
            $minutes
        ) : sprintf(
            /* translators: 1: service name, 2: start time, 3: duration so far in minutes */
            esc_html__('%1$s: since %2$s, ongoing (%3$d min)', 'controleonline-status'),
            esc_html($incident['service']),
            co_status_time($incident['started_at']),
            $minutes
        )) . '</li>';
    }

    return $html . '</ul>';
}
