<?php
// wp-plugins/kaf-wp-connector/includes/redirect_rules.php
// FAZ 2.6 — §8.9 URL Redirect Kuralları.
// 1 kod: LINKS.TRAILING_SLASH_INCONSISTENCY (site tercihi: "with_slash" | "without_slash")
//
// Policy: wp_options.kaf_redirect_rules (JSON).
//   {
//     "trailing_slash": "with" | "without" | null,
//     "custom": [{"from":"/old","to":"/new","status":301}]
//   }

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Redirect_Rules {
    private $main;
    public $option_name = 'kaf_redirect_rules';

    public function __construct($main) {
        $this->main = $main;
        add_action('template_redirect', array($this, 'maybe_redirect'), 1);
        // FAZ 2.9 — underscore internal link rewrite (LINKS.UNDERSCORE_IN_URL)
        add_filter('the_content', array($this, 'rewrite_underscore_hrefs'), 11);
    }

    private function rules() {
        $raw = get_option($this->option_name, '');
        if (empty($raw)) return null;
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function bypass_active() {
        return isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request();
    }

    public function maybe_redirect() {
        if ($this->bypass_active()) return;
        if (is_admin()) return;
        $rules = $this->rules();
        if (!$rules) return;

        $request_uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
        $parts = parse_url($request_uri);
        $path = isset($parts['path']) ? $parts['path'] : '/';
        $query = isset($parts['query']) ? $parts['query'] : '';

        // Custom redirects — trailing-slash duyarsız eşleşme (WooCommerce path'leri sondaki
        // '/' ile gelir; redirect-resolver from'u slash'sız üretebilir → her iki form da eşleşsin).
        // Self-redirect (hedef = mevcut path) loop guard ile atlanır.
        if (!empty($rules['custom']) && is_array($rules['custom'])) {
            $path_norm = rtrim($path, '/');
            foreach ($rules['custom'] as $rule) {
                if (empty($rule['from']) || empty($rule['to'])) continue;
                if (rtrim($rule['from'], '/') === $path_norm && rtrim($rule['to'], '/') !== $path_norm) {
                    $status = isset($rule['status']) ? (int) $rule['status'] : 301;
                    wp_redirect($rule['to'], $status);
                    exit;
                }
            }
        }

        // FAZ 2.9 — C-class URL normalization rules (7 kod):
        // URL.UPPERCASE, URL.TRAILING_QUESTION_MARK, URL.SESSION_ID,
        // URL.DUPLICATE_PARAMETERS, URL.TOO_MANY_PARAMETERS, LINKS.UNDERSCORE_IN_URL
        $new_path = $path;
        $new_query = $query;
        $changed = false;

        // URL.UPPERCASE → lowercase path
        if (!empty($rules['force_lowercase']) && preg_match('/[A-Z]/', $path)) {
            $new_path = strtolower($new_path);
            $changed = true;
        }

        // LINKS.UNDERSCORE_IN_URL → path'teki '_' → '-'
        if (!empty($rules['underscore_to_hyphen']) && strpos($new_path, '_') !== false) {
            $new_path = str_replace('_', '-', $new_path);
            $changed = true;
        }

        if (!empty($rules['query_cleanup']) && is_array($rules['query_cleanup'])) {
            $qc = $rules['query_cleanup'];
            // URL.TRAILING_QUESTION_MARK → URI'de ? var ama query boş → `?`'yi tamamen at
            if (!empty($qc['strip_trailing_qmark']) && $query === '' && strpos($request_uri, '?') !== false) {
                wp_redirect($new_path, 301);
                exit;
            }
            if ($new_query !== '') {
                parse_str($new_query, $params);
                // URL.DUPLICATE_PARAMETERS → key bazında dedupe (PHP parse_str zaten son değeri alır)
                $original_params = $params;
                // URL.SESSION_ID → session id pattern'leri sil
                if (!empty($qc['strip_session_id'])) {
                    $session_keys = array('sid','phpsessid','jsessionid','sessid','session','asp.net_sessionid');
                    foreach ($session_keys as $sk) {
                        foreach (array_keys($params) as $k) {
                            if (strtolower($k) === $sk) unset($params[$k]);
                        }
                    }
                }
                // URL.TOO_MANY_PARAMETERS → whitelist dışı parametreleri sil
                if (!empty($qc['param_whitelist']) && is_array($qc['param_whitelist'])) {
                    $wl = array_map('strtolower', $qc['param_whitelist']);
                    foreach (array_keys($params) as $k) {
                        if (!in_array(strtolower($k), $wl, true)) unset($params[$k]);
                    }
                }
                $new_query = http_build_query($params);
                if ($new_query !== $query) $changed = true;
            }
        }

        if ($changed && ($new_path !== $path || $new_query !== $query)) {
            $new_url = $new_path . ($new_query !== '' ? '?' . $new_query : '');
            wp_redirect($new_url, 301);
            exit;
        }

        // Trailing slash normalization
        $pref = isset($rules['trailing_slash']) ? $rules['trailing_slash'] : null;
        if ($pref && $path !== '/' && !preg_match('/\.[a-z0-9]{2,5}$/i', $path)) {
            if ($pref === 'with' && substr($path, -1) !== '/') {
                $new = $path . '/' . ($query ? '?' . $query : '');
                wp_redirect($new, 301);
                exit;
            }
            if ($pref === 'without' && substr($path, -1) === '/') {
                $new = rtrim($path, '/') . ($query ? '?' . $query : '');
                wp_redirect($new, 301);
                exit;
            }
        }
    }

    // FAZ 2.9 — the_content filter: underscore_to_hyphen aktifse post body'deki
    // internal anchor href'lerinde `_` → `-` rewrite (LINKS.UNDERSCORE_IN_URL).
    public function rewrite_underscore_hrefs($content) {
        if ($this->bypass_active()) return $content;
        $rules = $this->rules();
        if (empty($rules['underscore_to_hyphen']) || empty($content)) return $content;
        $site_host = parse_url(get_site_url(), PHP_URL_HOST);
        if (empty($site_host)) return $content;
        return preg_replace_callback('#(href|src)=(["\'])(https?://' . preg_quote($site_host, '#') . '[^"\']*)\2#i', function($m) {
            $attr = $m[1]; $q = $m[2]; $url = $m[3];
            $parts = parse_url($url);
            if (!empty($parts['path']) && strpos($parts['path'], '_') !== false) {
                $parts['path'] = str_replace('_', '-', $parts['path']);
                $rebuilt = ($parts['scheme'] ?? 'http') . '://' . $parts['host'];
                if (!empty($parts['port'])) $rebuilt .= ':' . $parts['port'];
                $rebuilt .= $parts['path'];
                if (!empty($parts['query'])) $rebuilt .= '?' . $parts['query'];
                if (!empty($parts['fragment'])) $rebuilt .= '#' . $parts['fragment'];
                return $attr . '=' . $q . $rebuilt . $q;
            }
            return $m[0];
        }, $content);
    }

    public function set_rules($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) return new WP_Error('invalid_body', 'JSON body.', array('status' => 400));
        if (isset($body['trailing_slash']) && !in_array($body['trailing_slash'], array('with', 'without', null), true)) {
            return new WP_Error('invalid_trailing_slash', 'trailing_slash: "with" | "without" | null', array('status' => 400));
        }
        update_option($this->option_name, wp_json_encode($body));
        return array('success' => true, 'rules' => $body);
    }

    public function get_rules($request) {
        return array('success' => true, 'rules' => $this->rules());
    }
}
