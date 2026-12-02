<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Server_Config {
    const OPTION = 'kaf_htaccess_write';
    const MARKER = 'KAF Security Headers';

    private $main;

    public function __construct($main) {
        $this->main = $main;
    }

    public static function enabled() {
        return get_option(self::OPTION, '') === '1';
    }

    public static function server_kind() {
        $software = strtolower(KAF_Content::server_var('SERVER_SOFTWARE'));
        if (strpos($software, 'litespeed') !== false) return 'litespeed';
        if (strpos($software, 'apache') !== false) return 'apache';
        if (strpos($software, 'nginx') !== false) return 'nginx';
        return 'other';
    }

    public static function supports_htaccess() {
        return in_array(self::server_kind(), array('apache', 'litespeed'), true);
    }

    public static function headers_module() {
        if (self::server_kind() === 'litespeed') return true;
        if (!function_exists('apache_get_modules')) return null;
        return in_array('mod_headers', (array) apache_get_modules(), true);
    }

    private static function htaccess_path() {
        if (!function_exists('get_home_path')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        return trailingslashit(get_home_path()) . '.htaccess';
    }

    public static function frame_ancestors($cfg) {
        if (empty($cfg['csp_frame_ancestors'])) return '';
        $value = strtolower(trim((string) $cfg['csp_frame_ancestors'], " '\""));
        return $value === 'none' ? "'none'" : "'self'";
    }

    public static function header_lines() {
        $raw = get_option('kaf_security_headers', '');
        $cfg = !empty($raw) ? json_decode($raw, true) : array();
        if (!is_array($cfg)) $cfg = array();

        $lines = array();
        if (!empty($cfg['hsts_max_age']) && KAF_Content::site_is_https()) {
            $parts = array('max-age=' . max(0, (int) $cfg['hsts_max_age']));
            if (!empty($cfg['hsts_include_subdomains'])) $parts[] = 'includeSubDomains';
            if (!empty($cfg['hsts_preload'])) $parts[] = 'preload';
            $lines[] = 'Header always set Strict-Transport-Security "' . implode('; ', $parts) . '"';
        }
        if (!empty($cfg['xframe_options'])) {
            $xfo = in_array($cfg['xframe_options'], array('DENY', 'SAMEORIGIN'), true) ? $cfg['xframe_options'] : 'SAMEORIGIN';
            $lines[] = 'Header always set X-Frame-Options "' . $xfo . '"';
        }
        if (!empty($cfg['content_type_options'])) {
            $lines[] = 'Header always set X-Content-Type-Options "nosniff"';
        }
        $fa = self::frame_ancestors($cfg);
        if ($fa !== '') {
            $lines[] = 'Header always add Content-Security-Policy "frame-ancestors ' . $fa . '"';
        }
        if (empty($lines)) return array();
        return array_merge(array('<IfModule mod_headers.c>'), $lines, array('</IfModule>'));
    }

    public static function sync() {
        $path = self::htaccess_path();
        $want = (self::enabled() && self::supports_htaccess()) ? self::header_lines() : array();
        $exists = file_exists($path);

        if (!$exists && empty($want)) {
            return array('writable' => wp_is_writable(dirname($path)), 'written' => false);
        }
        $writable = $exists ? wp_is_writable($path) : wp_is_writable(dirname($path));
        if (!$writable) {
            return array('writable' => false, 'written' => false);
        }
        if (!function_exists('insert_with_markers')) {
            require_once ABSPATH . 'wp-admin/includes/misc.php';
        }
        $ok = insert_with_markers($path, self::MARKER, $want);
        $effective = (bool) $ok && !empty($want) && self::headers_module() !== false;
        return array('writable' => true, 'written' => $effective);
    }

    public static function remove_block() {
        $previous = get_option(self::OPTION, '');
        update_option(self::OPTION, '', false);
        self::sync();
        update_option(self::OPTION, $previous, false);
    }

    public function handle(WP_REST_Request $request) {
        if ($request->get_method() === 'POST') {
            $on = rest_sanitize_boolean($request->get_param('htaccess_write'));
            update_option(self::OPTION, $on ? '1' : '', false);
        }
        $result = self::sync();
        return rest_ensure_response(array(
            'success'        => true,
            'htaccess_write' => self::enabled(),
            'server'         => self::server_kind(),
            'supported'      => self::supports_htaccess(),
            'headers_module' => self::headers_module(),
            'writable'       => $result['writable'],
            'written'        => $result['written'],
            'has_headers'    => !empty(self::header_lines()),
        ));
    }
}
