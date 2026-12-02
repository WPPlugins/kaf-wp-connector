<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Redirect_Rules {
    private $main;
    public $option_name = 'kaf_redirect_rules';

    public function __construct($main) {
        $this->main = $main;
        add_action('template_redirect', array($this, 'maybe_redirect'), 1);
        add_action('template_redirect', array($this, 'redirect_old_path'), 2);
        add_action('post_updated', array($this, 'remember_post_path'), 10, 3);
        add_action('edit_terms', array($this, 'hold_term_path'), 10, 2);
        add_action('edited_term', array($this, 'remember_term_path'), 10, 3);

        add_filter('the_content', array($this, 'rewrite_underscore_hrefs'), 11);
    }

    const OLD_PATHS_OPTION = 'kaf_old_paths';
    const OLD_PATHS_CAP = 1000;
    private $held_term_paths = array();

    private static function link_path($link) {
        if (!is_string($link) || $link === '') return '';
        $path = wp_parse_url($link, PHP_URL_PATH);
        return is_string($path) ? rtrim($path, '/') : '';
    }

    private static function is_read_request() {
        $method = strtoupper(KAF_Content::server_var('REQUEST_METHOD'));
        return $method === '' || $method === 'GET' || $method === 'HEAD';
    }

    private function store_old_path($old, $new, $target) {
        if ($old === '' || $old === $new) return;
        $paths = get_option(self::OLD_PATHS_OPTION, array());
        if (!is_array($paths)) $paths = array();
        unset($paths[$old]);
        foreach ($paths as $p => $t) {
            if ($p === $new) unset($paths[$p]);
        }
        $paths[$old] = $target;
        if (count($paths) > self::OLD_PATHS_CAP) $paths = array_slice($paths, -self::OLD_PATHS_CAP, null, true);
        update_option(self::OLD_PATHS_OPTION, $paths, false);
    }

    public function remember_post_path($post_id, $after, $before) {
        if (wp_is_post_revision($post_id) || !$before || $before->post_status !== 'publish' || $after->post_status !== 'publish') return;
        if (!is_post_type_viewable($after->post_type)) return;
        $this->store_old_path(self::link_path(get_permalink($before)), self::link_path(get_permalink($after)), 'p:' . (int) $post_id);
    }

    public function hold_term_path($term_id, $taxonomy) {
        $link = get_term_link((int) $term_id, $taxonomy);
        if (!is_wp_error($link)) $this->held_term_paths[(int) $term_id] = self::link_path($link);
    }

    public function remember_term_path($term_id, $tt_id, $taxonomy) {
        if (!isset($this->held_term_paths[(int) $term_id])) return;
        $link = get_term_link((int) $term_id, $taxonomy);
        if (is_wp_error($link)) return;
        $this->store_old_path($this->held_term_paths[(int) $term_id], self::link_path($link), 't:' . (int) $term_id . ':' . $taxonomy);
        unset($this->held_term_paths[(int) $term_id]);
    }

    public static function resolve_old_target($target) {
        if (!is_string($target)) return '';
        if (strpos($target, 'p:') === 0) {
            $id = (int) substr($target, 2);
            return get_post_status($id) === 'publish' ? (string) get_permalink($id) : '';
        }
        if (strpos($target, 't:') === 0) {
            $parts = explode(':', $target, 3);
            if (count($parts) !== 3) return '';
            $link = get_term_link((int) $parts[1], $parts[2]);
            return is_wp_error($link) ? '' : (string) $link;
        }
        return '';
    }

    public function redirect_old_path() {
        if (is_admin() || !is_404() || !self::is_read_request()) return;
        $paths = get_option(self::OLD_PATHS_OPTION, array());
        if (!is_array($paths) || empty($paths)) return;
        $request_uri = KAF_Content::request_uri();
        $path = self::link_path($request_uri !== '' ? $request_uri : '/');
        if ($path === '' || !isset($paths[$path])) return;
        $to = self::resolve_old_target($paths[$path]);
        if ($to === '' || self::link_path($to) === $path) return;
        wp_safe_redirect($to, 301);
        exit;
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
        if (is_admin() || !self::is_read_request()) return;
        $rules = $this->rules();
        if (!$rules) return;

        $request_uri = KAF_Content::request_uri();
        if ($request_uri === '') $request_uri = '/';
        $parts = wp_parse_url($request_uri);
        $path = isset($parts['path']) ? $parts['path'] : '/';
        $query = isset($parts['query']) ? $parts['query'] : '';

        if (!empty($rules['custom']) && is_array($rules['custom'])) {
            $path_norm = rtrim($path, '/');
            foreach ($rules['custom'] as $rule) {
                if (empty($rule['from']) || empty($rule['to'])) continue;
                if (rtrim($rule['from'], '/') === $path_norm && rtrim($rule['to'], '/') !== $path_norm) {
                    $status = isset($rule['status']) ? (int) $rule['status'] : 301;
                    wp_redirect(esc_url_raw($rule['to']), $status); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
                    exit;
                }
            }
        }

        $new_path = $path;
        $new_query = $query;
        $changed = false;

        if (!empty($rules['force_lowercase']) && preg_match('/[A-Z]/', preg_replace('/%[0-9A-Fa-f]{2}/', '', $path))) {
            $lower = preg_replace_callback('/(%[0-9A-Fa-f]{2})|([^%]+)/', function ($m) {
                return isset($m[2]) && $m[2] !== '' ? strtolower($m[2]) : $m[1];
            }, $new_path);
            $current_id = (int) get_queried_object_id();
            if ($current_id > 0 && (int) url_to_postid(home_url($lower)) === $current_id) {
                $new_path = $lower;
                $changed = true;
            }
        }

        if (!empty($rules['underscore_to_hyphen']) && strpos($new_path, '_') !== false) {
            $new_path = str_replace('_', '-', $new_path);
            $changed = true;
        }

        if (!empty($rules['query_cleanup']) && is_array($rules['query_cleanup'])) {
            $qc = $rules['query_cleanup'];

            if (!empty($qc['strip_trailing_qmark']) && $query === '' && strpos($request_uri, '?') !== false) {
                wp_safe_redirect($new_path, 301);
                exit;
            }
            if ($new_query !== '') {
                parse_str($new_query, $params);

                $original_params = $params;

                if (!empty($qc['strip_session_id'])) {
                    $session_keys = array('sid','phpsessid','jsessionid','aspsessionid','session_id','zenid','oscsid','sessid','session','asp.net_sessionid');
                    foreach ($session_keys as $sk) {
                        foreach (array_keys($params) as $k) {
                            if (strtolower($k) === $sk) unset($params[$k]);
                        }
                    }
                }

                if (!empty($qc['param_whitelist']) && is_array($qc['param_whitelist'])) {
                    $wl = array_map('strtolower', $qc['param_whitelist']);
                    foreach (array_keys($params) as $k) {
                        if (!in_array(strtolower($k), $wl, true)) unset($params[$k]);
                    }
                }
                if (count($params) !== count($original_params)) {
                    $new_query = http_build_query($params);
                    $changed = true;
                } else {
                    $new_query = $query;
                }
            }
        }

        if ($changed && ($new_path !== $path || $new_query !== $query)) {
            $new_url = $new_path . ($new_query !== '' ? '?' . $new_query : '');
            wp_safe_redirect($new_url, 301);
            exit;
        }

        $pref = isset($rules['trailing_slash']) ? $rules['trailing_slash'] : null;
        if ($pref === 'permalink') {
            $structure = (string) get_option('permalink_structure', '');
            $pref = $structure === '' ? null : (substr($structure, -1) === '/' ? 'with' : 'without');
        }
        if ($pref && $path !== '/' && !preg_match('/\.[a-z0-9]{2,5}$/i', $path)) {
            if ($pref === 'with' && substr($path, -1) !== '/') {
                $new = $path . '/' . ($query ? '?' . $query : '');
                wp_safe_redirect($new, 301);
                exit;
            }
            if ($pref === 'without' && substr($path, -1) === '/') {
                $new = rtrim($path, '/') . ($query ? '?' . $query : '');
                wp_safe_redirect($new, 301);
                exit;
            }
        }
    }

    public function rewrite_underscore_hrefs($content) {
        if ($this->bypass_active()) return $content;
        $rules = $this->rules();
        if (empty($rules['underscore_to_hyphen']) || empty($content)) return $content;
        $site_host = KAF_Content::site_host();
        if (empty($site_host)) return $content;
        return preg_replace_callback('#(href|src)=(["\'])(https?://' . preg_quote($site_host, '#') . '[^"\']*)\2#i', function($m) {
            $attr = $m[1]; $q = $m[2]; $url = $m[3];
            $parts = wp_parse_url($url);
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
        if (isset($body['trailing_slash']) && !in_array($body['trailing_slash'], array('with', 'without', 'permalink', null), true)) {
            return new WP_Error('invalid_trailing_slash', 'trailing_slash: "with" | "without" | "permalink" | null', array('status' => 400));
        }
        update_option($this->option_name, wp_json_encode($body));
        return array('success' => true, 'rules' => $body);
    }

    public function get_rules($request) {
        return array('success' => true, 'rules' => $this->rules());
    }
}
