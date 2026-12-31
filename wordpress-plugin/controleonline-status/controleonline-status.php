<?php
/**
 * Plugin Name: Controle Online Status
 * Description: Status/SLA page of the Controle Online services: shortcode [controleonline_status] and a /status page.
 * Version: 1.0.0
 * Requires PHP: 7.4
 */

defined('ABSPATH') || exit;

const CO_STATUS_SOURCE = 'https://c3po.controleonline.com/monitor/status/page';
const CO_STATUS_TEMPLATE = 'controleonline-status-template.php';

/** Document of the monitor, cached for 60 s; the last good reading is shown when the monitor is unreachable. */
function co_status_document()
{
    $cached = get_transient('co_status');
    if (false !== $cached) {
        return $cached;
    }
    $response = wp_remote_get(apply_filters('co_status_source', CO_STATUS_SOURCE), ['timeout' => 5]);
    $document = null;
    if (!is_wp_error($response) && 200 === wp_remote_retrieve_response_code($response)) {
        $document = json_decode(wp_remote_retrieve_body($response), true);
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

function co_status_time($iso)
{
    return $iso ? esc_html(wp_date('d/m/Y H:i', strtotime($iso))) : '-';
}

function co_status_render()
{
    $labels = ['ok' => 'Operacional', 'degradado' => 'Desempenho reduzido', 'fora' => 'Fora do ar', 'desconhecido' => 'Sem informação'];
    $document = co_status_document();
    if (!is_array($document)) {
        return '<p class="co-status">Não foi possível consultar a situação agora.</p>';
    }
    $html = '<div class="co-status"><style>.co-status table{width:100%}.co-status .co-ok{color:#1a7f37}.co-status .co-degradado{color:#9a6700}.co-status .co-fora{color:#cf222e}</style>';
    $status = isset($labels[$document['status']]) ? $document['status'] : 'desconhecido';
    $html .= sprintf('<p class="co-%s"><strong>%s</strong></p>', esc_attr($status), esc_html($labels[$status]));
    $html .= '<table><thead><tr><th>Serviço</th><th>Situação</th><th>Disponibilidade</th></tr></thead><tbody>';
    foreach ($document['services'] as $service) {
        $state = isset($labels[$service['status']]) ? $service['status'] : 'desconhecido';
        $uptime = null === $service['uptime_percent'] ? '-' : number_format_i18n($service['uptime_percent'], 2) . '% (' . (int) $service['uptime_days'] . ' d)';
        $html .= sprintf('<tr><td>%s</td><td class="co-%s">%s</td><td>%s</td></tr>', esc_html($service['name']), esc_attr($state), esc_html($labels[$state]), esc_html($uptime));
    }
    $html .= '</tbody></table><h3>Ocorrências recentes</h3>';
    if (!$document['incidents']) {
        $html .= '<p>Nenhuma ocorrência registrada.</p>';
    } else {
        $html .= '<ul>';
        foreach ($document['incidents'] as $incident) {
            $end = $incident['ended_at'] ? co_status_time($incident['ended_at']) : 'em andamento';
            $html .= sprintf('<li>%s: %s até %s (%d min)</li>', esc_html($incident['service']), co_status_time($incident['started_at']), $end, max(1, (int) round($incident['duration_seconds'] / 60)));
        }
        $html .= '</ul>';
    }
    $html .= '<p><small>Última leitura: ' . co_status_time($document['generated_at']) . ($document['stale'] ? ' (desatualizada)' : '') . '</small></p></div>';

    return $html;
}
add_shortcode('controleonline_status', 'co_status_render');

add_filter('theme_page_templates', function ($templates) {
    $templates[CO_STATUS_TEMPLATE] = 'Controle Online Status';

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
            'post_title' => 'Status dos serviços',
            'post_content' => '[controleonline_status]',
            'page_template' => '',
            'meta_input' => ['_wp_page_template' => CO_STATUS_TEMPLATE],
        ]);
    }
});
