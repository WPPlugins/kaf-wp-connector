<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Instagram_Feed {

    const SHORTCODE = 'kaf_instagram_feed';
    const HANDLE = 'kaf-instagram-feed';
    const SRC = 'https://cdn.kaf.simur.org/kaf-instagram-feed.js';
    const SKIP_ATTRS = 'async data-no-optimize="1" data-cfasync="false" nowprocket nitro-exclude';

    public static function init() {
        add_action('init', array(__CLASS__, 'register'));
        add_filter('script_loader_tag', array(__CLASS__, 'script_tag'), 20, 2);
    }

    public static function register() {
        add_shortcode(self::SHORTCODE, array(__CLASS__, 'render'));
    }

    public static function render($atts) {
        $atts = shortcode_atts(array('id' => ''), $atts, self::SHORTCODE);
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $atts['id']);
        if ($id === '') {
            return '';
        }
        wp_enqueue_script(self::HANDLE, self::SRC, array(), null, true);
        return '<div class="kaf-instagram-feed" data-kaf-instagram-feed="' . esc_attr($id) . '"></div>';
    }

    public static function script_tag($tag, $handle) {
        if ($handle !== self::HANDLE || strpos($tag, 'data-no-optimize') !== false) {
            return $tag;
        }
        return str_replace('<script ', '<script ' . self::SKIP_ATTRS . ' ', $tag);
    }
}

KAF_Instagram_Feed::init();
