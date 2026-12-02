<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_SEO_Repair_Apply {
    private $main;

    private $current_batch_id = null;
    private $pending_removals = array();
    const BATCH_CAP = 100;
    const OPTIMIZE_CAP = 20;
    const UNRESOLVED_TARGET = 'unresolved_target';

    public function __construct($main) {
        $this->main = $main;
        add_action('wp_head', array($this, 'render_seo_head'), 2);
        add_action('wp', array($this, 'register_framework_filters'));

        add_action('template_redirect', array($this, 'maybe_remove_core_canonical'));

        add_filter('the_content', array($this, 'apply_headings_override'), 9);

        // wp-plugin.md#R43
        add_filter('the_content', array($this, 'render_content_blocks'), 20);

        add_filter('wp_get_attachment_image_attributes', array($this, 'apply_image_loading_policy'), 10, 3);

        // wp-plugin.md#R39
        add_action('template_redirect', array($this, 'start_page_overlay'), 1);

        add_action('send_headers', array($this, 'render_security_headers'));

        add_action('wp_head', array($this, 'render_custom_css'), 99);

        // wp-plugin.md#R28
        add_filter('wp_robots', array($this, 'apply_meta_robots_directive'), 20);

        // wp-plugin.md#R27
        add_action('wp_head', array($this, 'kaf_removals_buffer_start'), 0);
        add_action('wp_head', array($this, 'kaf_removals_buffer_end'), PHP_INT_MAX);
    }

    // wp-plugin.md#R28
    public function apply_meta_robots_directive($robots) {
        if (!is_singular()) return $robots;
        $post_id = get_queried_object_id();
        if (!$post_id) return $robots;
        if (!KAF_Content::post_meta_belongs_here($post_id)) return $robots;
        $value = get_post_meta($post_id, '_kaf_meta_robots', true);
        if (empty($value)) return $robots;
        $out = is_array($robots) ? $robots : array();
        foreach (array('index', 'noindex', 'follow', 'nofollow') as $t) unset($out[$t]);
        foreach (array_map('trim', explode(',', $value)) as $token) {
            if ($token === '') continue;
            $parts = explode(':', $token, 2);
            $ad = strtolower($parts[0]);
            $out[$ad] = count($parts) > 1 ? $parts[1] : true;
        }
        return $out;
    }

    // wp-plugin.md#R27
    private static $removal_targets = array(
        'duplicate_title'          => '#<title\b[^>]*>.*?</title\s*>#is',
        'duplicate_description'    => '#<meta\b[^>]*\bname\s*=\s*(["\'])description\1[^>]*>#i',
        'duplicate_canonical'      => '#<link\b[^>]*\brel\s*=\s*(["\'])canonical\1[^>]*>#i',
        'duplicate_og_description' => '#<meta\b[^>]*\bproperty\s*=\s*(["\'])og:description\1[^>]*>#i',
        'duplicate_og_title'       => '#<meta\b[^>]*\bproperty\s*=\s*(["\'])og:title\1[^>]*>#i',
    );

    // wp-plugin.md#R27
    private function removals_for_current_url() {
        $map = json_decode(get_option('kaf_removals', 'null'), true);
        if (!is_array($map) || empty($map)) return array();
        $current = home_url(add_query_arg(array(), $GLOBALS['wp']->request ? $GLOBALS['wp']->request : ''));
        foreach ($map as $url => $targets) {
            if (!is_array($targets)) continue;
            if (untrailingslashit($url) === untrailingslashit($current)) return $targets;
        }
        return array();
    }

    // wp-plugin.md#R27
    public function kaf_removals_buffer_start() {
        $this->pending_removals = $this->removals_for_current_url();
        if (empty($this->pending_removals)) return;
        ob_start();
    }

    // wp-plugin.md#R27
    public function kaf_removals_buffer_end() {
        if (empty($this->pending_removals)) return;
        $html = ob_get_clean();
        if (!is_string($html) || $html === '') { echo $html; return; } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        $jsonld = array();
        foreach ($this->pending_removals as $target) {
            if (preg_match('/^jsonld_nth:(\d+)$/', (string) $target, $m)) { $jsonld[] = (int) $m[1]; continue; }
            if (!isset(self::$removal_targets[$target])) continue;
            $html = self::drop_repeats($html, self::$removal_targets[$target]);
        }
        $html = self::drop_jsonld_indexes($html, $jsonld);
        $this->pending_removals = array();
        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    // wp-plugin.md#R27
    private static function drop_jsonld_indexes($html, $indexes) {
        if (empty($indexes)) return $html;
        if (!preg_match_all('#<script\b[^>]*\btype\s*=\s*(["\'])application/ld\+json\1[^>]*>.*?</script\s*>#is', $html, $m, PREG_OFFSET_CAPTURE)) return $html;
        $indexes = array_unique(array_filter(array_map('intval', $indexes)));
        rsort($indexes);
        foreach ($indexes as $n) {
            if (!isset($m[0][$n - 1])) continue;
            $html = substr_replace($html, '', $m[0][$n - 1][1], strlen($m[0][$n - 1][0]));
        }
        return $html;
    }

    // wp-plugin.md#R27
    private static function drop_repeats($html, $pattern) {
        if (!preg_match_all($pattern, $html, $m, PREG_OFFSET_CAPTURE)) return $html;
        if (count($m[0]) < 2) return $html;
        for ($i = count($m[0]) - 1; $i >= 1; $i--) {
            $html = substr_replace($html, '', $m[0][$i][1], strlen($m[0][$i][0]));
        }
        return $html;
    }

    private function apply_security_headers($rows) {
        $applied = 0;
        $existing_raw = get_option('kaf_security_headers', '');
        $cfg = !empty($existing_raw) ? (json_decode($existing_raw, true) ?: array()) : array();
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            foreach (array('hsts_max_age','hsts_include_subdomains','hsts_preload','xframe_options','csp_frame_ancestors','content_type_options') as $k) {
                if (array_key_exists($k, $row)) {
                    $cfg[$k] = $row[$k];
                }
            }
            $applied++;
        }
        KAF_Content::capture_pristine_option('kaf_security_headers'); // wp-plugin.md#R26
        update_option('kaf_security_headers', wp_json_encode($cfg));
        // wp-plugin.md#R38
        KAF_Server_Config::sync();
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    public function render_security_headers() {
        if (is_admin()) return;
        $raw = get_option('kaf_security_headers', '');
        if (empty($raw)) return;
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) return;

        if (!empty($cfg['hsts_max_age']) && KAF_Content::request_is_https()) {
            $max_age = max(0, (int) $cfg['hsts_max_age']);
            $parts = array('max-age=' . $max_age);
            if (!empty($cfg['hsts_include_subdomains'])) $parts[] = 'includeSubDomains';
            if (!empty($cfg['hsts_preload'])) $parts[] = 'preload';
            if (!headers_sent()) header('Strict-Transport-Security: ' . implode('; ', $parts));
        }

        if (!empty($cfg['xframe_options'])) {
            $xfo = in_array($cfg['xframe_options'], array('DENY','SAMEORIGIN'), true) ? $cfg['xframe_options'] : 'SAMEORIGIN';
            if (!headers_sent()) header('X-Frame-Options: ' . $xfo);
        }

        if (!empty($cfg['content_type_options']) && !headers_sent()) {
            header('X-Content-Type-Options: nosniff');
        }

        $fa = KAF_Server_Config::frame_ancestors($cfg);
        if ($fa !== '' && !headers_sent()) {
            header('Content-Security-Policy: frame-ancestors ' . $fa, false);
        }
    }

    private function apply_custom_css($rows) {
        $applied = 0;
        $skipped = 0;
        $errors  = array();

        $existing = get_option('kaf_custom_css', '');
        $blocks   = KAF_Css_Guard::safe_blocks(is_string($existing) ? $existing : '');

        foreach ($rows as $row) {
            if (empty($row['css']) || !is_string($row['css'])) { $skipped++; continue; }

            $res = KAF_Css_Guard::validate($row['css']);
            if (!$res['ok']) { $errors[] = $res['error']; continue; }
            if (in_array($res['css'], $blocks, true)) { $skipped++; continue; }

            $blocks[] = $res['css'];
            $applied++;
        }

        if (count($blocks) > KAF_Css_Guard::MAX_STORED_BLOCKS) {
            $blocks = array_slice($blocks, -KAF_Css_Guard::MAX_STORED_BLOCKS);
        }

        $merged = '';
        $stamp  = gmdate('c');
        foreach ($blocks as $block) {
            $merged .= '/* ' . KAF_Css_Guard::BLOCK_MARKER . ' — ' . $stamp . " */\n" . $block . "\n";
        }

        KAF_Content::capture_pristine_option('kaf_custom_css'); // wp-plugin.md#R26
        update_option('kaf_custom_css', trim($merged));
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    public function render_custom_css() {
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) return;
        $stored = get_option('kaf_custom_css', '');
        if (empty($stored) || !is_string($stored)) return;

        $blocks = KAF_Css_Guard::safe_blocks($stored);
        if (empty($blocks)) return;

        echo '<style id="kaf-custom-css">' . "\n" . implode("\n", $blocks) . "\n" . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    public static function jsonld_for_script($raw) {
        $decoded = json_decode((string) $raw);
        if ($decoded === null) return '';
        $out = wp_json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        return is_string($out) ? $out : '';
    }

    private static function write_attr($attrs, $name, $value) {
        $value = esc_attr($value);
        $pattern = '/\\b' . preg_quote($name, '/') . '=(["\']).*?\\1/i';
        if (preg_match($pattern, $attrs)) {
            return preg_replace($pattern, $name . '="' . $value . '"', $attrs, 1);
        }
        return $attrs . ' ' . $name . '="' . $value . '"';
    }

    private static function drop_attr($attrs, $name) {
        return preg_replace('/\\s\\b' . preg_quote($name, '/') . '=(["\']).*?\\1/i', '', $attrs);
    }

    private static function write_alt_attr($attrs, $alt) {
        $value = esc_attr($alt);
        if ($value === '') return $attrs;
        if (preg_match('/\balt=(["\'])\1/', $attrs)) {
            return preg_replace('/\balt=(["\'])\1/', 'alt="' . $value . '"', $attrs, 1);
        }
        if (preg_match('/\balt=/', $attrs)) return $attrs;
        return $attrs . ' alt="' . $value . '"';
    }

    const SITE_ALT_MAP = 'kaf_image_alt_site_map';

    private $overlay = null;

    const H1_ATTR = 'data-kaf-h1';
    const HERO_RE = '/slider|slick|swiper|carousel|rev_slider|revslider|owl-|banner|hero|flexslider/i';
    const HIDDEN_RE = '/display-none|hidden|sr-only|screen-reader|visually-hidden/i';

    private static function visible_text($node) {
        if (preg_match(self::HIDDEN_RE, $node->getAttribute('class'))) return '';
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $node->textContent));
    }

    // wp-plugin.md#R53
    private static function in_hero($node) {
        for ($n = $node->parentNode; $n instanceof DOMElement; $n = $n->parentNode) {
            if (preg_match(self::HERO_RE, $n->getAttribute('class') . ' ' . $n->getAttribute('id'))) return true;
        }
        return false;
    }

    public static function place_h1($dom, $text, $root = null) {
        $text = trim((string) $text);
        if ($text === '') return false;
        $xp = new DOMXPath($dom);
        $anchor = null;
        foreach ($xp->query('.//h2|.//h3|.//h4|.//h5|.//h6', $root ?: $dom) as $h) {
            if (!self::in_hero($h) && self::visible_text($h) !== '') { $anchor = $h; break; }
        }
        $copy = $anchor;
        if (!$anchor) {
            foreach ($xp->query('.//p', $root ?: $dom) as $p) {
                if (!self::in_hero($p) && self::visible_text($p) !== '') { $anchor = $p; break; }
            }
        }
        $h1 = $dom->createElement('h1');
        $h1->appendChild($dom->createTextNode($text));
        $h1->setAttribute(self::H1_ATTR, '1');
        if ($copy) {
            if ($copy->getAttribute('class') !== '') $h1->setAttribute('class', $copy->getAttribute('class'));
            $own = trim($copy->getAttribute('style'), " ;");
            $h1->setAttribute('style', ($own !== '' ? $own . ';' : '') . 'margin-bottom:0.6em');
        } else {
            $h1->setAttribute('class', 'entry-title');
            if ($anchor && preg_match('/text-align\s*:\s*(left|center|right)/i', $anchor->getAttribute('style'), $al)) {
                $h1->setAttribute('style', 'text-align:' . strtolower($al[1]));
            }
        }
        if ($anchor && $anchor->parentNode) {
            $anchor->parentNode->insertBefore($h1, $anchor);
            return true;
        }
        $root = $dom->documentElement;
        if ($root && $root->firstChild) { $root->insertBefore($h1, $root->firstChild); return true; }
        return false;
    }

    // wp-plugin.md#R53
    private static function overlay_h1($html) {
        if (strpos($html, self::H1_ATTR . '="1"') === false) return $html;
        $ours = '#<h1\b[^>]*' . self::H1_ATTR . '="1"[^>]*>.*?</h1\s*>#is';
        $has_text_h1 = false;
        preg_replace_callback('#<h1\b([^>]*)>(.*?)</h1\s*>#is', function ($m) use (&$has_text_h1) {
            if (strpos($m[1], self::H1_ATTR . '=') !== false) return $m[0];
            if (self::heading_text($m[2]) !== '') $has_text_h1 = true;
            return $m[0];
        }, $html);
        if ($has_text_h1) return preg_replace($ours, '', $html);
        return preg_replace_callback('#<h1\b([^>]*)>(.*?)</h1\s*>#is', function ($m) {
            if (strpos($m[1], self::H1_ATTR . '=') !== false) return $m[0];
            return '<div' . $m[1] . '>' . $m[2] . '</div>';
        }, $html);
    }

    private static function override_h1_text($post_id) {
        $ovr = self::read_headings_override($post_id);
        return ($ovr && isset($ovr['h1']) && is_string($ovr['h1'])) ? trim($ovr['h1']) : '';
    }

    // wp-plugin.md#R39
    public function start_page_overlay() {
        if (is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) return;
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) return;
        $maps = array('alt' => array(), 'loading' => array(), 'patterns' => array(), 'optimized' => array(), 'headings' => array(), 'links' => array(), 'phrases' => array(), 'priority' => array(), 'h1' => array());
        $site_alt = get_option(self::SITE_ALT_MAP);
        if (is_array($site_alt)) $maps['alt'] = $site_alt;
        $post_id = is_singular() ? (int) get_queried_object_id() : 0;
        if ($post_id && KAF_Content::post_meta_belongs_here($post_id)) {
            $maps['alt'] = array_merge($maps['alt'], self::meta_array($post_id, '_kaf_image_alt_map'));
            $maps['loading'] = self::meta_array($post_id, '_kaf_image_loading_map');
            $maps['patterns'] = self::meta_array($post_id, '_kaf_image_alt_patterns');
            $maps['optimized'] = self::meta_array($post_id, '_kaf_image_optimized_map');
            $maps['headings'] = self::text_heading_ops($post_id);
            $maps['links'] = self::meta_array($post_id, '_kaf_link_text_map');
            $maps['phrases'] = self::meta_array($post_id, '_kaf_phrase_map');
            $priority = get_post_meta($post_id, '_kaf_image_priority', true);
            if (is_string($priority) && $priority !== '') $maps['priority'] = array($priority);
            $h1_text = self::override_h1_text($post_id);
            if ($h1_text !== '') $maps['h1'] = array($h1_text);
        }
        foreach ($maps as $m) {
            if (!empty($m)) {
                $this->overlay = $maps;
                ob_start(array($this, 'apply_page_overlay'));
                return;
            }
        }
    }

    // wp-plugin.md#R54
    public static function kses_body($body, $current = '') {
        $keep = array();
        if (preg_match_all('#<style\b[^>]*>.*?</style>#is', (string) $current, $m)) $keep = array_unique($m[0]);
        $tokens = array();
        $body = preg_replace_callback('#<style\b[^>]*>.*?</style>#is', function ($mm) use ($keep, &$tokens) {
            if (!in_array($mm[0], $keep, true)) return '';
            $t = 'kafstyle' . count($tokens) . 'x';
            $tokens[$t] = $mm[0];
            return '<!--' . $t . '-->';
        }, (string) $body);
        $clean = wp_kses_post($body);
        foreach ($tokens as $t => $style) $clean = str_replace('<!--' . $t . '-->', $style, $clean);
        return $clean;
    }

    public static function clean_text($value) {
        $value = wp_check_invalid_utf8((string) $value);
        $value = wp_strip_all_tags(wp_pre_kses_less_than($value), true);
        return trim(preg_replace('/[\r\n\t ]+/', ' ', $value));
    }

    private static function meta_array($post_id, $key) {
        $value = get_post_meta($post_id, $key, true);
        return is_array($value) ? $value : array();
    }

    private static function read_headings_override($post_id) {
        $raw = get_post_meta($post_id, '_kaf_headings_override', true);
        if (empty($raw)) return null;
        $raw = preg_replace('/(?<!\\\\)u([0-9a-fA-F]{4})/', '\\\\u$1', $raw);
        $ovr = json_decode($raw, true);
        return is_array($ovr) ? $ovr : null;
    }

    private static function heading_text($html) {
        $text = html_entity_decode(wp_strip_all_tags((string) $html), ENT_QUOTES, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private static function text_heading_ops($post_id) {
        $ovr = self::read_headings_override($post_id);
        if (!$ovr) return array();
        $ops = array();
        $looks = array();
        if (isset($ovr['keep_style']) && is_array($ovr['keep_style'])) {
            foreach ($ovr['keep_style'] as $t => $css) {
                if (is_string($css)) $looks[self::heading_text($t)] = self::safe_look($css);
            }
        }
        foreach ($ovr as $key => $val) {
            if (preg_match('/^change_(h[1-6])_to_(h[1-6])$/', $key, $m)) {
                $kind = 'change'; $from = $m[1]; $to = $m[2];
            } elseif (preg_match('/^remove_(h[1-6])_by_text$/', $key, $m)) {
                $kind = 'remove'; $from = $m[1]; $to = null;
            } else {
                continue;
            }
            foreach ((array) $val as $text) {
                if (!is_string($text)) continue;
                $text = self::heading_text($text);
                if ($text !== '') $ops[] = array($kind, $from, $to, $text, ($kind === 'change' && isset($looks[$text])) ? $looks[$text] : '');
            }
        }
        return $ops;
    }

    public function apply_page_overlay($html) {
        if (!is_string($html) || $html === '' || !is_array($this->overlay) || stripos($html, '<html') === false) return $html;
        $maps = $this->overlay;
        if (!empty($maps['h1'])) {
            $html = self::overlay_h1($html);
        }
        if (!empty($maps['alt']) || !empty($maps['loading']) || !empty($maps['patterns']) || !empty($maps['optimized'])) {
            $html = self::overlay_images($html, $maps['alt'], $maps['loading'], $maps['patterns'], $maps['optimized']);
        }
        if (!empty($maps['headings'])) {
            $html = self::overlay_headings($html, $maps['headings']);
        }
        if (!empty($maps['links'])) {
            $html = self::overlay_links($html, $maps['links']);
        }
        if (!empty($maps['phrases'])) {
            $html = self::overlay_phrases($html, $maps['phrases']);
        }
        if (!empty($maps['priority'])) {
            $html = self::overlay_priority($html, $maps['priority'][0]);
        }
        return $html;
    }

    private static function overlay_priority($html, $src) {
        $hit = false;
        $html = preg_replace_callback('#<img\b([^>]*?)(/?)>#i', function ($m) use ($src, &$hit) {
            if ($hit) return $m[0];
            list($img_src, $js_lazy) = self::image_identity($m[1]);
            if (html_entity_decode($img_src, ENT_QUOTES, 'UTF-8') !== $src || $js_lazy) return $m[0];
            $hit = true;
            $attrs = self::write_attr($m[1], 'fetchpriority', 'high');
            if (preg_match('/\bloading=["\']?lazy/i', $attrs)) $attrs = self::write_attr($attrs, 'loading', 'eager');
            return '<img' . $attrs . $m[2] . '>';
        }, $html);
        if (!$hit || stripos($html, 'rel="preload" as="image" href="' . esc_url($src) . '"') !== false) return $html;
        $link = '<link rel="preload" as="image" href="' . esc_url($src) . '" fetchpriority="high" />' . "\n";
        $pos = stripos($html, '</head>');
        return $pos === false ? $html : substr_replace($html, $link, $pos, 0);
    }

    // wp-plugin.md#R42
    private static function link_key($href) {
        $href = html_entity_decode(trim((string) $href), ENT_QUOTES, 'UTF-8');
        $path = (string) wp_parse_url($href, PHP_URL_PATH);
        $query = (string) wp_parse_url($href, PHP_URL_QUERY);
        return rtrim($path, '/') . ($query !== '' ? '?' . $query : '');
    }

    private static function overlay_links($html, $links) {
        $by_href = array();
        foreach ($links as $item) {
            if (!is_array($item) || empty($item['href']) || !isset($item['from'], $item['to'])) continue;
            $from = self::heading_text($item['from']);
            if ($from === '' || trim((string) $item['to']) === '') continue;
            $by_href[self::link_key($item['href'])][$from] = (string) $item['to'];
        }
        if (empty($by_href)) return $html;
        return preg_replace_callback('#<a\b([^>]*)>(.*?)</a>#is', function ($m) use ($by_href) {
            $key = self::link_key(self::read_attr($m[1], 'href'));
            if (!isset($by_href[$key])) return $m[0];
            $text = self::heading_text($m[2]);
            if (!isset($by_href[$key][$text])) return $m[0];
            $to = esc_html($by_href[$key][$text]);
            if (strpos($m[2], '<') === false) return '<a' . $m[1] . '>' . $to . '</a>';
            $inner = preg_replace_callback('/>([^<]*)</', function ($t) use ($text, $to) {
                return self::heading_text($t[1]) === $text ? '>' . $to . '<' : $t[0];
            }, '>' . $m[2] . '<');
            return '<a' . $m[1] . '>' . substr($inner, 1, -1) . '</a>';
        }, $html);
    }

    private function apply_link_texts($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $links = isset($row['links']) && is_array($row['links']) ? $row['links'] : array();
            if (empty($links)) { $skipped++; continue; }
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $map = self::meta_array($post_id, '_kaf_link_text_map');
            foreach ($links as $l) {
                $href = esc_url_raw($l['href'] ?? '');
                $from = self::clean_text($l['from'] ?? '');
                $to = self::clean_text($l['to'] ?? '');
                if ($href === '' || $from === '' || $to === '') continue;
                $map[md5(self::link_key($href) . '|' . $from)] = array('href' => $href, 'from' => $from, 'to' => $to);
            }
            update_post_meta($post_id, '_kaf_link_text_map', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    // wp-plugin.md#R48
    const PHRASE_SKIP_TAGS = 'script|style|textarea|noscript|template|title|svg';
    const PHRASE_INLINE_TAGS = 'a|abbr|b|bdi|bdo|cite|code|data|dfn|em|font|i|kbd|mark|q|s|samp|small|span|strong|sub|sup|time|u|var';

    private static function phrase_pattern($from) {
        $words = preg_split('/[\s\x{00A0}]+/u', self::heading_text($from), -1, PREG_SPLIT_NO_EMPTY);
        if (empty($words)) return null;
        return '/' . implode('[\s\x{00A0}]+', array_map(function ($w) { return preg_quote($w, '/'); }, $words)) . '/u';
    }

    const PHRASE_META_KEYS = array('description', 'og:description', 'twitter:description');

    private static function replace_pairs($text, $pairs) {
        foreach ($pairs as $pair) {
            $to = $pair[1];
            $text = preg_replace_callback($pair[0], function () use ($to) { return $to; }, $text);
        }
        return $text;
    }

    private static function overlay_meta_phrases($head, $pairs) {
        return preg_replace_callback('#<meta\b[^>]*>#i', function ($m) use ($pairs) {
            $name = self::read_attr($m[0], 'name');
            $key = strtolower($name !== '' ? $name : self::read_attr($m[0], 'property'));
            if (!in_array($key, self::PHRASE_META_KEYS, true)) return $m[0];
            if (!preg_match('/\bcontent=(["\'])(.*?)\1/is', $m[0], $c)) return $m[0];
            $text = html_entity_decode($c[2], ENT_QUOTES, 'UTF-8');
            $out = self::replace_pairs($text, $pairs);
            if ($out === $text) return $m[0];
            return str_replace($c[0], 'content=' . $c[1] . esc_attr($out) . $c[1], $m[0]);
        }, $head);
    }

    private static function replace_across($texts, $pairs) {
        foreach ($pairs as $pair) {
            $joined = implode('', $texts);
            if (!preg_match_all($pair[0], $joined, $found, PREG_OFFSET_CAPTURE)) continue;
            $starts = array();
            $at = 0;
            foreach ($texts as $k => $t) { $starts[$k] = $at; $at += strlen($t); }
            $count = count($texts);
            $part_at = function ($pos) use ($starts, $count) {
                $k = 0;
                while ($k + 1 < $count && $starts[$k + 1] <= $pos) $k++;
                return $k;
            };
            foreach (array_reverse($found[0]) as $hit) {
                $s = $hit[1];
                $e = $s + strlen($hit[0]);
                if ($e === $s) continue;
                $first = $part_at($s);
                for ($k = $part_at($e - 1); $k >= $first; $k--) {
                    $from = max($s, $starts[$k]) - $starts[$k];
                    $to = min($e, $starts[$k] + strlen($texts[$k])) - $starts[$k];
                    $texts[$k] = substr($texts[$k], 0, $from) . ($k === $first ? $pair[1] : '') . substr($texts[$k], $to);
                }
            }
        }
        return $texts;
    }

    private static function overlay_phrases($html, $phrases) {
        $pairs = array();
        $meta_pairs = array();
        foreach ($phrases as $item) {
            if (!is_array($item) || !isset($item['from'], $item['to'])) continue;
            $pattern = self::phrase_pattern($item['from']);
            $to = trim((string) $item['to']);
            if ($pattern === null || $to === '') continue;
            $pairs[] = array($pattern, $to);
            if (!empty($item['meta'])) $meta_pairs[] = array($pattern, $to);
        }
        $body = stripos($html, '<body');
        if (empty($pairs) || $body === false) return $html;
        $parts = preg_split('/(<!--.*?-->|<[^>]*>)/s', substr($html, $body), -1, PREG_SPLIT_DELIM_CAPTURE);
        $runs = array();
        $run = array();
        $skip = null;
        foreach ($parts as $i => $part) {
            if ($part === '') continue;
            if ($part[0] === '<') {
                if (strpos($part, '<!--') === 0) continue;
                $name = preg_match('#^</?([a-z0-9]+)\b#i', $part, $m) ? strtolower($m[1]) : '';
                if ($skip === null && $part[1] !== '/' && preg_match('#^(' . self::PHRASE_SKIP_TAGS . ')$#', $name)) {
                    if (!empty($run)) $runs[] = $run;
                    $run = array();
                    $skip = $name;
                    continue;
                }
                if ($skip !== null) {
                    if (preg_match('#^</' . $skip . '\s*>#i', $part)) $skip = null;
                    continue;
                }
                if (!preg_match('#^(' . self::PHRASE_INLINE_TAGS . ')$#', $name)) {
                    if (!empty($run)) $runs[] = $run;
                    $run = array();
                }
                continue;
            }
            if ($skip === null) $run[] = $i;
        }
        if (!empty($run)) $runs[] = $run;
        foreach ($runs as $run) {
            $before = array();
            foreach ($run as $i) $before[] = html_entity_decode($parts[$i], ENT_QUOTES, 'UTF-8');
            $after = self::replace_across($before, $pairs);
            foreach ($run as $k => $i) {
                if ($after[$k] !== $before[$k]) $parts[$i] = esc_html($after[$k]);
            }
        }
        $head = substr($html, 0, $body);
        if (!empty($meta_pairs)) $head = self::overlay_meta_phrases($head, $meta_pairs);
        return $head . implode('', $parts);
    }

    private $phrase_posts = array();

    private function apply_phrase_texts($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $phrases = isset($row['phrases']) && is_array($row['phrases']) ? $row['phrases'] : array();
            if (!$post_id) {
                if (empty($phrases)) { $skipped++; } else { $errors[] = self::unresolved_row($row); }
                continue;
            }
            if (!get_post($post_id)) { $skipped++; continue; }
            $first = !isset($this->phrase_posts[$post_id]);
            $this->phrase_posts[$post_id] = true;
            $map = $first ? array() : self::meta_array($post_id, '_kaf_phrase_map');
            if (empty($phrases)) {
                if ($first && get_post_meta($post_id, '_kaf_phrase_map', true) !== '') {
                    delete_post_meta($post_id, '_kaf_phrase_map');
                    $applied++;
                } else {
                    $skipped++;
                }
                continue;
            }
            foreach ($phrases as $p) {
                $from = self::clean_text($p['from'] ?? '');
                $to = self::clean_text($p['to'] ?? '');
                if ($from === '' || $to === '' || self::phrase_pattern($from) === null) continue;
                $map[md5(self::heading_text($from))] = array('from' => $from, 'to' => $to, 'meta' => !empty($p['meta']));
            }
            update_post_meta($post_id, '_kaf_phrase_map', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    // wp-plugin.md#R43
    const CONTENT_BLOCK_POSITIONS = array('kaf-tldr' => 'start', 'kaf-updated' => 'start', 'kaf-conclusion' => 'end', 'kaf-cta' => 'end');

    private function apply_content_blocks($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $blocks = isset($row['blocks']) && is_array($row['blocks']) ? $row['blocks'] : array();
            $replace = !empty($row['replace']);
            if (empty($blocks) && !$replace) { $skipped++; continue; }
            if (!$post_id) {
                if (empty($blocks)) { $skipped++; continue; }
                $errors[] = self::unresolved_row($row);
                continue;
            }
            if (!get_post($post_id)) { $skipped++; continue; }
            $current = self::meta_array($post_id, '_kaf_content_blocks');
            $map = $replace ? array() : $current;
            $wrote = false;
            foreach ($blocks as $b) {
                $id = is_array($b) && isset($b['id']) ? (string) $b['id'] : '';
                if (!isset(self::CONTENT_BLOCK_POSITIONS[$id])) continue;
                $html = trim(wp_kses_post((string) ($b['html'] ?? '')));
                if ($html === '') continue;
                $map[$id] = $html;
                $wrote = true;
            }
            if (!$wrote && $map === $current) { $skipped++; continue; }
            if (empty($map)) delete_post_meta($post_id, '_kaf_content_blocks');
            else update_post_meta($post_id, '_kaf_content_blocks', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    public function render_content_blocks($content) {
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) return $content;
        if (!is_singular() || !in_the_loop() || !is_main_query()) return $content;
        $post_id = (int) get_the_ID();
        if ($post_id <= 0 || $post_id !== (int) get_queried_object_id() || !KAF_Content::post_meta_belongs_here($post_id)) return $content;
        return self::wrap_content_blocks((string) $content, self::meta_array($post_id, '_kaf_content_blocks'));
    }

    public static function wrap_content_blocks($content, $map) {
        $start = ''; $end = '';
        foreach (self::CONTENT_BLOCK_POSITIONS as $id => $pos) {
            if (empty($map[$id]) || !is_string($map[$id])) continue;
            if (strpos($content, 'data-kaf-block="' . $id . '"') !== false) continue;
            $block = '<div class="kaf-block" data-kaf-block="' . esc_attr($id) . '">' . wp_kses_post($map[$id]) . '</div>';
            if ($id === 'kaf-cta') {
                $block = '<style>.kaf-block[data-kaf-block="kaf-cta"]{margin:1.5em 0}.kaf-block[data-kaf-block="kaf-cta"] a.cta{display:inline-block;padding:12px 24px;border-radius:6px;border:2px solid currentColor;background:transparent;color:inherit;text-decoration:none;font-weight:600}</style>' . $block;
            }
            if ($pos === 'start') $start .= $block; else $end .= $block;
        }
        // wp-plugin.md#R53
        $align = self::content_alignment($content);
        if ($align !== '') {
            $start = str_replace('<div class="kaf-block"', '<div style="text-align:' . $align . '" class="kaf-block"', $start);
            $end = str_replace('<div class="kaf-block"', '<div style="text-align:' . $align . '" class="kaf-block"', $end);
        }
        if ($start !== '' && preg_match('#<p[\s>]#i', $content, $m, PREG_OFFSET_CAPTURE)) {
            return substr_replace($content, $start, $m[0][1], 0) . $end;
        }
        return $start . $content . $end;
    }

    private static function content_alignment($content) {
        if (!preg_match('#<p\b([^>]*)>#i', (string) $content, $m)) return '';
        if (preg_match('/text-align\s*:\s*(center|right)/i', $m[1], $a)) return strtolower($a[1]);
        if (preg_match('/class=(["\'])[^"\']*\b(?:has-text-align-|text-|align)(center|right)\b/i', $m[1], $a)) return strtolower($a[2]);
        return '';
    }

    private static function read_attr($attrs, $name) {
        return preg_match('/\b' . preg_quote($name, '/') . '=(["\'])(.*?)\1/i', $attrs, $m) ? $m[2] : '';
    }

    private static function image_identity($attrs) {
        $src = self::read_attr($attrs, 'src');
        $lazy_src = self::read_attr($attrs, 'data-lazy-src');
        if ($lazy_src === '') $lazy_src = self::read_attr($attrs, 'data-src');
        $js_lazy = $lazy_src !== '' || (bool) preg_match('/\bclass=(["\'])[^"\']*\b(lazyload|lazyloaded|lazy|perfmatters-lazy|rocket-lazyload|litespeed-loaded)\b/i', $attrs);
        if (($src === '' || stripos($src, 'data:') === 0) && $lazy_src !== '') $src = $lazy_src;
        return array($src, $js_lazy);
    }

    private static function overlay_images($html, $alt_map, $loading_map, $alt_patterns, $optimized_map) {
        $pattern_used = array();
        $base_map = array();
        foreach ($alt_map as $key => $value) {
            $base = self::image_size_base($key);
            if (!isset($base_map[$base])) $base_map[$base] = $value;
        }
        return preg_replace_callback('#<img\b([^>]*?)(/?)>#i', function ($m) use ($alt_map, $base_map, $loading_map, $alt_patterns, $optimized_map, &$pattern_used) {
            $attrs = $m[1];
            list($src, $js_lazy) = self::image_identity($attrs);
            if ($src === '' || stripos($src, 'data:') === 0) return $m[0];

            $has_alt = (bool) preg_match('/\balt=(["\'])(?!\1).*?\1/', $attrs);
            $mapped_alt = isset($alt_map[$src]) ? $alt_map[$src] : ($has_alt ? null : self::alt_for_src($alt_map, $base_map, $src));
            if ($mapped_alt !== null) {
                $attrs = self::write_alt_attr($attrs, $mapped_alt);
                $has_alt = true;
            }
            if (!$has_alt) {
                foreach ($alt_patterns as $i => $pat) {
                    $needle = isset($pat['needle']) ? $pat['needle'] : null;
                    if ($needle !== null && $needle !== '' && stripos($src, $needle) === false) continue;
                    if (empty($pat['all']) && !empty($pattern_used[$i])) continue;
                    $alt = isset($pat['alt']) ? $pat['alt'] : '';
                    if ($alt === '') continue;
                    $attrs = self::write_alt_attr($attrs, $alt);
                    $pattern_used[$i] = true;
                    break;
                }
            }
            if (isset($loading_map[$src]) && !$js_lazy && !preg_match('/\bloading=/i', $attrs)) {
                $attrs .= ' loading="' . esc_attr($loading_map[$src]) . '"';
            }
            if (isset($optimized_map[$src]) && !empty($optimized_map[$src]['url'])) {
                $attrs = self::write_attr($attrs, 'src', esc_url_raw($optimized_map[$src]['url']));
                $attrs = self::drop_attr($attrs, 'srcset');
                $attrs = self::drop_attr($attrs, 'sizes');
                if (!empty($optimized_map[$src]['width'])) $attrs = self::write_attr($attrs, 'width', (int) $optimized_map[$src]['width']);
                if (!empty($optimized_map[$src]['height'])) $attrs = self::write_attr($attrs, 'height', (int) $optimized_map[$src]['height']);
            }
            return '<img' . $attrs . $m[2] . '>';
        }, $html);
    }

    private static function overlay_headings($html, $ops) {
        foreach ($ops as $op) {
            list($kind, $from, $to, $text) = $op;
            $look = isset($op[4]) ? (string) $op[4] : '';
            $html = preg_replace_callback('#<' . $from . '\b([^>]*)>(.*?)</' . $from . '\s*>#is', function ($m) use ($kind, $to, $text, $look) {
                if (self::heading_text($m[2]) !== $text) return $m[0];
                if ($kind === 'remove') return '';
                $attrs = $m[1];
                if ($look !== '') {
                    $own = self::read_attr($attrs, 'style');
                    $attrs = self::write_attr($attrs, 'style', $look . ($own !== '' ? ';' . $own : ''));
                }
                return '<' . $to . $attrs . '>' . $m[2] . '</' . $to . '>';
            }, $html);
        }
        return $html;
    }

    // wp-plugin.md#R55
    const LOOK_PROPS = array('font-family', 'font-size', 'font-weight', 'line-height', 'letter-spacing', 'text-transform', 'color', 'margin-top', 'margin-bottom');

    private static function safe_look($css) {
        $out = array();
        foreach (explode(';', (string) $css) as $part) {
            $i = strpos($part, ':');
            if ($i === false || $i < 1) continue;
            $prop = strtolower(trim(substr($part, 0, $i)));
            $val = trim(substr($part, $i + 1));
            if (!in_array($prop, self::LOOK_PROPS, true) || $val === '' || preg_match('/[<>{}\\\\]|url\(|expression/i', $val)) continue;
            $out[] = $prop . ':' . $val;
        }
        return implode(';', $out);
    }

    public function maybe_remove_core_canonical() {
        if (KAF_Content::active_seo_framework()) return;
        if (!is_singular()) return;
        global $post;
        if (!$post) return;
        // wp-plugin.md#R15
        if (!KAF_Content::post_meta_belongs_here($post->ID)) return;
        $kaf_canonical = get_post_meta($post->ID, '_kaf_canonical', true);
        if (!empty($kaf_canonical) && KAF_Content::canonical_belongs_here($kaf_canonical)) {
            remove_action('wp_head', 'rel_canonical');
        }
    }

    public function apply_batch($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return new WP_Error('invalid_body', 'JSON body bekleniyor.', array('status' => 400));
        }

        $batch_id = isset($body['batchId']) ? sanitize_text_field($body['batchId']) : 'batch-' . time();

        $this->current_batch_id = $batch_id;

        $results = array();
        $categories = array(
            'titles'           => 'apply_titles',
            'descriptions'     => 'apply_descriptions',
            'og_titles'        => 'apply_og_titles',
            'og_descriptions'  => 'apply_og_descriptions',
            'canonicals'       => 'apply_canonicals',
            'meta_robots'      => 'apply_meta_robots',
            'headings'         => 'apply_headings',
            'image_alts'       => 'apply_image_alts',
            'schemas'          => 'apply_schemas',

            'removals'             => 'apply_removals',
            'image_loading'        => 'apply_image_loading',
            'meta_injects'         => 'apply_meta_injects',
            'lang_code'            => 'apply_lang_code',

            'hreflang_self'        => 'apply_hreflang_self',
            'image_alt_by_src'     => 'apply_image_alt_by_src',
            'image_alt_patterns'   => 'apply_image_alt_patterns',
            'image_loading_by_src' => 'apply_image_loading_by_src',
            'image_priority'       => 'apply_image_priority',
            'image_optimize'       => 'apply_image_optimize',

            'url_redirects'        => 'apply_url_redirects',
            'business_info'        => 'apply_business_info',
            'post_slug'            => 'apply_post_slug',

            'internal_links'       => 'apply_related_links',
            'link_texts'           => 'apply_link_texts',
            'phrase_texts'         => 'apply_phrase_texts',
            'content_blocks'       => 'apply_content_blocks',

            'content_body'         => 'apply_content_body',
            'page_create'          => 'apply_page_create',
            'post_status_update'   => 'apply_post_status_update',

            'security_headers'     => 'apply_security_headers',
            'custom_css'           => 'apply_custom_css',
        );

        $diffs_by_post = array();

        foreach ($categories as $key => $method) {
            if (!isset($body[$key]) || !is_array($body[$key])) {
                continue;
            }
            $rows = array_slice($body[$key], 0, self::BATCH_CAP);

            $snapshot = $this->capture_pre_post_meta($key, $rows);
            // wp-plugin.md#R26
            self::capture_mirror_pristine($key, $snapshot);
            KAF_Content::capture_pristine_batch($key, $snapshot);

            $results[$key] = $this->$method($rows);

            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $pid = $this->resolve_post_id($row);
                if ($pid <= 0) continue;
                $before = array_key_exists($pid, $snapshot) ? $snapshot[$pid] : null;
                $after  = $this->extract_after_value($key, $row);
                if ($before === null && $after === null) continue;
                if (!isset($diffs_by_post[$pid])) $diffs_by_post[$pid] = array();
                $diffs_by_post[$pid][] = array(
                    'category' => $key,
                    'before'   => $before,
                    'after'    => $after,
                );
            }
        }

        if (class_exists('KAF_Health')) {
            KAF_Health::record_batch($batch_id, $results);
        }

        self::record_history($batch_id, $body, array_keys($categories), $diffs_by_post);
        if (isset($body['_meta']) && is_array($body['_meta'])) {
            self::record_state($body['_meta']);
        }

        return array(
            'success'  => true,
            'batchId'  => $batch_id,
            'results'  => $results,
        );
    }

    private static $meta_field_map = array(
        'titles'              => '_kaf_seo_title',
        'descriptions'        => '_kaf_seo_description',
        'og_titles'           => '_kaf_og_title',
        'og_descriptions'     => '_kaf_og_description',
        'canonicals'          => '_kaf_canonical',
        'meta_robots'         => '_kaf_meta_robots',
        'headings'            => '_kaf_headings_override',
        'schemas'             => '_kaf_schema_jsonld',
        'image_alts'          => '_wp_attachment_image_alt',
        'link_texts'          => '_kaf_link_text_map',
        'phrase_texts'        => '_kaf_phrase_map',
        'content_blocks'      => '_kaf_content_blocks',
    );

    private function capture_pre_post_meta($category, $rows) {
        $snap = array();
        if (!is_array($rows)) return $snap;

        if ($category === 'post_slug') {
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $pid = $this->resolve_post_id($row);
                if ($pid <= 0) continue;
                $p = get_post($pid);
                $snap[$pid] = $p ? (string) $p->post_name : '';
            }
            return $snap;
        }
        if ($category === 'content_body') {
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $pid = $this->resolve_post_id($row);
                if ($pid <= 0) continue;
                $p = get_post($pid);
                $snap[$pid] = $p ? (string) $p->post_content : '';
            }
            return $snap;
        }

        if (!isset(self::$meta_field_map[$category])) return $snap;
        $meta_key = self::$meta_field_map[$category];

        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $pid = isset($row['attachment_id']) ? (int) $row['attachment_id'] : $this->resolve_post_id($row);
            if ($pid <= 0) continue;
            $val = get_post_meta($pid, $meta_key, true);
            $snap[$pid] = $val;
        }
        return $snap;
    }

    private static function encode_json_ld($json_ld) {
        return wp_json_encode($json_ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function extract_after_value($category, $row) {
        if (!is_array($row)) return null;
        switch ($category) {
            case 'titles':
            case 'descriptions':
            case 'og_titles':
            case 'og_descriptions':
            case 'canonicals':
            case 'meta_robots':
                return isset($row['value']) ? (string) $row['value'] : null;
            case 'image_alts':
                return isset($row['alt']) ? (string) $row['alt'] : null;
            case 'headings':
                $h = array();
                if (isset($row['h1']))      $h['h1'] = $row['h1'];
                if (isset($row['h2_list'])) $h['h2_list'] = $row['h2_list'];
                if (isset($row['h3_list'])) $h['h3_list'] = $row['h3_list'];
                return wp_json_encode($h);
            case 'schemas':
                return isset($row['json_ld']) ? self::encode_json_ld($row['json_ld']) : null;
            case 'post_slug':
                return isset($row['slug']) ? (string) $row['slug'] : null;
            case 'content_blocks':
                return isset($row['blocks']) ? wp_json_encode($row['blocks']) : null;
            case 'content_body':
                return isset($row['content']) ? (string) $row['content'] : (isset($row['html']) ? (string) $row['html'] : null);
            default:
                return null;
        }
    }

    public static function record_history($batch_id, $body, $known_categories, $diffs_by_post = array()) {
        if (!is_array($body) || !is_array($known_categories)) return;

        $touched = array();
        foreach ($known_categories as $cat) {
            if (!isset($body[$cat]) || !is_array($body[$cat])) continue;
            foreach ($body[$cat] as $row) {
                if (!is_array($row)) continue;
                $pid = 0;
                if (isset($row['post_id']))           $pid = (int) $row['post_id'];
                elseif (isset($row['attachment_id'])) $pid = (int) $row['attachment_id'];
                elseif (isset($row['id']))            $pid = (int) $row['id'];
                // wp-plugin.md#R17
                elseif (!empty($row['url']))          $pid = KAF_Content::resolve_post_id_for_url((string) $row['url']);
                if ($pid <= 0) continue;
                if (!isset($touched[$pid])) $touched[$pid] = array();
                if (!in_array($cat, $touched[$pid], true)) $touched[$pid][] = $cat;
            }
        }

        $pages = array();
        foreach ($touched as $pid => $cats) {
            $post = get_post($pid);
            $pages[] = array(
                'post_id'    => $pid,
                'title'      => $post ? $post->post_title : ('#' . $pid),
                'url'        => $post ? get_permalink($pid) : '',
                'post_type'  => $post ? $post->post_type : '',
                'categories' => array_values($cats),
                'mutations'  => isset($diffs_by_post[$pid]) ? $diffs_by_post[$pid] : array(),
            );
        }

        if (empty($pages)) return;

        $entry = array(
            'batchId' => $batch_id,
            'at'      => gmdate('c'),
            'count'   => count($pages),
            'pages'   => $pages,
        );

        $raw  = get_option('kaf_mutation_history', '');
        $hist = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($hist)) $hist = array();

        array_unshift($hist, $entry);

        $hist = self::prune_history_inline($hist);

        update_option('kaf_mutation_history', wp_json_encode($hist), false);

        if (class_exists('KAF_History')) {
            KAF_History::invalidate_cache();
        }
    }

    public static function prune_history_inline($hist) {
        if (!is_array($hist)) return array();
        $cutoff = time() - (7 * 86400);
        $out = array();
        foreach ($hist as $entry) {
            if (!is_array($entry)) continue;
            $at = isset($entry['at']) ? strtotime($entry['at']) : 0;
            if ($at <= 0 || $at >= $cutoff) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    // wp-plugin.md#R26
    public function restore_pristine($request) {
        $params = $request->get_params();
        $post_id = isset($params['post_id']) ? (int) $params['post_id'] : 0;
        if ($post_id <= 0 && !empty($params['url'])) {
            $post_id = KAF_Content::resolve_post_id_for_url($params['url']);
        }
        if ($post_id <= 0 || !get_post($post_id)) {
            return new WP_Error('post_not_found', 'İçerik bulunamadı.', array('status' => 404));
        }

        $istenen = (isset($params['categories']) && is_array($params['categories']))
            ? array_map('strval', $params['categories'])
            : null;
        $sonuc = self::restore_post_pristine($post_id, $istenen);

        return new WP_REST_Response(array(
            'success'  => true,
            'post_id'  => $post_id,
            'restored' => $sonuc['restored'],
            'skipped'  => $sonuc['skipped'],
        ), 200);
    }

    // wp-plugin.md#R41
    public static function restore_post_pristine($post_id, $categories = null) {
        $post_id = (int) $post_id;
        $istenen = is_array($categories) ? $categories : KAF_Content::pristine_categories($post_id);

        $geri = array(); $atlanan = array();
        foreach ($istenen as $kategori) {
            if (strpos((string) $kategori, self::MIRROR_PRISTINE_PREFIX) === 0) continue;
            $deger = KAF_Content::read_pristine($post_id, $kategori);
            if ($deger === null) { $atlanan[] = $kategori; continue; }

            if ($kategori === 'content_body') {
                KAF_Content::update_post(array('ID' => $post_id, 'post_content' => KAF_Content::keep_related_block($deger, get_post_field('post_content', $post_id))), true);
            } elseif ($kategori === 'post_slug') {
                KAF_Content::update_post(array('ID' => $post_id, 'post_name' => sanitize_title((string) $deger)), true);
            } elseif (isset(self::$meta_field_map[$kategori])) {
                self::restore_framework_meta($post_id, $kategori, $deger);
            } else {
                $atlanan[] = $kategori; continue;
            }
            $geri[] = $kategori;
        }
        return array('restored' => $geri, 'skipped' => $atlanan);
    }

    public function restore_batch($request) {
        $body = is_array($request) ? $request : (method_exists($request, 'get_json_params') ? $request->get_json_params() : array());
        if (!is_array($body)) {
            return new WP_Error('invalid_body', 'JSON body bekleniyor.', array('status' => 400));
        }
        $batch_id = isset($body['batchId']) ? sanitize_text_field((string) $body['batchId']) : '';
        if ($batch_id === '') {
            return new WP_Error('invalid_batch', 'batchId zorunlu.', array('status' => 400));
        }

        // wp-plugin.md#R52
        if (!empty($body['overlays_only'])) {
            $overlays_removed = array();
            $rows = isset($body['remove_overlays']) && is_array($body['remove_overlays']) ? $body['remove_overlays'] : array();
            foreach ($rows as $row) {
                if (!is_array($row) || empty($row['url']) || !isset($row['categories']) || !is_array($row['categories'])) continue;
                $path = KAF_Content::normalize_kaf_path((string) $row['url']);
                if ($path === '') continue;
                $cats = array_map('sanitize_key', array_map('strval', $row['categories']));
                $values = isset($row['values']) && is_array($row['values']) ? $row['values'] : array();
                $originals = isset($row['originals']) && is_array($row['originals']) ? $row['originals'] : array();
                $overlays_removed[$path] = $this->remove_overlays_for_url((string) $row['url'], $cats, $values, $originals);
            }
            return array(
                'success' => true,
                'batchId' => $batch_id,
                'restored' => 0,
                'overlays_removed' => (object) $overlays_removed,
            );
        }

        // wp-plugin.md#R24
        $only_paths = array();
        if (isset($body['urls']) && is_array($body['urls'])) {
            foreach ($body['urls'] as $u) {
                $p = KAF_Content::normalize_kaf_path((string) $u);
                if ($p !== '') $only_paths[$p] = true;
            }
            if (empty($only_paths)) {
                return new WP_Error('invalid_urls', 'urls[] cozumlenemedi.', array('status' => 400));
            }
        }

        // wp-plugin.md#R45
        $only_cats = array();
        if (isset($body['categories']) && is_array($body['categories'])) {
            foreach ($body['categories'] as $c) {
                $c = sanitize_key((string) $c);
                if ($c !== '') $only_cats[$c] = true;
            }
        }

        $raw  = get_option('kaf_mutation_history', '');
        $hist = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($hist)) $hist = array();

        $hist = self::prune_history_inline($hist);

        $supported = self::$meta_field_map;
        $restored = 0;
        $skipped_no_data = 0;
        $skipped_unsupported = 0;
        $matched = false;
        $remaining = array();

        foreach ($hist as $entry) {
            $eid = isset($entry['batchId']) ? (string) $entry['batchId'] : '';
            if ($eid !== $batch_id) {
                $remaining[] = $entry;
                continue;
            }
            $matched = true;
            $pages = isset($entry['pages']) && is_array($entry['pages']) ? $entry['pages'] : array();
            $kept_pages = array();

            foreach ($pages as $page) {
                $post_id = isset($page['post_id']) ? intval($page['post_id']) : 0;
                if ($post_id <= 0) continue;
                if (!empty($only_paths)) {
                    $page_url = isset($page['url']) ? (string) $page['url'] : '';
                    if ($page_url === '') $page_url = (string) get_permalink($post_id);
                    $page_path = KAF_Content::normalize_kaf_path($page_url);
                    if (!isset($only_paths[$page_path])) { $kept_pages[] = $page; continue; }
                }
                $muts = isset($page['mutations']) && is_array($page['mutations']) ? $page['mutations'] : array();
                $kept_muts = array();

                foreach ($muts as $mut) {
                    $cat = isset($mut['category']) ? (string) $mut['category'] : '';
                    if (!empty($only_cats) && !isset($only_cats[$cat])) { $kept_muts[] = $mut; continue; }
                    $before = array_key_exists('before', $mut) ? $mut['before'] : null;

                    if ($before === null) { $skipped_no_data++; continue; }

                    if ($cat === 'post_slug') {
                        KAF_Content::update_post(array('ID' => $post_id, 'post_name' => sanitize_title((string) $before)));
                        $restored++;
                        continue;
                    }
                    if ($cat === 'content_body') {
                        KAF_Content::update_post(array('ID' => $post_id, 'post_content' => KAF_Content::keep_related_block($before, get_post_field('post_content', $post_id))));
                        $restored++;
                        continue;
                    }
                    if (isset($supported[$cat])) {
                        self::restore_framework_meta($post_id, $cat, $before);
                        $restored++;
                        continue;
                    }

                    $skipped_unsupported++;
                }
                if (!empty($kept_muts)) {
                    $page['mutations'] = $kept_muts;
                    $kept_pages[] = $page;
                }
            }

            if (!empty($kept_pages)) {
                $entry['pages'] = $kept_pages;
                $entry['count'] = count($kept_pages);
                $remaining[] = $entry;
            }
        }

        $url_restored = 0;
        if (empty($only_cats) || isset($only_cats['titles'])) {
            $url_restored = empty($only_paths) ? $this->restore_url_titles($batch_id) : $this->restore_url_titles_for($batch_id, $only_paths);
        }
        if ($url_restored > 0) { $restored += $url_restored; $matched = true; }

        update_option('kaf_mutation_history', wp_json_encode($remaining), false);

        if (class_exists('KAF_History')) {
            KAF_History::invalidate_cache();
        }

        return array(
            'success' => true,
            'batchId' => $batch_id,
            'matched' => $matched,
            'restored' => $restored,
            'skipped_no_data' => $skipped_no_data,
            'skipped_unsupported' => $skipped_unsupported,
        );
    }

    const REMOVABLE_OVERLAYS = array('titles', 'descriptions', 'og_titles', 'og_descriptions', 'canonicals', 'meta_robots', 'headings', 'schemas');

    private static $overlay_url_maps = array(
        'titles'          => '_kaf_url_titles',
        'descriptions'    => '_kaf_url_descriptions',
        'og_titles'       => '_kaf_url_og_titles',
        'og_descriptions' => '_kaf_url_og_descriptions',
        'canonicals'      => '_kaf_url_canonicals',
        'schemas'         => '_kaf_url_schemas',
    );

    // wp-plugin.md#R52
    private function remove_overlays_for_url($url, $categories, $values = array(), $originals = array()) {
        $cats = array_values(array_intersect(self::REMOVABLE_OVERLAYS, (array) $categories));
        $removed = array();
        if (empty($cats)) return $removed;
        $path = KAF_Content::normalize_kaf_path($url);

        $post_id = KAF_Content::resolve_post_id_for_url($url);
        if ($post_id > 0 && get_post($post_id) && self::overlay_owned_by_path($post_id, $path)) {
            foreach ($cats as $cat) {
                $key = self::$meta_field_map[$cat];
                $own_exists = metadata_exists('post', $post_id, $key);
                $kaf_values = $own_exists ? array((string) get_post_meta($post_id, $key, true)) : array();
                foreach (isset($values[$cat]) ? (array) $values[$cat] : array() as $sent) {
                    if (is_string($sent)) $kaf_values[] = self::clean_text($sent);
                }
                $kaf_values = array_values(array_unique(array_filter($kaf_values, 'strlen')));
                $original = isset($originals[$cat]) && is_string($originals[$cat]) ? self::clean_text($originals[$cat]) : '';
                $mirrored = !empty($kaf_values) && self::restore_framework_mirrors($post_id, $cat, '', $kaf_values, $original);
                if ($own_exists) delete_post_meta($post_id, $key);
                if ($own_exists || $mirrored) $removed[] = $cat;
            }
        }

        $term_id = $post_id > 0 ? 0 : KAF_Term_Target::resolve_term_id_for_url($url);
        if ($term_id > 0) {
            $term_keys = array('headings' => KAF_Term_Target::META_H1, 'meta_robots' => KAF_Term_Target::META_ROBOTS);
            foreach ($term_keys as $cat => $key) {
                if (!in_array($cat, $cats, true) || !metadata_exists('term', $term_id, $key)) continue;
                delete_term_meta($term_id, $key);
                $removed[] = $cat;
            }
        }

        if ($path !== '') {
            foreach (self::$overlay_url_maps as $cat => $option_key) {
                if (!in_array($cat, $cats, true)) continue;
                $map = get_option($option_key);
                if (!is_array($map) || !array_key_exists($path, $map)) continue;
                unset($map[$path]);
                update_option($option_key, $map, false);
                $removed[] = $cat;
            }
        }

        if (!empty($removed)) KAF_Cache::record_url($url);
        return array_values(array_unique($removed));
    }

    private static function overlay_owned_by_path($post_id, $path) {
        $source = get_post_meta($post_id, '_kaf_source_path', true);
        if (is_string($source) && $source !== '') return $source === $path;
        return KAF_Content::normalize_kaf_path((string) get_permalink($post_id)) === $path;
    }

    public static function record_state($meta) {
        if (!is_array($meta)) return;
        $allowed = array('autonomousMode', 'activeMode', 'enabled', 'totalMinutesSaved', 'totalFixCount', 'autoDeployedUrls', 'projectId', 'domain');
        $state = array();
        foreach ($allowed as $k) {
            if (!array_key_exists($k, $meta)) continue;
            if (is_string($meta[$k])) {
                $state[$k] = sanitize_text_field($meta[$k]);
            } elseif (is_numeric($meta[$k]) || is_bool($meta[$k]) || is_null($meta[$k])) {
                $state[$k] = $meta[$k];
            }
        }
        if (empty($state)) return;
        $state['updated_at'] = gmdate('c');
        update_option('kaf_repair_state', wp_json_encode($state), false);
    }

    private function resolve_term_id($row) {
        if (!empty($row['url'])) {
            return KAF_Term_Target::resolve_term_id_for_url((string) $row['url']);
        }
        return 0;
    }

    private function resolve_post_id($row) {
        if (!empty($row['post_id'])) {
            return intval($row['post_id']);
        }
        if (empty($row['url'])) {
            return 0;
        }

        return KAF_Content::resolve_post_id_for_url((string) $row['url']);
    }

    private function store_url_map($option_key, $url, $value) {
        // wp-plugin.md#R12
        if (KAF_Content::multilingual_plugin() !== '' && KAF_Content::url_host_is_foreign($url)) {
            return 'skipped';
        }
        $path = KAF_Content::normalize_kaf_path($url);
        if ($path === '') return 'skipped';
        $map = get_option($option_key);
        if (!is_array($map)) $map = array();
        $map[$path] = $value;
        update_option($option_key, $map, false);
        KAF_Cache::record_url($url);
        return 'stored_url';
    }

    private function record_url_title_history($path, $before) {
        $bid = $this->current_batch_id;
        if (empty($bid) || $path === '') return;
        $hist = get_option('_kaf_url_titles_hist');
        if (!is_array($hist)) $hist = array();
        if (!isset($hist[$bid]) || !is_array($hist[$bid])) {
            $hist[$bid] = array('at' => gmdate('c'), 'items' => array());
        }
        $hist[$bid]['items'][] = array('path' => $path, 'before' => $before);
        $cutoff = time() - (7 * 86400);
        foreach ($hist as $b => $e) {
            $at = (is_array($e) && isset($e['at'])) ? strtotime($e['at']) : 0;
            if ($at > 0 && $at < $cutoff) unset($hist[$b]);
        }
        update_option('_kaf_url_titles_hist', $hist, false);
    }

    private function restore_url_titles($batch_id) {
        $hist = get_option('_kaf_url_titles_hist');
        if (!is_array($hist) || !isset($hist[$batch_id]['items']) || !is_array($hist[$batch_id]['items'])) {
            return 0;
        }
        $map = get_option('_kaf_url_titles');
        if (!is_array($map)) $map = array();
        $n = 0;
        foreach ($hist[$batch_id]['items'] as $it) {
            $p = isset($it['path']) ? (string) $it['path'] : '';
            if ($p === '') continue;
            $before = array_key_exists('before', $it) ? $it['before'] : null;
            if ($before === null || $before === '') { unset($map[$p]); }
            else { $map[$p] = $before; }
            $n++;
        }
        update_option('_kaf_url_titles', $map, false);
        if ($n > 0) KAF_Cache::record_all();
        unset($hist[$batch_id]);
        update_option('_kaf_url_titles_hist', $hist, false);
        return $n;
    }

    private function restore_url_titles_for($batch_id, $only_paths) {
        $hist = get_option('_kaf_url_titles_hist');
        if (!is_array($hist) || !isset($hist[$batch_id]['items']) || !is_array($hist[$batch_id]['items'])) {
            return 0;
        }
        $map = get_option('_kaf_url_titles');
        if (!is_array($map)) $map = array();
        $n = 0;
        $kept = array();
        foreach ($hist[$batch_id]['items'] as $it) {
            $p = isset($it['path']) ? (string) $it['path'] : '';
            if ($p === '') continue;
            if (!isset($only_paths[$p])) { $kept[] = $it; continue; }
            $before = array_key_exists('before', $it) ? $it['before'] : null;
            if ($before === null || $before === '') { unset($map[$p]); }
            else { $map[$p] = $before; }
            $n++;
        }
        update_option('_kaf_url_titles', $map, false);
        if ($n > 0) KAF_Cache::record_all();
        if (empty($kept)) unset($hist[$batch_id]);
        else $hist[$batch_id]['items'] = $kept;
        update_option('_kaf_url_titles_hist', $hist, false);
        return $n;
    }

    private function apply_titles($rows) {
        return $this->each($rows, function ($row) {
            $value = self::clean_text($row['value'] ?? '');
            if ($value === '') return 'skipped';
            $post_id = $this->resolve_post_id($row);
            if ($post_id && get_post($post_id)) {
                $this->write_framework_meta($post_id, '_kaf_seo_title', 'titles', $value, $row);
                return true;
            }
            if (!empty($row['url'])) {
                // wp-plugin.md#R12
                if (KAF_Content::multilingual_plugin() !== '' && KAF_Content::url_host_is_foreign($row['url'])) {
                    return 'skipped';
                }
                $path = KAF_Content::normalize_kaf_path($row['url']);
                $map = get_option('_kaf_url_titles');
                if (!is_array($map)) $map = array();
                $this->record_url_title_history($path, array_key_exists($path, $map) ? $map[$path] : null);
                $map[$path] = $value;
                update_option('_kaf_url_titles', $map, false);
                KAF_Cache::record_url((string) $row['url']);
                return 'stored_url';
            }
            return 'skipped';
        });
    }

    private function apply_descriptions($rows) {
        return $this->each($rows, function ($row) {
            $value   = self::clean_text($row['value'] ?? '');
            if ($value === '') return 'skipped';
            $post_id = $this->resolve_post_id($row);
            if ($post_id && get_post($post_id)) {
                $this->write_framework_meta($post_id, '_kaf_seo_description', 'descriptions', $value, $row);
                return true;
            }
            if (!empty($row['url'])) {
                return $this->store_url_map('_kaf_url_descriptions', $row['url'], $value);
            }
            return 'skipped';
        });
    }

    const MIRROR_PRISTINE_PREFIX = 'mirror_';

    private static $framework_key_prefixes = array(
        'yoast'    => '_yoast_wpseo_',
        'rankmath' => 'rank_math_',
        'aioseo'   => '_aioseo_',
        'seopress' => '_seopress_',
    );

    // wp-plugin.md#R17
    private static function capture_mirror_pristine($category, $snapshot) {
        $mirrors = KAF_Content::seo_framework_mirror_fields($category);
        if (empty($mirrors) || !is_array($snapshot)) return;
        foreach (array_keys($snapshot) as $post_id) {
            if (KAF_Content::read_pristine($post_id, $category) !== null) continue;
            foreach ($mirrors as $key) {
                $current = metadata_exists('post', $post_id, $key) ? (string) get_post_meta($post_id, $key, true) : '';
                KAF_Content::capture_pristine($post_id, self::MIRROR_PRISTINE_PREFIX . ltrim($key, '_'), $current);
            }
        }
    }

    private static function mirror_original($post_id, $key, $legacy_original) {
        $saved = KAF_Content::read_pristine($post_id, self::MIRROR_PRISTINE_PREFIX . ltrim($key, '_'));
        if ($saved !== null) return (string) $saved;
        $slug = KAF_Content::active_seo_framework();
        if ($slug && isset(self::$framework_key_prefixes[$slug]) && strpos($key, self::$framework_key_prefixes[$slug]) === 0) {
            return (string) $legacy_original;
        }
        return '';
    }

    private static function write_or_delete_meta($post_id, $key, $value) {
        if ($value === '' || $value === null) {
            delete_post_meta($post_id, $key);
        } else {
            update_post_meta($post_id, $key, $value);
        }
    }

    // wp-plugin.md#R17
    public static function restore_framework_meta($post_id, $category, $value) {
        self::write_or_delete_meta($post_id, self::$meta_field_map[$category], $value);
        self::restore_framework_mirrors($post_id, $category, $value);
    }

    public static function restore_framework_mirrors($post_id, $category, $value, $only_values = null, $legacy_original = '') {
        $restored = false;
        $aioseo_value = null;
        foreach (KAF_Content::seo_framework_mirror_fields($category) as $key) {
            if (is_array($only_values)) {
                if (!metadata_exists('post', $post_id, $key)) continue;
                if (!in_array((string) get_post_meta($post_id, $key, true), $only_values, true)) continue;
            }
            $next = ($value === '' || $value === null) ? self::mirror_original($post_id, $key, $legacy_original) : $value;
            self::write_or_delete_meta($post_id, $key, $next);
            if (strpos($key, self::$framework_key_prefixes['aioseo']) === 0) $aioseo_value = $next;
            $restored = true;
        }
        $aioseo_field = KAF_Content::aioseo_model_field($category);
        if ($aioseo_field !== '' && ($restored || !is_array($only_values))) {
            self::write_aioseo_model($post_id, array($aioseo_field => $aioseo_value === null ? (string) $value : $aioseo_value));
        }
        return $restored;
    }

    private static function write_aioseo_model($post_id, $fields) {
        if (!class_exists('AIOSEO\\Plugin\\Common\\Models\\Post')) return false;
        if (!method_exists('AIOSEO\\Plugin\\Common\\Models\\Post', 'savePost')) return false;
        try {
            call_user_func(array('AIOSEO\\Plugin\\Common\\Models\\Post', 'savePost'), $post_id, $fields);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function unresolved_row($row) {
        return array(
            'id'  => 0,
            'url' => isset($row['url']) ? (string) $row['url'] : '',
            'msg' => self::UNRESOLVED_TARGET,
        );
    }

    private static function builder_rendered_row($post_id, $row, $reason = '') {
        $reason = (string) $reason;
        return array(
            'id'  => (int) $post_id,
            'url' => isset($row['url']) ? (string) $row['url'] : '',
            'msg' => $reason === ''
                ? KAF_Content::BUILDER_RENDERED
                : KAF_Content::BUILDER_RENDERED . ':' . $reason,
        );
    }

    private function stamp_source_path($post_id, $row) {
        if (!is_array($row) || empty($row['url'])) return;
        // wp-plugin.md#R12
        update_post_meta($post_id, '_kaf_source_path', KAF_Content::normalize_kaf_path($row['url']));
    }

    private function write_framework_meta($post_id, $own_key, $category, $value, $row = null, $mirror_value = null) {
        $this->stamp_source_path($post_id, $row);
        update_post_meta($post_id, $own_key, $value);
        $mirror = $mirror_value === null ? $value : $mirror_value;
        foreach (KAF_Content::seo_framework_mirror_fields($category) as $meta_key) {
            update_post_meta($post_id, $meta_key, $mirror);
        }
        $aioseo_field = KAF_Content::aioseo_model_field($category);
        if ($aioseo_field !== '') {
            $this->write_aioseo_model($post_id, array($aioseo_field => $mirror));
        }
    }

    private function apply_og_titles($rows) {
        return $this->each($rows, function ($row) {
            $value   = self::clean_text($row['value'] ?? '');
            if ($value === '') return 'skipped';
            $post_id = $this->resolve_post_id($row);
            if ($post_id && get_post($post_id)) {
                $this->write_framework_meta($post_id, '_kaf_og_title', 'og_titles', $value, $row);
                return true;
            }
            if (!empty($row['url'])) {
                return $this->store_url_map('_kaf_url_og_titles', $row['url'], $value);
            }
            return 'skipped';
        });
    }

    private function apply_og_descriptions($rows) {
        return $this->each($rows, function ($row) {
            $value   = self::clean_text($row['value'] ?? '');
            if ($value === '') return 'skipped';
            $post_id = $this->resolve_post_id($row);
            if ($post_id && get_post($post_id)) {
                $this->write_framework_meta($post_id, '_kaf_og_description', 'og_descriptions', $value, $row);
                return true;
            }
            if (!empty($row['url'])) {
                return $this->store_url_map('_kaf_url_og_descriptions', $row['url'], $value);
            }
            return 'skipped';
        });
    }

    private function apply_canonicals($rows) {
        return $this->each($rows, function ($row) {
            // wp-plugin.md#R34
            $value   = KAF_Content::canonical_site_form(esc_url_raw($row['value'] ?? ''));
            if ($value === '') return 'skipped';
            $post_id = $this->resolve_post_id($row);
            if ($post_id && get_post($post_id)) {
                // wp-plugin.md#R37
                if (!empty($row['self']) || KAF_Content::post_matches_url($post_id, $value)) {
                    $self = KAF_Content::self_canonical_url($post_id);
                    if ($self !== '') {
                        $this->write_framework_meta($post_id, '_kaf_canonical', 'canonicals', $self, $row, '');
                        return true;
                    }
                }
                $this->write_framework_meta($post_id, '_kaf_canonical', 'canonicals', $value, $row);
                return true;
            }
            if (!empty($row['url'])) {
                return $this->store_url_map('_kaf_url_canonicals', $row['url'], $value);
            }
            return 'skipped';
        });
    }

    private function apply_meta_robots($rows) {
        $allowed_tokens = KAF_Content::robots_allowed_tokens();
        return $this->each($rows, function ($row) use ($allowed_tokens) {
            $post_id = $this->resolve_post_id($row);
            $value   = sanitize_text_field($row['value'] ?? '');
            if ($value === '') return 'skipped';
            // wp-plugin.md#R31
            if (!$post_id) {
                $term_id = $this->resolve_term_id($row);
                if ($term_id > 0) {
                    return KAF_Term_Target::write_robots($term_id, $value) ? true : self::UNRESOLVED_TARGET;
                }
            }
            // wp-plugin.md#R16
            if (!$post_id) return self::UNRESOLVED_TARGET;
            if (!get_post($post_id)) return 'post_not_found';
            $tokens = array_map('trim', explode(',', $value));
            foreach ($tokens as $t) {
                $t_base = strtolower(explode(':', $t)[0]);
                if (!in_array($t_base, $allowed_tokens, true)) {
                    return 'invalid_robots_directive:' . $t;
                }
            }
            update_post_meta($post_id, '_kaf_meta_robots', $value);
            // wp-plugin.md#R28
            foreach (KAF_Content::robots_framework_meta($value) as $meta_key => $meta_value) {
                if ($meta_value === '' || $meta_value === array()) { delete_post_meta($post_id, $meta_key); continue; }
                update_post_meta($post_id, $meta_key, $meta_value);
            }
            return true;
        });
    }

    private function apply_headings($rows) {

        $per_post = array();
        $unresolved = array();
        $url_by_post = array();
        $term_applied = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $post_id = $this->resolve_post_id($row);
            $headings = isset($row['headings']) && is_array($row['headings']) ? $row['headings'] : null;
            if (!$headings) continue;
            // wp-plugin.md#R31
            if (!$post_id) {
                $term_id = $this->resolve_term_id($row);
                if ($term_id > 0) {
                    $h1 = isset($headings['h1']) ? self::clean_text((string) $headings['h1']) : '';
                    if ($h1 !== '' && KAF_Term_Target::write_h1($term_id, $h1)) { $term_applied++; continue; }
                }
            }
            // wp-plugin.md#R16
            if (!$post_id) { $unresolved[] = self::unresolved_row($row); continue; }
            if (isset($row['url'])) $url_by_post[$post_id] = (string) $row['url'];
            if (!isset($per_post[$post_id])) $per_post[$post_id] = array();
            foreach ($headings as $k => $v) {
                if (in_array($k, array('remove_h1_by_text','remove_h2_by_text','remove_h3_by_text','remove_h4_by_text','remove_h5_by_text','remove_h6_by_text'), true)) {

                    if (!isset($per_post[$post_id][$k])) $per_post[$post_id][$k] = array();
                    if (is_array($v)) {
                        $per_post[$post_id][$k] = array_values(array_unique(array_merge($per_post[$post_id][$k], $v)));
                    } else {
                        $per_post[$post_id][$k][] = $v;
                        $per_post[$post_id][$k] = array_values(array_unique($per_post[$post_id][$k]));
                    }
                } elseif ($k === 'keep_style' && is_array($v)) {
                    // wp-plugin.md#R55
                    $prev = isset($per_post[$post_id][$k]) && is_array($per_post[$post_id][$k]) ? $per_post[$post_id][$k] : array();
                    $per_post[$post_id][$k] = array_merge($prev, $v);
                } elseif (preg_match('/^change_h[1-6]_to_h[1-6]$/', $k) && is_string($v)) {
                    // wp-plugin.md#R39
                    $prev = isset($per_post[$post_id][$k]) ? $per_post[$post_id][$k] : array();
                    $prev = is_array($prev) ? $prev : (is_string($prev) ? array($prev) : array());
                    $per_post[$post_id][$k] = array_values(array_unique(array_merge($prev, array($v))));
                } else {

                    $per_post[$post_id][$k] = $v;
                }
            }
        }
        $applied = $term_applied;
        $skipped = 0;
        $errors = array();
        foreach ($per_post as $post_id => $merged) {
            if (!get_post($post_id)) { $errors[] = array('id'=>$post_id,'url'=>isset($url_by_post[$post_id]) ? $url_by_post[$post_id] : '','msg'=>'post_not_found'); continue; }
            update_post_meta($post_id, '_kaf_headings_override', wp_slash(wp_json_encode($merged)));
            $applied++;
        }

        $errors = array_merge($unresolved, $errors);
        return compact('applied','skipped','errors');
    }

    private function apply_image_alts($rows) {
        return $this->each($rows, function ($row) {
            $attachment_id = intval($row['attachment_id'] ?? 0);
            $alt           = self::clean_text($row['alt'] ?? '');
            if (!$attachment_id || $alt === '') return 'skipped';
            $post = get_post($attachment_id);
            if (!$post || $post->post_type !== 'attachment') return 'attachment_not_found';
            update_post_meta($attachment_id, '_wp_attachment_image_alt', $alt);
            return true;
        });
    }

    private function apply_removals($rows) {

        $map = json_decode(get_option('kaf_removals', 'null'), true);
        if (!is_array($map)) $map = array();
        $applied = 0;
        foreach ($rows as $row) {
            if (empty($row['url']) || empty($row['target'])) continue;
            $target = (string) $row['target'];
            if ($target === 'jsonld_nth') {
                $n = isset($row['index']) ? (int) $row['index'] : 0;
                if ($n < 1) continue;
                $target = 'jsonld_nth:' . $n;
            } elseif (!isset(self::$removal_targets[$target])) {
                continue;
            }
            $map[$row['url']] = $map[$row['url']] ?? array();
            if (!in_array($target, $map[$row['url']], true)) {
                $map[$row['url']][] = $target;
            }
            $applied++;
        }
        KAF_Content::capture_pristine_option('kaf_removals'); // wp-plugin.md#R26
        update_option('kaf_removals', wp_json_encode($map));
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    private function build_related_block($links) {
        $items = '';
        foreach ($links as $l) {
            $anchor = isset($l['anchor']) ? trim((string) $l['anchor']) : '';
            $target = isset($l['target']) ? trim((string) $l['target']) : '';
            if ($anchor === '' || $target === '') continue;
            $items .= '<li><a href="' . esc_url(KAF_Content::site_href($target)) . '">' . esc_html($anchor) . '</a></li>';
        }
        if ($items === '') return '';
        return "\n<!-- kaf-related-links -->\n"
            . '<div class="kaf-related-links"><h4>İlgili Sayfalar</h4><ul>' . $items . '</ul></div>'
            . "\n<!-- /kaf-related-links -->";
    }

    private function apply_related_links($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        $registry = json_decode(get_option('kaf_internal_links', ''), true);
        if (!is_array($registry)) $registry = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            // wp-plugin.md#R47
            if (!empty($row['remove'])) {
                if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
                $post = get_post($post_id);
                if (!$post) { $skipped++; continue; }
                $stripped = KAF_Content::strip_related_block($post->post_content);
                if ($stripped !== (string) $post->post_content) {
                    $updated = KAF_Content::update_post(array('ID' => $post_id, 'post_content' => rtrim($stripped)), true);
                    if (is_wp_error($updated)) {
                        $errors[] = array('id' => $post_id, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $updated->get_error_message());
                        continue;
                    }
                }
                unset($registry[(string) ($row['url'] ?? $post_id)]);
                $applied++;
                continue;
            }
            $links = isset($row['links']) && is_array($row['links']) ? $row['links'] : array();
            if (empty($links)) { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            $post = get_post($post_id);
            if (!$post) { $skipped++; continue; }
            // wp-plugin.md#R25
            if (KAF_Content::post_is_builder_rendered($post_id)) {
                $skipped++;
                $errors[] = self::builder_rendered_row($post_id, $row);
                continue;
            }
            $block = $this->build_related_block($links);
            if ($block === '') { $skipped++; continue; }

            $content = rtrim(KAF_Content::strip_related_block($post->post_content)) . "\n" . $block;
            $updated = KAF_Content::update_post(array('ID' => $post_id, 'post_content' => $content), true);
            if (is_wp_error($updated)) {
                $errors[] = array('id' => $post_id, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $updated->get_error_message());
                continue;
            }
            $clean = array();
            foreach ($links as $l) {
                if (!empty($l['anchor']) && !empty($l['target'])) {
                    $clean[] = array('anchor' => (string) $l['anchor'], 'target' => (string) $l['target']);
                }
            }
            $registry[(string) ($row['url'] ?? $post_id)] = $clean;
            $applied++;
        }
        KAF_Content::capture_pristine_option('kaf_internal_links'); // wp-plugin.md#R26
        update_option('kaf_internal_links', wp_json_encode($registry), false);
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function body_has_layout_markup($html) {
        if (!is_string($html) || $html === '') return false;
        if (strpos($html, '<!-- wp:') !== false) return true;
        return (bool) preg_match(
            '/\[(vc_|rev_slider|et_pb|fusion_|elementor|wpb_|su_|gallery\b|embed\b|contact-form)/i',
            $html
        );
    }

    private function apply_content_body($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $body = $row['body'] ?? '';
            if (empty($body)) { $skipped++; continue; }
            // wp-plugin.md#R31
            if (!$post_id) {
                $term_id = $this->resolve_term_id($row);
                if ($term_id > 0 && KAF_Term_Target::write_body($term_id, self::kses_body($body, term_description($term_id)))) { $applied++; continue; }
            }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            $post = get_post($post_id);
            if (!$post) { $skipped++; continue; }

            // wp-plugin.md#R29
            $builder_kind = KAF_Content::post_builder_kind($post_id);
            if ($builder_kind !== '') {
                $written = KAF_BuilderBody::write($post_id, $builder_kind, $body);
                if (!empty($written['ok'])) {
                    $applied++;
                    continue;
                }
                $skipped++;
                $errors[] = self::builder_rendered_row($post_id, $row, $written['reason']);
                continue;
            }

            if ($this->body_has_layout_markup($post->post_content)
                && !$this->body_has_layout_markup($body)) {
                $skipped++;
                $errors[] = array(
                    'id'  => $post_id,
                    'url' => isset($row['url']) ? $row['url'] : null,
                    'msg' => 'layout_markup_would_be_lost',
                );
                continue;
            }

            if (!empty($row['backup']) || !isset($row['backup'])) {
                global $wpdb;
                $backup_limit = 5;
                $existing = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    "SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key ASC",
                    $post_id, '_kaf_ai_backup_%'
                ));
                if (count($existing) >= $backup_limit) {
                    delete_post_meta($post_id, $existing[0]);
                }
                update_post_meta($post_id, '_kaf_ai_backup_' . time(), $post->post_content);
            }
            $updated = KAF_Content::update_post(array(
                'ID' => $post_id,
                'post_content' => KAF_Content::keep_related_block(self::kses_body($body, $post->post_content), $post->post_content),
            ), true);
            if (is_wp_error($updated)) {
                $errors[] = array('id' => $post_id, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $updated->get_error_message());
            } else {
                $cover_url = isset($row['featured_image_url']) && is_string($row['featured_image_url']) ? trim($row['featured_image_url']) : '';
                $replace_cover = !empty($row['replace_featured_image']) && get_post_meta($post_id, '_kaf_cover_source', true) !== $cover_url;
                if (!empty($cover_url) && ($replace_cover || !has_post_thumbnail($post_id))) {
                    $cover_id = $this->sideload_featured_image($cover_url, $post_id, get_the_title($post_id));
                    if (!is_wp_error($cover_id) && (int) $cover_id > 0) {
                        set_post_thumbnail($post_id, (int) $cover_id);
                        update_post_meta($post_id, '_kaf_cover_source', $cover_url);
                    }
                }
                $applied++;
            }
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_page_create($rows) {
        $applied = 0; $skipped = 0; $errors = array();

        $created = array();

        $matched = array();
        foreach ($rows as $row) {
            $title = self::clean_text($row['title'] ?? '');
            $content = self::kses_body($row['content'] ?? '');
            $slug = sanitize_title($row['slug'] ?? $title);
            $raw_post_type = isset($row['post_type']) ? $row['post_type'] : 'page';
            $post_type = in_array($raw_post_type, array('page','post'), true) ? $raw_post_type : 'page';
            $raw_status = isset($row['status']) ? $row['status'] : 'draft';
            $status = in_array($raw_status, array('publish','draft','private'), true) ? $raw_status : 'draft';
            $excerpt = isset($row['excerpt']) && is_string($row['excerpt']) ? self::clean_text($row['excerpt']) : '';
            $author_id = isset($row['author_id']) && is_numeric($row['author_id']) ? (int) $row['author_id'] : 0;
            $category_ids = (isset($row['category_ids']) && is_array($row['category_ids']))
                ? array_values(array_filter(array_map('intval', $row['category_ids'])))
                : array();
            $tags = (isset($row['tags']) && is_array($row['tags']))
                ? array_values(array_filter(array_map(function ($t) { return self::clean_text($t); }, $row['tags'])))
                : array();

            $featured_image_url = isset($row['featured_image_url']) && is_string($row['featured_image_url']) ? trim($row['featured_image_url']) : '';

            if (empty($title) || empty($content) || empty($slug)) { $skipped++; continue; }

            $existing = get_posts(array(
                'name' => $slug, 'post_type' => $post_type === 'post' ? 'page' : 'post', 'numberposts' => 1,
                'post_status' => array('publish', 'future', 'private')
            ));
            if (empty($existing)) {
                $existing = get_posts(array(
                    'name' => $slug, 'post_type' => $post_type, 'numberposts' => 1,
                    'post_status' => array('publish', 'future', 'draft', 'pending', 'private', 'auto-draft')
                ));
            }
            $target_id = 0;
            $reused = null;
            if (!empty($existing)) {
                $ex = $existing[0];
                // wp-plugin.md#R25
                if (KAF_Content::post_is_builder_rendered($ex->ID)) {
                    $skipped++;
                    $errors[] = self::builder_rendered_row($ex->ID, $row);
                    continue;
                }
                if (in_array($ex->post_status, array('draft', 'pending', 'auto-draft'), true)) {

                    global $wpdb;
                    $backup_limit = 5;
                    $old_backups = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                        "SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key ASC",
                        $ex->ID, '_kaf_ai_backup_%'
                    ));
                    if (count($old_backups) >= $backup_limit) {
                        delete_post_meta($ex->ID, $old_backups[0]);
                    }
                    update_post_meta($ex->ID, '_kaf_ai_backup_' . time(), $ex->post_content);

                    $upd = array(
                        'ID' => $ex->ID,
                        'post_title' => $title,
                        'post_content' => $content,
                        'post_status' => $status,
                    );
                    if (!empty($excerpt)) { $upd['post_excerpt'] = $excerpt; }
                    if ($author_id > 0 && get_userdata($author_id)) { $upd['post_author'] = $author_id; }
                    $res = KAF_Content::update_post($upd, true);
                    if (is_wp_error($res)) {
                        $errors[] = array('id' => $ex->ID, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $res->get_error_message());
                        continue;
                    }
                    $target_id = (int) $ex->ID;
                    $reused = 'draft';
                } else {

                    $matched[] = array(
                        'id' => (int) $ex->ID,
                        'url' => get_permalink($ex->ID) ?: '',
                        'status' => $ex->post_status,
                        'slug' => $slug,
                    );
                    $skipped++;
                    continue;
                }
            } else {
                $insert_args = array(
                    'post_title' => $title,
                    'post_content' => $content,
                    'post_name' => $slug,
                    'post_type' => $post_type,
                    'post_status' => $status,
                );
                if (!empty($excerpt)) {
                    $insert_args['post_excerpt'] = $excerpt;
                }
                if ($author_id > 0 && get_userdata($author_id)) {
                    $insert_args['post_author'] = $author_id;
                }

                $new_id = wp_insert_post($insert_args, true);
                if (is_wp_error($new_id)) {
                    $errors[] = array('id' => 0, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $new_id->get_error_message());
                    continue;
                }
                $target_id = (int) $new_id;
            }

            update_post_meta($target_id, '_kaf_auto_created', 1);
            update_post_meta($target_id, '_kaf_auto_created_at', current_time('mysql'));

            if (!empty($this->current_batch_id)) {
                update_post_meta($target_id, '_kaf_batch_id', $this->current_batch_id);
            }

            if ($post_type === 'post' && !empty($category_ids)) {
                $valid_cats = array();
                foreach ($category_ids as $cid) {
                    if (term_exists($cid, 'category')) $valid_cats[] = $cid;
                }
                if (!empty($valid_cats)) {
                    wp_set_post_categories($target_id, $valid_cats, false);
                }
            }

            if ($post_type === 'post' && !empty($tags)) {
                wp_set_post_tags($target_id, $tags, false);
            }

            if (!empty($featured_image_url) && !has_post_thumbnail($target_id)) {
                $attachment_id = $this->sideload_featured_image($featured_image_url, $target_id, $title);
                if (!is_wp_error($attachment_id) && (int) $attachment_id > 0) {
                    set_post_thumbnail($target_id, (int) $attachment_id);
                }
            }

            $created[] = array(
                'id' => $target_id,
                'url' => get_permalink($target_id) ?: '',
                'edit_url' => admin_url("post.php?post={$target_id}&action=edit"),
                'status' => get_post_status($target_id) ?: $status,
                'slug' => $slug,
                'reused' => $reused,
            );

            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors, 'created' => $created, 'matched' => $matched);
    }

    private function sideload_featured_image($url, $post_id, $desc) {
        if (!function_exists('media_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $url = html_entity_decode($url, ENT_QUOTES);
        $url = esc_url_raw(trim($url));
        if (empty($url)) {
            return new WP_Error('kaf_bad_image_url', 'Empty/invalid featured image URL.');
        }

        $tmp = download_url($url, 25);
        if (is_wp_error($tmp)) {
            return $tmp;
        }

        $ext = '';
        $size = @getimagesize($tmp);
        if ($size && !empty($size['mime'])) {
            $mime_to_ext = array(
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/gif'  => 'gif',
                'image/webp' => 'webp',
            );
            if (isset($mime_to_ext[$size['mime']])) {
                $ext = $mime_to_ext[$size['mime']];
            }
        }
        if (empty($ext)) {

            $path = wp_parse_url($url, PHP_URL_PATH);
            if ($path && preg_match('/\.(jpe?g|png|gif|webp)$/i', $path, $mm)) {
                $ext = (strtolower($mm[1]) === 'jpeg') ? 'jpg' : strtolower($mm[1]);
            } else {
                $ext = 'jpg';
            }
        }

        $base = sanitize_title(get_the_title($post_id));
        if (empty($base)) {
            $base = 'kaf-featured-' . (int) $post_id;
        }
        $file_array = array(
            'name'     => $base . '.' . $ext,
            'tmp_name' => $tmp,
        );

        $attachment_id = media_handle_sideload($file_array, $post_id, $desc);
        if (is_wp_error($attachment_id)) {

            if (file_exists($tmp)) {
                wp_delete_file($tmp);
            }
            return $attachment_id;
        }
        return (int) $attachment_id;
    }

    private function apply_post_status_update($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        $updated = array();
        foreach ($rows as $row) {
            $post_id = isset($row['id']) ? (int) $row['id'] : 0;
            $status = isset($row['status']) && in_array($row['status'], array('publish','draft','private'), true) ? $row['status'] : '';
            if ($post_id <= 0 || $status === '') { $skipped++; continue; }
            $post = get_post($post_id);
            if (!$post) { $skipped++; continue; }
            if ($post->post_status === $status) {

                $updated[] = array(
                    'id' => $post_id,
                    'url' => get_permalink($post_id) ?: '',
                    'edit_url' => admin_url("post.php?post={$post_id}&action=edit"),
                    'status' => $status,
                );
                $applied++;
                continue;
            }
            if ($status !== 'draft' && in_array($post->post_type, array('post', 'page'), true) && $post->post_name !== '') {
                $taken = get_posts(array(
                    'name' => $post->post_name, 'post_type' => $post->post_type === 'post' ? 'page' : 'post', 'numberposts' => 1,
                    'post_status' => array('publish', 'future', 'private'), 'fields' => 'ids'
                ));
                if (!empty($taken)) {
                    $errors[] = array('id' => $post_id, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => 'slug_taken', 'conflict_id' => (int) $taken[0]);
                    continue;
                }
            }
            $res = KAF_Content::update_post(array('ID' => $post_id, 'post_status' => $status), true);
            if (is_wp_error($res)) {
                $errors[] = array('id' => $post_id, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $res->get_error_message());
                continue;
            }
            $updated[] = array(
                'id' => $post_id,
                'url' => get_permalink($post_id) ?: '',
                'edit_url' => admin_url("post.php?post={$post_id}&action=edit"),
                'status' => $status,
            );
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors, 'updated' => $updated);
    }

    private function apply_url_redirects($rows) {
        $applied = 0;
        $existing_raw = get_option('kaf_redirect_rules', '');
        $rules = !empty($existing_raw) ? (json_decode($existing_raw, true) ?: array()) : array();
        if (!isset($rules['query_cleanup']) || !is_array($rules['query_cleanup'])) $rules['query_cleanup'] = array();
        if (!isset($rules['custom']) || !is_array($rules['custom'])) $rules['custom'] = array();
        foreach ($rows as $row) {

            if (!empty($row['from']) && !empty($row['remove'])) {
                $from = '/' . ltrim(sanitize_text_field($row['from']), '/');
                $before = count($rules['custom']);
                $rules['custom'] = array_values(array_filter($rules['custom'], function ($c) use ($from) {
                    return !(isset($c['from']) && rtrim($c['from'], '/') === rtrim($from, '/'));
                }));
                if (count($rules['custom']) !== $before) $applied++;
                continue;
            }

            if (!empty($row['from']) && !empty($row['to'])) {
                $from = '/' . ltrim(sanitize_text_field($row['from']), '/');
                $to = sanitize_text_field($row['to']);
                $status = (isset($row['status']) && (int) $row['status'] === 302) ? 302 : 301;
                $found = false;
                foreach ($rules['custom'] as &$c) {
                    if (isset($c['from']) && rtrim($c['from'], '/') === rtrim($from, '/')) {
                        $c['to'] = $to; $c['status'] = $status; $found = true; break;
                    }
                }
                unset($c);
                if (!$found) $rules['custom'][] = array('from' => $from, 'to' => $to, 'status' => $status);
                $applied++;
                continue;
            }
            $type = sanitize_key($row['type'] ?? '');
            $value = $row['value'] ?? null;
            if (empty($type)) continue;
            if ($type === 'force_lowercase' || $type === 'underscore_to_hyphen') {
                $rules[$type] = (bool) $value;
                $applied++;
            } elseif (in_array($type, array('strip_trailing_qmark','strip_session_id'), true)) {
                $rules['query_cleanup'][$type] = (bool) $value;
                $applied++;
            } elseif ($type === 'param_whitelist' && is_array($value)) {
                $rules['query_cleanup']['param_whitelist'] = array_values(array_filter(array_map('strval', $value)));
                $applied++;
            }
        }
        KAF_Content::capture_pristine_option('kaf_redirect_rules'); // wp-plugin.md#R26
        update_option('kaf_redirect_rules', wp_json_encode($rules));
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    private function apply_business_info($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $info = array_filter(array(
                'name' => self::clean_text($row['name'] ?? ''),
                'address' => self::clean_text($row['address'] ?? ''),
                'email' => sanitize_email($row['email'] ?? ''),
                'phone' => sanitize_text_field($row['phone'] ?? ''),
                'url' => esc_url_raw($row['site_url'] ?? get_site_url()),
            ));
            if (empty($info)) { $skipped++; continue; }
            update_post_meta($post_id, '_kaf_business_info', $info);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_post_slug($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $slug = sanitize_title($row['slug'] ?? '');
            if (empty($slug)) { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            $post = get_post($post_id);
            if (!$post) { $skipped++; continue; }
            $updated = KAF_Content::update_post(array('ID' => $post_id, 'post_name' => $slug), true);
            if (is_wp_error($updated)) {
                $errors[] = array('id' => $post_id, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $updated->get_error_message());
            } else {
                $applied++;
            }
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_hreflang_self($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $hreflang = sanitize_text_field($row['hreflang'] ?? '');
            $href = esc_url_raw($row['href'] ?? '');
            if (empty($hreflang) || empty($href)) { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }

            $existing = get_post_meta($post_id, '_kaf_hreflang_self', true);
            if (is_array($existing)) {
                $list = $existing;
            } elseif (empty($existing)) {
                $list = array();
            } else {
                $decoded = json_decode($existing, true);
                $list = is_array($decoded) ? $decoded : array();
            }

            $list = array_values(array_filter($list, function($e) use ($hreflang) { return $e['hreflang'] !== $hreflang; }));
            $list[] = array('hreflang' => $hreflang, 'href' => $href);
            update_post_meta($post_id, '_kaf_hreflang_self', $list);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_image_alt_by_src($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        $site_rows = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $src = esc_url_raw($row['src'] ?? '');
            $alt = self::clean_text($row['alt'] ?? '');
            if (empty($src) || empty($alt)) { $skipped++; continue; }
            // wp-plugin.md#R39
            $in_post = $post_id && get_post($post_id) && self::image_src_in_content(get_post_field('post_content', $post_id), $src);
            if (!$in_post && KAF_Content::multilingual_plugin() === '') {
                $site_rows[$src] = $alt;
                $applied++;
                continue;
            }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $existing = get_post_meta($post_id, '_kaf_image_alt_map', true);
            $map = is_array($existing) ? $existing : array();
            $map[$src] = $alt;
            update_post_meta($post_id, '_kaf_image_alt_map', $map);
            $applied++;
        }
        if (!empty($site_rows)) {
            KAF_Content::capture_pristine_option(self::SITE_ALT_MAP); // wp-plugin.md#R26
            $site_map = get_option(self::SITE_ALT_MAP);
            update_option(self::SITE_ALT_MAP, array_merge(is_array($site_map) ? $site_map : array(), $site_rows));
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private static function image_src_in_content($content, $src) {
        if (!is_string($content) || $content === '' || $src === '') { return false; }
        if (strpos($content, $src) !== false) { return true; }
        $base = preg_replace('/-\d+x\d+(\.[a-zA-Z0-9]+)$/', '$1', $src);
        return $base !== $src && strpos($content, $base) !== false;
    }

    private static function image_size_base($src) {
        $path = preg_replace('/[?#].*$/', '', (string) $src);
        $path = preg_replace('/-\d+x\d+(\.[a-zA-Z0-9]+)$/', '$1', $path);
        return preg_replace('/-scaled(\.[a-zA-Z0-9]+)$/', '$1', $path);
    }

    private static function alt_for_src($alt_map, $base_map, $src) {
        if (isset($alt_map[$src])) return $alt_map[$src];
        $base = self::image_size_base($src);
        return isset($base_map[$base]) ? $base_map[$base] : null;
    }

    private function apply_image_optimize($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        $processed = 0;
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $src = esc_url_raw($row['src'] ?? '');
            $max_w = isset($row['max_width']) ? (int) $row['max_width'] : 0;
            $max_h = isset($row['max_height']) ? (int) $row['max_height'] : 0;
            if (empty($src) || $max_w <= 0 || $max_h <= 0) { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            // wp-plugin.md#R35
            if (!self::image_src_in_content(get_post_field('post_content', $post_id), $src)) {
                $errors[] = array(
                    'id'  => (int) $post_id,
                    'url' => isset($row['url']) ? (string) $row['url'] : '',
                    'msg' => 'not_in_content',
                );
                continue;
            }
            if ($processed >= self::OPTIMIZE_CAP) { $skipped++; continue; }
            $processed++;
            $built = KAF_Media::build_optimized($src, $max_w, $max_h);
            if (!is_array($built) || empty($built['url'])) { $skipped++; continue; }
            $existing = get_post_meta($post_id, '_kaf_image_optimized_map', true);
            $map = is_array($existing) ? $existing : array();
            $map[$src] = $built;
            update_post_meta($post_id, '_kaf_image_optimized_map', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_image_alt_patterns($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        $by_post = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $alt = self::clean_text($row['alt'] ?? '');
            if ($alt === '') { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $needle = isset($row['needle']) && $row['needle'] !== null
                ? self::clean_text($row['needle'])
                : null;
            if (!isset($by_post[$post_id])) $by_post[$post_id] = array();
            $by_post[$post_id][] = array(
                'needle' => $needle,
                'alt'    => $alt,
                'all'    => !empty($row['all']),
            );
            $applied++;
        }
        foreach ($by_post as $post_id => $patterns) {
            update_post_meta($post_id, '_kaf_image_alt_patterns', $patterns);
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_image_loading_by_src($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $src = esc_url_raw($row['src'] ?? '');
            $loading = sanitize_text_field($row['loading'] ?? 'lazy');
            if (empty($src)) { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $existing = get_post_meta($post_id, '_kaf_image_loading_map', true);
            $map = is_array($existing) ? $existing : array();
            $map[$src] = $loading;
            update_post_meta($post_id, '_kaf_image_loading_map', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_image_priority($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $src = esc_url_raw($row['src'] ?? '');
            $clear = !empty($row['clear']);
            if (empty($src) && !$clear) { $skipped++; continue; }
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            if ($clear) { delete_post_meta($post_id, '_kaf_image_priority'); $applied++; continue; }
            update_post_meta($post_id, '_kaf_image_priority', $src);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_meta_injects($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $type = sanitize_key($row['type'] ?? '');
            $value = self::clean_text($row['value'] ?? '');
            if (empty($type) || empty($value)) { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }

            update_post_meta($post_id, '_kaf_meta_' . $type, $value);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private function apply_lang_code($rows) {
        // wp-plugin.md#R13
        if (KAF_Content::multilingual_plugin() !== '') {
            return array('applied' => 0, 'skipped' => count($rows), 'errors' => array());
        }
        $applied = 0;
        foreach ($rows as $row) {
            if (empty($row['value'])) continue;

            KAF_Content::capture_pristine_option('kaf_lang_code'); // wp-plugin.md#R26
            update_option('kaf_lang_code', sanitize_text_field($row['value']));
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    private function apply_image_loading($rows) {

        $applied = 0;
        foreach ($rows as $row) {
            if (empty($row['value'])) continue;
            KAF_Content::capture_pristine_option('kaf_image_loading_policy'); // wp-plugin.md#R26
            update_option('kaf_image_loading_policy', sanitize_text_field($row['value']));
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    public function apply_image_loading_policy($attrs, $attachment, $size) {
        $policy = get_option('kaf_image_loading_policy', '');
        if (empty($policy)) return $attrs;
        if (!isset($attrs['loading'])) {
            $attrs['loading'] = $policy;
        }
        return $attrs;
    }

    private function apply_schemas($rows) {
        return $this->each($rows, function ($row) {
            if (!empty($row['remove'])) {
                $post_id = $this->resolve_post_id($row);
                if ($post_id && get_post($post_id)) {
                    delete_post_meta($post_id, '_kaf_schema_jsonld');
                    return true;
                }
                if (!empty($row['url'])) {
                    return $this->store_url_map('_kaf_url_schemas', $row['url'], '');
                }
                return 'skipped';
            }
            $json_ld = $row['json_ld'] ?? null;
            if ($json_ld === null) return 'skipped';
            $encoded = (is_array($json_ld) || is_object($json_ld))
                ? self::encode_json_ld($json_ld)
                : (string) $json_ld;
            if (json_decode($encoded) === null && strtolower(trim($encoded)) !== 'null') {
                return 'invalid_json_ld';
            }
            $post_id = $this->resolve_post_id($row);
            // wp-plugin.md#R40
            if ($post_id && get_post($post_id)) {
                $merged = $this->merge_batch_schema('p' . $post_id, $encoded, get_post_meta($post_id, '_kaf_schema_jsonld', true));
                update_post_meta($post_id, '_kaf_schema_jsonld', wp_slash($merged));
                return true;
            }
            if (!empty($row['url'])) {
                $path = KAF_Content::normalize_kaf_path($row['url']);
                $map = get_option('_kaf_url_schemas');
                $previous = (is_array($map) && isset($map[$path])) ? $map[$path] : '';
                return $this->store_url_map('_kaf_url_schemas', $row['url'], $this->merge_batch_schema('u' . $path, $encoded, $previous));
            }
            return 'skipped';
        });
    }

    private $schema_batch_seen = array();

    private static function schema_nodes($encoded) {
        $data = json_decode((string) $encoded, true);
        if (!is_array($data)) return array();
        $list = (array_keys($data) === range(0, count($data) - 1)) ? $data : array($data);
        $nodes = array();
        foreach ($list as $node) {
            if (!is_array($node)) continue;
            if (isset($node['@graph']) && is_array($node['@graph'])) {
                foreach ($node['@graph'] as $child) {
                    if (is_array($child)) $nodes[] = $child;
                }
                continue;
            }
            unset($node['@context']);
            $nodes[] = $node;
        }
        return $nodes;
    }

    private function merge_batch_schema($key, $encoded, $previous) {
        $incoming = self::schema_nodes($encoded);
        if (empty($incoming)) return $encoded;
        $base = isset($this->schema_batch_seen[$key]) ? self::schema_nodes($previous) : array();
        $this->schema_batch_seen[$key] = true;
        $type_of = function ($n) { return isset($n['@type']) ? wp_json_encode($n['@type']) : ''; };
        $incoming_types = array_map($type_of, $incoming);
        $kept = array();
        foreach ($base as $n) {
            if (!in_array($type_of($n), $incoming_types, true)) $kept[] = $n;
        }
        $all = array_merge($kept, $incoming);
        if (count($all) === 1) {
            return self::encode_json_ld(array_merge(array('@context' => 'https://schema.org'), $all[0]));
        }
        return self::encode_json_ld(array('@context' => 'https://schema.org', '@graph' => $all));
    }

    private function each($rows, $fn) {
        $applied = 0;
        $skipped = 0;
        $errors  = array();
        $stored  = array();
        foreach ($rows as $row) {
            if (!is_array($row)) { $skipped++; continue; }
            $res = $fn($row);
            // wp-plugin.md#R57
            if ($res === 'stored_url' && !KAF_Content::wp_renders_path((string) ($row['url'] ?? ''))) {
                $stored[] = array(
                    'id'  => intval($row['post_id'] ?? 0),
                    'url' => isset($row['url']) ? (string) $row['url'] : '',
                );
            } elseif ($res === true || $res === 'stored_url') {
                $applied++;
            } elseif ($res === 'skipped') {
                $skipped++;
            } else {
                $errors[] = array(
                    'id'  => intval($row['post_id'] ?? $row['attachment_id'] ?? 0),
                    'url' => isset($row['url']) ? (string) $row['url'] : '',
                    'msg' => (string) $res,
                );
            }
        }
        return compact('applied', 'skipped', 'errors', 'stored');
    }

    private function meta_or_url_map($post_id, $meta_key, $url_map_option) {
        $value = get_post_meta($post_id, $meta_key, true);
        if ($value === '' || $value === false || $value === null) {
            $value = KAF_Content::get_url_map_value($url_map_option);
        }
        return $value;
    }

    public function register_framework_filters() {
        if (!KAF_Content::active_seo_framework()) {
            return;
        }
        $singular = is_singular();
        $post_id = $singular ? get_queried_object_id() : 0;
        if ($singular && !$post_id) return;
        // wp-plugin.md#R12
        if ($singular && !KAF_Content::post_meta_belongs_here($post_id)) return;
        $pairs = array(
            'canonicals'      => array('_kaf_canonical', '_kaf_url_canonicals'),
            'og_titles'       => array('_kaf_og_title', '_kaf_url_og_titles'),
            'og_descriptions' => array('_kaf_og_description', '_kaf_url_og_descriptions'),
            'descriptions'    => array('_kaf_seo_description', '_kaf_url_descriptions'),
            'titles'          => array('_kaf_seo_title', '_kaf_url_titles'),
        );
        foreach ($pairs as $category => $keys) {
            $value = $singular
                ? get_post_meta($post_id, $keys[0], true)
                : KAF_Content::get_url_map_value($keys[1]);
            if ($value === '' || $value === false || $value === null) continue;
            // wp-plugin.md#R15
            if ($category === 'canonicals') {
                if (!KAF_Content::canonical_belongs_here($value)) continue;
                // wp-plugin.md#R37
                $value = KAF_Content::self_canonical_url($singular ? $post_id : 0);
                if ($value === '') continue;
            }
            foreach (KAF_Content::seo_framework_filters($category) as $filter) {
                add_filter($filter, function () use ($value) { return $value; }, 99);
            }
            foreach (KAF_Content::seo_framework_array_filters($category) as $filter => $array_key) {
                add_filter($filter, function ($tags) use ($array_key, $value) {
                    if (is_array($tags)) { $tags[$array_key] = $value; }
                    return $tags;
                }, 99);
            }
        }
    }

    public function render_seo_head() {

        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) {
            return;
        }

        $seo_framework = KAF_Content::active_seo_framework();

        if (!is_singular()) {
            if ($seo_framework) {
                $u_schema_only = KAF_Content::get_url_map_value('_kaf_url_schemas');
                if ($u_schema_only !== '' && json_decode($u_schema_only) !== null) {
                    echo '<script type="application/ld+json" data-kaf-schema="1">' . self::jsonld_for_script($u_schema_only) . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                }
                return;
            }
            $u_og_title = KAF_Content::get_url_map_value('_kaf_url_og_titles');
            if ($u_og_title !== '') {
                echo '<meta property="og:title" content="' . esc_attr($u_og_title) . '" />' . "\n";
            }
            $u_og_desc = KAF_Content::get_url_map_value('_kaf_url_og_descriptions');
            if ($u_og_desc !== '') {
                echo '<meta property="og:description" content="' . esc_attr($u_og_desc) . '" />' . "\n";
            }
            $u_canonical = KAF_Content::get_url_map_value('_kaf_url_canonicals');
            if ($u_canonical !== '' && KAF_Content::canonical_belongs_here($u_canonical)) {
                echo '<link rel="canonical" href="' . esc_url(KAF_Content::self_canonical_url()) . '" />' . "\n";
            }
            $u_schema = KAF_Content::get_url_map_value('_kaf_url_schemas');
            if ($u_schema !== '' && json_decode($u_schema) !== null) {
                echo '<script type="application/ld+json" data-kaf-schema="1">' . self::jsonld_for_script($u_schema) . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            }
            return;
        }
        global $post;
        if (!$post) return;
        $post_id = $post->ID;
        // wp-plugin.md#R12
        if (!KAF_Content::post_meta_belongs_here($post_id)) return;

        $og_title = $this->meta_or_url_map($post_id, '_kaf_og_title', '_kaf_url_og_titles');
        if (!$seo_framework && !empty($og_title)) {
            echo '<meta property="og:title" content="' . esc_attr($og_title) . '" />' . "\n";
        }

        $og_desc = $this->meta_or_url_map($post_id, '_kaf_og_description', '_kaf_url_og_descriptions');
        if (!$seo_framework && !empty($og_desc)) {
            echo '<meta property="og:description" content="' . esc_attr($og_desc) . '" />' . "\n";
        }

        $canonical = $this->meta_or_url_map($post_id, '_kaf_canonical', '_kaf_url_canonicals');
        if (!$seo_framework && !empty($canonical) && KAF_Content::canonical_belongs_here($canonical)) {
            echo '<link rel="canonical" href="' . esc_url(KAF_Content::self_canonical_url($post_id)) . '" />' . "\n";
        }

        $schema = $this->meta_or_url_map($post_id, '_kaf_schema_jsonld', '_kaf_url_schemas');
        if (!empty($schema) && json_decode($schema) !== null) {
            echo '<script type="application/ld+json" data-kaf-schema="1">' . self::jsonld_for_script($schema) . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }

        $viewport = get_post_meta($post_id, '_kaf_meta_viewport', true);
        if (!empty($viewport)) {
            echo '<meta name="viewport" content="' . esc_attr($viewport) . '" />' . "\n";
        }
        $author = get_post_meta($post_id, '_kaf_meta_author', true);
        if (!empty($author)) {
            echo '<meta name="author" content="' . esc_attr($author) . '" />' . "\n";
        }

        $charset = get_post_meta($post_id, '_kaf_meta_charset', true);
        if (!empty($charset)) {
            echo '<!-- kaf-charset-override: ' . esc_attr($charset) . ' -->' . "\n";
        }

        $hreflang_self = get_post_meta($post_id, '_kaf_hreflang_self', true);
        if (!$seo_framework && is_array($hreflang_self) && !empty($hreflang_self)) {
            foreach ($hreflang_self as $entry) {
                if (empty($entry['hreflang']) || empty($entry['href'])) continue;
                printf('<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                    esc_attr($entry['hreflang']), esc_url($entry['href']));
            }
        }

        $business = get_post_meta($post_id, '_kaf_business_info', true);
        if (!$seo_framework && is_array($business) && !empty($business)) {
            $schema = array('@context' => 'https://schema.org', '@type' => 'Organization');
            if (!empty($business['name'])) $schema['name'] = $business['name'];
            if (!empty($business['url']))  $schema['url'] = $business['url'];
            if (!empty($business['address'])) {
                $schema['address'] = array('@type' => 'PostalAddress', 'streetAddress' => $business['address']);
            }
            $contact = array();
            if (!empty($business['email'])) $contact['email'] = $business['email'];
            if (!empty($business['phone'])) $contact['telephone'] = $business['phone'];
            if (!empty($contact)) {
                $schema['contactPoint'] = array_merge(array('@type' => 'ContactPoint', 'contactType' => 'customer service'), $contact);
            }
            echo '<script type="application/ld+json" data-kaf-business="1">' . wp_json_encode($schema) . '</script>' . "\n";
        }
    }

    public function apply_headings_override($content) {
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) {
            return $content;
        }
        if (!is_singular() || empty($content)) return $content;
        global $post;
        if (!$post) return $content;
        $ovr = self::read_headings_override($post->ID);
        if (!$ovr) return $content;

        if (!class_exists('DOMDocument')) return $content;

        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        foreach (array('h1','h2','h3','h4','h5','h6') as $lvl) {
            if (!empty($ovr[$lvl])) {
                $nodes = $dom->getElementsByTagName($lvl);
                $first = $nodes->length > 0 ? $nodes->item(0) : null;
                if ($first instanceof DOMElement) {

                    $first->nodeValue = $ovr[$lvl];
                } else {
                    // wp-plugin.md#R53
                    if ($lvl === 'h1') { self::place_h1($dom, (string) $ovr[$lvl]); continue; }
                    $new = $dom->createElement($lvl, htmlspecialchars($ovr[$lvl]));
                    $first = $dom->documentElement ?? null;
                    if ($first && $first->firstChild) {
                        $first->insertBefore($new, $first->firstChild);
                    }
                }
            }
        }

        foreach (array('h1','h2','h3','h4','h5','h6') as $lvl) {
            if (!empty($ovr['remove_' . $lvl])) {
                $nodes = $dom->getElementsByTagName($lvl);

                $toRemove = array();
                for ($i = 1; $i < $nodes->length; $i++) {
                    $toRemove[] = $nodes->item($i);
                }
                foreach ($toRemove as $n) {
                    if ($n && $n->parentNode) $n->parentNode->removeChild($n);
                }
            }
        }

        foreach ($ovr as $key => $val) {
            if (!preg_match('/^change_(h[1-6])_to_(h[1-6])$/', $key, $m)) continue;
            // wp-plugin.md#R39
            if (is_string($val) || is_array($val)) continue;
            $from = $m[1]; $to = $m[2];
            $nodes = $dom->getElementsByTagName($from);
            for ($i = 0; $i < $nodes->length; $i++) {
                $node = $nodes->item($i);
                $new_node = $dom->createElement($to);
                while ($node->firstChild) { $new_node->appendChild($node->firstChild); }
                foreach ($node->attributes as $attr) {
                    $new_node->setAttribute($attr->nodeName, $attr->nodeValue);
                }
                $node->parentNode->replaceChild($new_node, $node);
                break;
            }
        }

        $new_content = '';
        foreach ($dom->childNodes as $child) {
            $new_content .= $dom->saveHTML($child);
        }

        $new_content = preg_replace('/<\?xml encoding="UTF-8"\s*\??>/', '', $new_content);
        return $new_content;
    }
}
