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

        add_filter('wp_get_attachment_image_attributes', array($this, 'apply_image_loading_policy'), 10, 3);

        add_filter('the_content', array($this, 'apply_image_attrs_by_src'), 8);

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
        if (!is_string($html) || $html === '') { echo $html; return; }
        foreach ($this->pending_removals as $target) {
            if (!isset(self::$removal_targets[$target])) continue;
            $html = self::drop_repeats($html, self::$removal_targets[$target]);
        }
        $this->pending_removals = array();
        echo $html;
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
            foreach (array('hsts_max_age','hsts_include_subdomains','hsts_preload','xframe_options','csp_frame_ancestors') as $k) {
                if (array_key_exists($k, $row)) {
                    $cfg[$k] = $row[$k];
                }
            }
            $applied++;
        }
        KAF_Content::capture_pristine_option('kaf_security_headers'); // wp-plugin.md#R26
        update_option('kaf_security_headers', wp_json_encode($cfg));
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    public function render_security_headers() {
        if (is_admin()) return;
        $raw = get_option('kaf_security_headers', '');
        if (empty($raw)) return;
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) return;

        if (!empty($cfg['hsts_max_age']) && is_ssl()) {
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
        $stamp  = date('c');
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

        echo '<style id="kaf-custom-css">' . "\n" . implode("\n", $blocks) . "\n" . '</style>' . "\n";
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

    public function apply_image_attrs_by_src($content) {
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) {
            return $content;
        }
        if (!is_singular() || empty($content)) return $content;
        global $post;
        if (!$post) return $content;
        $alt_map = get_post_meta($post->ID, '_kaf_image_alt_map', true);
        $loading_map = get_post_meta($post->ID, '_kaf_image_loading_map', true);
        $alt_patterns = get_post_meta($post->ID, '_kaf_image_alt_patterns', true);
        $optimized_map = get_post_meta($post->ID, '_kaf_image_optimized_map', true);
        if (!is_array($alt_map)) $alt_map = array();
        if (!is_array($loading_map)) $loading_map = array();
        if (!is_array($alt_patterns)) $alt_patterns = array();
        if (!is_array($optimized_map)) $optimized_map = array();
        if (empty($alt_map) && empty($loading_map) && empty($alt_patterns) && empty($optimized_map)) return $content;

        $pattern_used = array();

        $content = preg_replace_callback('#<img([^>]*?)src=(["\'])([^"\']+)\2([^>]*?)>#i', function($m) use ($alt_map, $loading_map, $alt_patterns, $optimized_map, &$pattern_used) {
            $pre = $m[1]; $q = $m[2]; $src = $m[3]; $post = $m[4];
            $all_attrs = $pre . $post;

            $has_alt = preg_match('/\balt=(["\'])(?!\1).*?\1/', $all_attrs);

            if (isset($alt_map[$src])) {
                $all_attrs = self::write_alt_attr($all_attrs, $alt_map[$src]);
                $has_alt = true;
            }

            if (!$has_alt) {
                foreach ($alt_patterns as $i => $pat) {
                    $needle = isset($pat['needle']) ? $pat['needle'] : null;
                    if ($needle !== null && $needle !== '' && stripos($src, $needle) === false) continue;
                    if (empty($pat['all']) && !empty($pattern_used[$i])) continue;
                    $alt = isset($pat['alt']) ? $pat['alt'] : '';
                    if ($alt === '') continue;
                    $all_attrs = self::write_alt_attr($all_attrs, $alt);
                    $pattern_used[$i] = true;
                    break;
                }
            }

            if (isset($loading_map[$src])) {
                $new_loading = esc_attr($loading_map[$src]);
                if (!preg_match('/\bloading=/', $all_attrs)) {
                    $all_attrs .= ' loading="' . $new_loading . '"';
                }
            }
            $out_src = $src;
            if (isset($optimized_map[$src]) && !empty($optimized_map[$src]['url'])) {
                $out_src = $optimized_map[$src]['url'];
                $all_attrs = self::drop_attr($all_attrs, 'srcset');
                $all_attrs = self::drop_attr($all_attrs, 'sizes');
                if (!empty($optimized_map[$src]['width'])) {
                    $all_attrs = self::write_attr($all_attrs, 'width', (int) $optimized_map[$src]['width']);
                }
                if (!empty($optimized_map[$src]['height'])) {
                    $all_attrs = self::write_attr($all_attrs, 'height', (int) $optimized_map[$src]['height']);
                }
            }
            return '<img' . $all_attrs . ' src=' . $q . $out_src . $q . '>';
        }, $content);
        return $content;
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
            'image_optimize'       => 'apply_image_optimize',

            'url_redirects'        => 'apply_url_redirects',
            'business_info'        => 'apply_business_info',
            'post_slug'            => 'apply_post_slug',

            'internal_links'       => 'apply_related_links',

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
            : KAF_Content::pristine_categories($post_id);

        $geri = array(); $atlanan = array();
        foreach ($istenen as $kategori) {
            $deger = KAF_Content::read_pristine($post_id, $kategori);
            if ($deger === null) { $atlanan[] = $kategori; continue; }

            if ($kategori === 'content_body') {
                wp_update_post(array('ID' => $post_id, 'post_content' => (string) $deger), true);
            } elseif ($kategori === 'post_slug') {
                wp_update_post(array('ID' => $post_id, 'post_name' => sanitize_title((string) $deger)), true);
            } elseif (isset(self::$meta_field_map[$kategori])) {
                $alan = self::$meta_field_map[$kategori];
                if ($deger === '') { delete_post_meta($post_id, $alan); }
                else { update_post_meta($post_id, $alan, $deger); }
            } else {
                $atlanan[] = $kategori; continue;
            }
            $geri[] = $kategori;
        }

        return new WP_REST_Response(array(
            'success'  => true,
            'post_id'  => $post_id,
            'restored' => $geri,
            'skipped'  => $atlanan,
        ), 200);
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

                foreach ($muts as $mut) {
                    $cat = isset($mut['category']) ? (string) $mut['category'] : '';
                    $before = array_key_exists('before', $mut) ? $mut['before'] : null;

                    if ($before === null) { $skipped_no_data++; continue; }

                    if ($cat === 'post_slug') {
                        wp_update_post(array('ID' => $post_id, 'post_name' => sanitize_title((string) $before)));
                        $restored++;
                        continue;
                    }
                    if ($cat === 'content_body') {
                        wp_update_post(array('ID' => $post_id, 'post_content' => (string) $before));
                        $restored++;
                        continue;
                    }
                    if (isset($supported[$cat])) {
                        $meta_key = $supported[$cat];
                        if ($before === '' || $before === null) {
                            delete_post_meta($post_id, $meta_key);
                        } else {
                            update_post_meta($post_id, $meta_key, $before);
                        }

                        // wp-plugin.md#R17
                        foreach (KAF_Content::seo_framework_mirror_fields($cat) as $mirror_key) {
                            if ($before === '' || $before === null) {
                                delete_post_meta($post_id, $mirror_key);
                            } else {
                                update_post_meta($post_id, $mirror_key, $before);
                            }
                        }
                        $aioseo_field = KAF_Content::aioseo_model_field($cat);
                        if ($aioseo_field !== '') {
                            $this->write_aioseo_model($post_id, array($aioseo_field => $before));
                        }
                        $restored++;
                        continue;
                    }

                    $skipped_unsupported++;
                }
            }

            if (!empty($only_paths) && !empty($kept_pages)) {
                $entry['pages'] = $kept_pages;
                $entry['count'] = count($kept_pages);
                $remaining[] = $entry;
            }
        }

        $url_restored = empty($only_paths) ? $this->restore_url_titles($batch_id) : $this->restore_url_titles_for($batch_id, $only_paths);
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
            $value = sanitize_text_field($row['value'] ?? '');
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
            $value   = sanitize_text_field($row['value'] ?? '');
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

    private function write_aioseo_model($post_id, $fields) {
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

    private function write_framework_meta($post_id, $own_key, $category, $value, $row = null) {
        $this->stamp_source_path($post_id, $row);
        update_post_meta($post_id, $own_key, $value);
        foreach (KAF_Content::seo_framework_mirror_fields($category) as $meta_key) {
            update_post_meta($post_id, $meta_key, $value);
        }
        $aioseo_field = KAF_Content::aioseo_model_field($category);
        if ($aioseo_field !== '') {
            $this->write_aioseo_model($post_id, array($aioseo_field => $value));
        }
    }

    private function apply_og_titles($rows) {
        return $this->each($rows, function ($row) {
            $value   = sanitize_text_field($row['value'] ?? '');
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
            $value   = sanitize_text_field($row['value'] ?? '');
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
                    $h1 = isset($headings['h1']) ? sanitize_text_field((string) $headings['h1']) : '';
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
            $alt           = sanitize_text_field($row['alt'] ?? '');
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
            $map[$row['url']] = $map[$row['url']] ?? array();
            if (!in_array($row['target'], $map[$row['url']], true)) {
                $map[$row['url']][] = $row['target'];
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
            $items .= '<li><a href="' . esc_url(home_url($target)) . '">' . esc_html($anchor) . '</a></li>';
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

            $content = preg_replace('/\n?<!-- kaf-related-links -->.*?<!-- \/kaf-related-links -->/s', '', (string) $post->post_content);
            $content = rtrim($content) . "\n" . $block;
            $updated = wp_update_post(array('ID' => $post_id, 'post_content' => $content), true);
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
                if ($term_id > 0 && KAF_Term_Target::write_body($term_id, wp_kses_post($body))) { $applied++; continue; }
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
                $existing = $wpdb->get_col($wpdb->prepare(
                    "SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key ASC",
                    $post_id, '_kaf_ai_backup_%'
                ));
                if (count($existing) >= $backup_limit) {
                    delete_post_meta($post_id, $existing[0]);
                }
                update_post_meta($post_id, '_kaf_ai_backup_' . time(), $post->post_content);
            }
            $updated = wp_update_post(array(
                'ID' => $post_id,
                'post_content' => wp_kses_post($body),
            ), true);
            if (is_wp_error($updated)) {
                $errors[] = array('id' => $post_id, 'url' => isset($row['url']) ? (string) $row['url'] : '', 'msg' => $updated->get_error_message());
            } else {
                $cover_url = isset($row['featured_image_url']) && is_string($row['featured_image_url']) ? trim($row['featured_image_url']) : '';
                if (!empty($cover_url) && !has_post_thumbnail($post_id)) {
                    $cover_id = $this->sideload_featured_image($cover_url, $post_id, get_the_title($post_id));
                    if ($cover_id) { set_post_thumbnail($post_id, (int) $cover_id); }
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
            $title = sanitize_text_field($row['title'] ?? '');
            $content = wp_kses_post($row['content'] ?? '');
            $slug = sanitize_title($row['slug'] ?? $title);
            $raw_post_type = isset($row['post_type']) ? $row['post_type'] : 'page';
            $post_type = in_array($raw_post_type, array('page','post'), true) ? $raw_post_type : 'page';
            $raw_status = isset($row['status']) ? $row['status'] : 'draft';
            $status = in_array($raw_status, array('publish','draft','private'), true) ? $raw_status : 'draft';
            $excerpt = isset($row['excerpt']) && is_string($row['excerpt']) ? sanitize_text_field($row['excerpt']) : '';
            $author_id = isset($row['author_id']) && is_numeric($row['author_id']) ? (int) $row['author_id'] : 0;
            $category_ids = (isset($row['category_ids']) && is_array($row['category_ids']))
                ? array_values(array_filter(array_map('intval', $row['category_ids'])))
                : array();
            $tags = (isset($row['tags']) && is_array($row['tags']))
                ? array_values(array_filter(array_map('sanitize_text_field', $row['tags'])))
                : array();

            $featured_image_url = isset($row['featured_image_url']) && is_string($row['featured_image_url']) ? trim($row['featured_image_url']) : '';

            if (empty($title) || empty($content) || empty($slug)) { $skipped++; continue; }

            $existing = get_posts(array(
                'name' => $slug, 'post_type' => $post_type, 'numberposts' => 1,
                'post_status' => array('publish', 'future', 'draft', 'pending', 'private', 'auto-draft')
            ));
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
                    $old_backups = $wpdb->get_col($wpdb->prepare(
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
                    $res = wp_update_post($upd, true);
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
                } else if (is_wp_error($attachment_id)) {

                    error_log('[KAF] featured image sideload failed for post ' . $target_id . ': ' . $attachment_id->get_error_message());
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
                @unlink($tmp);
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
            $res = wp_update_post(array('ID' => $post_id, 'post_status' => $status), true);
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
                'name' => sanitize_text_field($row['name'] ?? ''),
                'address' => sanitize_text_field($row['address'] ?? ''),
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
            $updated = wp_update_post(array('ID' => $post_id, 'post_name' => $slug), true);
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
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $src = esc_url_raw($row['src'] ?? '');
            $alt = sanitize_text_field($row['alt'] ?? '');
            if (empty($src) || empty($alt)) { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $existing = get_post_meta($post_id, '_kaf_image_alt_map', true);
            $map = is_array($existing) ? $existing : array();
            $map[$src] = $alt;
            update_post_meta($post_id, '_kaf_image_alt_map', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    private static function image_src_in_content($content, $src) {
        if (!is_string($content) || $content === '' || $src === '') { return false; }
        if (strpos($content, $src) !== false) { return true; }
        $base = preg_replace('/-\d+x\d+(\.[a-zA-Z0-9]+)$/', '$1', $src);
        return $base !== $src && strpos($content, $base) !== false;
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
            $alt = sanitize_text_field($row['alt'] ?? '');
            if ($alt === '') { $skipped++; continue; }
            // wp-plugin.md#R16
            if (!$post_id) { $errors[] = self::unresolved_row($row); continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $needle = isset($row['needle']) && $row['needle'] !== null
                ? sanitize_text_field($row['needle'])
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

    private function apply_meta_injects($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $type = sanitize_key($row['type'] ?? '');
            $value = sanitize_text_field($row['value'] ?? '');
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
            if ($post_id && get_post($post_id)) {
                update_post_meta($post_id, '_kaf_schema_jsonld', wp_slash($encoded));
                return true;
            }
            if (!empty($row['url'])) {
                return $this->store_url_map('_kaf_url_schemas', $row['url'], $encoded);
            }
            return 'skipped';
        });
    }

    private function each($rows, $fn) {
        $applied = 0;
        $skipped = 0;
        $errors  = array();
        foreach ($rows as $row) {
            if (!is_array($row)) { $skipped++; continue; }
            $res = $fn($row);
            if ($res === true || $res === 'stored_url') {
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
        return compact('applied', 'skipped', 'errors');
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
        );
        foreach ($pairs as $category => $keys) {
            $value = $singular
                ? get_post_meta($post_id, $keys[0], true)
                : KAF_Content::get_url_map_value($keys[1]);
            if ($value === '' || $value === false || $value === null) continue;
            // wp-plugin.md#R15
            if ($category === 'canonicals') {
                if (!KAF_Content::canonical_belongs_here($value)) continue;
                // wp-plugin.md#R34
                $value = KAF_Content::canonical_site_form($value);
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
                    echo '<script type="application/ld+json" data-kaf-schema="1">' . $u_schema_only . '</script>' . "\n";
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
                echo '<link rel="canonical" href="' . esc_url(KAF_Content::canonical_site_form($u_canonical)) . '" />' . "\n";
            }
            $u_schema = KAF_Content::get_url_map_value('_kaf_url_schemas');
            if ($u_schema !== '' && json_decode($u_schema) !== null) {
                echo '<script type="application/ld+json" data-kaf-schema="1">' . $u_schema . '</script>' . "\n";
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
            echo '<link rel="canonical" href="' . esc_url(KAF_Content::canonical_site_form($canonical)) . '" />' . "\n";
        }

        $schema = $this->meta_or_url_map($post_id, '_kaf_schema_jsonld', '_kaf_url_schemas');
        if (!empty($schema) && json_decode($schema) !== null) {
            echo '<script type="application/ld+json" data-kaf-schema="1">' . $schema . '</script>' . "\n";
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
        $raw = get_post_meta($post->ID, '_kaf_headings_override', true);
        if (empty($raw)) return $content;
        $raw = preg_replace('/(?<!\\\\)u([0-9a-fA-F]{4})/', '\\\\u$1', $raw);
        $ovr = json_decode($raw, true);
        if (!is_array($ovr)) return $content;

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

        if (!empty($ovr['remove_h1_by_text'])) {
            $targets = is_array($ovr['remove_h1_by_text']) ? $ovr['remove_h1_by_text'] : array($ovr['remove_h1_by_text']);
            $nodes = $dom->getElementsByTagName('h1');
            $toRemove = array();
            for ($i = 0; $i < $nodes->length; $i++) {
                $node = $nodes->item($i);
                $txt = trim($node->textContent);
                if (in_array($txt, $targets, true)) $toRemove[] = $node;
            }
            foreach ($toRemove as $n) {
                if ($n && $n->parentNode) $n->parentNode->removeChild($n);
            }
        }

        if (!empty($ovr['remove_empty'])) {
            foreach (array('h1','h2','h3','h4','h5','h6') as $lvl) {
                $nodes = $dom->getElementsByTagName($lvl);
                $toRemove = array();
                for ($i = 0; $i < $nodes->length; $i++) {
                    $node = $nodes->item($i);
                    if (trim($node->textContent) === '' && $node->childNodes->length === 0) {
                        $toRemove[] = $node;
                    }
                }
                foreach ($toRemove as $n) {
                    if ($n && $n->parentNode) $n->parentNode->removeChild($n);
                }
            }
        }

        foreach ($ovr as $key => $val) {
            if (!preg_match('/^change_(h[1-6])_to_(h[1-6])$/', $key, $m)) continue;
            $from = $m[1]; $to = $m[2];
            $nodes = $dom->getElementsByTagName($from);
            $match_text = is_string($val) ? $val : null;
            for ($i = 0; $i < $nodes->length; $i++) {
                $node = $nodes->item($i);
                if ($match_text !== null && trim($node->textContent) !== trim($match_text)) continue;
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
