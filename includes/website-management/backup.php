<?php
/**
 * KAF WP Connector — Website Management: Yedekleme (UpdraftPlus)
 * Roadmap: MD-Files/kaf-wp-connector-v2.md §5
 *
 * UpdraftPlus eklentisini KAF panelden tetikleme + yedek geçmişi okuma.
 *
 * Tasarım kararı: UpdraftPlus en yaygın yedekleme eklentisi (1M+ aktif kurulum). Plugin v1.4.0
 * ile sadece UpdraftPlus desteklenir; BackWPup / Duplicator / WPVivid gelecek minor sürümde
 * eklenir. Eğer UpdraftPlus kurulu/aktif değilse `BACKUP_PLUGIN_NOT_INSTALLED` döner — KAF UI'da
 * "Önce UpdraftPlus eklentisini /manage/plugins/install ile kur" yönlendirmesi gösterilir.
 *
 * Tetikleme: UpdraftPlus'ın kendi backup-now mekanizması (admin AJAX endpoint) yerine
 * doğrudan global $updraftplus->boot_backup() çağrılır. Bu UpdraftPlus 1.16+'da stabil.
 *
 * Status: UpdraftPlus_Backup_History::get_history() varsa o; yoksa option fallback.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Backup {
    private $main;

    /** Desteklenen backup eklentileri (slug → main file) */
    const SUPPORTED_PLUGINS = array(
        'updraftplus' => 'updraftplus/updraftplus.php',
    );

    public function __construct($main) {
        $this->main = $main;
    }

    /** UpdraftPlus aktif mi? + ana global'i hazır mı? */
    private function detect_updraftplus() {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $is_active = is_plugin_active(self::SUPPORTED_PLUGINS['updraftplus']);
        $version = null;
        if ($is_active && defined('UPDRAFTPLUS_VERSION')) {
            $version = UPDRAFTPLUS_VERSION;
        } elseif ($is_active) {
            $data = get_plugin_data(WP_PLUGIN_DIR . '/' . self::SUPPORTED_PLUGINS['updraftplus'], false, false);
            $version = $data['Version'] ?? null;
        }
        return array(
            'active' => $is_active,
            'version' => $version,
            'object_loaded' => isset($GLOBALS['updraftplus']) && is_object($GLOBALS['updraftplus']),
        );
    }

    public function get_status(WP_REST_Request $request) {
        $detect = $this->detect_updraftplus();
        if (!$detect['active']) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => 'UpdraftPlus eklentisi kurulu/aktif değil. Eklenti yönetiminden kur.',
                'code' => 'BACKUP_PLUGIN_NOT_INSTALLED',
                'supported_plugins' => array_keys(self::SUPPORTED_PLUGINS),
                'detect' => $detect,
            ), 409);
        }

        $history = $this->get_backup_history();
        $running = $this->detect_running_backup();
        $schedules = array(
            'files'    => wp_get_schedule('updraft_backup'),
            'database' => wp_get_schedule('updraft_backup_database'),
        );
        $next = array(
            'files'    => wp_next_scheduled('updraft_backup') ?: null,
            'database' => wp_next_scheduled('updraft_backup_database') ?: null,
        );

        return new WP_REST_Response(array(
            'plugin' => 'updraftplus',
            'plugin_version' => $detect['version'],
            'is_running' => $running,
            'last_backup' => $this->summarize_last($history),
            'history_count' => is_array($history) ? count($history) : 0,
            'schedule' => $schedules,
            'next_run' => $next,
            'storage_destinations' => $this->get_active_destinations(),
        ), 200);
    }

    public function trigger(WP_REST_Request $request) {
        $detect = $this->detect_updraftplus();
        if (!$detect['active']) {
            return new WP_REST_Response(array(
                'error' => 'UpdraftPlus aktif değil.',
                'code' => 'BACKUP_PLUGIN_NOT_INSTALLED'
            ), 409);
        }

        $body = $request->get_json_params() ?: $request->get_params();
        $only_files = !empty($body['only_files']);
        $only_db = !empty($body['only_db']);
        $cloud = !empty($body['cloud']); // true → upload to remote storage

        // Default: hem files hem db, cloud sürümüne göre yükleme.
        $do_files = $only_files || (!$only_files && !$only_db);
        $do_db    = $only_db || (!$only_files && !$only_db);

        if (!isset($GLOBALS['updraftplus']) || !is_object($GLOBALS['updraftplus'])) {
            // Force-load UpdraftPlus class — bazı admin-only init flow'lar REST context'de eksik kalır
            $loader = WP_PLUGIN_DIR . '/' . self::SUPPORTED_PLUGINS['updraftplus'];
            if (file_exists($loader)) {
                require_once $loader;
            }
        }
        $up = $GLOBALS['updraftplus'] ?? null;
        if (!$up || !method_exists($up, 'boot_backup')) {
            return new WP_REST_Response(array(
                'error' => 'updraftplus_object_unavailable',
                'detail' => 'UpdraftPlus global yüklenemedi (REST context).',
            ), 502);
        }

        // boot_backup($backup_files, $backup_database, $remote_clean=null, $debug=false, $skip_pending=true)
        $started = $up->boot_backup($do_files, $do_db, $cloud ? null : false);

        if ($started === false) {
            return new WP_REST_Response(array(
                'error' => 'boot_backup_returned_false',
                'detail' => 'UpdraftPlus zaten çalışan bir job buldu veya başlatamadı.'
            ), 409);
        }
        return new WP_REST_Response(array(
            'started' => true,
            'files' => $do_files,
            'database' => $do_db,
            'cloud_upload' => $cloud,
            'note' => 'UpdraftPlus backup arka planda çalışıyor; ilerleme durumu için /backup/status sorgula.'
        ), 202);
    }

    /** ── Internal helpers ──────────────────────────────────────────── */

    private function get_backup_history() {
        if (class_exists('UpdraftPlus_Backup_History')) {
            try {
                return UpdraftPlus_Backup_History::get_history();
            } catch (Throwable $e) {
                // fall through to option
            }
        }
        // Fallback: option doğrudan
        $h = get_option('updraft_backup_history', array());
        return is_array($h) ? $h : array();
    }

    private function summarize_last($history) {
        if (empty($history) || !is_array($history)) return null;
        // history key'leri timestamp; en yeni
        krsort($history);
        $first_key = array_key_first($history);
        $entry = $history[$first_key] ?? null;
        if (!is_array($entry)) return null;
        $timestamp = is_int($first_key) ? $first_key : intval($first_key);
        return array(
            'timestamp' => $timestamp,
            'date' => $timestamp ? gmdate('c', $timestamp) : null,
            'nonce' => $entry['nonce'] ?? null,
            'has_db' => !empty($entry['db']),
            'has_files' => !empty(array_intersect_key($entry, array_flip(array('plugins','themes','uploads','others')))),
            'service' => $entry['service'] ?? null,
        );
    }

    private function detect_running_backup() {
        // UpdraftPlus running flag — option 'updraft_backup_running' varsa veya jobdata transient'inde
        $jobdata_keys = wp_cache_get('kaf_updraft_jobs') ?: array();
        if (!empty($jobdata_keys)) return true;
        $options = (array) get_option('updraft_jobdata_array', array());
        return !empty($options);
    }

    private function get_active_destinations() {
        // UpdraftPlus desteklediği remote storage seçenekleri 'updraft_service' option'unda
        $service = get_option('updraft_service', '');
        if (empty($service)) return array();
        if (is_string($service)) return array_filter(array_map('trim', explode(',', $service)));
        if (is_array($service))  return array_values($service);
        return array();
    }
}
