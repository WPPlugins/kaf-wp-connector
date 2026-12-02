<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Site_Chatbot {

    const SHORTCODE = 'kaf_site_chatbot';
    const HANDLE = 'kaf-site-chatbot';
    const SRC = 'https://cdn.kaf.simur.org/kaf-site-chatbot.js';
    const SKIP_ATTRS = 'async data-no-optimize="1" data-cfasync="false" nowprocket nitro-exclude';

    private static $public_id = '';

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
        if ($id === '' || self::$public_id !== '') {
            return '';
        }
        self::$public_id = $id;
        wp_enqueue_script(self::HANDLE, self::SRC, array(), null, true); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
        return '';
    }

    public static function script_tag($tag, $handle) {
        if ($handle !== self::HANDLE || self::$public_id === '' || strpos($tag, 'data-kaf-site-chatbot') !== false) {
            return $tag;
        }
        return str_replace('<script ', '<script ' . self::SKIP_ATTRS . ' data-kaf-site-chatbot="' . esc_attr(self::$public_id) . '" ', $tag);
    }
}

KAF_Site_Chatbot::init();
