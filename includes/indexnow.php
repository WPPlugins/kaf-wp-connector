<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_IndexNow {
    const OPTION = 'kaf_indexnow_key';
    const FILE = 'kaf-indexnow.txt';

    private $main;

    public function __construct($main) {
        $this->main = $main;
        add_action('parse_request', array($this, 'serve'), 0);
    }

    public static function is_valid_key($key) {
        return is_string($key) && preg_match('/^[A-Za-z0-9-]{8,128}$/', $key) === 1;
    }

    public function serve() {
        $uri = KAF_Content::request_uri();
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $home = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if ($path !== '/' . self::FILE && $path !== rtrim($home, '/') . '/' . self::FILE) {
            return;
        }
        $key = (string) get_option(self::OPTION, '');
        if (!self::is_valid_key($key)) {
            return;
        }
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo esc_html($key);
        exit;
    }

    public function update_key($key) {
        $key = trim((string) $key);
        if (!self::is_valid_key($key)) {
            return new WP_Error('invalid_key', 'Geçersiz anahtar.', array('status' => 400));
        }
        update_option(self::OPTION, $key, false);
        return array('url' => home_url('/' . self::FILE));
    }

    public function delete_key() {
        $had = (string) get_option(self::OPTION, '') !== '';
        if ($had) {
            delete_option(self::OPTION);
        }
        return array('removed' => $had);
    }
}
