<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Llms {
    const OPTION = 'kaf_llms_txt_content';
    const FILE = 'llms.txt';

    private $main;

    public function __construct($main) {
        $this->main = $main;
        add_action('parse_request', array($this, 'serve'), 0);
        add_action('update_option_' . self::OPTION, array($this, 'sync_file'), 10, 2);
        add_action('add_option_' . self::OPTION, array($this, 'sync_file_added'), 10, 2);
    }

    private static function path() {
        return ABSPATH . self::FILE;
    }

    public function serve() {
        $uri = KAF_Content::request_uri();
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        $home = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
        if ($path !== rtrim($home, '/') . '/' . self::FILE) {
            return;
        }
        $content = (string) get_option(self::OPTION, '');
        if ($content === '') {
            return;
        }
        status_header(200);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    public function update_llms_txt($content) {
        $content = str_replace("\r\n", "\n", (string) $content);
        if (trim($content) === '') {
            return new WP_Error('invalid_content', 'llms.txt içeriği boş olamaz.', array('status' => 400));
        }
        $current = (string) get_option(self::OPTION, '');
        $file = self::path();
        if (file_exists($file) && (string) @file_get_contents($file) !== $current) {
            return new WP_Error('foreign_file', 'Sitede KAF dışında oluşturulmuş bir llms.txt var; üzerine yazılmadı.', array('status' => 409));
        }

        KAF_Content::capture_pristine_option(self::OPTION); // wp-plugin.md#R26
        if ($current === $content) {
            $this->write_file($content);
        } else {
            update_option(self::OPTION, $content, false);
        }

        return array(
            'physical' => file_exists($file) && (string) @file_get_contents($file) === $content,
            'url'      => home_url('/' . self::FILE),
        );
    }

    public function delete_llms_txt() {
        $had = (string) get_option(self::OPTION, '') !== '';
        if ($had) {
            update_option(self::OPTION, '', false);
        }
        return array('removed' => $had, 'physical' => file_exists(self::path()));
    }

    public function sync_file($old_value, $value) {
        $value = (string) $value;
        if ($value === '') {
            $file = self::path();
            if (file_exists($file) && (string) @file_get_contents($file) === (string) $old_value) {
                wp_delete_file($file);
            }
            return;
        }
        $this->write_file($value);
    }

    public function sync_file_added($option, $value) {
        if ((string) $value !== '') {
            $this->write_file((string) $value);
        }
    }

    private function write_file($content) {
        if (!wp_is_writable(ABSPATH)) {
            return false;
        }
        return @file_put_contents(self::path(), $content) !== false;
    }
}
