<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Embed_Shortcodes {

    const CDN = 'https://cdn.kaf.simur.org/';
    const SKIP_ATTRS = 'async data-no-optimize="1" data-cfasync="false" nowprocket nitro-exclude';

    private static $widgets = array(
        'kaf_linkedin_feed' => 'kaf-linkedin-feed',
        'kaf_instagram_feed' => 'kaf-instagram-feed',
        'kaf_google_reviews' => 'kaf-google-reviews',
        'kaf_youtube_feed' => 'kaf-youtube-feed',
        'kaf_site_form' => 'kaf-site-form',
        'kaf_booking' => 'kaf-booking',
    );

    public static function init() {
        add_action('init', array(__CLASS__, 'register'));
        add_filter('script_loader_tag', array(__CLASS__, 'script_tag'), 20, 2);
    }

    public static function register() {
        foreach (array_keys(self::$widgets) as $shortcode) {
            add_shortcode($shortcode, array(__CLASS__, 'render'));
        }
    }

    public static function render($atts, $content = '', $shortcode = '') {
        if (!isset(self::$widgets[$shortcode])) {
            return '';
        }
        $slug = self::$widgets[$shortcode];
        $atts = shortcode_atts(array('id' => ''), $atts, $shortcode);
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $atts['id']);
        if ($id === '') {
            return '';
        }
        wp_enqueue_script($slug, self::CDN . $slug . '.js', array(), null, true); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
        return '<div class="' . $slug . '" data-' . $slug . '="' . esc_attr($id) . '"></div>';
    }

    public static function script_tag($tag, $handle) {
        if (!in_array($handle, self::$widgets, true) || strpos($tag, 'data-no-optimize') !== false) {
            return $tag;
        }
        return str_replace('<script ', '<script ' . self::SKIP_ATTRS . ' ', $tag);
    }
}

KAF_Embed_Shortcodes::init();
