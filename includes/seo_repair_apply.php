<?php
// wp-plugins/kaf-wp-connector/includes/seo_repair_apply.php
// Mutation Apply Endpoint
// KAF Panel tek POST ile birden Ã§ok kategori
// mutation'ı plugin'e gönderir; bu sınıf server-side fan-out yaparak
// kategori başına helper fonksiyonu çalıştırır, aggregate response döndürür.
//
// Kategori post_meta stratejisi:
// titles / descriptions: mevcut agresif SEO plugin fallback (meta_operations
// deseni) — 13+ plugin key + KAF kendi `_kaf_seo_*`
// og_* / canonical / meta_robots: KAF-owned `_kaf_*` post_meta; render
// `wp_head` action ile enjekte (render_seo_head)
// headings: mevcut headings_operations re-use (DOMDocument parse)
// image_alts: WP native `_wp_attachment_image_alt`
// schemas: KAF `_kaf_schema_jsonld` post_meta + wp_head JSON-LD render
//
// Batch size cap: 100 satır/kategori (PHP max_execution_time güvenliği).

if (!defined('ABSPATH')) {
    exit;
}

class KAF_SEO_Repair_Apply {
    private $main;
    /** Mevcut apply-batch çağrısının batchId'i. apply_page_create gibi alt-method'ların
     *  oluşturduğu post'lara `_kaf_batch_id` post_meta yazabilmesi için class scope. */
    private $current_batch_id = null;
    const BATCH_CAP = 100;

    public function __construct($main) {
        $this->main = $main;
        add_action('wp_head', array($this, 'render_seo_head'), 2);
        // KAF canonical varsa WP Core'un rel_canonical'ını kaldır
        // → duplicate <link rel="canonical"> çakışması engellenir.
        add_action('template_redirect', array($this, 'maybe_remove_core_canonical'));
        // Headings render layer — DOM parse/replace the_content filter'ında.
        add_filter('the_content', array($this, 'apply_headings_override'), 9);
        // img loading=lazy policy (site-level)
        add_filter('wp_get_attachment_image_attributes', array($this, 'apply_image_loading_policy'), 10, 3);
        // per-src image alt + loading injection (the_content filter)
        add_filter('the_content', array($this, 'apply_image_attrs_by_src'), 8);
        // HTTP security headers (HSTS, X-Frame-Options)
        add_action('send_headers', array($this, 'render_security_headers'));
        // custom CSS inject (mobile/font-size fix)
        add_action('wp_head', array($this, 'render_custom_css'), 99);
    }

    // security_headers (TECHNICAL.HSTS_MISSING, XFRAME_OPTIONS_MISSING)
    // Body: {security_headers: [{hsts_max_age, hsts_include_subdomains, hsts_preload, xframe_options, csp_frame_ancestors}]}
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
        update_option('kaf_security_headers', wp_json_encode($cfg));
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    public function render_security_headers() {
        if (is_admin()) return;
        $raw = get_option('kaf_security_headers', '');
        if (empty($raw)) return;
        $cfg = json_decode($raw, true);
        if (!is_array($cfg)) return;
        // HSTS (TECHNICAL.HSTS_MISSING)
        if (!empty($cfg['hsts_max_age']) && is_ssl()) {
            $max_age = max(0, (int) $cfg['hsts_max_age']);
            $parts = array('max-age=' . $max_age);
            if (!empty($cfg['hsts_include_subdomains'])) $parts[] = 'includeSubDomains';
            if (!empty($cfg['hsts_preload'])) $parts[] = 'preload';
            if (!headers_sent()) header('Strict-Transport-Security: ' . implode('; ', $parts));
        }
        // X-Frame-Options (TECHNICAL.XFRAME_OPTIONS_MISSING)
        if (!empty($cfg['xframe_options'])) {
            $xfo = in_array($cfg['xframe_options'], array('DENY','SAMEORIGIN'), true) ? $cfg['xframe_options'] : 'SAMEORIGIN';
            if (!headers_sent()) header('X-Frame-Options: ' . $xfo);
        }
    }

    // custom_css (MOBILE.FONT_SIZE_TOO_SMALL, UX.FONT_SIZE_TOO_SMALL_GENERAL,
    // MOBILE.CONTENT_OVERFLOW, MOBILE.FIXED_WIDTH_LAYOUT, MOBILE.TAP_TARGETS_TOO_CLOSE)
    // Body: {custom_css: [{css: "@media..."}]}  — site-level CSS merge
    private function apply_custom_css($rows) {
        $applied = 0;
        $existing = get_option('kaf_custom_css', '');
        $merged = is_string($existing) ? $existing : '';
        foreach ($rows as $row) {
            if (empty($row['css']) || !is_string($row['css'])) continue;
            // Dedupe: aynı CSS bloğu varsa atla
            $css = trim($row['css']);
            if ($css === '' || strpos($merged, $css) !== false) continue;
            $merged .= "\n/* KAF Phase C — " . date('c') . " */\n" . $css;
            $applied++;
        }
        update_option('kaf_custom_css', $merged);
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    public function render_custom_css() {
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) return;
        $css = get_option('kaf_custom_css', '');
        if (empty($css) || !is_string($css)) return;
        // Basic sanitization: script/expression vb. pattern'leri at
        $css = preg_replace('/<\/?(script|iframe|object|embed)[^>]*>/i', '', $css);
        $css = preg_replace('/expression\s*\(/i', '', $css);
        echo '<style id="kaf-custom-css">' . "\n" . $css . "\n" . '</style>' . "\n";
    }

