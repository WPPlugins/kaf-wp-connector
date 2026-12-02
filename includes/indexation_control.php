<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Indexation_Control {
    private $main;
    public $option_name = 'kaf_indexation_rules';

    public function __construct($main) {
        $this->main = $main;
        add_filter('wp_robots', array($this, 'filter_robots'));
        add_filter('wp_sitemaps_taxonomies', array($this, 'filter_sitemap_taxonomies'));
    }

    public function filter_sitemap_taxonomies($taxonomies) {
        $map = array('/tag/*' => 'post_tag', '/category/*' => 'category');
        foreach ($this->rules() as $rule) {
            $pattern = isset($rule['pattern']) ? $rule['pattern'] : '';
            $directive = isset($rule['directive']) ? $rule['directive'] : 'noindex,follow';
            if (isset($map[$pattern]) && strpos($directive, 'noindex') !== false) unset($taxonomies[$map[$pattern]]);
        }
        return $taxonomies;
    }

    private function rules() {
        $raw = get_option($this->option_name, '');
        if (empty($raw)) return array();
        $decoded = json_decode($raw, true);
        return (is_array($decoded) && isset($decoded['rules']) && is_array($decoded['rules']))
            ? $decoded['rules']
            : array();
    }

    private function bypass_active() {
        return isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request();
    }

    private function match_rule($rule, $url, $path, $query) {
        if (!empty($rule['url']) && $rule['url'] === $url) return true;
        if (!empty($rule['pattern'])) {
            $p = $rule['pattern'];

            if (substr($p, 0, 1) === '/' && substr($p, -1) === '*') {
                $prefix = substr($p, 0, -1);
                if (strpos($path, $prefix) === 0) return true;
            }

            if (substr($p, 0, 1) === '/' && substr($p, -1) !== '*' && $path === $p) return true;

            if (substr($p, 0, 1) === '?' && substr($p, -1) === '*') {
                $needle = substr($p, 1, -1);
                if ($query && substr($needle, -1) === '=') {
                    parse_str($query, $params);
                    if (array_key_exists(substr($needle, 0, -1), $params)) return true;
                } elseif ($query && strpos($query, $needle) !== false) {
                    return true;
                }
            }
        }
        return false;
    }

    public function filter_robots($directives) {
        if ($this->bypass_active()) return $directives;
        if (is_front_page() || is_home()) return $directives;
        $rules = $this->rules();
        if (empty($rules)) return $directives;

        $request_uri = KAF_Content::request_uri();
        if ($request_uri === '') $request_uri = '/';
        $parts = wp_parse_url($request_uri);
        $path = isset($parts['path']) ? $parts['path'] : '/';
        $query = isset($parts['query']) ? $parts['query'] : '';
        $full_url = (is_ssl() ? 'https://' : 'http://') . KAF_Content::server_var('HTTP_HOST') . $request_uri;

        foreach ($rules as $rule) {
            if ($this->match_rule($rule, $full_url, $path, $query)) {
                $directive = $rule['directive'] ?? 'noindex,follow';
                $tokens = array_map('trim', explode(',', $directive));
                $directives = array();
                foreach ($tokens as $t) {
                    if ($t === 'noindex') $directives['noindex'] = true;
                    elseif ($t === 'nofollow') $directives['nofollow'] = true;
                    elseif ($t === 'noarchive') $directives['noarchive'] = true;
                    elseif ($t === 'follow') unset($directives['nofollow']);
                }
                break;
            }
        }
        return $directives;
    }

    public function set_rules($request) {
        $body = $request->get_json_params();
        if (!is_array($body) || !isset($body['rules']) || !is_array($body['rules'])) {
            return new WP_Error('invalid_body', 'rules[] zorunlu.', array('status' => 400));
        }
        update_option($this->option_name, wp_json_encode($body));
        return array('success' => true, 'rules' => $body['rules']);
    }

    public function get_rules($request) {
        return array('success' => true, 'rules' => $this->rules());
    }
}
