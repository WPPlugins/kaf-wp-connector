<?php
// wp-plugins/kaf-wp-connector/includes/link_rel_policy.php
// FAZ 2.6 — §8.6 Link rel Yönetimi.
// 2 kod: LINKS.EXTERNAL_DOFOLLOW_TOO_MANY + LINKS.INTERNAL_NOFOLLOW
//
// Policy: wp_options.kaf_link_rel_policy (JSON).
//   {
//     "external": { "default_rel": "nofollow noopener", "whitelist_domains": ["partner.com"] },
//     "internal": { "strip_nofollow": true }
//   }
//
// Runtime injection via the_content — DB'ye yazmaz, revert tek tık.
// <a data-kaf-skip="rel"> manuel override.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Link_Rel_Policy {
    private $main;
    public $option_name = 'kaf_link_rel_policy';

    public function __construct($main) {
        $this->main = $main;
        // Sonra çalışsın — diğer filter'lar content'i şekillendirmiş olsun (mixed_content dahil)
        add_filter('the_content', array($this, 'filter_content'), 1000);
    }

    private function policy() {
        $raw = get_option($this->option_name, '');
        if (empty($raw)) return null;
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function bypass_active() {
        return isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request();
    }

    public function filter_content($content) {
        if ($this->bypass_active()) return $content;
        $policy = $this->policy();
        if (!$policy) return $content;
        if (empty($content) || strpos($content, '<a ') === false) return $content;

        $site_host = parse_url(get_site_url(), PHP_URL_HOST);
        $ext = isset($policy['external']) && is_array($policy['external']) ? $policy['external'] : array();
        $int = isset($policy['internal']) && is_array($policy['internal']) ? $policy['internal'] : array();
        $whitelist = isset($ext['whitelist_domains']) && is_array($ext['whitelist_domains']) ? $ext['whitelist_domains'] : array();
        $default_rel = isset($ext['default_rel']) ? $ext['default_rel'] : 'nofollow noopener';
        $strip_nofollow_internal = !empty($int['strip_nofollow']);

        $self = $this;
        return preg_replace_callback('#<a\s([^>]*)>#i', function ($m) use ($site_host, $whitelist, $default_rel, $strip_nofollow_internal, $self) {
            $attrs = $m[1];
            // Skip opt-out
            if (preg_match('/data-kaf-skip=([\'"])rel\1/', $attrs)) return $m[0];
            // href yakala
            if (!preg_match('/href=([\'"])(.*?)\1/i', $attrs, $href_m)) return $m[0];
            $href = $href_m[2];
            $host = parse_url($href, PHP_URL_HOST);
            $is_external = !empty($host) && $host !== $site_host;
            // whitelist → external ama policy uygulanma
            foreach ($whitelist as $w) {
                if (stripos($host, $w) !== false) { $is_external = false; break; }
            }
            if ($is_external && !empty($default_rel)) {
                return $self->merge_rel($m[0], $default_rel);
            }
            if (!$is_external && $strip_nofollow_internal) {
                return $self->strip_rel_token($m[0], 'nofollow');
            }
            return $m[0];
        }, $content);
    }

    public function merge_rel($tag, $new_rel) {
        if (preg_match('/rel=([\'"])([^\'"]*)\1/', $tag, $m)) {
            $existing = $m[2];
            $tokens = array_filter(array_map('trim', explode(' ', $existing . ' ' . $new_rel)));
            $unique = array_unique($tokens);
            $merged = implode(' ', $unique);
            return preg_replace('/rel=([\'"])([^\'"]*)\1/', 'rel="' . esc_attr($merged) . '"', $tag, 1);
        }
        return str_replace('<a ', '<a rel="' . esc_attr($new_rel) . '" ', $tag);
    }

    public function strip_rel_token($tag, $token) {
        if (!preg_match('/rel=([\'"])([^\'"]*)\1/', $tag, $m)) return $tag;
        $tokens = array_filter(array_map('trim', explode(' ', $m[2])));
        $filtered = array_values(array_diff($tokens, array($token)));
        if (empty($filtered)) {
            return preg_replace('/\srel=([\'"])[^\'"]*\1/', '', $tag, 1);
        }
        return preg_replace('/rel=([\'"])([^\'"]*)\1/', 'rel="' . esc_attr(implode(' ', $filtered)) . '"', $tag, 1);
    }

    public function set_policy($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return new WP_Error('invalid_body', 'JSON body bekleniyor.', array('status' => 400));
        }
        update_option($this->option_name, wp_json_encode($body));
        return array('success' => true, 'policy' => $body);
    }

    public function get_policy($request) {
        return array('success' => true, 'policy' => $this->policy());
    }
}
