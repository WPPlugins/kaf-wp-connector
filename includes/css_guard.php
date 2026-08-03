<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Css_Guard {

    const MAX_CSS_LENGTH        = 2000;
    const MAX_DECLARATION_BLOCKS = 12;
    const MAX_MEDIA_WIDTH_PX    = 1024;
    const MAX_STORED_BLOCKS     = 20;
    const BLOCK_MARKER          = 'KAF Phase C';

    private static function allowed_properties() {
        return array(
            'font-size'      => '/^(?:\d{1,3}(?:\.\d+)?(?:px|rem|em|pt)|\d{2,3}%)$/',
            'line-height'    => '/^(?:normal|\d{1,3}(?:\.\d+)?(?:px|rem|em|%)?)$/',
            'overflow-x'     => '/^(?:hidden|auto|scroll|visible|clip)$/',
            'overflow-wrap'  => '/^(?:normal|break-word|anywhere)$/',
            'word-break'     => '/^(?:normal|break-all|break-word|keep-all)$/',
            'max-width'      => '/^(?:none|\d{1,5}(?:\.\d+)?(?:px|rem|em|vw)|\d{1,3}%)$/',
            'width'          => '/^(?:auto|\d{1,5}(?:\.\d+)?(?:px|rem|em|vw)|\d{1,3}%)$/',
            'height'         => '/^(?:auto|\d{1,5}(?:\.\d+)?(?:px|rem|em|vh)|\d{1,3}%)$/',
        );
    }

    private static function fail($error) {
        return array('ok' => false, 'css' => '', 'error' => $error);
    }

    public static function validate($input) {
        if (!is_string($input)) return self::fail('css string degil');

        $css = trim(preg_replace('#/\*[\s\S]*?\*/#', ' ', $input));
        if ($css === '') return self::fail('css bos');
        if (strlen($css) > self::MAX_CSS_LENGTH) return self::fail('css boyut tavani asildi');
        if (preg_match('/<|>|javascript:|expression\s*\(|@import|url\s*\(/i', $css)) {
            return self::fail('css yasak token iceriyor');
        }

        $parts  = array();
        $blocks = 0;
        $rest   = $css;

        while (trim($rest) !== '') {
            $at = strpos($rest, '@media');
            if ($at === false) return self::fail('medya sorgusu disinda kural');
            if (trim(substr($rest, 0, $at)) !== '') return self::fail('medya sorgusu disinda kural');

            $open = strpos($rest, '{', $at);
            if ($open === false) return self::fail('@media govdesiz');

            $prelude = trim(substr($rest, $at + 6, $open - ($at + 6)));
            if (!preg_match('/^(?:(?:only\s+)?(?:screen|all)\s+and\s+)?\(\s*max-width\s*:\s*(\d{2,4})px\s*\)$/i', $prelude, $m)) {
                return self::fail('@media kosulu desteklenmiyor');
            }
            $width = (int) $m[1];
            if ($width > self::MAX_MEDIA_WIDTH_PX) return self::fail('@media max-width masaustunu kapsiyor');

            $depth = 0;
            $end   = -1;
            $len   = strlen($rest);
            for ($i = $open; $i < $len; $i++) {
                if ($rest[$i] === '{') {
                    $depth++;
                } elseif ($rest[$i] === '}') {
                    $depth--;
                    if ($depth === 0) { $end = $i; break; }
                }
            }
            if ($end === -1) return self::fail('@media blogu kapanmamis');

            $inner = self::validate_media_body(substr($rest, $open + 1, $end - $open - 1), $blocks);
            if (!$inner['ok']) return $inner;

            $parts[] = '@media (max-width:' . $width . 'px){' . $inner['css'] . '}';
            $rest = substr($rest, $end + 1);
        }

        if (empty($parts)) return self::fail('gecerli kural yok');
        return array('ok' => true, 'css' => implode("\n", $parts), 'error' => '');
    }

    private static function validate_media_body($body, &$blocks) {
        $allowed = self::allowed_properties();
        $out     = array();
        $rest    = $body;

        while (trim($rest) !== '') {
            $open = strpos($rest, '{');
            if ($open === false) return self::fail('govdesiz artik');
            $close = strpos($rest, '}', $open);
            if ($close === false) return self::fail('kapanmamis kural blogu');

            $selector = trim(substr($rest, 0, $open));
            $decls    = substr($rest, $open + 1, $close - $open - 1);
            $rest     = substr($rest, $close + 1);

            if ($selector === '') return self::fail('bos selector');
            if (strpos($selector, '@') === 0) return self::fail('ic ice at-rule yasak');
            if (!preg_match('/^[a-zA-Z0-9\s,.#_\-\[\]=\'":()>+~^$|*]+$/', $selector)) {
                return self::fail('selector gecersiz karakter iceriyor');
            }
            if (preg_match('/(^|,)\s*\*/', $selector)) return self::fail('evrensel selector yasak');

            $blocks++;
            if ($blocks > self::MAX_DECLARATION_BLOCKS) return self::fail('kural blogu tavani asildi');

            $kept = array();
            foreach (explode(';', $decls) as $raw) {
                $decl = trim($raw);
                if ($decl === '') continue;
                $colon = strpos($decl, ':');
                if ($colon === false) return self::fail('bozuk deklarasyon');

                $prop  = strtolower(trim(substr($decl, 0, $colon)));
                $value = strtolower(trim(substr($decl, $colon + 1)));

                if (stripos($decl, '!important') !== false) return self::fail('!important yasak');
                if (!isset($allowed[$prop])) return self::fail('property whitelist disi: ' . $prop);
                if (!preg_match($allowed[$prop], $value)) return self::fail('gecersiz deger: ' . $prop);

                $kept[] = $prop . ':' . $value;
            }

            if (empty($kept)) return self::fail('bos kural blogu');
            $out[] = preg_replace('/\s+/', ' ', $selector) . '{' . implode(';', $kept) . '}';
        }

        if (empty($out)) return self::fail('medya blogu bos');
        return array('ok' => true, 'css' => implode('', $out), 'error' => '');
    }

    public static function split_stored($stored) {
        if (!is_string($stored) || trim($stored) === '') return array();
        $marker = '#/\*\s*' . preg_quote(self::BLOCK_MARKER, '#') . '[^*]*\*/#';
        $chunks = preg_split($marker, $stored);
        if (!is_array($chunks)) return array();

        $out = array();
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk !== '') $out[] = $chunk;
        }
        return $out;
    }

    public static function safe_blocks($stored) {
        $out = array();
        foreach (self::split_stored($stored) as $chunk) {
            $res = self::validate($chunk);
            if ($res['ok'] && !in_array($res['css'], $out, true)) $out[] = $res['css'];
        }
        if (count($out) > self::MAX_STORED_BLOCKS) {
            $out = array_slice($out, -self::MAX_STORED_BLOCKS);
        }
        return $out;
    }

    public static function audit($stored) {
        $total = 0;
        $safe  = 0;
        $reasons = array();
        foreach (self::split_stored($stored) as $chunk) {
            $total++;
            $res = self::validate($chunk);
            if ($res['ok']) {
                $safe++;
            } else {
                $reasons[$res['error']] = isset($reasons[$res['error']]) ? $reasons[$res['error']] + 1 : 1;
            }
        }
        return array('total' => $total, 'safe' => $safe, 'blocked' => $total - $safe, 'reasons' => $reasons);
    }
}
