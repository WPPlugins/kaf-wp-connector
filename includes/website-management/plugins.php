<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Plugins {
    private $main;

    const LOCK_OPT = 'kaf_plugin_locks';

    const ABANDONED_DAYS = 730;

    public function __construct($main) {
        $this->main = $main;

        add_filter('pre_set_site_transient_update_plugins', array($this, 'filter_locked_from_updates'), 50);

        add_filter('auto_update_plugin', array($this, 'block_locked_auto_update'), 10, 2);
    }

    private function ensure_includes() {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (!class_exists('Plugin_Upgrader')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/misc.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
        }
    }

    private function get_locks() {
        $locks = get_option(self::LOCK_OPT, array());
        return is_array($locks) ? $locks : array();
    }

    private function set_locks($locks) {
        update_option(self::LOCK_OPT, $locks, false);
    }

    private function plugin_to_array($file, $data) {
        $auto_updates = (array) get_site_option('auto_update_plugins', array());
        $update_info = $this->get_update_info_for($file);
        $locks = $this->get_locks();
        return array(
            'file'         => $file,
            'slug'         => dirname($file) === '.' ? basename($file, '.php') : dirname($file),
            'name'         => isset($data['Name']) ? $data['Name'] : $file,
            'version'      => isset($data['Version']) ? $data['Version'] : '',
            'description'  => isset($data['Description']) ? $data['Description'] : '',
            'author'       => isset($data['Author']) ? wp_strip_all_tags($data['Author']) : '',
            'plugin_uri'   => isset($data['PluginURI']) ? $data['PluginURI'] : '',
            'is_active'    => is_plugin_active($file),
            'is_network'   => isset($data['Network']) && $data['Network'],
            'auto_update'  => in_array($file, $auto_updates, true),
            'lock'         => !empty($locks[$file]),
            'update_available' => !empty($update_info),
            'new_version'  => $update_info['new_version'] ?? null,
            'tested_up_to' => $update_info['tested'] ?? null,
        );
    }

    private function get_update_info_for($plugin_file) {
        $updates = get_site_transient('update_plugins');
        if (empty($updates) || empty($updates->response)) return null;
        $entry = $updates->response[$plugin_file] ?? null;
        if (!$entry) return null;
        return array(
            'new_version' => $entry->new_version ?? null,
            'tested'      => $entry->tested ?? null,
            'package'     => $entry->package ?? null,
        );
    }

    public function list_plugins(WP_REST_Request $request) {
        $this->ensure_includes();
        $all = get_plugins();
        $list = array();
        foreach ($all as $file => $data) {
            $list[] = $this->plugin_to_array($file, $data);
        }

        usort($list, function($a, $b) {
            if ($a['is_active'] !== $b['is_active']) return $a['is_active'] ? -1 : 1;
            return strcasecmp($a['name'], $b['name']);
        });
        return new WP_REST_Response(array(
            'plugins' => $list,
            'total' => count($list),
            'updates_available' => count(array_filter($list, fn($p) => $p['update_available']))
        ), 200);
    }

    public function toggle_plugin(WP_REST_Request $request) {
        $this->ensure_includes();
        $slug   = $this->resolve_plugin_file($request['slug']);
        $action = $request['action'];

        if (!$slug) return new WP_REST_Response(array('error' => 'plugin_not_found'), 404);

        if ($action === 'activate') {
            $result = activate_plugin($slug);
            if (is_wp_error($result)) {
                return new WP_REST_Response(array('error' => 'activate_failed', 'detail' => $result->get_error_message()), 500);
            }
            return new WP_REST_Response(array('plugin' => $slug, 'is_active' => true), 200);
        }

        if ($action === 'deactivate') {

            if (basename(dirname($slug)) === 'kaf-wp-connector' || basename($slug, '.php') === 'KAF_Connector') {
                return new WP_REST_Response(array('error' => 'cannot_deactivate_self'), 400);
            }
            deactivate_plugins(array($slug));
            return new WP_REST_Response(array('plugin' => $slug, 'is_active' => false), 200);
        }

        return new WP_REST_Response(array('error' => 'invalid_action'), 400);
    }

    public function delete_plugin(WP_REST_Request $request) {
        $this->ensure_includes();
        $slug = $this->resolve_plugin_file($request['slug']);
        if (!$slug) return new WP_REST_Response(array('error' => 'plugin_not_found'), 404);

        if (basename(dirname($slug)) === 'kaf-wp-connector') {
            return new WP_REST_Response(array('error' => 'cannot_delete_self'), 400);
        }
        if (is_plugin_active($slug)) {
            deactivate_plugins(array($slug));
        }
        $res = delete_plugins(array($slug));
        if (is_wp_error($res) || $res === false) {
            $msg = is_wp_error($res) ? $res->get_error_message() : 'delete_returned_false';
            return new WP_REST_Response(array('error' => 'delete_failed', 'detail' => $msg), 500);
        }

        $locks = $this->get_locks();
        unset($locks[$slug]);
        $this->set_locks($locks);
        $this->remove_from_auto_update($slug);
        return new WP_REST_Response(array('deleted' => $slug), 200);
    }

    public function install_plugin(WP_REST_Request $request) {
        $this->ensure_includes();
        $body = $request->get_json_params() ?: $request->get_params();
        $source_type = $body['source'] ?? 'wp_org_slug';
        $activate = !empty($body['activate']);

        $package = null;

        if ($source_type === 'wp_org_slug') {
            $slug = sanitize_key($body['slug'] ?? '');
            if (!$slug) return new WP_REST_Response(array('error' => 'missing_slug'), 400);

            include_once ABSPATH . 'wp-admin/includes/plugin-install.php';
            $api = plugins_api('plugin_information', array('slug' => $slug, 'fields' => array('sections' => false)));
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
        $upgrader = new Plugin_Upgrader($skin);
        $result = $upgrader->install($package);
        if (is_wp_error($result) || $result === false) {
            $err = is_wp_error($result) ? $result->get_error_message() : implode('; ', $skin->get_errors()->get_error_messages() ?: array('install_failed'));
            return new WP_REST_Response(array('error' => 'install_failed', 'detail' => $err), 500);
        }
        $installed = $upgrader->plugin_info();
        if ($activate && $installed) {
            activate_plugin($installed);
        }
        return new WP_REST_Response(array(
            'installed_file' => $installed,
            'is_active' => $installed ? is_plugin_active($installed) : false
        ), 201);
    }

    private function install_specific_version($plugin_file, $version) {
        if (!preg_match('/^\d+\.\d+(\.\d+)?$/', $version)) {
            return new WP_REST_Response(array('error' => 'invalid_target_version', 'detail' => $version), 400);
        }
        $installed = get_plugins()[$plugin_file]['Version'] ?? null;
        if ($installed && version_compare($version, $installed, '<=')) {
            return new WP_REST_Response(array('plugin' => $plugin_file, 'new_version' => $installed, 'noop' => true), 200);
        }

        $wporg_slug = dirname($plugin_file);
        $package = sprintf('https://downloads.wordpress.org/plugin/%s.%s.zip', $wporg_slug, $version);
        $was_active = is_plugin_active($plugin_file);

        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $upgrader->init();
        $upgrader->upgrade_strings();
        $result = $upgrader->run(array(
            'package'                     => $package,
            'destination'                 => WP_PLUGIN_DIR,
            'clear_destination'           => true,
            'clear_working'               => true,
            'abort_if_destination_exists' => false,
            'hook_extra'                  => array(
                'plugin' => $plugin_file,
                'type'   => 'plugin',
                'action' => 'update',
            ),
        ));

        $skin_errors = $skin->get_errors();
        if (is_wp_error($result) || $result === false || (is_wp_error($skin_errors) && $skin_errors->has_errors())) {
            $err = is_wp_error($result) ? $result->get_error_message()
                : (is_wp_error($skin_errors) && $skin_errors->has_errors()
                    ? implode('; ', $skin_errors->get_error_messages())
                    : 'install_failed');
            return new WP_REST_Response(array('error' => 'update_failed', 'detail' => $err), 500);
        }

        wp_clean_plugins_cache(false);
        if ($was_active && !is_plugin_active($plugin_file)) {
            activate_plugin($plugin_file);
        }
        $data = get_plugins()[$plugin_file] ?? array();
        return new WP_REST_Response(array(
            'plugin' => $plugin_file,
            'new_version' => $data['Version'] ?? null
        ), 200);
    }

    public function update_plugin(WP_REST_Request $request) {
        $this->ensure_includes();
        $slug = $this->resolve_plugin_file($request['slug']);
        if (!$slug) return new WP_REST_Response(array('error' => 'plugin_not_found'), 404);

        $locks = $this->get_locks();
        if (!empty($locks[$slug])) {
            return new WP_REST_Response(array('error' => 'plugin_locked', 'detail' => 'Sürüm kilidi kaldırılmadan güncellenemez.'), 423);
        }

        $body = $request->get_json_params() ?: $request->get_params();
        $target_version = isset($body['target_version']) ? sanitize_text_field($body['target_version']) : '';
        if ($target_version !== '') {
            return $this->install_specific_version($slug, $target_version);
        }

        wp_update_plugins();
        $skin = new WP_Ajax_Upgrader_Skin();
        $upgrader = new Plugin_Upgrader($skin);
        $result = $upgrader->upgrade($slug);
        if (is_wp_error($result) || $result === false) {
            $err = is_wp_error($result) ? $result->get_error_message() : implode('; ', $skin->get_errors()->get_error_messages() ?: array('update_failed_or_no_update'));
            return new WP_REST_Response(array('error' => 'update_failed', 'detail' => $err), 500);
        }

        if (!is_plugin_active($slug)) {
            activate_plugin($slug);
        }
        $data = get_plugins('/' . dirname($slug))[basename($slug)] ?? get_plugins()[$slug] ?? array();
        return new WP_REST_Response(array(
            'plugin' => $slug,
            'new_version' => $data['Version'] ?? null
        ), 200);
    }

    public function set_auto_update(WP_REST_Request $request) {
        $this->ensure_includes();
        $slug = $this->resolve_plugin_file($request['slug']);
        if (!$slug) return new WP_REST_Response(array('error' => 'plugin_not_found'), 404);
        $body = $request->get_json_params() ?: $request->get_params();
        $enabled = !empty($body['enabled']);

        $list = (array) get_site_option('auto_update_plugins', array());
        if ($enabled) {
            if (!in_array($slug, $list, true)) $list[] = $slug;
        } else {
            $list = array_values(array_diff($list, array($slug)));
        }
        update_site_option('auto_update_plugins', $list);
        return new WP_REST_Response(array('plugin' => $slug, 'auto_update' => $enabled), 200);
    }

    public function set_version_lock(WP_REST_Request $request) {
        $this->ensure_includes();
        $slug = $this->resolve_plugin_file($request['slug']);
        if (!$slug) return new WP_REST_Response(array('error' => 'plugin_not_found'), 404);
        $body = $request->get_json_params() ?: $request->get_params();
        $lock = !empty($body['lock']);

        $locks = $this->get_locks();
        if ($lock) {
            $locks[$slug] = true;

            $this->remove_from_auto_update($slug);
        } else {
            unset($locks[$slug]);
        }
        $this->set_locks($locks);
        return new WP_REST_Response(array('plugin' => $slug, 'lock' => $lock), 200);
    }

    public function list_abandoned(WP_REST_Request $request) {
        $this->ensure_includes();
        if (!function_exists('plugins_api')) {
            include_once ABSPATH . 'wp-admin/includes/plugin-install.php';
        }
        $all = get_plugins();
        $threshold = strtotime('-' . self::ABANDONED_DAYS . ' days');
        $report = array();
        foreach ($all as $file => $data) {
            $slug = dirname($file) === '.' ? basename($file, '.php') : dirname($file);

            $info = plugins_api('plugin_information', array('slug' => $slug, 'fields' => array('sections' => false, 'last_updated' => true)));
            if (is_wp_error($info)) {
                $report[] = array(
                    'file' => $file,
                    'slug' => $slug,
                    'name' => $data['Name'] ?? $file,
                    'last_updated' => null,
                    'days_since_update' => null,
                    'abandoned' => false,
                    'note' => 'wp_org_unknown'
                );
                continue;
            }
            $last = isset($info->last_updated) ? strtotime($info->last_updated) : null;
            $days = $last ? floor((time() - $last) / 86400) : null;
            $report[] = array(
                'file' => $file,
                'slug' => $slug,
                'name' => $data['Name'] ?? $file,
                'last_updated' => $info->last_updated ?? null,
                'days_since_update' => $days,
                'abandoned' => ($last !== null && $last < $threshold),
                'tested_up_to' => $info->tested ?? null,
                'active_installs' => $info->active_installs ?? null,
            );
        }
        return new WP_REST_Response(array(
            'plugins' => $report,
            'abandoned_count' => count(array_filter($report, fn($p) => !empty($p['abandoned']))),
            'threshold_days' => self::ABANDONED_DAYS,
        ), 200);
    }

    public function filter_locked_from_updates($value) {
        if (empty($value) || empty($value->response)) return $value;
        $locks = $this->get_locks();
        if (empty($locks)) return $value;
        foreach (array_keys($locks) as $file) {
            unset($value->response[$file]);
        }
        return $value;
    }

    public function block_locked_auto_update($update, $item) {
        $locks = $this->get_locks();
        if (empty($locks)) return $update;
        $file = is_object($item) && isset($item->plugin) ? $item->plugin : null;
        if ($file && !empty($locks[$file])) return false;
        return $update;
    }

    private function resolve_plugin_file($slug_or_file) {
        $this->ensure_includes();
        $all = get_plugins();

        if (isset($all[$slug_or_file])) return $slug_or_file;

        foreach (array_keys($all) as $file) {
            if (dirname($file) === $slug_or_file) return $file;
            if (basename($file, '.php') === $slug_or_file) return $file;
        }
        return null;
    }

    private function remove_from_auto_update($plugin_file) {
        $list = (array) get_site_option('auto_update_plugins', array());
        $new = array_values(array_diff($list, array($plugin_file)));
        if (count($new) !== count($list)) {
            update_site_option('auto_update_plugins', $new);
        }
    }
}
