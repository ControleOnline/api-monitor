<?php
defined('ABSPATH') || exit;

function co_status_stale_notice($iso)
{
    return '<div class="co-status__notice" role="status"><span class="co-status__icon co-status__icon--alert" aria-hidden="true">!</span><p><strong>'
        . esc_html__('We could not update right now.', 'controleonline-status') . '</strong> '
        . sprintf(
            /* translators: 1: date, 2: time of the last reading */
            esc_html__('You are seeing the last reading, from %1$s at %2$s.', 'controleonline-status'),
            co_status_date($iso),
            co_status_hour($iso)
        ) . '</p></div>';
}

function co_status_summary($status, array $services)
{
    $total = count($services);
    $problems = count(array_filter($services, function ($service) {
        return 'ok' !== co_status_key($service['status'] ?? null);
    }));
    $detail = $problems
        /* translators: 1: services with problems, 2: total of services */
        ? sprintf(esc_html__('%1$d of %2$d services with problems', 'controleonline-status'), $problems, $total)
        /* translators: %d: total of services */
        : sprintf(esc_html__('All %d services operational', 'controleonline-status'), $total);

    return sprintf(
        '<div class="co-status__summary co-status--%1$s"><span class="co-status__shape co-status__shape--lg" aria-hidden="true"></span><div><p class="co-status__headline">%2$s</p><p class="co-status__detail">%3$s</p></div></div>',
        esc_attr($status),
        esc_html(co_status_headlines()[$status]),
        $detail
    );
}

function co_status_services(array $services)
{
    if (!$services) {
        return '<p class="co-status__card co-status__empty">' . esc_html__('No services available to check at the moment.', 'controleonline-status') . '</p>';
    }
    $html = '<ul class="co-status__card co-status__services">';
    foreach ($services as $service) {
        $html .= sprintf(
            '<li class="co-status__service"><span class="co-status__name">%s</span>%s<span class="co-status__uptime">%s</span></li>',
            esc_html($service['name']),
            co_status_badge(co_status_key($service['status'] ?? null)),
            co_status_uptime($service)
        );
    }

    return $html . '</ul>';
}

function co_status_incident_period(array $incident)
{
    $minutes = max(1, (int) round($incident['duration_seconds'] / 60));
    $start = $incident['started_at'];
    $end = $incident['ended_at'];
    if (!$end) {
        /* translators: 1: start date, 2: start time, 3: minutes so far */
        return sprintf(esc_html__('Since %1$s at %2$s · %3$d min so far', 'controleonline-status'), co_status_date($start), co_status_hour($start), $minutes);
    }
    if (co_status_date($start) === co_status_date($end)) {
        /* translators: 1: date, 2: start time, 3: end time, 4: duration in minutes */
        return sprintf(esc_html__('%1$s, from %2$s to %3$s · %4$d min', 'controleonline-status'), co_status_date($start), co_status_hour($start), co_status_hour($end), $minutes);
    }

    /* translators: 1: start date, 2: start time, 3: end date, 4: end time, 5: duration in minutes */
    return sprintf(esc_html__('From %1$s at %2$s to %3$s at %4$s · %5$d min', 'controleonline-status'), co_status_date($start), co_status_hour($start), co_status_date($end), co_status_hour($end), $minutes);
}

function co_status_incidents(array $incidents)
{
    if (!$incidents) {
        return '<p class="co-status__card co-status__empty">' . esc_html__('No incidents recorded.', 'controleonline-status') . '</p>';
    }
    $html = '<ul class="co-status__card co-status__incidents">';
    foreach ($incidents as $incident) {
        $open = empty($incident['ended_at']);
        $html .= sprintf(
            '<li><p><strong>%1$s</strong> <span class="co-status__tag co-status__tag--%2$s">%3$s</span></p><p class="co-status__period">%4$s</p></li>',
            esc_html($incident['service']),
            $open ? 'open' : 'closed',
            $open ? esc_html__('Ongoing', 'controleonline-status') : esc_html__('Resolved', 'controleonline-status'),
            co_status_incident_period($incident)
        );
    }

    return $html . '</ul>';
}
