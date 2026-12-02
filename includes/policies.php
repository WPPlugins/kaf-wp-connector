<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Policies {
    private $main;

    public function __construct($main) {
        $this->main = $main;
        add_action('admin_menu', array($this, 'add_submenu'), 12);
    }

    public function add_submenu() {
        if (empty(get_option('kaf_connection_code'))) return;
        add_submenu_page(
            'kaf-connector',
            'Aktif Kurallar',
            'Aktif Kurallar',
            'manage_options',
            'kaf-connector-policies',
            array($this, 'render_page')
        );
    }

    private static function opt_json($key) {
        $raw = get_option($key, '');
        if (empty($raw)) return null;
        $val = json_decode($raw, true);
        return is_array($val) ? $val : null;
    }

    private static function bool_pill($on, $on_label = 'aktif', $off_label = 'pasif') {
        if ($on) {
            return '<span class="kaf-pill kaf-pill-connected"><span class="kaf-dot"></span> ' . esc_html($on_label) . '</span>';
        }
        return '<span class="kaf-pill kaf-pill-idle"><span class="kaf-dot kaf-dot-idle"></span> ' . esc_html($off_label) . '</span>';
    }

    public function render_page() {
        if (!current_user_can('manage_options')) wp_die('Yetkiniz yok.');

        $back_url = admin_url('admin.php?page=kaf-connector');
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-history-head">
                <div>
                    <a href="<?php echo esc_url($back_url); ?>" class="kaf-back">
                        <span class="dashicons dashicons-arrow-left-alt2"></span> KAF AI SEO
                    </a>
                    <h1>Aktif Kurallar</h1>
                    <p class="kaf-history-sub">
                        KAF AI'nın bu sitede çalıştırdığı tüm SEO ayarları — hangi sayfada hangi düzeltme aktif,
                        hangi yönlendirme tanımlı, hangi dil eşlemesi var. Hepsi şeffaf şekilde burada.
                    </p>
                </div>
            </div>

            <nav class="kaf-policy-nav">
                <a href="#post-meta">Sayfa SEO Alanları</a>
                <a href="#robots">Robots.txt</a>
                <a href="#sitemap">Sitemap</a>
                <a href="#indexation">İndeksleme</a>
                <a href="#hreflang">Çoklu Dil</a>
                <a href="#link-rel">Link Politikası</a>
                <a href="#redirect">Yönlendirme</a>
                <a href="#parse-time">Sayfa Hızı</a>
                <a href="#image">Görsel</a>
                <a href="#removals">Eleman Kaldırma</a>
                <a href="#security">Güvenlik Başlıkları</a>
                <a href="#custom-css">Özel CSS</a>
            </nav>

            <?php
            $this->section_post_meta();
            $this->section_robots();
            $this->section_sitemap();
            $this->section_indexation();
            $this->section_hreflang();
            $this->section_link_rel();
            $this->section_redirect();
            $this->section_parse_time();
            $this->section_image();
            $this->section_removals();
            $this->section_security();
            $this->section_custom_css();
            ?>
        </div>
        <?php
    }

    /* ============================================================
       Post Meta — apply-batch'in yazdığı `_kaf_*` post_meta'lar
       ============================================================ */
    private function section_post_meta() {
        global $wpdb;
        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT meta_key, COUNT(DISTINCT post_id) AS posts
             FROM {$wpdb->postmeta}
             WHERE meta_key LIKE '\_kaf\_%'
             GROUP BY meta_key
             ORDER BY posts DESC"
        );
        $total_meta = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_kaf\_%'"
        );
        $unique_posts = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_kaf\_%'"
        );
        $labels = array(
            '_kaf_seo_title'           => 'Title',
            '_kaf_seo_description'     => 'Meta Description',
            '_kaf_og_title'            => 'OG Başlık',
            '_kaf_og_description'      => 'OG Açıklama',
            '_kaf_canonical'           => 'Canonical URL',
            '_kaf_meta_robots'         => 'Meta Robots',
            '_kaf_headings_override'   => 'Başlıklar (H1-H6)',
            '_kaf_schema_jsonld'       => 'JSON-LD Şema',
            '_kaf_image_alt_map'       => 'Görsel ALT (eşleme)',
            '_kaf_link_text_map'       => 'Link Metni (eşleme)',
            '_kaf_phrase_map'          => 'Cümle Düzeltmesi (eşleme)',
            '_kaf_content_blocks'      => 'İçerik Bloğu',
            '_kaf_image_loading_map'   => 'Lazy Loading (eşleme)',
            '_kaf_image_priority'      => 'Ana Görsel Önceliği',
            '_kaf_image_alt_patterns'  => 'Görsel ALT (desen)',
            '_kaf_image_optimized_map' => 'Görsel Optimizasyonu (eşleme)',
        );
        ?>
        <section id="post-meta" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-database"></span> Post Meta Kapsama</h2>
                <p>KAF AI bu sitede <strong><?php echo (int) $unique_posts; ?></strong> sayfada SEO bilgilerini güncelledi —
                başlık, meta açıklama, schema gibi <strong><?php echo (int) $total_meta; ?></strong> ayrı alan.</p>
            </div>
            <?php if (empty($rows)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Henüz hiçbir sayfaya SEO düzeltmesi uygulanmamış.</p></div></div>
            <?php else: ?>
                <div class="kaf-card kaf-table-card">
                    <table class="kaf-table">
                        <thead>
                            <tr>
                                <th>Tür</th>
                                <th>Meta Key</th>
                                <th class="kaf-col-stats">Sayfa</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $r):
                                $key = $r->meta_key;
                                $label = isset($labels[$key]) ? $labels[$key] : preg_replace('/^_kaf_/', '', $key);
                            ?>
                                <tr>
                                    <td><strong><?php echo esc_html($label); ?></strong></td>
                                    <td><code class="kaf-code"><?php echo esc_html($key); ?></code></td>
                                    <td class="kaf-col-stats"><div class="kaf-stat-num"><?php echo (int) $r->posts; ?></div></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Robots.txt */
    private function section_robots() {
        $content = get_option('kaf_robots_txt_content', '');
        ?>
        <section id="robots" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-shield-alt"></span> Robots.txt</h2>
                <?php echo wp_kses_post(self::bool_pill(!empty($content), 'KAF yönetiyor', 'WP varsayılanı')); ?>
            </div>
            <?php if (!empty($content)): ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <pre class="kaf-pre"><?php echo esc_html($content); ?></pre>
                        <div class="kaf-policy-foot">
                            <strong><?php echo (int) substr_count($content, "\n"); ?></strong> satır ·
                            <strong><?php echo (int) strlen($content); ?></strong> bayt
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">robots.txt'i KAF AI yönetmiyor; WordPress varsayılanı kullanılıyor.</p></div></div>
            <?php endif; ?>
        </section>
        <?php
    }

    private function section_sitemap() {
        $urls_raw = get_option('kaf_sitemap_urls', '');
        $urls = is_array($urls_raw) ? $urls_raw : (is_string($urls_raw) ? maybe_unserialize($urls_raw) : array());
        if (!is_array($urls)) $urls = array();
        ?>
        <section id="sitemap" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-networking"></span> Sitemap</h2>
                <span class="kaf-impact-meta"><?php echo count($urls); ?> URL</span>
            </div>
            <?php if (empty($urls)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Sitemap URL'i kaydedilmemiş.</p></div></div>
            <?php else: ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <ul class="kaf-flat-list">
                            <?php foreach ($urls as $u): ?>
                                <li><a href="<?php echo esc_url($u); ?>" target="_blank" rel="noopener"><span class="dashicons dashicons-external"></span><?php echo esc_html($u); ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Indexation Rules */
    private function section_indexation() {
        $cfg = self::opt_json('kaf_indexation_rules');
        $rules = ($cfg && isset($cfg['rules']) && is_array($cfg['rules'])) ? $cfg['rules'] : array();
        ?>
        <section id="indexation" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-filter"></span> İndeksleme Kuralları</h2>
                <span class="kaf-impact-meta"><?php echo count($rules); ?> kural</span>
            </div>
            <?php if (empty($rules)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Henüz indeksleme kuralı tanımlanmamış.</p></div></div>
            <?php else: ?>
                <div class="kaf-card kaf-table-card">
                    <table class="kaf-table">
                        <thead>
                            <tr><th>Pattern</th><th>Tip</th><th>Aksiyon</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rules as $r):
                                $pattern = isset($r['pattern']) ? $r['pattern'] : (isset($r['url']) ? $r['url'] : '—');
                                $type = isset($r['type']) ? $r['type'] : 'pattern';
                                $action = isset($r['action']) ? $r['action'] : 'noindex';
                            ?>
                                <tr>
                                    <td><code class="kaf-code"><?php echo esc_html($pattern); ?></code></td>
                                    <td><span class="kaf-cat-chip"><?php echo esc_html($type); ?></span></td>
                                    <td><span class="kaf-cat-chip"><?php echo esc_html($action); ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Hreflang */
    private function section_hreflang() {
        $cfg = self::opt_json('kaf_hreflang_map');
        $entries = array();
        if (is_array($cfg)) {
            if (isset($cfg['map']) && is_array($cfg['map']))           $entries = $cfg['map'];
            elseif (isset($cfg['pages']) && is_array($cfg['pages']))   $entries = $cfg['pages'];
        }
        $lang = get_option('kaf_lang_code', '');
        ?>
        <section id="hreflang" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-translation"></span> Hreflang</h2>
                <span class="kaf-impact-meta">
                    <?php echo count($entries); ?> sayfa
                    <?php if (!empty($lang)): ?> · <code class="kaf-code"><?php echo esc_html($lang); ?></code><?php endif; ?>
                </span>
            </div>
            <?php if (empty($entries)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Henüz çoklu dil eşlemesi tanımlanmamış.</p></div></div>
            <?php else: ?>
                <div class="kaf-card kaf-table-card">
                    <table class="kaf-table">
                        <thead><tr><th>URL</th><th>Alternatifler</th></tr></thead>
                        <tbody>
                            <?php foreach ($entries as $e):
                                $url = isset($e['url']) ? $e['url'] : '';
                                $alts = isset($e['alternates']) && is_array($e['alternates']) ? $e['alternates'] : array();
                            ?>
                                <tr>
                                    <td>
                                        <a class="kaf-page-url-strong" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">
                                            <span class="dashicons dashicons-external"></span><?php echo esc_html($url); ?>
                                        </a>
                                    </td>
                                    <td>
                                        <div class="kaf-cat-list">
                                            <?php foreach ($alts as $a):
                                                $hl = isset($a['hreflang']) ? $a['hreflang'] : '?';
                                                $href = isset($a['href']) ? $a['href'] : '';
                                            ?>
                                                <span class="kaf-cat-chip" title="<?php echo esc_attr($href); ?>"><?php echo esc_html($hl); ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Link Rel Policy */
    private function section_link_rel() {
        $cfg = self::opt_json('kaf_link_rel_policy');
        ?>
        <section id="link-rel" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-admin-links"></span> Link Politikası</h2>
                <?php echo wp_kses_post(self::bool_pill($cfg !== null)); ?>
            </div>
            <?php if (empty($cfg)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Link politikası tanımlanmamış.</p></div></div>
            <?php else:
                $ext = isset($cfg['external']) ? $cfg['external'] : array();
                $int = isset($cfg['internal']) ? $cfg['internal'] : array();
                $whitelist = isset($ext['whitelist_domains']) && is_array($ext['whitelist_domains']) ? $ext['whitelist_domains'] : array();
            ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">Dış bağlantı kuralı</span>
                            <code class="kaf-code"><?php echo esc_html(isset($ext['default_rel']) ? $ext['default_rel'] : '—'); ?></code>
                        </div>
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">İç bağlantılarda nofollow temizliği</span>
                            <span><?php echo !empty($int['strip_nofollow']) ? '<span class="kaf-inline-ok"><span class="dashicons dashicons-yes"></span> aktif</span>' : '<span class="kaf-inline-soft">pasif</span>'; ?></span>
                        </div>
                        <div class="kaf-kv kaf-kv-stack">
                            <span class="kaf-kv-label">İzinli alan adları (<?php echo count($whitelist); ?>)</span>
                            <?php if (!empty($whitelist)): ?>
                                <div class="kaf-cat-list">
                                    <?php foreach ($whitelist as $d): ?>
                                        <span class="kaf-cat-chip"><?php echo esc_html($d); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <span class="kaf-inline-soft">tanımlı değil</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Redirect Rules */
    private function section_redirect() {
        $cfg = self::opt_json('kaf_redirect_rules');
        $custom = ($cfg && isset($cfg['custom']) && is_array($cfg['custom'])) ? $cfg['custom'] : array();
        $qclean = ($cfg && isset($cfg['query_cleanup']) && is_array($cfg['query_cleanup'])) ? $cfg['query_cleanup'] : array();
        $trailing = $cfg ? (isset($cfg['trailing_slash']) ? $cfg['trailing_slash'] : null) : null;
        ?>
        <section id="redirect" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-randomize"></span> Yönlendirme Kuralları</h2>
                <span class="kaf-impact-meta"><?php echo count($custom) + count($qclean); ?> kural</span>
            </div>
            <?php if (empty($cfg)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Yönlendirme kuralı yok.</p></div></div>
            <?php else: ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">URL sonu eğik çizgi</span>
                            <span>
                                <?php if ($trailing === 'with'): ?><span class="kaf-cat-chip">/ ekle</span>
                                <?php elseif ($trailing === 'without'): ?><span class="kaf-cat-chip">/ kaldır</span>
                                <?php else: ?><span class="kaf-inline-soft">değişmez</span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                </div>
                <?php if (!empty($custom)): ?>
                    <div class="kaf-card kaf-table-card" style="margin-top: 12px;">
                        <table class="kaf-table">
                            <thead><tr><th>Kaynak URL</th><th>Hedef URL</th><th class="kaf-col-stats">Tip</th></tr></thead>
                            <tbody>
                                <?php foreach ($custom as $r): ?>
                                    <tr>
                                        <td><code class="kaf-code"><?php echo esc_html(isset($r['from']) ? $r['from'] : '—'); ?></code></td>
                                        <td><code class="kaf-code"><?php echo esc_html(isset($r['to']) ? $r['to'] : '—'); ?></code></td>
                                        <td class="kaf-col-stats"><span class="kaf-cat-chip">301</span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <?php if (!empty($qclean)): ?>
                    <div class="kaf-card" style="margin-top: 12px;">
                        <div class="kaf-card-body">
                            <div class="kaf-kv kaf-kv-stack">
                                <span class="kaf-kv-label">URL parametre temizliği (<?php echo count($qclean); ?>)</span>
                                <div class="kaf-cat-list">
                                    <?php foreach ($qclean as $q): ?>
                                        <span class="kaf-cat-chip"><?php echo esc_html(is_string($q) ? $q : wp_json_encode($q)); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Parse-Time Filters */
    private function section_parse_time() {
        $cfg = self::opt_json('kaf_parse_time_config');
        ?>
        <section id="parse-time" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-controls-forward"></span> Sayfa Hızı Filtreleri</h2>
                <?php echo wp_kses_post(self::bool_pill($cfg !== null)); ?>
            </div>
            <?php if (empty($cfg)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Sayfa hızı düzenlemesi tanımlanmamış.</p></div></div>
            <?php else:
                $defer_excl  = isset($cfg['defer_exclude']) && is_array($cfg['defer_exclude']) ? $cfg['defer_exclude'] : array();
                $crit        = isset($cfg['critical_css_handles']) && is_array($cfg['critical_css_handles']) ? $cfg['critical_css_handles'] : array();
            ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">Script erteleme</span>
                            <?php echo !empty($cfg['defer_scripts']) ? '<span class="kaf-inline-ok"><span class="dashicons dashicons-yes"></span> aktif</span>' : '<span class="kaf-inline-soft">pasif</span>'; ?>
                        </div>
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">Kritik olmayan CSS önyükleme</span>
                            <?php echo !empty($cfg['preload_non_critical_css']) ? '<span class="kaf-inline-ok"><span class="dashicons dashicons-yes"></span> aktif</span>' : '<span class="kaf-inline-soft">pasif</span>'; ?>
                        </div>
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">HTTPS dönüşümü</span>
                            <?php echo !empty($cfg['mixed_content_swap']) ? '<span class="kaf-inline-ok"><span class="dashicons dashicons-yes"></span> aktif</span>' : '<span class="kaf-inline-soft">pasif</span>'; ?>
                        </div>
                        <div class="kaf-kv kaf-kv-stack">
                            <span class="kaf-kv-label">Ertelemeden hariç tutulan script (<?php echo count($defer_excl); ?>)</span>
                            <?php if (!empty($defer_excl)): ?>
                                <div class="kaf-cat-list">
                                    <?php foreach ($defer_excl as $h): ?><span class="kaf-cat-chip"><?php echo esc_html($h); ?></span><?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <span class="kaf-inline-soft">yok</span>
                            <?php endif; ?>
                        </div>
                        <div class="kaf-kv kaf-kv-stack">
                            <span class="kaf-kv-label">Kritik CSS dosyası (<?php echo count($crit); ?>)</span>
                            <?php if (!empty($crit)): ?>
                                <div class="kaf-cat-list">
                                    <?php foreach ($crit as $h): ?><span class="kaf-cat-chip"><?php echo esc_html($h); ?></span><?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <span class="kaf-inline-soft">yok</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Image Attrs */
    private function section_image() {
        $cfg = self::opt_json('kaf_image_attrs');
        $loading = get_option('kaf_image_loading_policy', '');
        $fp = ($cfg && isset($cfg['fetchpriority_high_for']) && is_array($cfg['fetchpriority_high_for'])) ? $cfg['fetchpriority_high_for'] : array();
        $pre = ($cfg && isset($cfg['preload_critical']) && is_array($cfg['preload_critical'])) ? $cfg['preload_critical'] : array();
        ?>
        <section id="image" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-format-image"></span> Görsel Politikaları</h2>
                <span class="kaf-impact-meta"><?php echo count($fp) + count($pre); ?> kural</span>
            </div>
            <div class="kaf-card">
                <div class="kaf-card-body">
                    <div class="kaf-kv">
                        <span class="kaf-kv-label">Yükleme stratejisi</span>
                        <span><?php echo !empty($loading) ? '<code class="kaf-code">' . esc_html($loading) . '</code>' : '<span class="kaf-inline-soft">tanımsız</span>'; ?></span>
                    </div>
                    <div class="kaf-kv">
                        <span class="kaf-kv-label">Yüksek öncelik (LCP) atanmış görsel</span>
                        <span><strong><?php echo count($fp); ?></strong> sayfa</span>
                    </div>
                    <div class="kaf-kv kaf-kv-stack">
                        <span class="kaf-kv-label">Kritik kaynak önyükleme (<?php echo count($pre); ?>)</span>
                        <?php if (!empty($pre)): ?>
                            <ul class="kaf-flat-list">
                                <?php foreach ($pre as $p):
                                    $url = isset($p['url']) ? $p['url'] : '';
                                    $as  = isset($p['as']) ? $p['as'] : '';
                                ?>
                                    <li><code class="kaf-code"><?php echo esc_html($url); ?></code> <?php if ($as): ?><span class="kaf-cat-chip">as=<?php echo esc_html($as); ?></span><?php endif; ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <span class="kaf-inline-soft">yok</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
        <?php
    }

    /* Removals */
    private function section_removals() {
        $cfg = self::opt_json('kaf_removals') ?: array();
        $url_count = count($cfg);
        $total_elements = 0;
        foreach ($cfg as $els) { if (is_array($els)) $total_elements += count($els); }
        ?>
        <section id="removals" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-trash"></span> Eleman Kaldırma</h2>
                <span class="kaf-impact-meta"><?php echo (int) $url_count; ?> URL · <?php echo (int) $total_elements; ?> eleman</span>
            </div>
            <?php if (empty($cfg)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Eleman kaldırma kuralı yok.</p></div></div>
            <?php else: ?>
                <div class="kaf-card kaf-table-card">
                    <table class="kaf-table">
                        <thead><tr><th>URL</th><th>Kaldırılan</th></tr></thead>
                        <tbody>
                            <?php foreach ($cfg as $url => $els):
                                $els = is_array($els) ? $els : array();
                            ?>
                                <tr>
                                    <td>
                                        <a class="kaf-page-url-strong" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">
                                            <span class="dashicons dashicons-external"></span><?php echo esc_html($url); ?>
                                        </a>
                                    </td>
                                    <td>
                                        <div class="kaf-cat-list">
                                            <?php foreach ($els as $el): ?>
                                                <span class="kaf-cat-chip"><?php echo esc_html(is_string($el) ? $el : wp_json_encode($el)); ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Security Headers */
    private function section_security() {
        $cfg = self::opt_json('kaf_security_headers');
        ?>
        <section id="security" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-lock"></span> Güvenlik Başlıkları</h2>
                <?php echo wp_kses_post(self::bool_pill($cfg !== null)); ?>
            </div>
            <?php if (empty($cfg)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Güvenlik başlıkları yönetilmiyor.</p></div></div>
            <?php else: ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <?php if (isset($cfg['hsts_max_age'])):
                            $days = round(((int) $cfg['hsts_max_age']) / 86400);
                        ?>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">HSTS max-age</span>
                                <span><strong><?php echo (int) $cfg['hsts_max_age']; ?></strong> sn <em class="kaf-inline-soft">(~<?php echo esc_html($days); ?> gün)</em></span>
                            </div>
                        <?php endif; ?>
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">includeSubDomains</span>
                            <?php echo !empty($cfg['hsts_include_subdomains']) ? '<span class="kaf-inline-ok"><span class="dashicons dashicons-yes"></span> aktif</span>' : '<span class="kaf-inline-soft">pasif</span>'; ?>
                        </div>
                        <div class="kaf-kv">
                            <span class="kaf-kv-label">HSTS preload</span>
                            <?php echo !empty($cfg['hsts_preload']) ? '<span class="kaf-inline-ok"><span class="dashicons dashicons-yes"></span> aktif</span>' : '<span class="kaf-inline-soft">pasif</span>'; ?>
                        </div>
                        <?php if (!empty($cfg['xframe_options'])): ?>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">X-Frame-Options</span>
                                <code class="kaf-code"><?php echo esc_html($cfg['xframe_options']); ?></code>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($cfg['content_type_options'])): ?>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">X-Content-Type-Options</span>
                                <code class="kaf-code">nosniff</code>
                            </div>
                        <?php endif; ?>
                        <?php $kaf_fa = KAF_Server_Config::frame_ancestors($cfg); if ($kaf_fa !== ''): ?>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">Content-Security-Policy</span>
                                <code class="kaf-code"><?php echo esc_html('frame-ancestors ' . $kaf_fa); ?></code>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* Custom CSS */
    private function section_custom_css() {
        $css = get_option('kaf_custom_css', '');
        $size = strlen($css);
        $media_count = preg_match_all('/@media[^{]*\{/', $css, $m);
        $rule_count  = preg_match_all('/\{[^}]*\}/', $css, $r);
        $blocks = preg_match_all('/\/\*\s*KAF Phase C/', $css, $b);
        ?>
        <section id="custom-css" class="kaf-policy-section">
            <div class="kaf-policy-section-head">
                <h2><span class="dashicons dashicons-art"></span> Özel CSS Enjeksiyonu</h2>
                <span class="kaf-impact-meta"><?php echo (int) $size; ?> bayt</span>
            </div>
            <?php if (empty($css)): ?>
                <div class="kaf-card"><div class="kaf-card-body"><p class="kaf-empty">Özel CSS eklenmemiş.</p></div></div>
            <?php else: ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <div class="kaf-mini-stats">
                            <div class="kaf-mini-stat"><strong><?php echo (int) $blocks; ?></strong><span>KAF bloğu</span></div>
                            <div class="kaf-mini-stat"><strong><?php echo (int) $media_count; ?></strong><span>medya kuralı</span></div>
                            <div class="kaf-mini-stat"><strong><?php echo (int) $rule_count; ?></strong><span>CSS kuralı</span></div>
                            <div class="kaf-mini-stat"><strong><?php echo (int) $size; ?></strong><span>bayt</span></div>
                        </div>
                        <details class="kaf-details">
                            <summary>CSS içeriğini göster</summary>
                            <pre class="kaf-pre kaf-pre-css"><?php echo esc_html($css); ?></pre>
                        </details>
                    </div>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }
}
