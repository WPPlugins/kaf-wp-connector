<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Parse_Time_Filters {
    private $main;
    public $option_name = 'kaf_parse_time_config';

    public function __construct($main) {
        $this->main = $main;
        add_filter('script_loader_tag', array($this, 'filter_script_tag'), 10, 3);
        add_filter('style_loader_tag', array($this, 'filter_style_tag'), 10, 4);
        add_filter('the_content', array($this, 'filter_mixed_content'), 999);
    }

    private function config() {
        $raw = get_option($this->option_name, '');
        if (empty($raw)) return array();
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    private function bypass_active() {
        return isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request();
    }

    public function filter_script_tag($tag, $handle, $src) {
        if ($this->bypass_active()) return $tag;
        if (is_admin()) return $tag;
        $cfg = $this->config();
        if (empty($cfg['defer_scripts'])) return $tag;
        $exclude = isset($cfg['defer_exclude']) && is_array($cfg['defer_exclude']) ? $cfg['defer_exclude'] : array();
        if (in_array($handle, $exclude, true)) return $tag;

        if (strpos($tag, ' defer') !== false || strpos($tag, ' async') !== false) return $tag;
        return str_replace('<script ', '<script defer ', $tag);
    }

    public function filter_style_tag($tag, $handle, $href, $media) {
        if ($this->bypass_active()) return $tag;
        if (is_admin()) return $tag;
        $cfg = $this->config();
        if (empty($cfg['preload_non_critical_css'])) return $tag;
        $critical = isset($cfg['critical_css_handles']) && is_array($cfg['critical_css_handles']) ? $cfg['critical_css_handles'] : array();
        if (in_array($handle, $critical, true)) return $tag;

        if (strpos($tag, "rel='stylesheet'") === false && strpos($tag, 'rel="stylesheet"') === false) {
            return $tag;
        }
        $swapped = preg_replace(
            '/rel=([\'"])stylesheet\1/',
            'rel="preload" as="style" onload="this.onload=null;this.rel=\'stylesheet\'"',
            $tag,
            1
        );
        $noscript = "<noscript>" . $tag . "</noscript>";
        return $swapped . $noscript;
    }

    public function filter_mixed_content($content) {
        if ($this->bypass_active()) return $content;
        $cfg = $this->config();
        if (empty($cfg['mixed_content_swap'])) return $content;
        $site_host = parse_url(get_site_url(), PHP_URL_HOST);
        if (empty($site_host)) return $content;

        $pattern = '#(src|href)=([\'"])http://' . preg_quote($site_host, '#') . '#i';
        $replaced = preg_replace($pattern, '$1=$2https://' . $site_host, $content);
        return $replaced === null ? $content : $replaced;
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
        return array('success' => true, 'policy' => $this->config());
    }
}
