<?php
// wp-plugins/kaf-wp-connector/includes/health.php
// FAZ 2.7 — §8.4 Health Endpoint.
// GET /wp-json/kaf/v1/seo-repair/health
//   {
//     "success": true,
//     "plugin_version": "1.2.0",
//     "wordpress_version": "...",
//     "features": {
//       "apply_batch": true,
//       "crawler_bypass_token_configured": true,
//       "parse_time_filters": {"defer_scripts": true, "preload_css": false, "mixed_content_swap": true},
//       "indexation_rules_count": 3,
//       "link_rel_policy_active": true,
//       "hreflang_map_pages": 5,
//       "lang_code": "tr-TR",
//       "image_attrs_active": false,
//       "redirect_rules_active": false
//     },
//     "last_batch": { "batchId": "...", "at": "2026-04-23T22:00:00Z", "categories_applied": 5 }
//   }
//
// Son batch bilgisi plugin option'da saklanır (`kaf_last_batch_meta`) —
// apply-batch her çağrıda günceller (FAZ 2.7 eklemesi).

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Health {
    private $main;
    public $last_batch_option = 'kaf_last_batch_meta';

    public function __construct($main) {
        $this->main = $main;
    }

    public function get_health($request) {
        // Plugin header'dan dinamik version — FAZ 2.1'deki hardcoded 1.0.0 bug'ı düzeltildi
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugin_file = plugin_dir_path(__FILE__) . '../KAF_Connector.php';
        $plugin_data = file_exists($plugin_file) ? get_plugin_data($plugin_file, false, false) : array();

        $parse_cfg = json_decode(get_option('kaf_parse_time_config', ''), true) ?: array();
        $index_cfg = json_decode(get_option('kaf_indexation_rules', ''), true) ?: array();
        $link_rel = json_decode(get_option('kaf_link_rel_policy', ''), true) ?: null;
        $hreflang_map = json_decode(get_option('kaf_hreflang_map', ''), true) ?: null;
        $image_attrs = json_decode(get_option('kaf_image_attrs', ''), true) ?: null;
        $redirect = json_decode(get_option('kaf_redirect_rules', ''), true) ?: null;

        $last_batch_raw = get_option($this->last_batch_option, '');
        $last_batch = !empty($last_batch_raw) ? (json_decode($last_batch_raw, true) ?: null) : null;

        // SSoT: panel sync'inden gelen kaf_repair_state. class_exists yanlıştı —
        // KAF_SEO_Repair_Apply plugin boot'unda her zaman load ediliyor (admin.php fix ile aynı).
        $repair_state_raw = get_option('kaf_repair_state', '');
        $repair_state = !empty($repair_state_raw) ? (json_decode($repair_state_raw, true) ?: null) : null;

        return new WP_REST_Response(array(
            'success' => true,
            'plugin_version' => $plugin_data['Version'] ?? 'unknown',
            'wordpress_version' => get_bloginfo('version'),
            'features' => array(
                'apply_batch' => !empty($repair_state['enabled']),
                'crawler_bypass_token_configured' => !empty(get_option('kaf_project_token')),
                'parse_time_filters' => array(
                    'defer_scripts' => !empty($parse_cfg['defer_scripts']),
                    'preload_non_critical_css' => !empty($parse_cfg['preload_non_critical_css']),
                    'mixed_content_swap' => !empty($parse_cfg['mixed_content_swap']),
                ),
                'indexation_rules_count' => isset($index_cfg['rules']) ? count($index_cfg['rules']) : 0,
                'link_rel_policy_active' => $link_rel !== null,
                'hreflang_map_pages' => (function ($m) {
                    // FAZ 2.8 E2E fix: hem {map:[...]} hem {pages:[...]} şemasını destekle (bug #6)
                    if (!is_array($m)) return 0;
                    if (isset($m['map']) && is_array($m['map'])) return count($m['map']);
                    if (isset($m['pages']) && is_array($m['pages'])) return count($m['pages']);
                    return 0;
                })($hreflang_map),
                'lang_code' => get_option('kaf_lang_code', ''),
                'image_attrs_active' => $image_attrs !== null,
                'redirect_rules_active' => $redirect !== null,
            ),
            'last_batch' => $last_batch,
        ), 200);
    }

    // apply-batch'ten çağrılır — son batch meta'sını kaydet
    public static function record_batch($batchId, $results) {
        $categories_applied = 0;
        $total_errors = 0;
        if (is_array($results)) {
            foreach ($results as $cat => $stats) {
                if (!empty($stats['applied']) && $stats['applied'] > 0) $categories_applied++;
                if (!empty($stats['errors']) && is_array($stats['errors'])) $total_errors += count($stats['errors']);
            }
        }
        update_option('kaf_last_batch_meta', wp_json_encode(array(
            'batchId' => $batchId,
            'at' => gmdate('c'),
            'categories_applied' => $categories_applied,
            'total_errors' => $total_errors,
        )));
    }
}
