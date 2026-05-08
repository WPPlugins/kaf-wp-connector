<?php
/**
 * KAF WP Connector — Website Management: Stub Helper
 * Faz B/C/D dosyaları gerçek implementasyon gelene kadar bu helper'ı çağırarak
 * 501 NOT_IMPLEMENTED_IN_THIS_VERSION döner. Plugin v1.5.0+ ile gerçek dolar.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Stub {
    public static function not_implemented($faz = 'B', $next_version = '1.5.0') {
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $data = get_plugin_data(plugin_dir_path(__FILE__) . '../../KAF_Connector.php', false, false);
        $version = isset($data['Version']) ? $data['Version'] : null;

        return new WP_REST_Response(array(
            'success' => false,
            'error' => 'Bu özellik plugin v' . $next_version . ' ile aktif olacak.',
            'code' => 'NOT_IMPLEMENTED_IN_THIS_VERSION',
            'faz' => $faz,
            'plugin_version' => $version
        ), 501);
    }
}
