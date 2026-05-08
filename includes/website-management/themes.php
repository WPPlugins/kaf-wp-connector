<?php
/**
 * KAF WP Connector — Website Management: Tema Yönetimi
 * Roadmap: MD-Files/kaf-wp-connector-v2.md §2
 *
 * Liste / aktif et / kur / sil / güncelle.
 * WP Core API: wp_get_themes, switch_theme, delete_theme, Theme_Upgrader.
 *
 * Aktif tema silinemez (delete_theme zaten engeller; biz açıkça error döneriz).
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Themes {
    private $main;

    public function __construct($main) {
        $this->main = $main;
    }

    private function ensure_includes() {
        if (!function_exists('delete_theme') || !function_exists('themes_api')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/theme.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        }
    }

    private function theme_to_array(WP_Theme $t, $active_stylesheet) {
        $update_info = $this->get_update_info_for($t->get_stylesheet());
        return array(
            'stylesheet'   => $t->get_stylesheet(),
            'template'     => $t->get_template(),
            'name'         => $t->display('Name', false, true),
            'version'      => $t->display('Version', false, true),
            'description'  => $t->display('Description', false, true),
            'author'       => $t->display('Author', false, true),
            'screenshot'   => $t->get_screenshot(),
            'theme_uri'    => $t->display('ThemeURI', false, true),
            'is_active'    => ($t->get_stylesheet() === $active_stylesheet),
            'is_block_theme' => method_exists($t, 'is_block_theme') ? $t->is_block_theme() : false,
            'parent'       => $t->parent() ? $t->parent()->get_stylesheet() : null,
            'update_available' => !empty($update_info),
            'new_version'  => $update_info['new_version'] ?? null,
        );
    }

    private function get_update_info_for($stylesheet) {
        $updates = get_site_transient('update_themes');
        if (empty($updates) || empty($updates->response)) return null;
        $entry = $updates->response[$stylesheet] ?? null;
        if (!$entry) return null;
        return array(
            'new_version' => $entry['new_version'] ?? null,
            'package'     => $entry['package'] ?? null,
        );
    }

    /** ── Endpoints ─────────────────────────────────────────────────── */

    public function list_themes(WP_REST_Request $request) {
        $this->ensure_includes();
        $themes = wp_get_themes();
        $active = get_stylesheet();
        $list = array();
        foreach ($themes as $stylesheet => $t) {
            $list[] = $this->theme_to_array($t, $active);
        }
        usort($list, function($a, $b) {
            if ($a['is_active'] !== $b['is_active']) return $a['is_active'] ? -1 : 1;
            return strcasecmp($a['name'], $b['name']);
        });
        return new WP_REST_Response(array(
            'themes' => $list,
            'active_stylesheet' => $active,
            'total' => count($list),
            'updates_available' => count(array_filter($list, fn($t) => $t['update_available']))
        ), 200);
    }

    public function activate_theme(WP_REST_Request $request) {
        $this->ensure_includes();
        $stylesheet = sanitize_text_field($request['slug']);
        $themes = wp_get_themes();
        if (!isset($themes[$stylesheet])) {
            return new WP_REST_Response(array('error' => 'theme_not_found'), 404);
        }
        if (!$themes[$stylesheet]->exists()) {
            return new WP_REST_Response(array('error' => 'theme_invalid'), 400);
        }
        switch_theme($stylesheet);
        return new WP_REST_Response(array('active_stylesheet' => get_stylesheet()), 200);
    }

    public function delete_theme(WP_REST_Request $request) {
        $this->ensure_includes();
        $stylesheet = sanitize_text_field($request['slug']);
        $themes = wp_get_themes();
        if (!isset($themes[$stylesheet])) {
            return new WP_REST_Response(array('error' => 'theme_not_found'), 404);
        }
        if ($stylesheet === get_stylesheet()) {
            return new WP_REST_Response(array('error' => 'cannot_delete_active_theme'), 400);
        }
        if ($stylesheet === get_template()) {
            return new WP_REST_Response(array('error' => 'cannot_delete_parent_of_active'), 400);
        }
        $res = delete_theme($stylesheet);
        if (is_wp_error($res) || $res === false) {
            $msg = is_wp_error($res) ? $res->get_error_message() : 'delete_returned_false';
            return new WP_REST_Response(array('error' => 'delete_failed', 'detail' => $msg), 500);
        }
        return new WP_REST_Response(array('deleted' => $stylesheet), 200);
    }

    public function install_theme(WP_REST_Request $request) {
        $this->ensure_includes();
        $body = $request->get_json_params() ?: $request->get_params();
        $source_type = $body['source'] ?? 'wp_org_slug';
        $activate = !empty($body['activate']);
        $package = null;

        if ($source_type === 'wp_org_slug') {
            $slug = sanitize_key($body['slug'] ?? '');
            if (!$slug) return new WP_REST_Response(array('error' => 'missing_slug'), 400);
            $api = themes_api('theme_information', array('slug' => $slug, 'fields' => array('sections' => false)));
            if (is_wp_error($api)) {
                return new WP_REST_Response(array('error' => 'wp_org_lookup_failed', 'detail' => $api->get_error_message()), 502);
            }
            $package = $api->download_link;
        } elseif ($source_type === 'zip_url') {
            $package = esc_url_raw($body['zip_url'] ?? '');
            if (!$package) return new WP_REST_Response(array('error' => 'missing_zip_url'), 400);
        } else {
            return new WP_REST_Response(array('error' => 'invalid_source'), 400);
        }

        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Theme_Upgrader($skin);
        $result = $upgrader->install($package);
        if (is_wp_error($result) || $result === false) {
            $err = is_wp_error($result) ? $result->get_error_message() : implode('; ', $skin->get_errors()->get_error_messages() ?: array('install_failed'));
            return new WP_REST_Response(array('error' => 'install_failed', 'detail' => $err), 500);
        }
        $stylesheet = $upgrader->result['destination_name'] ?? null;
        if ($activate && $stylesheet) {
            switch_theme($stylesheet);
        }
        return new WP_REST_Response(array(
            'installed_stylesheet' => $stylesheet,
            'is_active' => $stylesheet ? ($stylesheet === get_stylesheet()) : false
        ), 201);
    }

    public function update_theme(WP_REST_Request $request) {
        $this->ensure_includes();
        $stylesheet = sanitize_text_field($request['slug']);
        $themes = wp_get_themes();
        if (!isset($themes[$stylesheet])) {
            return new WP_REST_Response(array('error' => 'theme_not_found'), 404);
        }
        wp_update_themes();

        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Theme_Upgrader($skin);
        $result = $upgrader->upgrade($stylesheet);
        if (is_wp_error($result) || $result === false) {
            $err = is_wp_error($result) ? $result->get_error_message() : implode('; ', $skin->get_errors()->get_error_messages() ?: array('update_failed_or_no_update'));
            return new WP_REST_Response(array('error' => 'update_failed', 'detail' => $err), 500);
        }
        wp_clean_themes_cache();
        $themes = wp_get_themes();
        return new WP_REST_Response(array(
            'theme' => $stylesheet,
            'new_version' => $themes[$stylesheet]->display('Version', false, true)
        ), 200);
    }
}
