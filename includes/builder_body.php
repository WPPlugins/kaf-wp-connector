<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_BuilderBody {

    const PRISTINE_CATEGORY = 'builder_body';

    const MIN_TARGET_WORDS = 12;

    // wp-plugin.md#R29.4
    const SHORTCODE_TEXT_TAGS = array(
        'divi'     => 'et_pb_text',
        'wpbakery' => 'vc_column_text',
    );

    // wp-plugin.md#R29.3
    public static function supported_kinds() {
        return array('elementor');
    }

    public static function supports($kind) {
        return in_array((string) $kind, self::supported_kinds(), true);
    }

    // wp-plugin.md#R29
    public static function write($post_id, $kind, $html) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) return self::fail('invalid_post');
        if (!is_string($html) || trim($html) === '') return self::fail('empty_body');
        if (!self::supports($kind)) return self::fail('builder_not_supported');
        if ((string) $kind === 'elementor') return self::write_elementor($post_id, $html);
        return self::write_shortcode($post_id, (string) $kind, $html);
    }

    // wp-plugin.md#R29.4
    private static function write_shortcode($post_id, $kind, $html) {
        $content = (string) get_post_field('post_content', $post_id);
        $target = self::pick_shortcode_target($content, $kind);
        if (isset($target['reason'])) return self::fail($target['reason']);
        $target_id = $kind . ':' . $target['index'];

        // wp-plugin.md#R26
        KAF_Content::capture_pristine($post_id, self::PRISTINE_CATEGORY, wp_json_encode(array(
            'widget_id' => $target_id,
            'editor'    => $target['inner'],
        )));

        $next = self::replace_shortcode_inner($content, $target, KAF_SEO_Repair_Apply::kses_body($html));
        if ($next === null) return self::fail('target_lost');

        $res = KAF_Content::update_post(array('ID' => $post_id, 'post_content' => wp_slash($next)), true);
        if (is_wp_error($res)) return self::fail('write_failed');
        self::flush_render_cache($post_id);

        return array('ok' => true, 'reason' => '', 'widget_id' => $target_id);
    }

    // wp-plugin.md#R29.4
    public static function pick_shortcode_target($content, $kind) {
        $kind = (string) $kind;
        if (!isset(self::SHORTCODE_TEXT_TAGS[$kind])) return array('reason' => 'builder_not_supported');
        $content = (string) $content;
        if (trim($content) === '') return array('reason' => 'builder_data_missing');

        $tag = self::SHORTCODE_TEXT_TAGS[$kind];
        $pattern = '/\[' . $tag . '(?=[\s\]])[^\]]*\](.*?)\[\/' . $tag . '\]/s';
        if (!preg_match_all($pattern, $content, $hits, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return array('reason' => 'no_text_widget');
        }

        $best = null;
        foreach ($hits as $i => $hit) {
            $words = self::word_count($hit[1][0]);
            if ($best === null || $words > $best['words']) {
                $best = array('index' => $i, 'offset' => $hit[1][1], 'inner' => $hit[1][0], 'words' => $words);
            }
        }
        if ($best['words'] < self::MIN_TARGET_WORDS) return array('reason' => 'no_prose_widget');
        return $best;
    }

    // wp-plugin.md#R29.4
    public static function replace_shortcode_inner($content, $target, $html) {
        $content = (string) $content;
        $len = strlen($target['inner']);
        if (substr($content, $target['offset'], $len) !== $target['inner']) return null;
        return substr_replace($content, (string) $html, $target['offset'], $len);
    }

    private static function write_elementor($post_id, $html) {
        $loaded = self::load_elementor($post_id);
        if (isset($loaded['reason'])) return self::fail($loaded['reason']);
        $data = $loaded['data'];
        $target = $loaded['target'];

        // wp-plugin.md#R26
        KAF_Content::capture_pristine($post_id, self::PRISTINE_CATEGORY, wp_json_encode(array(
            'widget_id' => $target['id'],
            'editor'    => $target['editor'],
        )));

        if (!self::replace_editor($data, $target['id'], KAF_SEO_Repair_Apply::kses_body($html))) {
            return self::fail('target_lost');
        }

        $encoded = wp_json_encode($data);
        if (!is_string($encoded)) return self::fail('encode_failed');

        update_post_meta($post_id, '_elementor_data', wp_slash($encoded));
        self::flush_render_cache($post_id);

        return array('ok' => true, 'reason' => '', 'widget_id' => $target['id']);
    }

    // wp-plugin.md#R29
    public static function read_body($post_id, $kind) {
        if (!self::supports($kind)) return '';
        if ((string) $kind !== 'elementor') {
            $target = self::pick_shortcode_target(get_post_field('post_content', (int) $post_id), $kind);
            return isset($target['reason']) ? '' : $target['inner'];
        }
        $loaded = self::load_elementor((int) $post_id);
        return isset($loaded['reason']) ? '' : $loaded['target']['editor'];
    }

    // wp-plugin.md#R29
    private static function load_elementor($post_id) {
        $raw = get_post_meta($post_id, '_elementor_data', true);
        if (!is_string($raw) || $raw === '') return array('reason' => 'builder_data_missing');

        $data = json_decode($raw, true);
        if (!is_array($data)) return array('reason' => 'builder_data_unreadable');

        $target = self::pick_target($data);
        if ($target === null) return array('reason' => 'no_text_widget');
        if ($target['words'] < self::MIN_TARGET_WORDS) return array('reason' => 'no_prose_widget');

        return array('data' => $data, 'target' => $target);
    }

    // wp-plugin.md#R29
    private static function pick_target($elements) {
        $best = null;
        $walk = function ($els) use (&$walk, &$best) {
            foreach ($els as $el) {
                if (!is_array($el)) continue;
                if (isset($el['widgetType']) && $el['widgetType'] === 'text-editor') {
                    $editor = isset($el['settings']['editor']) ? (string) $el['settings']['editor'] : '';
                    $words = self::word_count($editor);
                    if ($best === null || $words > $best['words']) {
                        $best = array(
                            'id'     => isset($el['id']) ? (string) $el['id'] : '',
                            'editor' => $editor,
                            'words'  => $words,
                        );
                    }
                }
                if (!empty($el['elements']) && is_array($el['elements'])) $walk($el['elements']);
            }
        };
        $walk($elements);
        if ($best !== null && $best['id'] === '') return null;
        return $best;
    }

    private static function word_count($html) {
        $text = trim(wp_strip_all_tags((string) $html));
        if ($text === '') return 0;
        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        return is_array($parts) ? count($parts) : 0;
    }

    private static function replace_editor(&$elements, $widget_id, $html) {
        $done = false;
        $walk = function (&$els) use (&$walk, $widget_id, $html, &$done) {
            foreach ($els as &$el) {
                if (!is_array($el)) continue;
                if (isset($el['id']) && (string) $el['id'] === $widget_id) {
                    $el['settings']['editor'] = $html;
                    $done = true;
                }
                if (!empty($el['elements']) && is_array($el['elements'])) $walk($el['elements']);
            }
            unset($el);
        };
        $walk($elements);
        return $done;
    }

    // wp-plugin.md#R29.1
    private static function flush_render_cache($post_id) {
        delete_post_meta($post_id, '_elementor_element_cache');
        delete_post_meta($post_id, '_elementor_css');
        delete_post_meta($post_id, '_elementor_page_assets');
        if (class_exists('\Elementor\Plugin')
            && isset(\Elementor\Plugin::$instance->files_manager)) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }
        if (is_callable(array('ET_Core_PageResource', 'remove_static_resources'))) {
            ET_Core_PageResource::remove_static_resources($post_id, 'all');
        }
        clean_post_cache($post_id);
    }

    private static function fail($reason) {
        return array('ok' => false, 'reason' => $reason);
    }
}
