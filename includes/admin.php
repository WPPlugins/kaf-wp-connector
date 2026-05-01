<?php
// wp-plugins/kaf-wp-connector/includes/admin.php
// KAF Connector — WP Admin Dashboard UI
// Plugin'in WP içindeki ayar sayfasını render eder.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Admin {
    private $main;

    public function __construct($main) {
        $this->main = $main;

        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('wp_ajax_kaf_verify_connection', array($this, 'verify_connection'));
        add_action('wp_ajax_kaf_disconnect', array($this, 'disconnect'));
    }

    public function add_admin_menu() {
        add_menu_page(
            'KAF Connector',
            'KAF Connector',
            'manage_options',
            'kaf-connector',
            array($this, 'admin_page'),
            'dashicons-chart-line',
            58
        );
    }

    private function gather_status() {
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugin_file = plugin_dir_path(__FILE__) . '../KAF_Connector.php';
        $plugin_data = file_exists($plugin_file) ? get_plugin_data($plugin_file, false, false) : array();

        $parse_cfg   = json_decode(get_option('kaf_parse_time_config', ''), true) ?: array();
        $index_cfg   = json_decode(get_option('kaf_indexation_rules', ''), true) ?: array();
        $link_rel    = json_decode(get_option('kaf_link_rel_policy', ''), true) ?: null;
        $hreflang    = json_decode(get_option('kaf_hreflang_map', ''), true) ?: null;
        $image_attrs = json_decode(get_option('kaf_image_attrs', ''), true) ?: null;
        $redirect    = json_decode(get_option('kaf_redirect_rules', ''), true) ?: null;
        $last_batch  = json_decode(get_option('kaf_last_batch_meta', ''), true) ?: null;

        $hreflang_pages = 0;
        if (is_array($hreflang)) {
            if (isset($hreflang['map']) && is_array($hreflang['map']))      $hreflang_pages = count($hreflang['map']);
            elseif (isset($hreflang['pages']) && is_array($hreflang['pages'])) $hreflang_pages = count($hreflang['pages']);
        }

        // Repair state (backend `_meta` push'larına göre dolar)
        $repair_state_raw = get_option('kaf_repair_state', '');
        $repair_state = !empty($repair_state_raw) ? (json_decode($repair_state_raw, true) ?: null) : null;

        // Aggregate (history)
        $agg = class_exists('KAF_History') ? KAF_History::aggregate() : array(
            'by_url' => array(), 'by_category' => array(),
            'total_batches' => 0, 'total_changes' => 0, 'total_minutes_saved' => 0,
        );

        // Top categories (count desc) — bar chart için
        $top_categories = array();
        foreach ($agg['by_category'] as $cat => $urls) {
            $top_categories[$cat] = count($urls);
        }
        arsort($top_categories);
        $top_categories = array_slice($top_categories, 0, 8, true);

        // Top pages (total_changes desc) — kompakt liste için
        $top_pages = $agg['by_url'];
        uasort($top_pages, function ($a, $b) { return $b['total_changes'] - $a['total_changes']; });
        $top_pages = array_slice($top_pages, 0, 5, true);

        // Son 7 gün günlük düzeltme — sparkline
        $activity_7d = array();
        for ($i = 6; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', time() - ($i * 86400));
            $activity_7d[$d] = 0;
        }
        $hist_raw = get_option('kaf_mutation_history', '');
        $hist     = !empty($hist_raw) ? (json_decode($hist_raw, true) ?: array()) : array();
        if (is_array($hist)) {
            foreach ($hist as $batch) {
                $at = isset($batch['at']) ? $batch['at'] : '';
                $d  = $at ? gmdate('Y-m-d', strtotime($at)) : '';
                if ($d && isset($activity_7d[$d])) {
                    $pages = isset($batch['pages']) && is_array($batch['pages']) ? $batch['pages'] : array();
                    foreach ($pages as $p) {
                        $cs = isset($p['categories']) && is_array($p['categories']) ? count($p['categories']) : 0;
                        $activity_7d[$d] += $cs;
                    }
                }
            }
        }

        // WP compat detection
        $active_theme = wp_get_theme();
        $theme_name   = $active_theme ? $active_theme->get('Name') : '';

        $seo_plugins = array();
        $known_seo = array(
            'wordpress-seo/wp-seo.php'                => 'Yoast SEO',
            'seo-by-rank-math/rank-math.php'          => 'Rank Math',
            'all-in-one-seo-pack/all_in_one_seo_pack.php' => 'AIOSEO',
            'autodescription/autodescription.php'     => 'SEO Framework',
            'wp-seopress/seopress.php'                => 'SEOPress',
        );
        if (!function_exists('is_plugin_active')) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach ($known_seo as $slug => $name) {
            if (is_plugin_active($slug)) $seo_plugins[] = $name;
        }

        // Mutation penetration — postmeta'da `_kaf_*` key'i olan post_id sayısı
        global $wpdb;
        $kaf_postmeta_posts = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_kaf\_%'"
        );
        $published_posts = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page')"
        );

        // Connected days
        $connected_at = get_option('kaf_connected_at', '');
        $connected_days = 0;
        if ($connected_at) {
            $connected_days = max(0, (int) floor((time() - strtotime($connected_at)) / 86400));
        }

        // Connection log
        $log_raw = get_option('kaf_connection_log', '');
        $connection_log = !empty($log_raw) ? (json_decode($log_raw, true) ?: array()) : array();
        if (!is_array($connection_log)) $connection_log = array();
        $connection_log = array_slice($connection_log, 0, 5);

        return array(
            'plugin_version'     => $plugin_data['Version'] ?? 'unknown',
            'wp_version'         => get_bloginfo('version'),
            'php_version'        => phpversion(),
            'site_name'          => get_bloginfo('name'),
            'site_url'           => get_site_url(),
            'crawler_bypass'     => !empty(get_option('kaf_project_token')),
            'apply_batch'        => class_exists('KAF_SEO_Repair_Apply'),
            'parse_time'         => array(
                'defer_scripts'             => !empty($parse_cfg['defer_scripts']),
                'preload_non_critical_css'  => !empty($parse_cfg['preload_non_critical_css']),
                'mixed_content_swap'        => !empty($parse_cfg['mixed_content_swap']),
            ),
            'indexation_rules'   => isset($index_cfg['rules']) ? count($index_cfg['rules']) : 0,
            'link_rel_policy'    => $link_rel !== null,
            'hreflang_pages'     => $hreflang_pages,
            'lang_code'          => get_option('kaf_lang_code', ''),
            'image_attrs_active' => $image_attrs !== null,
            'redirect_active'    => $redirect !== null,
            'last_batch'         => $last_batch,
            'repair_state'       => $repair_state,
            'agg'                => $agg,
            'top_categories'     => $top_categories,
            'top_pages'          => $top_pages,
            'activity_7d'        => $activity_7d,
            'theme_name'         => $theme_name,
            'is_ssl'             => is_ssl(),
            'permalink_structure'=> get_option('permalink_structure', ''),
            'seo_plugins'        => $seo_plugins,
            'kaf_postmeta_posts' => $kaf_postmeta_posts,
            'published_posts'    => $published_posts,
            'connected_days'     => $connected_days,
            'connected_at'       => $connected_at,
            'connection_log'     => $connection_log,
        );
    }

    // Otonomi & kanal etiketleri (KAF Panel ile aynı dil)
    private function autonomy_label($mode) {
        if ($mode === 'full') return array('label' => 'Tam Otonom', 'class' => 'kaf-mode-full',
            'desc' => 'Crawl bitiminde KAF AI bulduğu fix\'leri otomatik canlıya alır.');
        if ($mode === 'semi') return array('label' => 'Yarı Otonom', 'class' => 'kaf-mode-semi',
            'desc' => 'KAF AI fix önerilerini hazırlar, sen panel\'den onaylayıp deploy edersin.');
        return array('label' => 'Tanımlanmadı', 'class' => 'kaf-mode-none',
            'desc' => 'KAF Panel\'den senkronize ediliyor…');
    }
    private function channel_label($mode) {
        if ($mode === 'wp_plugin') return array('label' => 'WordPress Plugin', 'class' => 'kaf-channel-wp');
        if ($mode === 'pixel')     return array('label' => 'JS Pixel', 'class' => 'kaf-channel-pixel');
        return array('label' => 'Tanımlanmadı', 'class' => 'kaf-channel-none');
    }

    private function relative_time($iso_string) {
        if (empty($iso_string)) return '—';
        $ts = strtotime($iso_string);
        if (!$ts) return '—';
        $diff = time() - $ts;
        if ($diff < 60)        return $diff . ' sn önce';
        if ($diff < 3600)      return floor($diff / 60) . ' dk önce';
        if ($diff < 86400)     return floor($diff / 3600) . ' sa önce';
        if ($diff < 86400 * 7) return floor($diff / 86400) . ' gün önce';
        return date_i18n('d M Y', $ts);
    }

    private function mask_code($code) {
        $len = strlen($code);
        if ($len <= 6) return str_repeat('•', $len);
        return substr($code, 0, 4) . str_repeat('•', max(4, $len - 7)) . substr($code, -3);
    }

    public function admin_page() {
        $connection_code = get_option($this->main->option_name);
        $is_connected    = !empty($connection_code);
        $s               = $this->gather_status();

        // Aktif feature sayacı
        $active_features = 0;
        if ($s['apply_batch'])                            $active_features++;
        if ($s['crawler_bypass'])                         $active_features++;
        if ($s['parse_time']['defer_scripts'])            $active_features++;
        if ($s['parse_time']['preload_non_critical_css']) $active_features++;
        if ($s['parse_time']['mixed_content_swap'])       $active_features++;
        if ($s['indexation_rules'] > 0)                   $active_features++;
        if ($s['link_rel_policy'])                        $active_features++;
        if ($s['hreflang_pages'] > 0)                     $active_features++;
        if (!empty($s['lang_code']))                      $active_features++;
        if ($s['image_attrs_active'])                     $active_features++;
        if ($s['redirect_active'])                        $active_features++;
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-header">
                <div class="kaf-header-brand">
                    <div class="kaf-logo" aria-hidden="true">
                        <img src="<?php echo esc_url(plugins_url('assets/kaf-logo.svg', dirname(__FILE__))); ?>" alt="KAF" />
                    </div>
                    <div class="kaf-header-text">
                        <h1>KAF Connector</h1>
                        <p>WordPress siteni KAF Panel ile köprüle — SEO Repair tarafından yönetilen kalıcı mutasyonlar.</p>
                    </div>
                </div>
                <div class="kaf-header-meta">
                    <span class="kaf-pill kaf-pill-version">v<?php echo esc_html($s['plugin_version']); ?></span>
                    <?php if ($is_connected): ?>
                        <span class="kaf-pill kaf-pill-connected"><span class="kaf-dot"></span> Bağlı</span>
                    <?php else: ?>
                        <span class="kaf-pill kaf-pill-idle"><span class="kaf-dot kaf-dot-idle"></span> Beklemede</span>
                    <?php endif; ?>
                </div>
            </div>

            <div id="kaf-message" class="kaf-message" role="status" aria-live="polite"></div>

            <?php if (!$is_connected): ?>
                <div class="kaf-card kaf-card-connect">
                    <div class="kaf-card-icon">
                        <span class="dashicons dashicons-admin-network"></span>
                    </div>
                    <div class="kaf-card-body">
                        <h2>KAF Panel ile bağlantıyı kur</h2>
                        <p>Bağlanmak için KAF Panel → Proje Ayarları → <strong>WordPress Entegrasyonu</strong> sekmesinden eşleştirme anahtarını oluştur ve aşağıya yapıştır.</p>
                        <div class="kaf-input-row">
                            <input type="text"
                                   id="kaf_connection_code"
                                   class="regular-text"
                                   placeholder="KAF_xxxxxxxxxxx"
                                   autocomplete="off"
                                   spellcheck="false" />
                            <button type="button" class="kaf-btn kaf-btn-primary" id="kaf-connect">
                                <span class="dashicons dashicons-admin-links"></span> Bağlan
                            </button>
                        </div>
                        <p class="kaf-hint">Anahtar bu siteye özeldir; başka bir WordPress kurulumu için ayrı anahtar üret.</p>
                    </div>
                </div>
            <?php else: ?>
                <?php
                $agg          = $s['agg'];
                $total_pages  = count($agg['by_url']);
                $total_fixes  = (int) $agg['total_changes'];
                $total_mins   = (int) $agg['total_minutes_saved'];
                $autonomy     = $this->autonomy_label($s['repair_state']['autonomousMode'] ?? null);
                $channel      = $this->channel_label($s['repair_state']['activeMode'] ?? null);
                $repair_on    = isset($s['repair_state']['enabled']) ? (bool) $s['repair_state']['enabled'] : null;
                $history_url  = admin_url('admin.php?page=kaf-connector-history');
                $kaf_project_id = $s['repair_state']['projectId'] ?? '';
                $kaf_deeplink   = !empty($kaf_project_id)
                    ? 'https://kaf.simur.org/seo/projects/' . urlencode($kaf_project_id) . '/seo-repair'
                    : 'https://kaf.simur.org';
                ?>

                <?php if ($total_fixes > 0): ?>
                    <div class="kaf-hero">
                        <div class="kaf-hero-bg" aria-hidden="true"></div>
                        <div class="kaf-hero-content">
                            <div class="kaf-hero-badge">
                                <span class="dashicons dashicons-superhero"></span> KAF AI raporu
                            </div>
                            <h2 class="kaf-hero-title">
                                Manuel yapsaydın
                                <strong><?php echo esc_html(KAF_History::format_duration($total_mins)); ?></strong>
                                harcardın.
                            </h2>
                            <p class="kaf-hero-sub">
                                KAF AI bu siteye <strong><?php echo (int) $total_fixes; ?></strong> SEO düzeltmesi uyguladı —
                                <strong><?php echo (int) $total_pages; ?></strong> ayrı sayfada.
                            </p>
                            <div class="kaf-hero-stats">
                                <div class="kaf-hero-stat">
                                    <div class="kaf-hero-stat-num"><?php echo (int) $total_fixes; ?></div>
                                    <div class="kaf-hero-stat-label">Toplam düzeltme</div>
                                </div>
                                <div class="kaf-hero-stat">
                                    <div class="kaf-hero-stat-num"><?php echo (int) $total_pages; ?></div>
                                    <div class="kaf-hero-stat-label">Düzeltilen sayfa</div>
                                </div>
                                <div class="kaf-hero-stat">
                                    <div class="kaf-hero-stat-num"><?php echo (int) $agg['total_batches']; ?></div>
                                    <div class="kaf-hero-stat-label">Çalıştırma sayısı</div>
                                </div>
                            </div>
                            <a class="kaf-btn kaf-btn-primary kaf-hero-cta" href="<?php echo esc_url($history_url); ?>">
                                <span class="dashicons dashicons-list-view"></span> Tüm Geçmişi Gör
                            </a>
                        </div>
                    </div>

                    <?php
                    $top_cat_max = !empty($s['top_categories']) ? max($s['top_categories']) : 1;
                    $act_max     = !empty($s['activity_7d']) ? max($s['activity_7d']) : 0;
                    $act_total   = array_sum($s['activity_7d']);
                    ?>
                    <div class="kaf-impact-grid">
                        <!-- Top Categories — yatay bar -->
                        <div class="kaf-card kaf-impact-card">
                            <div class="kaf-card-head">
                                <h3><span class="dashicons dashicons-chart-bar"></span> Düzeltme Türleri</h3>
                                <span class="kaf-impact-meta"><?php echo count($s['top_categories']); ?> kategori</span>
                            </div>
                            <div class="kaf-card-body">
                                <?php if (!empty($s['top_categories'])): ?>
                                    <div class="kaf-bars">
                                        <?php foreach ($s['top_categories'] as $cat => $count):
                                            $w = $top_cat_max > 0 ? ($count / $top_cat_max) * 100 : 0;
                                        ?>
                                            <div class="kaf-bar-row">
                                                <div class="kaf-bar-label">
                                                    <a href="<?php echo esc_url($history_url . '&view=category&cat=' . urlencode($cat)); ?>"><?php echo esc_html(KAF_History::category_label($cat)); ?></a>
                                                </div>
                                                <div class="kaf-bar-track">
                                                    <div class="kaf-bar-fill" style="width: <?php echo (float) $w; ?>%"></div>
                                                </div>
                                                <div class="kaf-bar-count"><?php echo (int) $count; ?></div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <p class="kaf-empty">Henüz veri yok.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Top Pages — kompakt liste -->
                        <div class="kaf-card kaf-impact-card">
                            <div class="kaf-card-head">
                                <h3><span class="dashicons dashicons-star-filled"></span> En Çok Düzeltilen Sayfalar</h3>
                                <span class="kaf-impact-meta">Top 5</span>
                            </div>
                            <div class="kaf-card-body">
                                <?php if (!empty($s['top_pages'])): ?>
                                    <ol class="kaf-top-pages">
                                        <?php $idx = 0; foreach ($s['top_pages'] as $url => $row): $idx++; ?>
                                            <li>
                                                <span class="kaf-top-rank"><?php echo $idx; ?></span>
                                                <div class="kaf-top-page-info">
                                                    <div class="kaf-top-title"><?php echo esc_html(!empty($row['title']) ? $row['title'] : '(başlıksız)'); ?></div>
                                                    <a class="kaf-top-url" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">
                                                        <?php echo esc_html(parse_url($url, PHP_URL_PATH) ?: $url); ?>
                                                    </a>
                                                </div>
                                                <span class="kaf-top-count" title="<?php echo (int) $row['total_changes']; ?> düzeltme · <?php echo (int) $row['batch_count']; ?> batch">
                                                    <strong><?php echo (int) $row['total_changes']; ?></strong>
                                                </span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ol>
                                <?php else: ?>
                                    <p class="kaf-empty">Henüz veri yok.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- 7-day Activity sparkline -->
                        <div class="kaf-card kaf-impact-card">
                            <div class="kaf-card-head">
                                <h3><span class="dashicons dashicons-chart-line"></span> Son 7 Gün</h3>
                                <span class="kaf-impact-meta"><?php echo (int) $act_total; ?> düzeltme</span>
                            </div>
                            <div class="kaf-card-body">
                                <?php if ($act_max > 0): ?>
                                    <div class="kaf-spark">
                                        <?php foreach ($s['activity_7d'] as $day => $count):
                                            $h = $act_max > 0 ? max(6, ($count / $act_max) * 100) : 6;
                                            $is_zero = $count === 0;
                                            $weekday = wp_date('D', strtotime($day));
                                        ?>
                                            <div class="kaf-spark-col" title="<?php echo esc_attr($day . ' — ' . $count . ' düzeltme'); ?>">
                                                <div class="kaf-spark-bar <?php echo $is_zero ? 'is-zero' : ''; ?>" style="height: <?php echo (float) $h; ?>%"></div>
                                                <div class="kaf-spark-day"><?php echo esc_html(mb_substr($weekday, 0, 2)); ?></div>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <div class="kaf-spark-foot">
                                        En aktif gün: <strong><?php
                                            $best_day = array_keys($s['activity_7d'], $act_max);
                                            echo esc_html(wp_date('d M', strtotime($best_day[0])));
                                        ?></strong> (<?php echo (int) $act_max; ?> düzeltme)
                                    </div>
                                <?php else: ?>
                                    <p class="kaf-empty">Son 7 günde aktivite yok.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="kaf-grid">
                    <!-- Otomasyon Modu -->
                    <div class="kaf-card kaf-card-mode">
                        <div class="kaf-card-head">
                            <h3><span class="dashicons dashicons-superhero-alt"></span> Otomasyon Modu</h3>
                            <?php if ($repair_on === false): ?>
                                <span class="kaf-pill kaf-pill-idle"><span class="kaf-dot kaf-dot-idle"></span> Pasif</span>
                            <?php elseif ($repair_on === true): ?>
                                <span class="kaf-pill kaf-pill-connected"><span class="kaf-dot"></span> Aktif</span>
                            <?php endif; ?>
                        </div>
                        <div class="kaf-card-body">
                            <div class="kaf-mode-row <?php echo esc_attr($autonomy['class']); ?>">
                                <div class="kaf-mode-label">Otonom Düzey</div>
                                <div class="kaf-mode-value"><?php echo esc_html($autonomy['label']); ?></div>
                                <div class="kaf-mode-desc"><?php echo esc_html($autonomy['desc']); ?></div>
                            </div>
                            <div class="kaf-mode-row <?php echo esc_attr($channel['class']); ?>">
                                <div class="kaf-mode-label">Aktif Kanal</div>
                                <div class="kaf-mode-value"><?php echo esc_html($channel['label']); ?></div>
                                <div class="kaf-mode-desc">Backend SEO Repair'i hangi kanal üzerinden uyguluyor.</div>
                            </div>
                            <?php if (empty($s['repair_state'])): ?>
                                <p class="kaf-hint kaf-mode-hint">
                                    <span class="dashicons dashicons-clock"></span>
                                    Bu bilgiler KAF Panel ilk SEO Repair çalıştırmasında senkronize edilir.
                                </p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Bağlantı durumu -->
                    <div class="kaf-card kaf-card-status">
                        <div class="kaf-card-head">
                            <h3><span class="dashicons dashicons-yes-alt"></span> Bağlantı Aktif</h3>
                        </div>
                        <div class="kaf-card-body">
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">Eşleştirme Anahtarı</span>
                                <code class="kaf-code"
                                      data-full="<?php echo esc_attr($connection_code); ?>"><?php echo esc_html($this->mask_code($connection_code)); ?></code>
                            </div>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">Site Adı</span>
                                <span><?php echo esc_html($s['site_name']); ?></span>
                            </div>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">Site URL</span>
                                <span><a href="<?php echo esc_url($s['site_url']); ?>" target="_blank" rel="noopener"><?php echo esc_html($s['site_url']); ?></a></span>
                            </div>
                            <div class="kaf-actions">
                                <a class="kaf-btn kaf-btn-primary" href="<?php echo esc_url($kaf_deeplink); ?>" target="_blank" rel="noopener">
                                    <span class="dashicons dashicons-external"></span>
                                    <?php echo !empty($kaf_project_id) ? 'Bu Projeyi KAF Panel\'de Aç' : 'KAF Panel\'i Aç'; ?>
                                </a>
                                <button type="button" class="kaf-btn kaf-btn-ghost-danger" id="kaf-disconnect">
                                    <span class="dashicons dashicons-no-alt"></span> Bağlantıyı Kes
                                </button>
                            </div>
                            <?php if (!empty($s['connection_log'])): ?>
                                <div class="kaf-conn-log">
                                    <div class="kaf-conn-log-title">Bağlantı geçmişi</div>
                                    <ul>
                                        <?php foreach ($s['connection_log'] as $log_entry):
                                            $is_conn = ($log_entry['event'] ?? '') === 'connected';
                                        ?>
                                            <li class="<?php echo $is_conn ? 'kaf-conn-event-up' : 'kaf-conn-event-down'; ?>">
                                                <span class="kaf-conn-dot"></span>
                                                <span class="kaf-conn-msg"><?php echo esc_html($log_entry['message'] ?? '—'); ?></span>
                                                <span class="kaf-conn-time"><?php echo esc_html($this->relative_time($log_entry['at'] ?? '')); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Sistem & Uyumluluk -->
                    <div class="kaf-card kaf-card-system">
                        <div class="kaf-card-head">
                            <h3><span class="dashicons dashicons-info-outline"></span> Sistem & Uyumluluk</h3>
                        </div>
                        <div class="kaf-card-body">
                            <div class="kaf-kv"><span class="kaf-kv-label">Plugin sürümü</span><span>v<?php echo esc_html($s['plugin_version']); ?></span></div>
                            <div class="kaf-kv"><span class="kaf-kv-label">WordPress / PHP</span><span><?php echo esc_html($s['wp_version']); ?> · PHP <?php echo esc_html($s['php_version']); ?></span></div>
                            <?php if (!empty($s['theme_name'])): ?>
                                <div class="kaf-kv"><span class="kaf-kv-label">Aktif tema</span><span><?php echo esc_html($s['theme_name']); ?></span></div>
                            <?php endif; ?>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">HTTPS</span>
                                <?php if ($s['is_ssl']): ?>
                                    <span class="kaf-inline-ok"><span class="dashicons dashicons-shield"></span> aktif</span>
                                <?php else: ?>
                                    <span class="kaf-inline-warn"><span class="dashicons dashicons-warning"></span> yok</span>
                                <?php endif; ?>
                            </div>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">Permalink yapısı</span>
                                <?php if (!empty($s['permalink_structure'])): ?>
                                    <span class="kaf-inline-ok"><span class="dashicons dashicons-yes"></span> SEO uyumlu</span>
                                <?php else: ?>
                                    <span class="kaf-inline-warn"><span class="dashicons dashicons-warning"></span> "Plain" — Ayarlar → Kalıcı Bağlantılar</span>
                                <?php endif; ?>
                            </div>
                            <div class="kaf-kv">
                                <span class="kaf-kv-label">SEO eklentisi</span>
                                <?php if (!empty($s['seo_plugins'])): ?>
                                    <span><?php echo esc_html(implode(', ', $s['seo_plugins'])); ?> <em class="kaf-inline-soft">(KAF mirror yazıyor)</em></span>
                                <?php else: ?>
                                    <span class="kaf-inline-soft">tespit edilmedi</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($s['published_posts'] > 0):
                                $pen = round(($s['kaf_postmeta_posts'] / $s['published_posts']) * 100);
                            ?>
                                <div class="kaf-kv">
                                    <span class="kaf-kv-label">Mutation kapsamı</span>
                                    <span><strong><?php echo (int) $s['kaf_postmeta_posts']; ?></strong> / <?php echo (int) $s['published_posts']; ?> sayfa <em class="kaf-inline-soft">(%<?php echo $pen; ?>)</em></span>
                                </div>
                            <?php endif; ?>
                            <?php if ($s['connected_days'] > 0): ?>
                                <div class="kaf-kv"><span class="kaf-kv-label">KAF ile geçen süre</span><span><strong><?php echo (int) $s['connected_days']; ?></strong> gün</span></div>
                            <?php endif; ?>
                            <div class="kaf-kv"><span class="kaf-kv-label">Aktif özellik sayısı</span><span class="kaf-count"><?php echo (int) $active_features; ?>&nbsp;/&nbsp;11</span></div>
                        </div>
                    </div>

                    <!-- Son Aktivite -->
                    <div class="kaf-card kaf-card-activity">
                        <div class="kaf-card-head">
                            <h3><span class="dashicons dashicons-update"></span> Son Aktivite</h3>
                        </div>
                        <div class="kaf-card-body">
                            <?php if (!empty($s['last_batch']['batchId'])): ?>
                                <div class="kaf-activity-row">
                                    <div class="kaf-activity-time"><?php echo esc_html($this->relative_time($s['last_batch']['at'] ?? '')); ?></div>
                                    <div class="kaf-activity-id">Batch <code><?php echo esc_html($s['last_batch']['batchId']); ?></code></div>
                                </div>
                                <div class="kaf-activity-stats">
                                    <span class="kaf-stat kaf-stat-success">
                                        <strong><?php echo (int) ($s['last_batch']['categories_applied'] ?? 0); ?></strong> kategori
                                    </span>
                                    <?php $err = (int) ($s['last_batch']['total_errors'] ?? 0); ?>
                                    <span class="kaf-stat <?php echo $err > 0 ? 'kaf-stat-danger' : 'kaf-stat-muted'; ?>">
                                        <strong><?php echo $err; ?></strong> hata
                                    </span>
                                </div>
                            <?php else: ?>
                                <p class="kaf-empty">Henüz mutasyon uygulanmamış. KAF Panel'de SEO Repair'i tetikledikten sonra burada batch bilgisi görünecek.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Aktif Özellikler -->
                <div class="kaf-section-title kaf-section-title-row">
                    <div>
                        <h2>Aktif Özellikler</h2>
                        <p>KAF tarafından bu sitede çalışmakta olan SEO Repair modülleri.</p>
                    </div>
                    <a class="kaf-section-link" href="<?php echo esc_url(admin_url('admin.php?page=kaf-connector-policies')); ?>">
                        Tüm politika detayları <span class="dashicons dashicons-arrow-right-alt2"></span>
                    </a>
                </div>
                <div class="kaf-features">
                    <?php
                    $features = array(
                        array(
                            'label' => 'Mutation Apply',
                            'desc'  => 'Pixel\'in çözemediği server-side mutasyonlar (post_meta, post_content, sitemap).',
                            'on'    => $s['apply_batch'],
                            'icon'  => 'dashicons-database-add',
                        ),
                        array(
                            'label' => 'Crawler Bypass',
                            'desc'  => 'KAF crawler\'ı cache/CDN\'e takılmadan ham içeriği görsün.',
                            'on'    => $s['crawler_bypass'],
                            'icon'  => 'dashicons-shield',
                        ),
                        array(
                            'label' => 'Defer Scripts',
                            'desc'  => 'Render-blocking script\'leri ertele.',
                            'on'    => $s['parse_time']['defer_scripts'],
                            'icon'  => 'dashicons-controls-forward',
                        ),
                        array(
                            'label' => 'Preload CSS',
                            'desc'  => 'Kritik olmayan CSS\'i preload + onload swap.',
                            'on'    => $s['parse_time']['preload_non_critical_css'],
                            'icon'  => 'dashicons-art',
                        ),
                        array(
                            'label' => 'Mixed-Content Swap',
                            'desc'  => 'http:// kaynaklarını otomatik https://\'e çevir.',
                            'on'    => $s['parse_time']['mixed_content_swap'],
                            'icon'  => 'dashicons-lock',
                        ),
                        array(
                            'label' => 'Indexation Rules',
                            'desc'  => $s['indexation_rules'] . ' kural — pattern-based noindex.',
                            'on'    => $s['indexation_rules'] > 0,
                            'icon'  => 'dashicons-filter',
                        ),
                        array(
                            'label' => 'Link Rel Policy',
                            'desc'  => 'External nofollow + internal strip-nofollow.',
                            'on'    => $s['link_rel_policy'],
                            'icon'  => 'dashicons-admin-links',
                        ),
                        array(
                            'label' => 'Hreflang',
                            'desc'  => $s['hreflang_pages'] . ' sayfa — reciprocal hreflang + x-default.',
                            'on'    => $s['hreflang_pages'] > 0,
                            'icon'  => 'dashicons-translation',
                        ),
                        array(
                            'label' => 'Lang Code',
                            'desc'  => !empty($s['lang_code']) ? 'html[lang]="' . esc_html($s['lang_code']) . '"' : 'Henüz tanımlanmamış.',
                            'on'    => !empty($s['lang_code']),
                            'icon'  => 'dashicons-admin-site-alt3',
                        ),
                        array(
                            'label' => 'Image Attrs',
                            'desc'  => 'fetchpriority + critical preload.',
                            'on'    => $s['image_attrs_active'],
                            'icon'  => 'dashicons-format-image',
                        ),
                        array(
                            'label' => 'Redirect Rules',
                            'desc'  => 'Trailing slash + custom 301.',
                            'on'    => $s['redirect_active'],
                            'icon'  => 'dashicons-randomize',
                        ),
                    );
                    foreach ($features as $f):
                        $cls = $f['on'] ? 'kaf-feature kaf-feature-on' : 'kaf-feature kaf-feature-off';
                    ?>
                        <div class="<?php echo esc_attr($cls); ?>">
                            <div class="kaf-feature-icon"><span class="dashicons <?php echo esc_attr($f['icon']); ?>"></span></div>
                            <div class="kaf-feature-body">
                                <div class="kaf-feature-head">
                                    <span class="kaf-feature-label"><?php echo esc_html($f['label']); ?></span>
                                    <span class="kaf-feature-state"><?php echo $f['on'] ? 'aktif' : 'pasif'; ?></span>
                                </div>
                                <p class="kaf-feature-desc"><?php echo $f['desc']; // safe: caller'da kontrollü string ?></p>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="kaf-footer">
                    <p>
                        <span class="dashicons dashicons-book"></span>
                        Yardım için
                        <a href="https://kaf.simur.org" target="_blank" rel="noopener">KAF Panel</a>'i ziyaret et veya
                        <a href="https://tr.wordpress.org/plugins/kaf-wp-connector/" target="_blank" rel="noopener">eklenti dokümanı</a>na göz at.
                    </p>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    public function verify_connection() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Yetkiniz yok.');
            return;
        }

        $code = isset($_POST['code']) ? sanitize_text_field(wp_unslash($_POST['code'])) : '';

        if (empty($code)) {
            wp_send_json_error('Eşleştirme anahtarı boş olamaz.');
            return;
        }

        update_option($this->main->option_name, $code);
        update_option('kaf_connected_at', gmdate('c'));
        $this->append_connection_log('connected', 'Bağlantı kuruldu (anahtar girildi).');
        wp_send_json_success(array('message' => 'Anahtar kaydedildi. KAF Panel\'den bağlantıyı doğrula.'));
    }

    public function disconnect() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Yetkiniz yok.');
            return;
        }

        delete_option($this->main->option_name);
        delete_option('kaf_connected_at');
        $this->append_connection_log('disconnected', 'Bağlantı kesildi.');
        wp_send_json_success();
    }

    // Connection log — append-only, son 50 entry tutulur
    private function append_connection_log($event, $message) {
        $raw  = get_option('kaf_connection_log', '');
        $log  = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($log)) $log = array();
        $user = wp_get_current_user();
        array_unshift($log, array(
            'event'   => $event,
            'message' => $message,
            'at'      => gmdate('c'),
            'user'    => $user && $user->user_login ? $user->user_login : 'system',
        ));
        if (count($log) > 50) $log = array_slice($log, 0, 50);
        update_option('kaf_connection_log', wp_json_encode($log), false);
    }
}
