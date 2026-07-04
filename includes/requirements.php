<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Requirements {

    const MIN_PHP = '7.4';

    public static function check() {
        $php = phpversion();
        $has_dom = class_exists('DOMDocument');

        $checks = array();

        $checks[] = array(
            'key'     => 'php',
            'label'   => 'PHP sürümü',
            'type'    => 'required',
            'ok'      => version_compare($php, self::MIN_PHP, '>='),
            'current' => $php,
            'hint'    => 'PHP ' . self::MIN_PHP . ' veya üzeri gerekli. Hosting panelinizden PHP sürümünü yükseltin.',
        );

        $checks[] = array(
            'key'     => 'dom',
            'label'   => 'DOM / XML eklentisi (php-dom)',
            'type'    => 'required',
            'ok'      => $has_dom,
            'current' => $has_dom ? 'yüklü' : 'eksik',
            'hint'    => 'Başlık (H1–H6), şema ve içerik düzeltmeleri bu eklentiyi kullanır; yoksa bu düzeltmeler atlanır. '
                       . 'Hostinginizden "PHP dom/xml eklentisini etkinleştir" isteyin (cPanel/Plesk → PHP Extensions → dom, '
                       . 'ya da sunucuda php-xml paketi: örn. apt install php-xml).',
        );

        $has_json = function_exists('json_encode') && function_exists('json_decode');
        $checks[] = array(
            'key'     => 'json',
            'label'   => 'JSON eklentisi',
            'type'    => 'required',
            'ok'      => $has_json,
            'current' => $has_json ? 'yüklü' : 'eksik',
            'hint'    => 'JSON desteği zorunlu (PHP çekirdeğinde gelir). Yoksa hostinginize php-json paketini açtırın.',
        );

        $has_mb = function_exists('mb_strlen');
        $checks[] = array(
            'key'     => 'mbstring',
            'label'   => 'Çok baytlı metin (mbstring)',
            'type'    => 'recommended',
            'ok'      => $has_mb,
            'current' => $has_mb ? 'yüklü' : 'eksik',
            'hint'    => 'Türkçe/UTF-8 karakterlerin doğru sayımı için önerilir. Hostinginizden php-mbstring eklentisini açtırın.',
        );

        $has_sxml = function_exists('simplexml_load_string');
        $checks[] = array(
            'key'     => 'simplexml',
            'label'   => 'SimpleXML eklentisi',
            'type'    => 'recommended',
            'ok'      => $has_sxml,
            'current' => $has_sxml ? 'yüklü' : 'eksik',
            'hint'    => 'Sitemap doğrulama için kullanılır; yoksa sitemap kontrolü atlanır. Hostinginizden php-xml/simplexml açtırın.',
        );

        $mem = self::parse_bytes(ini_get('memory_limit'));
        $checks[] = array(
            'key'     => 'memory_limit',
            'label'   => 'Bellek limiti (memory_limit)',
            'type'    => 'recommended',
            'ok'      => ($mem <= 0 || $mem >= 128 * 1024 * 1024),
            'current' => (string) ini_get('memory_limit'),
            'hint'    => 'En az 128M önerilir (büyük sayfa içerik düzeltmeleri için 256M ideal). Hosting panelinden artırın.',
        );

        $max_exec = (int) ini_get('max_execution_time');
        $checks[] = array(
            'key'     => 'max_execution_time',
            'label'   => 'Maksimum çalışma süresi',
            'type'    => 'recommended',
            'ok'      => ($max_exec === 0 || $max_exec >= 30),
            'current' => $max_exec === 0 ? 'sınırsız' : ($max_exec . 's'),
            'hint'    => 'En az 30 saniye önerilir; toplu düzeltmeler daha uzun sürebilir.',
        );

        return $checks;
    }

    public static function missing_required() {
        $missing = array();
        foreach (self::check() as $c) {
            if ($c['type'] === 'required' && empty($c['ok'])) {
                $missing[] = $c;
            }
        }
        return $missing;
    }

    public static function has_dom() {
        return class_exists('DOMDocument');
    }

    private static function parse_bytes($val) {
        $val = trim((string) $val);
        if ($val === '') return 0;
        $last = strtolower($val[strlen($val) - 1]);
        $num  = (int) $val;
        switch ($last) {
            case 'g': $num *= 1024;
            case 'm': $num *= 1024;
            case 'k': $num *= 1024;
        }
        return $num;
    }
}
