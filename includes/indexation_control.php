<?php
// wp-plugins/kaf-wp-connector/includes/indexation_control.php
// FAZ 2.6 — §8.5 Indexation Control.
// 5 kod: CRAWL.FILTER/PAGINATION/SEARCH/TAG_PAGES_INDEXABLE + CRAWL_PRIORITY.LOW_VALUE_INDEXED
//
// Policy storage: wp_options.kaf_indexation_rules (JSON string).
// Structure:
//   {
//     "rules": [
//       { "pattern": "/tag/*",    "directive": "noindex,follow" },
//       { "pattern": "/search",   "directive": "noindex,nofollow" },
//       { "pattern": "?filter=*", "directive": "noindex,follow" },
//       { "url":     "https://example.com/low-value", "directive": "noindex" }
//     ]
//   }
//
// Guard: homepage + ön-tanımlı allowlist asla noindex.
// Filter: wp_robots (WP 5.7+). Ekleme / üzerine yazma; mevcut directive'i korumak için
// 'index' directive'ını kaldırıp 'noindex' ekliyoruz, diğerleri whitelist tabanlı merge.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Indexation_Control {
    private $main;
    public $option_name = 'kaf_indexation_rules';

    public function __construct($main) {
        $this->main = $main;
        add_filter('wp_robots', array($this, 'filter_robots'));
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
            // /tag/* → path starts with /tag/
            if (substr($p, 0, 1) === '/' && substr($p, -1) === '*') {
                $prefix = substr($p, 0, -1);
                if (strpos($path, $prefix) === 0) return true;
            }
            // /search → path exact
            if (substr($p, 0, 1) === '/' && substr($p, -1) !== '*' && $path === $p) return true;
            // ?filter=* → query string contains 'filter='
            if (substr($p, 0, 1) === '?' && substr($p, -1) === '*') {
                $needle = substr($p, 1, -1); // filter=
                if ($query && strpos($query, $needle) !== false) return true;
            }
        }
        return false;
    }

    public function filter_robots($directives) {
        if ($this->bypass_active()) return $directives;
        if (is_front_page() || is_home()) return $directives; // allowlist
        $rules = $this->rules();
        if (empty($rules)) return $directives;

        $request_uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/';
        $parts = parse_url($request_uri);
        $path = isset($parts['path']) ? $parts['path'] : '/';
        $query = isset($parts['query']) ? $parts['query'] : '';
        $full_url = (is_ssl() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . $request_uri;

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
