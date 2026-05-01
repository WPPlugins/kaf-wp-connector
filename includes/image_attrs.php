<?php
// wp-plugins/kaf-wp-connector/includes/image_attrs.php
// FAZ 2.6 — §8.8 Image Attribute Optimizasyonu.
// 2 kod: IMAGES.FETCH_PRIORITY_MISSING + IMAGES.PRELOAD_CRITICAL_MISSING
//
// Policy: wp_options.kaf_image_attrs (JSON).
//   {
//     "fetchpriority_high_attachment_ids": [123, 456],
//     "preload_critical": [{"url": "/wp-content/uploads/hero.webp", "as": "image", "type": "image/webp"}]
//   }

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Image_Attrs {
    private $main;
    public $option_name = 'kaf_image_attrs';

    public function __construct($main) {
        $this->main = $main;
        add_filter('wp_get_attachment_image_attributes', array($this, 'filter_image_attrs'), 10, 3);
        add_action('wp_head', array($this, 'render_preload'), 3);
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

    public function filter_image_attrs($attr, $attachment, $size) {
        if ($this->bypass_active()) return $attr;
        $policy = $this->policy();
        if (!$policy || empty($policy['fetchpriority_high_attachment_ids'])) return $attr;
        $target = (array) $policy['fetchpriority_high_attachment_ids'];
        $id = is_object($attachment) ? (int) $attachment->ID : (int) $attachment;
        if (in_array($id, $target, true)) {
            $attr['fetchpriority'] = 'high';
            // loading="lazy" fetchpriority=high ile çelişir, kaldırıyoruz
            if (isset($attr['loading']) && $attr['loading'] === 'lazy') {
                $attr['loading'] = 'eager';
            }
        }
        return $attr;
    }

    public function render_preload() {
        if ($this->bypass_active()) return;
        $policy = $this->policy();
        if (!$policy || empty($policy['preload_critical']) || !is_array($policy['preload_critical'])) return;
        foreach ($policy['preload_critical'] as $item) {
            if (empty($item['url'])) continue;
            $as = !empty($item['as']) ? $item['as'] : 'image';
            $type_attr = !empty($item['type']) ? ' type="' . esc_attr($item['type']) . '"' : '';
            printf('<link rel="preload" as="%s" href="%s"%s />' . "\n",
                esc_attr($as), esc_url($item['url']), $type_attr);
        }
    }

    public function set_policy($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) return new WP_Error('invalid_body', 'JSON body.', array('status' => 400));
        update_option($this->option_name, wp_json_encode($body));
        return array('success' => true, 'policy' => $body);
    }

    public function get_policy($request) {
        return array('success' => true, 'policy' => $this->policy());
    }
}
