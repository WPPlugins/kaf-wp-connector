<?php
/**
 * KAF WP Connector — Website Management: Code Snippets
 * Roadmap: MD-Files/kaf-wp-connector-v2.md §3
 *
 * functions.php'ye dokunmadan KAF panelden PHP snippet enjekte etme.
 *
 * Storage: option `kaf_snippets` — array of:
 *   { id: int, name: str, code: str, scope: 'global'|'admin'|'frontend',
 *     active: bool, created_at: int, updated_at: int, error: ?str }
 *
 * Execution: plugins_loaded hook'unda aktif snippet'ler eval edilir.
 *  - Her snippet ayrı try/catch içinde → bir snippet'in hatası diğerlerini durdurmaz.
 *  - Throwable yakalanır + snippet `error` alanına yazılır + snippet otomatik PASİFLEŞTİRİLİR
 *    ("güvenli bozulma": tek hata sürekli error_log spam yaratmasın).
 *  - Fatal error yakalanamaz; ama register_shutdown_function ile son çalışan snippet
 *    `kaf_snippet_last_executing` transient'inde tutulur, fatal'da admin uyarı görür.
 *
 * Güvenlik: snippet ekleme/güncelleme yalnızca KAF auth'lu (X-KAF-Auth) request'le yapılır
 * (api.php route'u). KAF panel admin paneli olarak güvenilir kabul edilir; kullanıcının
 * eval ettiği kodu kaf-wp-connector option'unda saklamak Code Snippets eklentisinin
 * çalışma şekliyle aynı.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Snippets {
    private $main;

    const OPT_KEY = 'kaf_snippets';
    const TRANSIENT_LAST = 'kaf_snippet_last_executing';

    public function __construct($main) {
        $this->main = $main;
        // Aktif snippet'leri plugins_loaded'da eval et (genel scope için)
        add_action('plugins_loaded', array($this, 'execute_active_snippets'), 99);
        // Fatal sonrası şüpheli snippet'i loglaya
        add_action('shutdown', array($this, 'detect_fatal_during_snippet'));
    }

    /** ── Storage helpers ──────────────────────────────────────────── */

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

    /** ── Endpoints ────────────────────────────────────────────────── */

    public function list_snippets(WP_REST_Request $request) {
        $list = $this->load_all();
        // Sıralama: aktif → pasif, sonra updated_at desc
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

        // Syntax validate (eval edilmeden önce)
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
            $item['error'] = null; // syntax fix → error reset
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
        return new WP_REST_Response(array('deleted' => $id), 200);
    }

    /** ── Execution ────────────────────────────────────────────────── */

    public function execute_active_snippets() {
        $list = $this->load_all();
        $is_admin = is_admin();
        $changed = false;
        foreach ($list as $i => $s) {
            if (empty($s['active'])) continue;
            $scope = $s['scope'] ?? 'global';
            if ($scope === 'admin' && !$is_admin) continue;
            if ($scope === 'frontend' && $is_admin) continue;

            // Şüpheli snippet'i markla — fatal error olursa shutdown handler bunu okuyup
            // pasifleştirir, infinite-fatal loop'unu engeller.
            set_transient(self::TRANSIENT_LAST, $s['id'], 60);

            try {
                // phpcs:ignore Squiz.PHP.Eval — snippets feature requires eval by design
                // Snippet pure PHP olarak yazılır (no <?php tag); eval'a doğrudan verilir.
                @eval($s['code']);
                // Başarılı çalıştı → eski error temizle
                if (!empty($s['error'])) {
                    $list[$i]['error'] = null;
                    $changed = true;
                }
            } catch (Throwable $e) {
                $list[$i]['error'] = $e->getMessage();
                $list[$i]['active'] = false; // güvenli bozulma — sürekli error spam'ini engelle
                $changed = true;
                if (function_exists('error_log')) {
                    error_log('[KAF Snippet #' . $s['id'] . ' "' . $s['name'] . '"] error: ' . $e->getMessage());
                }
            }

            delete_transient(self::TRANSIENT_LAST);
        }
        if ($changed) $this->save_all($list);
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

    /** ── Internal ─────────────────────────────────────────────────── */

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

    /** PHP kodunu eval etmeden lint et — fatal'dan önce yakalama hattı. */
    private function validate_syntax($code) {
        // PHP open-tag prefix ekle; eval HTML çıkış tag ile çalışıyor, lint için tam blok lazım.
        $wrapped = "<?php\n" . $code;
        $tmp = tempnam(sys_get_temp_dir(), 'kaf_snippet_');
        file_put_contents($tmp, $wrapped);
        $output = array();
        $exit = 0;
        @exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $output, $exit);
        @unlink($tmp);
        if ($exit === 0) return true;
        return implode("\n", $output);
    }
}