    // the_content filter: post_meta _kaf_image_alt_map + _kaf_image_loading_map
    // ile img src'sine göre alt + loading attribute'larını inject et.
    public function apply_image_attrs_by_src($content) {
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) {
            return $content;
        }
        if (!is_singular() || empty($content)) return $content;
        global $post;
        if (!$post) return $content;
        $alt_map = get_post_meta($post->ID, '_kaf_image_alt_map', true);
        $loading_map = get_post_meta($post->ID, '_kaf_image_loading_map', true);
        if (!is_array($alt_map)) $alt_map = array();
        if (!is_array($loading_map)) $loading_map = array();
        if (empty($alt_map) && empty($loading_map)) return $content;
        // Regex-based attribute inject — DOM parse burada performans için gereksiz
        $content = preg_replace_callback('#<img([^>]*?)src=(["\'])([^"\']+)\2([^>]*?)>#i', function($m) use ($alt_map, $loading_map) {
            $pre = $m[1]; $q = $m[2]; $src = $m[3]; $post = $m[4];
            $all_attrs = $pre . $post;
            // Alt inject: src'de karşılık varsa, mevcut alt boşsa veya yoksa ekle
            if (isset($alt_map[$src])) {
                $new_alt = esc_attr($alt_map[$src]);
                if (preg_match('/\balt=(["\'])\1/', $all_attrs)) {
                    $all_attrs = preg_replace('/\balt=(["\'])\1/', 'alt="' . $new_alt . '"', $all_attrs, 1);
                } elseif (!preg_match('/\balt=/', $all_attrs)) {
                    $all_attrs .= ' alt="' . $new_alt . '"';
                }
            }
            // Loading inject: src'de karşılık varsa, mevcut loading yoksa ekle
            if (isset($loading_map[$src])) {
                $new_loading = esc_attr($loading_map[$src]);
                if (!preg_match('/\bloading=/', $all_attrs)) {
                    $all_attrs .= ' loading="' . $new_loading . '"';
                }
            }
            return '<img' . $all_attrs . ' src=' . $q . $src . $q . '>';
        }, $content);
        return $content;
    }

    public function maybe_remove_core_canonical() {
        if (!is_singular()) return;
        global $post;
        if (!$post) return;
        $kaf_canonical = get_post_meta($post->ID, '_kaf_canonical', true);
        if (!empty($kaf_canonical)) {
            remove_action('wp_head', 'rel_canonical');
        }
    }

    public function apply_batch($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return new WP_Error('invalid_body', 'JSON body bekleniyor.', array('status' => 400));
        }

        $batch_id = isset($body['batchId']) ? sanitize_text_field($body['batchId']) : 'batch-' . time();
        // apply_page_create gibi alt-method'lar batchId'i `_kaf_batch_id` post_meta'sına yazsın diye sakla.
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
            // yeni kategoriler
            'removals'             => 'apply_removals',
            'image_loading'        => 'apply_image_loading',
            'meta_injects'         => 'apply_meta_injects',
            'lang_code'            => 'apply_lang_code',
            // final 9-code coverage
            'hreflang_self'        => 'apply_hreflang_self',
            'image_alt_by_src'     => 'apply_image_alt_by_src',
            'image_loading_by_src' => 'apply_image_loading_by_src',
            // C-class (11 kod)
            'url_redirects'        => 'apply_url_redirects',
            'business_info'        => 'apply_business_info',
            'post_slug'            => 'apply_post_slug',
            // İç linkleme — "İlgili Sayfalar" bloğu (deterministik)
            'internal_links'       => 'apply_related_links',
            // C-class (LLM content rewrite — 37 kod ortak altyapı)
            'content_body'         => 'apply_content_body',
            'page_create'          => 'apply_page_create',
            'post_status_update'   => 'apply_post_status_update',
            // C-class (yapılabilir "kapsam dışı" — 8 kod)
            'security_headers'     => 'apply_security_headers',
            'custom_css'           => 'apply_custom_css',
        );

        // post_id => [ { category, before, after }, ... ]
        $diffs_by_post = array();

        foreach ($categories as $key => $method) {
            if (!isset($body[$key]) || !is_array($body[$key])) {
                continue;
            }
            $rows = array_slice($body[$key], 0, self::BATCH_CAP);

            // BEFORE — writer çağrılmadan önce mevcut değerleri yakala
            $snapshot = $this->capture_pre_post_meta($key, $rows);

            $results[$key] = $this->$method($rows);

            // AFTER — row'un payload'undan beklenen yeni değeri çıkar (writer'ın yazdığı)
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

        // son batch meta'sını health endpoint için kaydet
        if (class_exists('KAF_Health')) {
            KAF_Health::record_batch($batch_id, $results);
        }

        // Mutation history (admin UI'da tüm geçmiş görüntülenir) + repair state senkronu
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

    // Diff hedefli post_meta tabanlı kategoriler — apply_batch öncesi mevcut değer okunur.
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

    // Yazma öncesi mevcut değer snapshot'ı al (post_id => before value).
    private function capture_pre_post_meta($category, $rows) {
        $snap = array();
        if (!is_array($rows)) return $snap;

        // post-bazlı kolon kategorileri (post_meta dışı — post_name / post_content)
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

        // post_meta tabanlı kategoriler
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

    // Apply-batch row'undan "yeni değer" çıkar (kategori başına şema farklı).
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
                return isset($row['json_ld']) ? wp_json_encode($row['json_ld']) : null;
            case 'post_slug':
                return isset($row['slug']) ? (string) $row['slug'] : null;
            case 'content_body':
                return isset($row['content']) ? (string) $row['content'] : (isset($row['html']) ? (string) $row['html'] : null);
            default:
                return null;
        }
    }

    // Etkilenen post_id'leri toplayıp `kaf_mutation_history` option'a yazar (limit yok,
    // autoload=false → her sayfa yüklemesinde belleğe alınmaz, sadece geçmiş sayfası okurken).
    public static function record_history($batch_id, $body, $known_categories, $diffs_by_post = array()) {
        if (!is_array($body) || !is_array($known_categories)) return;

        $touched = array(); // post_id => [category, ...]
        foreach ($known_categories as $cat) {
            if (!isset($body[$cat]) || !is_array($body[$cat])) continue;
            foreach ($body[$cat] as $row) {
                if (!is_array($row)) continue;
                $pid = 0;
                if (isset($row['post_id']))           $pid = (int) $row['post_id'];
                elseif (isset($row['attachment_id'])) $pid = (int) $row['attachment_id'];
                elseif (isset($row['id']))            $pid = (int) $row['id'];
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

        // 7-gün retention — eski batch history'sini inline temizle. Restore window
        // rollback penceresi 7 gÃ¼n. WP DB şişmesin: rollback edilemeyecek
        // batch'leri taşımanın anlamı yok.
        $hist = self::prune_history_inline($hist);

        // autoload=false zorunlu — büyüdükçe her admin sayfasında belleğe alınmasın.
        update_option('kaf_mutation_history', wp_json_encode($hist), false);

        // Aggregate transient'i invalidate et — yeni batch eklenince stale data göstermesin
        if (class_exists('KAF_History')) {
            KAF_History::invalidate_cache();
        }
    }

    // 7-gün retention helper. Hem record_history sırasında hem restore_batch
    // sırasında çağrılır; iso8601 'at' alanı eski olanları çıkarır. Eski entry'ler
    // zaten 7 günlük rollback penceresi sonrası panelde de listelenmez.
    public static function prune_history_inline($hist) {
        if (!is_array($hist)) return array();
        $cutoff = time() - (7 * 86400);
        $out = array();
        foreach ($hist as $entry) {
            if (!is_array($entry)) continue;
            $at = isset($entry['at']) ? strtotime($entry['at']) : 0;
            if ($at <= 0 || $at >= $cutoff) {
                $out[] = $entry; // taze (veya parse edilemezse korumacı tut)
            }
        }
        return $out;
    }

    // restore-batch handler. KAF panel geri-alma isteÄinden
    // gelir. batchId'ye ait 'before' değerlerini kaf_mutation_history'den okuyup
    // post_meta/post_column'a geri yazar. 7-gün retention; eski batch'ler reddedilir.
    //
    // Kapsam (ilk tur, 9 post-bound kategori):
    // titles, descriptions, og_titles, og_descriptions, canonicals, meta_robots,
    // headings, image_alts, schemas + post_slug, content_body
    // Kapsam dışı (kalıcı, restore edilmiyor):
    // security_headers, custom_css, business_info, page_create, removals,
    // image_loading*, hreflang_self, lang_code, url_redirects, meta_injects
    // → "skipped_unsupported_category" sayacında raporlanır.
    public function restore_batch($request) {
        $body = is_array($request) ? $request : (method_exists($request, 'get_json_params') ? $request->get_json_params() : array());
        if (!is_array($body)) {
            return new WP_Error('invalid_body', 'JSON body bekleniyor.', array('status' => 400));
        }
        $batch_id = isset($body['batchId']) ? sanitize_text_field((string) $body['batchId']) : '';
        if ($batch_id === '') {
            return new WP_Error('invalid_batch', 'batchId zorunlu.', array('status' => 400));
        }

        $raw  = get_option('kaf_mutation_history', '');
        $hist = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($hist)) $hist = array();

        // Inline 7-gün cleanup (eski batch'ler düştürülür ki tekrar restore denenmesin)
        $hist = self::prune_history_inline($hist);

        $supported = self::$meta_field_map; // titles, descriptions, og_*, canonicals, meta_robots, headings, image_alts, schemas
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

            foreach ($pages as $page) {
                $post_id = isset($page['post_id']) ? intval($page['post_id']) : 0;
                if ($post_id <= 0) continue;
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
                        // titles/descriptions üçüncü-parti SEO plugin alanlarına da yansıt
                        if ($cat === 'titles') {
                            update_post_meta($post_id, '_yoast_wpseo_title', $before);
                            update_post_meta($post_id, 'rank_math_title', $before);
                            update_post_meta($post_id, '_aioseo_title', $before);
                        } elseif ($cat === 'descriptions') {
                            update_post_meta($post_id, '_yoast_wpseo_metadesc', $before);
                            update_post_meta($post_id, 'rank_math_description', $before);
                            update_post_meta($post_id, '_aioseo_description', $before);
                        }
                        $restored++;
                        continue;
                    }
                    // Kapsam dışı kategori (security_headers, custom_css, business_info, page_create, vs)
                    $skipped_unsupported++;
                }
            }
            // Bu batch entry'sini history'den çıkar (rollback tek seferlik) — remaining'e koymuyoruz
        }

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

    // Backend `_meta: { autonomousMode, activeMode, enabled }` gönderirse plugin tarafına
    // senkronlanır → admin UI "Otomasyon Modu" kartında gösterilir.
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

    // ===== Writers =====

    // post_id veya url ile lookup — backend URL gönderirse plugin
    // `url_to_postid` ile post_id'ye çevirir (permalink-friendly site şart).
    // host rewrite — dev/staging ortamlarında backend project.domain
    // (host.docker.internal, intranet FQDN) WP home_url host'undan farklı olabilir.
    // url_to_postid strict host match yapar → 0 döner, mutation skipped.
    // Path eşleşiyorsa kabul et (prod'da zaten aynı host).
    private function resolve_post_id($row) {
        if (!empty($row['post_id'])) {
            return intval($row['post_id']);
        }
        if (!empty($row['url'])) {
            $url = (string) $row['url'];
            $id = url_to_postid($url);
            if ($id > 0) return $id;
            // Host rewrite fallback
            $incoming_path = parse_url($url, PHP_URL_PATH);
            if ($incoming_path) {
                $home_url = home_url($incoming_path);
                $id = url_to_postid($home_url);
                if ($id > 0) return $id;
            }
            return 0;
        }
        return 0;
    }

    private function apply_titles($rows) {
        return $this->each($rows, function ($row) {
            $post_id = $this->resolve_post_id($row);
            $value   = sanitize_text_field($row['value'] ?? '');
            if (!$post_id || $value === '') return 'skipped';
            if (!get_post($post_id)) return 'post_not_found';
            update_post_meta($post_id, '_kaf_seo_title', $value);
            update_post_meta($post_id, '_yoast_wpseo_title', $value);
            update_post_meta($post_id, 'rank_math_title', $value);
            update_post_meta($post_id, '_aioseo_title', $value);
            return true;
        });
    }

    private function apply_descriptions($rows) {
        return $this->each($rows, function ($row) {
            $post_id = $this->resolve_post_id($row);
            $value   = sanitize_text_field($row['value'] ?? '');
            if (!$post_id || $value === '') return 'skipped';
            if (!get_post($post_id)) return 'post_not_found';
            update_post_meta($post_id, '_kaf_seo_description', $value);
            update_post_meta($post_id, '_yoast_wpseo_metadesc', $value);
            update_post_meta($post_id, 'rank_math_description', $value);
            update_post_meta($post_id, '_aioseo_description', $value);
            return true;
        });
    }

    private function apply_og_titles($rows) {
        return $this->each($rows, function ($row) {
            $post_id = $this->resolve_post_id($row);
            $value   = sanitize_text_field($row['value'] ?? '');
            if (!$post_id || $value === '') return 'skipped';
            if (!get_post($post_id)) return 'post_not_found';
            update_post_meta($post_id, '_kaf_og_title', $value);
            return true;
        });
    }

    private function apply_og_descriptions($rows) {
        return $this->each($rows, function ($row) {
            $post_id = $this->resolve_post_id($row);
            $value   = sanitize_text_field($row['value'] ?? '');
            if (!$post_id || $value === '') return 'skipped';
            if (!get_post($post_id)) return 'post_not_found';
            update_post_meta($post_id, '_kaf_og_description', $value);
            return true;
        });
    }

    private function apply_canonicals($rows) {
        return $this->each($rows, function ($row) {
            $post_id = $this->resolve_post_id($row);
            $value   = esc_url_raw($row['value'] ?? '');
            if (!$post_id || $value === '') return 'skipped';
            if (!get_post($post_id)) return 'post_not_found';
            update_post_meta($post_id, '_kaf_canonical', $value);
            return true;
        });
    }

    private function apply_meta_robots($rows) {
        $allowed_tokens = array('index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex', 'max-snippet', 'max-image-preview', 'max-video-preview');
        return $this->each($rows, function ($row) use ($allowed_tokens) {
            $post_id = $this->resolve_post_id($row);
            $value   = sanitize_text_field($row['value'] ?? '');
            if (!$post_id || $value === '') return 'skipped';
            if (!get_post($post_id)) return 'post_not_found';
            $tokens = array_map('trim', explode(',', $value));
            foreach ($tokens as $t) {
                $t_base = strtolower(explode(':', $t)[0]);
                if (!in_array($t_base, $allowed_tokens, true)) {
                    return 'invalid_robots_directive:' . $t;
                }
            }
            update_post_meta($post_id, '_kaf_meta_robots', $value);
            return true;
        });
    }

    private function apply_headings($rows) {
        // Batch-level merge: aynı post_id'ye birden fazla headings row
        // (örn. H1_MULTIPLE 2 ayrı remove_h1_by_text rule üretir) geldiğinde
        // her biri post_meta'yı override etmesin — array-type key'leri append et.
        $per_post = array();
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $post_id = $this->resolve_post_id($row);
            $headings = isset($row['headings']) && is_array($row['headings']) ? $row['headings'] : null;
            if (!$post_id || !$headings) continue;
            if (!isset($per_post[$post_id])) $per_post[$post_id] = array();
            foreach ($headings as $k => $v) {
                if (in_array($k, array('remove_h1_by_text','remove_h2_by_text','remove_h3_by_text','remove_h4_by_text','remove_h5_by_text','remove_h6_by_text'), true)) {
                    // Array accumulate
                    if (!isset($per_post[$post_id][$k])) $per_post[$post_id][$k] = array();
                    if (is_array($v)) {
                        $per_post[$post_id][$k] = array_values(array_unique(array_merge($per_post[$post_id][$k], $v)));
                    } else {
                        $per_post[$post_id][$k][] = $v;
                        $per_post[$post_id][$k] = array_values(array_unique($per_post[$post_id][$k]));
                    }
                } else {
                    // Scalar/object override
                    $per_post[$post_id][$k] = $v;
                }
            }
        }
        $applied = 0;
        $skipped = 0;
        $errors = array();
        foreach ($per_post as $post_id => $merged) {
            if (!get_post($post_id)) { $errors[] = array('id'=>$post_id,'msg'=>'post_not_found'); continue; }
            update_post_meta($post_id, '_kaf_headings_override', wp_json_encode($merged));
            $applied++;
        }
        // Unresolvable rows (post_id=0) count as skipped
        foreach ($rows as $row) {
            if (!is_array($row)) { $skipped++; continue; }
            $pid = $this->resolve_post_id($row);
            if (!$pid) $skipped++;
        }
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

    // removals (META_REFRESH vb.) site-level policy kategorisi
    private function apply_removals($rows) {
        // URL granularite — her row'un target'ını kaf_removals option'ına URL bazlı kaydet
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
        update_option('kaf_removals', wp_json_encode($map));
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    // İç linkleme — "İlgili Sayfalar" bloğunu post_content sonuna ekler. Deterministik
    //. İdempotent: blok HTML marker ile sarılır, re-apply
    // mevcut bloğu değiştirir (dublike etmez). Admin "İç Linkler" sayfası için kaf_internal_links
    // option'a (url → links) kayıt yazılır.
    // Body: {internal_links: [{url, links: [{anchor, target}]}]}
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
            if (!$post_id || empty($links)) { $skipped++; continue; }
            $post = get_post($post_id);
            if (!$post) { $skipped++; continue; }
            $block = $this->build_related_block($links);
            if ($block === '') { $skipped++; continue; }
            // İdempotent: önce mevcut kaf-related-links bloğunu çıkar, sonra yenisini ekle.
            $content = preg_replace('/\n?<!-- kaf-related-links -->.*?<!-- \/kaf-related-links -->/s', '', (string) $post->post_content);
            $content = rtrim($content) . "\n" . $block;
            $updated = wp_update_post(array('ID' => $post_id, 'post_content' => $content), true);
            if (is_wp_error($updated)) {
                $errors[] = array('id' => $post_id, 'msg' => $updated->get_error_message());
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
        update_option('kaf_internal_links', wp_json_encode($registry), false);
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    // content_body: LLM-generated post body rewrite (post_content update)
    // 32 kod (LONG_PARAGRAPHS, LOW_WORD_COUNT, LOREM_IPSUM, FRESHNESS, TOPICAL, TRUST,
    // TRUST.KEYWORD_STUFFING, UX.CTA_MISSING, LINKS.*, INTERNAL_LINKS.*, INTENT.*) için ortak handler.
    // Body: {content_body: [{url, body, backup: true/false, keep_shortcodes: true/false}]}
    // Otomatik backup _kaf_ai_backup_<ts> post_meta (5 backup rotation — post_operations.php ile aynı).
    private function apply_content_body($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $body = $row['body'] ?? '';
            if (!$post_id || empty($body)) { $skipped++; continue; }
            $post = get_post($post_id);
            if (!$post) { $skipped++; continue; }
            // Backup rotation (post_operations.php pattern)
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
                $errors[] = array('id' => $post_id, 'msg' => $updated->get_error_message());
            } else {
                $applied++;
            }
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    // page_create: EEAT.ABOUT_CONTACT / AUTHOR_PAGE / LEGAL_PAGES
    // + Auto SEO Blog (D1 enriched fields)
    // Body: {page_create: [{title, content, slug, post_type, status,
    // category_ids?, tags?, featured_image_url?, excerpt?, author_id?}]}
    // Eksik alanlar tolere edilir — EEAT akışı çekirdek alanları yollar.
    // Idempotent: aynı slug varsa skip (duplicate yaratma).
    private function apply_page_create($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        // KAF backend Auto SEO Blog publisher'ın yarattığı post'un permalink'ini job'a yazabilmesi
        // için her oluşturulan post'un `id`, `url`, `edit_url` bilgisini response'a ekleriz.
        // Response'un en sonunda `created` key'i olarak döner.
        $created = array();
        // Aynı slug mevcut bir yayınlanmış içeriğe denk gelirse kopya oluşturmaz; eşleşmeyi döndürür.
        $matched = array();
        foreach ($rows as $row) {
            $title = sanitize_text_field($row['title'] ?? '');
            $content = wp_kses_post($row['content'] ?? '');
            $slug = sanitize_title($row['slug'] ?? $title);
            $post_type = in_array(($row['post_type'] ?? 'page'), array('page','post'), true) ? $row['post_type'] : 'page';
            $status = in_array(($row['status'] ?? 'publish'), array('publish','draft','private'), true) ? $row['status'] : 'publish';
            $excerpt = isset($row['excerpt']) && is_string($row['excerpt']) ? sanitize_text_field($row['excerpt']) : '';
            $author_id = isset($row['author_id']) && is_numeric($row['author_id']) ? (int) $row['author_id'] : 0;
            $category_ids = (isset($row['category_ids']) && is_array($row['category_ids']))
                ? array_values(array_filter(array_map('intval', $row['category_ids'])))
                : array();
            $tags = (isset($row['tags']) && is_array($row['tags']))
                ? array_values(array_filter(array_map('sanitize_text_field', $row['tags'])))
                : array();
            // Ham bırak — decode + esc_url_raw sideload helper'ında yapılır (backend
            // içeriği HTML olduğundan URL "&amp;" entity'leri taşıyabilir).
            $featured_image_url = isset($row['featured_image_url']) && is_string($row['featured_image_url']) ? trim($row['featured_image_url']) : '';

            if (empty($title) || empty($content) || empty($slug)) { $skipped++; continue; }

            // Aynı slug + post_type mevcutsa kopya oluşturma:
            // • Taslak → içeriği güncelle + istenen statüye çek (eski gövde yedeklenir).
            // • Yayınlanmış → oluşturma; `matched` olarak döndür.
            // Statüler explicit — 'any' taslakları kapsamaz.
            $existing = get_posts(array(
                'name' => $slug, 'post_type' => $post_type, 'numberposts' => 1,
                'post_status' => array('publish', 'future', 'draft', 'pending', 'private', 'auto-draft')
            ));
            $target_id = 0;
            $reused = null;
            if (!empty($existing)) {
                $ex = $existing[0];
                if (in_array($ex->post_status, array('draft', 'pending', 'auto-draft'), true)) {
                    // Taslağı güncelle — eski gövdeyi yedekle (5'li rotasyon).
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
                        $errors[] = array('id' => $ex->ID, 'msg' => $res->get_error_message());
                        continue;
                    }
                    $target_id = (int) $ex->ID;
                    $reused = 'draft';
                } else {
                    // Yayınlanmış içerik var — kopya oluşturma, eşleşmeyi döndür.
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
                    $errors[] = array('id' => 0, 'msg' => $new_id->get_error_message());
                    continue;
                }
                $target_id = (int) $new_id;
            }

            // Kaf marker — bu sayfayı KAF'ın oluşturduğunu/yönettiğini işaretle (audit/rollback için)
            update_post_meta($target_id, '_kaf_auto_created', 1);
            update_post_meta($target_id, '_kaf_auto_created_at', current_time('mysql'));
            // Hangi apply-batch'ten geldi — KAF AI İçerikleri admin sayfası "Batch / Kaynak"
            // kolonunda gösterir (auto-seo-blog-XYZ veya başka batch prefix'leri).
            if (!empty($this->current_batch_id)) {
                update_post_meta($target_id, '_kaf_batch_id', $this->current_batch_id);
            }

            // Kategori bağla — sadece geçerli term_id'leri (term_exists kontrolü).
            // post_type='post' için 'category', 'page' için kategori taxonomy yok → atla.
            if ($post_type === 'post' && !empty($category_ids)) {
                $valid_cats = array();
                foreach ($category_ids as $cid) {
                    if (term_exists($cid, 'category')) $valid_cats[] = $cid;
                }
                if (!empty($valid_cats)) {
                    wp_set_post_categories($target_id, $valid_cats, false);
                }
            }

            // Tag'leri bağla — wp_set_post_tags otomatik yeni tag yaratır.
            if ($post_type === 'post' && !empty($tags)) {
                wp_set_post_tags($target_id, $tags, false);
            }

            // Featured image — backend'in gönderdiği URL'i sideload edip post thumbnail set et.
            // sideload_featured_image() uzantısız CDN URL'lerini (Unsplash) ve &amp; entity'li
            // URL'leri de doğru işler; çıplak media_sideload_image() bunları reddediyordu.
            // Taslak reuse'da mevcut thumbnail varsa üzerine yazmayız (yalnız boşsa set edilir).
            if (!empty($featured_image_url) && !has_post_thumbnail($target_id)) {
                $attachment_id = $this->sideload_featured_image($featured_image_url, $target_id, $title);
                if (!is_wp_error($attachment_id) && (int) $attachment_id > 0) {
                    set_post_thumbnail($target_id, (int) $attachment_id);
                } else if (is_wp_error($attachment_id)) {
                    // Best-effort: sideload başarısız olursa post oluşmuş kalsın, sadece log.
                    error_log('[KAF] featured image sideload failed for post ' . $target_id . ': ' . $attachment_id->get_error_message());
                }
            }

            // Post oluşturuldu/güncellendi; permalink + edit URL'i response'a kaydet (KAF panel deep-link için).
            // get_edit_post_link admin user context gerektirir (REST handler'da boş döner) →
            // admin_url ile manuel kuruyoruz; sürekli çalışır. `reused` alanı taslak-yeniden-kullanımını işaretler.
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

    // Featured image'i URL'den indirip post thumbnail olarak ekler.
    //
    // Neden çıplak media_sideload_image() değil: WP çekirdeği (wp-admin/includes/media.php)
    // sideload edilecek URL'in path'inde dosya uzantısı (.jpg/.png/...) ARAR; yoksa
    // "Invalid image URL" WP_Error döner. Unsplash CDN URL'leri uzantısızdır
    // (".../photo-1551288049-bebda4e38f71?...") → featured image sessizce set edilemiyordu.
    // Ayrıca backend içeriği HTML olduğundan src "&amp;" entity'leri taşıyabiliyor.
    //
    // Bu helper: entity decode → download_url ile indir → gerçek MIME'dan uzantı türet →
    // düzgün uzantılı isimle media_handle_sideload (uzantı kontrolü artık geçer).
    //
    // @param string $url     Featured image URL (encode'lu olabilir)
    // @param int    $post_id Eklenecek post
    // @param string $desc    Attachment başlığı/alt için açıklama
    // @return int|WP_Error   attachment id veya hata
    private function sideload_featured_image($url, $post_id, $desc) {
        if (!function_exists('media_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        // HTML içeriğinden gelen "&amp;" gibi entity'leri gerçek URL'e çevir.
        $url = html_entity_decode($url, ENT_QUOTES);
        $url = esc_url_raw(trim($url));
        if (empty($url)) {
            return new WP_Error('kaf_bad_image_url', 'Empty/invalid featured image URL.');
        }

        // 1) Geçici dosyaya indir (redirect + SSL çekirdek tarafından handle edilir).
        $tmp = download_url($url, 25);
        if (is_wp_error($tmp)) {
            return $tmp;
        }

        // 2) Gerçek MIME'dan uzantı türet — URL'de uzantı olmasa bile (Unsplash).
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
            // MIME tespit edilemediyse: URL path'inden uzantı dene, son çare jpg.
            $path = wp_parse_url($url, PHP_URL_PATH);
            if ($path && preg_match('/\.(jpe?g|png|gif|webp)$/i', $path, $mm)) {
                $ext = (strtolower($mm[1]) === 'jpeg') ? 'jpg' : strtolower($mm[1]);
            } else {
                $ext = 'jpg';
            }
        }

        // 3) Düzgün uzantılı isimle sideload — WP'nin uzantı kontrolü artık geçer.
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
            // media_handle_sideload başarısızsa geçici dosyayı temizle (aksi halde sızar).
            if (file_exists($tmp)) {
                @unlink($tmp);
            }
            return $attachment_id;
        }
        return (int) $attachment_id;
    }

    // Auto SEO Blog — mevcut WP post'unun post_status'ünü günceller (draft → publish vb.).
    // Body: {post_status_update: [{id: <post_id>, status: 'publish'|'draft'|'private'}]}
    // Response: updated:[{id, url, edit_url, status}] — backend write-back wpPostUrl + status'i job'a yazsın diye.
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
                // idempotent — zaten hedef statüde, başarı say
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
                $errors[] = array('id' => $post_id, 'msg' => $res->get_error_message());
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

    // url_redirects: site-level URL normalization toggle flags
    // Body: {url_redirects: [{type: "force_lowercase"|"underscore_to_hyphen"|"strip_trailing_qmark"|
    // "strip_session_id"|"param_whitelist", value: true/array}]} → kaf_redirect_rules option'a merge
    private function apply_url_redirects($rows) {
        $applied = 0;
        $existing_raw = get_option('kaf_redirect_rules', '');
        $rules = !empty($existing_raw) ? (json_decode($existing_raw, true) ?: array()) : array();
        if (!isset($rules['query_cleanup']) || !is_array($rules['query_cleanup'])) $rules['query_cleanup'] = array();
        if (!isset($rules['custom']) || !is_array($rules['custom'])) $rules['custom'] = array();
        foreach ($rows as $row) {
            // 404 → 301 custom redirect. from/to path; from'a göre
            // dedupe (idempotent re-apply). Type-toggle satırlarından ayrı ele alınır.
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
        update_option('kaf_redirect_rules', wp_json_encode($rules));
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    // business_info: LocalBusiness schema post_meta (wp_head JSON-LD render)
    // Body: {business_info: [{url, name, address, email, phone}]}
    private function apply_business_info($rows) {
        $applied = 0; $skipped = 0;
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            if (!$post_id) { $skipped++; continue; }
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
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => array());
    }

    // post_slug: META.URL_TOO_LONG fix (slug/post_name rewrite)
    // Body: {post_slug: [{url, slug}]}
    private function apply_post_slug($rows) {
        $applied = 0; $skipped = 0; $errors = array();
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $slug = sanitize_title($row['slug'] ?? '');
            if (!$post_id || empty($slug)) { $skipped++; continue; }
            $post = get_post($post_id);
            if (!$post) { $skipped++; continue; }
            $updated = wp_update_post(array('ID' => $post_id, 'post_name' => $slug), true);
            if (is_wp_error($updated)) {
                $errors[] = array('id' => $post_id, 'msg' => $updated->get_error_message());
            } else {
                $applied++;
            }
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => $errors);
    }

    // hreflang_self: self-alternate link per URL (wp_head inject)
    private function apply_hreflang_self($rows) {
        $applied = 0; $skipped = 0;
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $hreflang = sanitize_text_field($row['hreflang'] ?? '');
            $href = esc_url_raw($row['href'] ?? '');
            if (!$post_id || empty($hreflang) || empty($href)) { $skipped++; continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            // Multi-hreflang per post: array persist
            $existing = get_post_meta($post_id, '_kaf_hreflang_self', true);
            if (is_array($existing)) {
                $list = $existing;
            } elseif (empty($existing)) {
                $list = array();
            } else {
                $decoded = json_decode($existing, true);
                $list = is_array($decoded) ? $decoded : array();
            }
            // Dedupe by hreflang
            $list = array_values(array_filter($list, function($e) use ($hreflang) { return $e['hreflang'] !== $hreflang; }));
            $list[] = array('hreflang' => $hreflang, 'href' => $href);
            update_post_meta($post_id, '_kaf_hreflang_self', $list);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => array());
    }

    // image alt by src (the_content filter ile img[src="..."] alt inject)
    private function apply_image_alt_by_src($rows) {
        $applied = 0; $skipped = 0;
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $src = esc_url_raw($row['src'] ?? '');
            $alt = sanitize_text_field($row['alt'] ?? '');
            if (!$post_id || empty($src) || empty($alt)) { $skipped++; continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $existing = get_post_meta($post_id, '_kaf_image_alt_map', true);
            $map = is_array($existing) ? $existing : array();
            $map[$src] = $alt;
            update_post_meta($post_id, '_kaf_image_alt_map', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => array());
    }

    // image loading by src (the_content filter ile img[src="..."] loading inject)
    private function apply_image_loading_by_src($rows) {
        $applied = 0; $skipped = 0;
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $src = esc_url_raw($row['src'] ?? '');
            $loading = sanitize_text_field($row['loading'] ?? 'lazy');
            if (!$post_id || empty($src)) { $skipped++; continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            $existing = get_post_meta($post_id, '_kaf_image_loading_map', true);
            $map = is_array($existing) ? $existing : array();
            $map[$src] = $loading;
            update_post_meta($post_id, '_kaf_image_loading_map', $map);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => array());
    }

    // meta_injects (charset/viewport/author) post_meta
    private function apply_meta_injects($rows) {
        $applied = 0; $skipped = 0;
        foreach ($rows as $row) {
            $post_id = $this->resolve_post_id($row);
            $type = sanitize_key($row['type'] ?? '');
            $value = sanitize_text_field($row['value'] ?? '');
            if (!$post_id || empty($type) || empty($value)) { $skipped++; continue; }
            if (!get_post($post_id)) { $skipped++; continue; }
            // Per-URL granularity, post_meta persist
            update_post_meta($post_id, '_kaf_meta_' . $type, $value);
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => $skipped, 'errors' => array());
    }

    // lang_code per-URL override (site-level wp_options daha güçlü; post-level ignored unless requested)
    private function apply_lang_code($rows) {
        $applied = 0;
        foreach ($rows as $row) {
            if (empty($row['value'])) continue;
            // Site-level write (aynı filter_language_attributes ile tetiklenir)
            update_option('kaf_lang_code', sanitize_text_field($row['value']));
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    // image_loading policy (site-level, URL agnostic)
    private function apply_image_loading($rows) {
        // Son row'un value'su (lazy/eager) option'a yazılır — site-level policy
        $applied = 0;
        foreach ($rows as $row) {
            if (empty($row['value'])) continue;
            update_option('kaf_image_loading_policy', sanitize_text_field($row['value']));
            $applied++;
        }
        return array('applied' => $applied, 'skipped' => 0, 'errors' => array());
    }

    // img[loading] attribute filter (site-level policy)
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
            $post_id = $this->resolve_post_id($row);
            $json_ld = $row['json_ld'] ?? null;
            if (!$post_id || $json_ld === null) return 'skipped';
            if (!get_post($post_id)) return 'post_not_found';
            $encoded = (is_array($json_ld) || is_object($json_ld))
                ? wp_json_encode($json_ld)
                : (string) $json_ld;
            if (json_decode($encoded) === null && strtolower(trim($encoded)) !== 'null') {
                return 'invalid_json_ld';
            }
            update_post_meta($post_id, '_kaf_schema_jsonld', $encoded);
            return true;
        });
    }

    // ===== Shared iterator =====

    private function each($rows, $fn) {
        $applied = 0;
        $skipped = 0;
        $errors  = array();
        foreach ($rows as $row) {
            if (!is_array($row)) { $skipped++; continue; }
            $res = $fn($row);
            if ($res === true) {
                $applied++;
            } elseif ($res === 'skipped') {
                $skipped++;
            } else {
                $errors[] = array(
                    'id'  => intval($row['post_id'] ?? $row['attachment_id'] ?? 0),
                    'msg' => (string) $res,
                );
            }
        }
        return compact('applied', 'skipped', 'errors');
    }

    // ===== wp_head renderer =====

    public function render_seo_head() {
        // guard: crawler bypass aktifse mutation'ları enjekte etme
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) {
            return;
        }
        if (!is_singular()) {
            return;
        }
        global $post;
        if (!$post) return;
        $post_id = $post->ID;

        $og_title = get_post_meta($post_id, '_kaf_og_title', true);
        if (!empty($og_title)) {
            echo '<meta property="og:title" content="' . esc_attr($og_title) . '" />' . "\n";
        }

        $og_desc = get_post_meta($post_id, '_kaf_og_description', true);
        if (!empty($og_desc)) {
            echo '<meta property="og:description" content="' . esc_attr($og_desc) . '" />' . "\n";
        }

        $canonical = get_post_meta($post_id, '_kaf_canonical', true);
        if (!empty($canonical)) {
            echo '<link rel="canonical" href="' . esc_url($canonical) . '" />' . "\n";
        }

        // not: meta robots artık tek kaynaktan yönetilir — `wp_robots`
        // filter (KAF_Indexation_Control). Post-level override apply-batch
        // ile post_meta'ya yazılır ama HTML render'ı `wp_robots` filter'ına FAZ
        // 2.7'de entegre edilir (indexation_control içinde per-URL directive'le
        // birleştirilecek). Şimdilik post_meta sadece audit/SeoMutation kaydı için.

        $schema = get_post_meta($post_id, '_kaf_schema_jsonld', true);
        if (!empty($schema) && json_decode($schema) !== null) {
            echo '<script type="application/ld+json">' . $schema . '</script>' . "\n";
        }

        // meta_injects (charset/viewport/author) render
        $viewport = get_post_meta($post_id, '_kaf_meta_viewport', true);
        if (!empty($viewport)) {
            echo '<meta name="viewport" content="' . esc_attr($viewport) . '" />' . "\n";
        }
        $author = get_post_meta($post_id, '_kaf_meta_author', true);
        if (!empty($author)) {
            echo '<meta name="author" content="' . esc_attr($author) . '" />' . "\n";
        }
        // charset: WP core zaten basar, ama KAF override varsa — tema WP head'e sok
        $charset = get_post_meta($post_id, '_kaf_meta_charset', true);
        if (!empty($charset)) {
            echo '<!-- kaf-charset-override: ' . esc_attr($charset) . ' -->' . "\n";
        }

        // self-hreflang links (per-URL reciprocal; hreflang-map endpoint'ten bağımsız)
        $hreflang_self = get_post_meta($post_id, '_kaf_hreflang_self', true);
        if (is_array($hreflang_self) && !empty($hreflang_self)) {
            foreach ($hreflang_self as $entry) {
                if (empty($entry['hreflang']) || empty($entry['href'])) continue;
                printf('<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                    esc_attr($entry['hreflang']), esc_url($entry['href']));
            }
        }

        // LocalBusiness / Organization schema (EEAT.BUSINESS_ADDRESS/CONTACT_*)
        $business = get_post_meta($post_id, '_kaf_business_info', true);
        if (is_array($business) && !empty($business)) {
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

    // Headings render layer. the_content filter priority 9 (KSES/autop öncesi).
    // _kaf_headings_override post_meta JSON:
    // { h1: "New H1", h2: "New H2",
    // remove_h1: true, change_h1_to_h2: "old text" }
    public function apply_headings_override($content) {
        if (isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request()) {
            return $content;
        }
        if (!is_singular() || empty($content)) return $content;
        global $post;
        if (!$post) return $content;
        $raw = get_post_meta($post->ID, '_kaf_headings_override', true);
        if (empty($raw)) return $content;
        $ovr = json_decode($raw, true);
        if (!is_array($ovr)) return $content;

        // DOMDocument yükleme — HTML5 için libxml_use_internal_errors ile warn bastır.
        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        // 1) set_text: h1/h2/... değerlerini doğrudan ilk eşleşene ata
        foreach (array('h1','h2','h3','h4','h5','h6') as $lvl) {
            if (!empty($ovr[$lvl])) {
                $nodes = $dom->getElementsByTagName($lvl);
                $first = $nodes->length > 0 ? $nodes->item(0) : null;
                if ($first instanceof DOMElement) {
                    // PHP 8.1+: DOMNameSpaceNode::$nodeValue readonly olduğu için
                    // doğrudan assignment yerine instanceof guard + nodeValue ata.
                    // DOMElement'te bu legal ve mevcut child'ları temizleyip text basar.
                    $first->nodeValue = $ovr[$lvl];
                } else {
                    // Yoksa içerik başına inject
                    $new = $dom->createElement($lvl, htmlspecialchars($ovr[$lvl]));
                    $first = $dom->documentElement ?? null;
                    if ($first && $first->firstChild) {
                        $first->insertBefore($new, $first->firstChild);
                    }
                }
            }
        }
        // 2) remove_hN: fazladan (ilk hariç) aynı level heading'leri kaldır
        foreach (array('h1','h2','h3','h4','h5','h6') as $lvl) {
            if (!empty($ovr['remove_' . $lvl])) {
                $nodes = $dom->getElementsByTagName($lvl);
                // ilk hariç hepsini sil (canlı list'ten kopya alıp)
                $toRemove = array();
                for ($i = 1; $i < $nodes->length; $i++) {
                    $toRemove[] = $nodes->item($i);
                }
                foreach ($toRemove as $n) {
                    if ($n && $n->parentNode) $n->parentNode->removeChild($n);
                }
            }
        }
        // 2b) — remove_h1_by_text: H1_MULTIPLE (matchText-based surgical removal)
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
        // 2c) — remove_empty (hN:empty rule-engine output)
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
        // 3) change_hN_to_hM: tag dönüşümü (matchText varsa o, değilse ilk eşleşme)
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
                break; // tek seferde
            }
        }

        // Serialize — wrapper div yok, doğrudan inner HTML
        $new_content = '';
        foreach ($dom->childNodes as $child) {
            $new_content .= $dom->saveHTML($child);
        }
        // xml encoding pragma'sını temizle
        $new_content = preg_replace('/<\?xml encoding="UTF-8"\?>/', '', $new_content);
        return $new_content;
    }
}
