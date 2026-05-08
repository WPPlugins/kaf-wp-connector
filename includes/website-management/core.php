<?php
/**
 * KAF WP Connector — Website Management: WP Çekirdek
 * Roadmap: MD-Files/kaf-wp-connector-v2.md §3
 *
 * Core info / core update / translation update / DB upgrade.
 * WP Core API: get_bloginfo, Core_Upgrader, Language_Pack_Upgrader, wp_upgrade.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Core {
    private $main;

    public function __construct($main) {
        $this->main = $main;
    }

    private function ensure_includes() {
        if (!class_exists('Core_Upgrader')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/misc.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        }
        if (!function_exists('get_core_updates')) {
            require_once ABSPATH . 'wp-admin/includes/update.php';
        }
    }

    public function get_info(WP_REST_Request $request) {
        $this->ensure_includes();

        $current = get_bloginfo('version');
        wp_version_check(array(), true); // taze update bilgisi
        $updates = get_core_updates();
        $available = null;
        if (is_array($updates) && !empty($updates)) {
            $first = $updates[0];
            if (isset($first->response) && $first->response === 'upgrade') {
                $available = array(
                    'version' => $first->version ?? null,
                    'php_version' => $first->php_version ?? null,
                    'mysql_version' => $first->mysql_version ?? null,
                    'partial_version' => $first->partial_version ?? null,
                    'package' => $first->package ?? null,
                );
            }
        }

        // DB upgrade gerekiyor mu? wp_get_db_schema değişti mi check
        $db_upgrade_needed = false;
        if (function_exists('get_option')) {
            $db_version_option = (int) get_option('db_version');
            $db_version_current = isset($GLOBALS['wp_db_version']) ? (int) $GLOBALS['wp_db_version'] : 0;
            $db_upgrade_needed = ($db_version_option > 0 && $db_version_current > 0 && $db_version_option < $db_version_current);
        }

        // Çeviri update'leri
        $translation_updates = wp_get_translation_updates();
        $translations_pending = is_array($translation_updates) ? count($translation_updates) : 0;

        return new WP_REST_Response(array(
            'wordpress' => array(
                'current_version' => $current,
                'available_update' => $available,
                'php_version' => PHP_VERSION,
                'mysql_version' => $this->get_mysql_version(),
                'site_url' => get_site_url(),
                'multisite' => is_multisite(),
            ),
            'db' => array(
                'option_db_version' => (int) get_option('db_version'),
                'core_db_version' => $GLOBALS['wp_db_version'] ?? null,
                'upgrade_needed' => $db_upgrade_needed,
            ),
            'translations' => array(
                'pending_count' => $translations_pending,
                'pending' => array_map(function($t) {
                    return array(
                        'type' => $t->type,
                        'slug' => $t->slug,
                        'language' => $t->language,
                        'version' => $t->version,
                    );
                }, is_array($translation_updates) ? $translation_updates : array())
            ),
            'auto_updates' => array(
                'core_major' => (bool) get_site_option('auto_update_core_major', true),
                'core_minor' => (bool) get_site_option('auto_update_core_minor', true),
            )
        ), 200);
    }

    public function update_core(WP_REST_Request $request) {
        $this->ensure_includes();

        wp_version_check(array(), true);
        $updates = get_core_updates();
        if (empty($updates) || $updates[0]->response !== 'upgrade') {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => 'no_update_available',
                'detail' => 'WordPress zaten güncel.'
            ), 409);
        }

        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Core_Upgrader($skin);
        $result = $upgrader->upgrade($updates[0]);
        if (is_wp_error($result) || $result === false) {
            $err = is_wp_error($result) ? $result->get_error_message() : implode('; ', $skin->get_errors()->get_error_messages() ?: array('upgrade_failed'));
            return new WP_REST_Response(array('error' => 'core_upgrade_failed', 'detail' => $err), 500);
        }
        return new WP_REST_Response(array(
            'previous_version' => null,
            'new_version' => $updates[0]->version ?? null,
            'note' => 'Sayfa yenilenince güncel sürüm aktif olur.'
        ), 200);
    }

    public function update_translations(WP_REST_Request $request) {
        $this->ensure_includes();

        $translation_updates = wp_get_translation_updates();
        if (empty($translation_updates)) {
            return new WP_REST_Response(array(
                'success' => true,
                'updated' => 0,
                'note' => 'Çeviri güncellemesi yok.'
            ), 200);
        }

        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Language_Pack_Upgrader($skin);
        $result = $upgrader->bulk_upgrade($translation_updates);
        if (is_wp_error($result)) {
            return new WP_REST_Response(array('error' => 'translation_upgrade_failed', 'detail' => $result->get_error_message()), 500);
        }
        $success_count = 0;
        $fail = array();
        if (is_array($result)) {
            foreach ($result as $i => $r) {
                if ($r === true || (is_array($r) && empty($r['error']))) $success_count++;
                else $fail[] = $translation_updates[$i]->slug ?? $i;
            }
        }
        return new WP_REST_Response(array(
            'requested' => count($translation_updates),
            'updated' => $success_count,
            'failed' => $fail
        ), 200);
    }

    public function db_upgrade(WP_REST_Request $request) {
        if (!function_exists('wp_upgrade')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        $before_db = (int) get_option('db_version');
        wp_upgrade();
        $after_db = (int) get_option('db_version');
        return new WP_REST_Response(array(
            'previous_db_version' => $before_db,
            'new_db_version' => $after_db,
            'changed' => $before_db !== $after_db
        ), 200);
    }

    private function get_mysql_version() {
        global $wpdb;
        if (!$wpdb) return null;
        try {
            $row = $wpdb->get_row("SELECT VERSION() AS v", ARRAY_A);
            return $row['v'] ?? null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
