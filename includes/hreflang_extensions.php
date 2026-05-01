<?php
// wp-plugins/kaf-wp-connector/includes/hreflang_extensions.php
// FAZ 2.6 — §8.7 Hreflang Extensions.
// 2 kod: INTL.HREFLANG_RETURN_MISSING (reciprocal hreflang inject) +
//        INTL.INVALID_LANG_CODE (<html lang> normalize)
//
// Policy:
//   wp_options.kaf_hreflang_map  (JSON) {
//     "pages": [
//       { "url": "https://example.com/tr/x", "locale": "tr-TR",
//         "alternates": [{"url":"https://example.com/en/x","locale":"en-US"}] }
//     ]
//   }
//   wp_options.kaf_lang_code    (string, e.g. "tr-TR") — language_attributes override.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Hreflang_Extensions {
    private $main;
    public $map_option = 'kaf_hreflang_map';
    public $lang_option = 'kaf_lang_code';

    public function __construct($main) {
        $this->main = $main;
        add_action('wp_head', array($this, 'render_hreflang'), 5);
        add_filter('language_attributes', array($this, 'filter_language_attributes'), 10, 2);
    }

    private function bypass_active() {
        return isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request();
    }

    private function current_url() {
        $scheme = is_ssl() ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        return $scheme . '://' . $host . $uri;
    }

    public function render_hreflang() {
        if ($this->bypass_active()) return;
        $raw = get_option($this->map_option, '');
        if (empty($raw)) return;
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return;

        // FAZ 2.8 E2E fix: MD §8.7 şemasına hizala →
        //   {"map":[{"url":"...","alternates":[{"hreflang":"tr-TR","href":"..."}]}]}
        // Eski kod `$decoded['pages']` + `locale` + `alternates[].{url,locale}` bekliyordu
        // ama set_map body'yi direk kaydediyor → render sessiz atlıyordu (bug #5).
        $pages = null;
        if (!empty($decoded['map']) && is_array($decoded['map'])) {
            $pages = $decoded['map'];
        } elseif (!empty($decoded['pages']) && is_array($decoded['pages'])) {
            $pages = $decoded['pages'];
        }
        if (!$pages) return;

        $cur = $this->current_url();
        foreach ($pages as $page) {
            if (empty($page['url']) || $page['url'] !== $cur) continue;

            $alternates = isset($page['alternates']) && is_array($page['alternates']) ? $page['alternates'] : array();
            foreach ($alternates as $alt) {
                // Yeni şema: {hreflang, href}
                $hreflang = $alt['hreflang'] ?? ($alt['locale'] ?? '');
                $href     = $alt['href']     ?? ($alt['url']    ?? '');
                if (empty($hreflang) || empty($href)) continue;
                printf('<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                    esc_attr($hreflang), esc_url($href));
            }

            // x-default = self URL
            printf('<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
                esc_url($page['url']));
            break;
        }
    }

    public function filter_language_attributes($output, $doctype) {
        if ($this->bypass_active()) return $output;
        $lang = get_option($this->lang_option, '');
        if (empty($lang)) return $output;
        // lang="..." attribute'unu override et
        if (preg_match('/lang=([\'"])([^\'"]*)\1/', $output)) {
            return preg_replace('/lang=([\'"])([^\'"]*)\1/', 'lang="' . esc_attr($lang) . '"', $output, 1);
        }
        return $output . ' lang="' . esc_attr($lang) . '"';
    }

    public function set_map($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) return new WP_Error('invalid_body', 'JSON body.', array('status' => 400));
        update_option($this->map_option, wp_json_encode($body));
        return array('success' => true, 'map' => $body);
    }

    public function set_lang($request) {
        $lang = sanitize_text_field($request->get_param('lang'));
        if (empty($lang) || !preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z]{2,4})?$/', $lang)) {
            return new WP_Error('invalid_lang', 'Geçersiz lang kodu (BCP 47 format: tr-TR, en-US).', array('status' => 400));
        }
        update_option($this->lang_option, $lang);
        return array('success' => true, 'lang' => $lang);
    }

    public function get_config($request) {
        return array(
            'success' => true,
            'map' => json_decode(get_option($this->map_option, 'null'), true),
            'lang' => get_option($this->lang_option, ''),
        );
    }
}
