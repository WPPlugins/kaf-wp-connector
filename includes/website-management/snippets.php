<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Snippets {
    private $main;

    const OPT_KEY = 'kaf_snippets';
    const TRANSIENT_LAST = 'kaf_snippet_last_executing';

    public function __construct($main) {
        $this->main = $main;

        add_action('plugins_loaded', array($this, 'execute_active_snippets'), 99);

        add_action('shutdown', array($this, 'detect_fatal_during_snippet'));
    }

    private function load_all() {
        $list = get_option(self::OPT_KEY, array());
        return is_array($list) ? array_values($list) : array();
    }

    private function save_all($list) {
        update_option(self::OPT_KEY, array_values($list), false);
    }

    private function next_id($list) {
        $max = 0;
        foreach ($list as $s) {
            $id = isset($s['id']) ? (int) $s['id'] : 0;
            if ($id > $max) $max = $id;
        }
        return $max + 1;
    }

    public function list_snippets(WP_REST_Request $request) {
        $list = $this->load_all();

        usort($list, function($a, $b) {
            if (!empty($a['active']) !== !empty($b['active'])) return !empty($a['active']) ? -1 : 1;
            return ($b['updated_at'] ?? 0) <=> ($a['updated_at'] ?? 0);
        });
        return new WP_REST_Response(array(
            'snippets' => $list,
            'total' => count($list),
            'active_count' => count(array_filter($list, fn($s) => !empty($s['active'])))
        ), 200);
    }

    public function create_snippet(WP_REST_Request $request) {
        $body = $request->get_json_params() ?: $request->get_params();
        $name  = sanitize_text_field($body['name'] ?? '');
        $code  = (string)($body['code'] ?? '');
        $scope = $this->sanitize_scope($body['scope'] ?? 'global');
        $active = !empty($body['active']);

        if ($name === '' || trim($code) === '') {
            return new WP_REST_Response(array('error' => 'name_and_code_required'), 400);
        }

        $syntax = $this->validate_syntax($code);
        if ($syntax !== true) {
            return new WP_REST_Response(array(
                'error' => 'syntax_error',
                'detail' => $syntax
            ), 400);
        }

        $list = $this->load_all();
        $id = $this->next_id($list);
        $now = time();
        $item = array(
            'id' => $id,
            'name' => $name,
            'code' => $code,
            'scope' => $scope,
            'active' => $active,
            'created_at' => $now,
            'updated_at' => $now,
            'error' => null,
        );
        $list[] = $item;
        $this->save_all($list);
        return new WP_REST_Response(array('snippet' => $item), 201);
    }

    public function update_snippet(WP_REST_Request $request) {
        $id = (int) $request['id'];
        $list = $this->load_all();
        $idx = $this->find_index($list, $id);
        if ($idx === null) return new WP_REST_Response(array('error' => 'snippet_not_found'), 404);

        $body = $request->get_json_params() ?: $request->get_params();
        $item = $list[$idx];
        if (isset($body['name']))   $item['name']   = sanitize_text_field($body['name']);
        if (isset($body['code']))   {
            $code = (string)$body['code'];
            $syntax = $this->validate_syntax($code);
            if ($syntax !== true) {
                return new WP_REST_Response(array('error' => 'syntax_error', 'detail' => $syntax), 400);
            }
            $item['code'] = $code;
            $item['error'] = null;
        }
        if (isset($body['scope']))  $item['scope']  = $this->sanitize_scope($body['scope']);
        if (isset($body['active'])) $item['active'] = !empty($body['active']);
        $item['updated_at'] = time();
        $list[$idx] = $item;
        $this->save_all($list);
        return new WP_REST_Response(array('snippet' => $item), 200);
    }

    public function delete_snippet(WP_REST_Request $request) {
        $id = (int) $request['id'];
        $list = $this->load_all();
        $idx = $this->find_index($list, $id);
        if ($idx === null) return new WP_REST_Response(array('error' => 'snippet_not_found'), 404);
        array_splice($list, $idx, 1);
        $this->save_all($list);
        $this->remove_snippet_files($id);
        return new WP_REST_Response(array('deleted' => $id), 200);
    }

    public function execute_active_snippets() {
        $list = $this->load_all();
        $is_admin = is_admin();
        $changed = false;
        foreach ($list as $i => $s) {
            if (empty($s['active'])) continue;
            $scope = $s['scope'] ?? 'global';
            if ($scope === 'admin' && !$is_admin) continue;
            if ($scope === 'frontend' && $is_admin) continue;

            $file = $this->snippet_file($s);
            if ($file === '') {
                if (($s['error'] ?? '') !== self::FILE_ERROR) {
                    $list[$i]['error'] = self::FILE_ERROR;
                    $changed = true;
                }
                continue;
            }

            set_transient(self::TRANSIENT_LAST, $s['id'], 60);

            try {
                include $file;

                if (!empty($s['error'])) {
                    $list[$i]['error'] = null;
                    $changed = true;
                }
            } catch (Throwable $e) {
                $list[$i]['error'] = $e->getMessage();
                $list[$i]['active'] = false;
                $changed = true;
            }

            delete_transient(self::TRANSIENT_LAST);
        }
        if ($changed) $this->save_all($list);
    }

    const FILE_ERROR = 'Snippet dosyası yazılamadı (wp-content yazılabilir değil).';

    private static function snippet_dir() {
        return trailingslashit(WP_CONTENT_DIR) . 'kaf-snippets';
    }

    private function snippet_file($s) {
        $code = (string) ($s['code'] ?? '');
        $id = (int) ($s['id'] ?? 0);
        if ($id <= 0 || trim($code) === '') return '';
        $dir = self::snippet_dir();
        $file = $dir . '/snippet-' . $id . '-' . md5($code) . '.php';
        if (file_exists($file)) return $file;
        if (!wp_mkdir_p($dir)) return '';
        if (!file_exists($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        }
        if (!file_exists($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        }
        $this->remove_snippet_files($id);
        $body = "<?php\nif (!defined('ABSPATH')) {\n    exit;\n}\n" . $code . "\n";
        $ok = @file_put_contents($file, $body, LOCK_EX); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        return $ok === false ? '' : $file;
    }

    private function remove_snippet_files($id) {
        $files = glob(self::snippet_dir() . '/snippet-' . (int) $id . '-*.php');
        if (!is_array($files)) return;
        foreach ($files as $f) {
            wp_delete_file($f);
        }
    }

    public function detect_fatal_during_snippet() {
        $err = error_get_last();
        if (!$err || !in_array($err['type'] ?? 0, array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
            return;
        }
        $last_id = get_transient(self::TRANSIENT_LAST);
        if (!$last_id) return;
        $list = $this->load_all();
        $idx = $this->find_index($list, (int)$last_id);
        if ($idx === null) return;
        $list[$idx]['active'] = false;
        $list[$idx]['error'] = 'Fatal error: ' . ($err['message'] ?? 'unknown');
        $this->save_all($list);
        delete_transient(self::TRANSIENT_LAST);
    }

    private function find_index($list, $id) {
        foreach ($list as $i => $s) {
            if ((int)($s['id'] ?? 0) === (int)$id) return $i;
        }
        return null;
    }

    private function sanitize_scope($scope) {
        $allowed = array('global', 'admin', 'frontend');
        return in_array($scope, $allowed, true) ? $scope : 'global';
    }

    private function validate_syntax($code) {

        $wrapped = "<?php\n" . $code;
        $tmp = tempnam(sys_get_temp_dir(), 'kaf_snippet_');
        file_put_contents($tmp, $wrapped);
        $output = array();
        $exit = 0;
        @exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $output, $exit);
        wp_delete_file($tmp);
        if ($exit === 0) return true;
        return implode("\n", $output);
    }
}
