<?php
// wp-plugins/kaf-wp-connector/includes/admin.php
// KAF Connector — WP Admin Dashboard UI
// Plugin'in WP içindeki ayar sayfasını render eder.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Admin {
    const UPSELL_VERSION     = 'v1';
    const UPSELL_HIDE_DAYS   = 60;
    const CROSS_SELL_VERSION   = 'v1';  // global cross-sell bildirimi kampanya versiyonu (dismiss key'i)
    const CROSS_SELL_HIDE_DAYS = 15;    // cross-sell bildirimi kapatılınca kaç gün gizli kalır

    private $main;

    public function __construct($main) {
        $this->main = $main;

        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('wp_ajax_kaf_verify_connection', array($this, 'verify_connection'));
        add_action('wp_ajax_kaf_disconnect', array($this, 'disconnect'));
        add_action('wp_ajax_kaf_upsell_dismiss', array($this, 'upsell_dismiss'));
        add_action('wp_ajax_kaf_crosssell_dismiss', array($this, 'crosssell_dismiss'));
        add_action('current_screen', array($this, 'suppress_third_party_notices'));
        // KAF sayfaları DIŞINDA (dashboard / diğer eklenti sayfaları) plana göre cross-sell.
        add_action('admin_notices', array($this, 'render_cross_sell_notice'));
    }

    public function suppress_third_party_notices() {
        $screen = get_current_screen();
        if (!$screen || empty($screen->id)) {
            return;
        }
        if (strpos($screen->id, 'kaf-connector') === false) {
            return;
        }
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
        remove_all_actions('user_admin_notices');
        remove_all_actions('network_admin_notices');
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
            // Panel'deki SEO Repair toggle'ı SSoT — `kaf_repair_state` option'ı backend
            // applyBatchMeta._meta push'ı ile dolar. class_exists kullanmak yanlıştı:
            // KAF_SEO_Repair_Apply plugin boot'unda her zaman load ediliyor (KAF_Connector.php:26),
            // bu nedenle plugin aktifse hep true dönüyordu — SEO Repair kapalı projelerde
            // "Sayfa Düzeltmeleri AKTİF" sahte sinyali veriyordu.
            'apply_batch'        => !empty($repair_state['enabled']),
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

    /**
     * Auto SEO Blog otonom düzey etiketi. Veri account-meta pull'undan gelir
     * ($asb = { enabled, keywordMode, publishMode, status }). keywordMode + publishMode
     * 'full_auto'/'semi_auto' kombinasyonundan düzey türetilir. Veri yoksa (backend eski
     * veya ulaşılamadı) "Tanımlanmadı".
     */
    private function auto_seo_blog_label($asb) {
        if (!is_array($asb)) return array('label' => 'Tanımlanmadı', 'class' => 'kaf-mode-none',
            'desc' => 'KAF Panel\'den senkronize ediliyor…');
        $kw  = $asb['keywordMode'] ?? null;
        $pub = $asb['publishMode'] ?? null;
        if ($kw === 'full_auto' && $pub === 'full_auto') return array('label' => 'Tam Otonom', 'class' => 'kaf-mode-full',
            'desc' => 'KAF AI kelimeleri seçer, içeriği üretir ve planlanan zamanda otomatik yayımlar.');
        if ($kw === 'semi_auto' && $pub === 'semi_auto') return array('label' => 'Manuel Kontrollü', 'class' => 'kaf-mode-none',
            'desc' => 'Kelime seçimini ve yayını sen panelden onaylarsın.');
        if ($kw === null && $pub === null) return array('label' => 'Tanımlanmadı', 'class' => 'kaf-mode-none',
            'desc' => 'Auto SEO Blog bu ay için henüz kurulmadı.');
        return array('label' => 'Yarı Otonom', 'class' => 'kaf-mode-semi',
            'desc' => 'Kelime seçimi veya yayından biri otomatik, diğeri senin onayınla.');
    }

    /** Otomasyon bölümü durum rozeti. true→Aktif, false→Pasif, null→— (bilinmiyor). */
    private function status_pill($on) {
        if ($on === true)  return '<span class="kaf-pill kaf-pill-connected"><span class="kaf-dot"></span> Aktif</span>';
        if ($on === false) return '<span class="kaf-pill kaf-pill-idle"><span class="kaf-dot kaf-dot-idle"></span> Pasif</span>';
        return '<span class="kaf-pill kaf-pill-idle"><span class="kaf-dot kaf-dot-idle"></span> —</span>';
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

    /**
     * Bağlı KAF hesabının efektif planını backend'den çeker (cross-sell kartı plana göre
     * davransın diye). 1 saat transient cache. Plugin server-side, hesabın planını başka
     * yoldan bilemez; bu pull handshake ile aynı plugin→backend yönü. Backend'e ulaşılamaz
     * veya cevap bozuksa null döner → kart eski (genel) davranışına düşer (güvenli default).
     *
     * @return array|null { plan, planKey, isTopTier, upgradeTarget } veya null
     */
    private function get_account_meta() {
        $code = get_option($this->main->option_name);
        if (empty($code)) {
            return null;
        }

        $cached = get_transient('kaf_account_meta');
        if (is_array($cached)) {
            return empty($cached['ok']) ? null : $cached;
        }

        $resp = wp_remote_get('https://kaf.simur.org/api/wordpress/wordpress/plugin/account-meta', array(
            'headers' => array('X-KAF-Auth' => $code),
            'timeout' => 8,
        ));

        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            // Geçici hatada her sayfa yüklemede backend'i dövmemek için kısa negatif cache.
            set_transient('kaf_account_meta', array('ok' => false), 10 * MINUTE_IN_SECONDS);
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body) || empty($body['ok'])) {
            set_transient('kaf_account_meta', array('ok' => false), 10 * MINUTE_IN_SECONDS);
            return null;
        }

        $meta = array(
            'ok'            => true,
            'plan'          => isset($body['plan']) ? (string) $body['plan'] : '',
            'planKey'       => isset($body['planKey']) ? (string) $body['planKey'] : '',
            'isTopTier'     => !empty($body['isTopTier']),
            'upgradeTarget' => isset($body['upgradeTarget']) && $body['upgradeTarget'] !== null
                                ? (string) $body['upgradeTarget'] : '',
            // Otomasyon paneli için Auto SEO Blog durumu (backend automations.autoSeoBlog).
            // Eski backend bu alanı dönmezse null → kart "Tanımlanmadı" gösterir.
            'autoSeoBlog'   => (isset($body['automations']['autoSeoBlog']) && is_array($body['automations']['autoSeoBlog']))
                                ? $body['automations']['autoSeoBlog'] : null,
            // Global cross-sell payload (backend plana göre üretir). Eski backend dönmezse null.
            'crossSell'     => (isset($body['crossSell']) && is_array($body['crossSell']))
                                ? $body['crossSell'] : null,
        );
        set_transient('kaf_account_meta', $meta, HOUR_IN_SECONDS);
        return $meta;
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

        // Header rozeti için bağlı hesabın efektif planı (transient-cache'li, get_account_meta
        // ile aynı kaynak). Backend erişilemezse plan boş → rozet gizlenir (güvenli default).
        $header_acct = $is_connected ? $this->get_account_meta() : null;
        $header_plan = ($header_acct && !empty($header_acct['plan'])) ? $header_acct['plan'] : '';
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-header">
                <div class="kaf-header-brand">
                    <div class="kaf-logo" aria-hidden="true">
                        <img src="<?php echo esc_url(plugins_url('assets/kaf-logo.svg', dirname(__FILE__))); ?>" alt="KAF" />
                    </div>
                    <div class="kaf-header-text">
                        <h1>KAF Connector</h1>
                        <p>Sitendeki SEO sorunlarını KAF AI'ya kalıcı şekilde düzelttir — KAF Panel'le bağlandığında otomatik çalışır.</p>
                    </div>
                </div>
                <div class="kaf-header-meta">
                    <?php if ($header_plan): ?>
                        <span class="kaf-pill kaf-pill-plan"><span class="dashicons dashicons-awards"></span> <?php echo esc_html($header_plan); ?></span>
                    <?php endif; ?>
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
                // Auto SEO Blog otomasyon durumu — account-meta pull'undan (1s transient cache;
                // aşağıdaki cross-sell kartı da aynı çağrıyı kullanır, ikinci çağrı cache'e düşer).
                $acct         = $this->get_account_meta();
                $asb          = ($acct && !empty($acct['autoSeoBlog'])) ? $acct['autoSeoBlog'] : null;
                $asb_on       = is_array($asb) ? !empty($asb['enabled']) : null;
                $asb_mode     = $this->auto_seo_blog_label($asb);
                $history_url  = admin_url('admin.php?page=kaf-connector-history');
                $kaf_project_id = $s['repair_state']['projectId'] ?? '';
                $kaf_deeplink   = !empty($kaf_project_id)
                    ? 'https://kaf.simur.org/projects/' . urlencode($kaf_project_id) . '/seo-repair'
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
                    <!-- Otomasyon Modu (birleşik panel: SEO Hata Düzeltme + Auto SEO Blog) -->
                    <div class="kaf-card kaf-card-mode">
                        <div class="kaf-card-head">
                            <h3><span class="dashicons dashicons-superhero-alt"></span> Otomasyon Modu</h3>
                        </div>
                        <div class="kaf-card-body">
                            <!-- SEO Hata Düzeltme -->
                            <div class="kaf-auto-section">
                                <div class="kaf-auto-section-head">
                                    <span class="kaf-auto-section-title">SEO Hata Düzeltme</span>
                                    <?php echo $this->status_pill($repair_on); ?>
                                </div>
                                <div class="kaf-mode-row <?php echo esc_attr($autonomy['class']); ?>">
                                    <div class="kaf-mode-label">Otonom Düzey</div>
                                    <div class="kaf-mode-value"><?php echo esc_html($autonomy['label']); ?></div>
                                    <div class="kaf-mode-desc"><?php echo esc_html($autonomy['desc']); ?></div>
                                </div>
                                <div class="kaf-mode-row <?php echo esc_attr($channel['class']); ?>">
                                    <div class="kaf-mode-label">Aktif Kanal</div>
                                    <div class="kaf-mode-value"><?php echo esc_html($channel['label']); ?></div>
                                    <div class="kaf-mode-desc">SEO Hata Düzeltme'nin sitende hangi kanaldan çalıştığını gösterir (WordPress eklentisi veya tarayıcı pixel'i).</div>
                                </div>
                                <?php if (empty($s['repair_state'])): ?>
                                    <p class="kaf-hint kaf-mode-hint">
                                        <span class="dashicons dashicons-clock"></span>
                                        İlk SEO Hata Düzeltme çalıştırmasından sonra bu alan otomatik dolar.
                                    </p>
                                <?php endif; ?>
                            </div>

                            <!-- Auto SEO Blog -->
                            <div class="kaf-auto-section">
                                <div class="kaf-auto-section-head">
                                    <span class="kaf-auto-section-title">Auto SEO Blog</span>
                                    <?php echo $this->status_pill($asb_on); ?>
                                </div>
                                <div class="kaf-mode-row <?php echo esc_attr($asb_mode['class']); ?>">
                                    <div class="kaf-mode-label">Otonom Düzey</div>
                                    <div class="kaf-mode-value"><?php echo esc_html($asb_mode['label']); ?></div>
                                    <div class="kaf-mode-desc"><?php echo esc_html($asb_mode['desc']); ?></div>
                                </div>
                                <?php if ($asb === null): ?>
                                    <p class="kaf-hint kaf-mode-hint">
                                        <span class="dashicons dashicons-clock"></span>
                                        Auto SEO Blog durumu KAF Panel'den senkronize ediliyor.
                                    </p>
                                <?php endif; ?>
                            </div>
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
                                    <span class="kaf-kv-label">Düzeltme kapsamı</span>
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
                                    <div class="kaf-activity-id">Çalıştırma <code><?php echo esc_html($s['last_batch']['batchId']); ?></code></div>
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
                                <p class="kaf-empty">Henüz düzeltme uygulanmamış. KAF Panel'de bu projede SEO Hata Düzeltme'yi başlattığında burada çalıştırma özeti görünecek.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Aktif Özellikler -->
                <div class="kaf-section-title kaf-section-title-row">
                    <div>
                        <h2>Aktif Özellikler</h2>
                        <p>KAF AI'nın şu an sitende aktif olarak yürüttüğü düzeltme türleri.</p>
                    </div>
                    <a class="kaf-section-link" href="<?php echo esc_url(admin_url('admin.php?page=kaf-connector-policies')); ?>">
                        Tüm aktif kuralları gör <span class="dashicons dashicons-arrow-right-alt2"></span>
                    </a>
                </div>
                <div class="kaf-features">
                    <?php
                    $features = array(
                        array(
                            'label' => 'Sayfa Düzeltmeleri',
                            'desc'  => 'Sunucuda kalıcı uygulanan SEO düzeltmeleri (başlık, meta açıklama, schema vb.).',
                            'on'    => $s['apply_batch'],
                            'icon'  => 'dashicons-database-add',
                        ),
                        array(
                            'label' => 'Tarayıcı Erişimi',
                            'desc'  => 'KAF tarayıcısı önbellek katmanlarına takılmadan sayfanın gerçek içeriğini analiz edebilsin.',
                            'on'    => $s['crawler_bypass'],
                            'icon'  => 'dashicons-shield',
                        ),
                        array(
                            'label' => 'Script Erteleme',
                            'desc'  => 'Sayfa açılışını yavaşlatan script\'leri sona iter (hız kazancı).',
                            'on'    => $s['parse_time']['defer_scripts'],
                            'icon'  => 'dashicons-controls-forward',
                        ),
                        array(
                            'label' => 'CSS Önyükleme',
                            'desc'  => 'Görüntüleme için zorunlu olmayan CSS dosyalarını arka planda yükler.',
                            'on'    => $s['parse_time']['preload_non_critical_css'],
                            'icon'  => 'dashicons-art',
                        ),
                        array(
                            'label' => 'HTTPS Düzeltmesi',
                            'desc'  => 'Sayfadaki güvensiz (http) bağlantıları https\'ye çevirir.',
                            'on'    => $s['parse_time']['mixed_content_swap'],
                            'icon'  => 'dashicons-lock',
                        ),
                        array(
                            'label' => 'İndeksleme Kuralları',
                            'desc'  => $s['indexation_rules'] . ' kural — belirli URL kalıplarını arama motoru indeksinden çıkarır.',
                            'on'    => $s['indexation_rules'] > 0,
                            'icon'  => 'dashicons-filter',
                        ),
                        array(
                            'label' => 'Link Politikası',
                            'desc'  => 'Dış bağlantılara otomatik nofollow ekler, iç bağlantılarda gereksiz nofollow\'ı temizler.',
                            'on'    => $s['link_rel_policy'],
                            'icon'  => 'dashicons-admin-links',
                        ),
                        array(
                            'label' => 'Çoklu Dil (Hreflang)',
                            'desc'  => $s['hreflang_pages'] . ' sayfa — dil/ülke alternatifleri arama motoruna doğru bildirilir.',
                            'on'    => $s['hreflang_pages'] > 0,
                            'icon'  => 'dashicons-translation',
                        ),
                        array(
                            'label' => 'Site Dili',
                            'desc'  => !empty($s['lang_code']) ? 'html[lang]="' . esc_html($s['lang_code']) . '" — sayfa dili etiketlendi.' : 'Henüz tanımlanmamış.',
                            'on'    => !empty($s['lang_code']),
                            'icon'  => 'dashicons-admin-site-alt3',
                        ),
                        array(
                            'label' => 'Görsel Optimizasyonu',
                            'desc'  => 'Görseller için yükleme sırası ve önceliği ayarlanır (LCP iyileştirmesi).',
                            'on'    => $s['image_attrs_active'],
                            'icon'  => 'dashicons-format-image',
                        ),
                        array(
                            'label' => 'Yönlendirme Kuralları',
                            'desc'  => 'URL sonu eğik çizgi düzenlemesi + özel 301 yönlendirmeleri.',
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

                <?php
                $upsell_dismissed_at = (int) get_user_meta(get_current_user_id(), 'kaf_upsell_dismissed_' . self::UPSELL_VERSION, true);
                $upsell_hide_secs    = self::UPSELL_HIDE_DAYS * DAY_IN_SECONDS;
                $show_upsell         = ($upsell_dismissed_at + $upsell_hide_secs) <= time();

                // Plana göre cross-sell: en üst pakette kart anlamsız (her şey zaten dahil) +
                // "Planını yükselt" yanlış → gizle. Alt pakette CTA kişiselleştirilir.
                // Plan bilinmiyorsa (backend erişilemez) eski genel davranış korunur.
                $acct = $this->get_account_meta();
                if ($acct && !empty($acct['isTopTier'])) {
                    $show_upsell = false;
                }
                $upsell_plan_label   = ($acct && !empty($acct['plan'])) ? $acct['plan'] : '';
                $upsell_target_label = ($acct && !empty($acct['upgradeTarget'])) ? $acct['upgradeTarget'] : '';

                if ($show_upsell):
                ?>
                <!-- Cross-sell: KAF Panel'de daha fazlası -->
                <div class="kaf-card kaf-upsell" data-upsell-version="<?php echo esc_attr(self::UPSELL_VERSION); ?>">
                    <div class="kaf-upsell-bg" aria-hidden="true"></div>
                    <button type="button" class="kaf-upsell-close" aria-label="<?php echo esc_attr__('Bu kartı 60 gün gizle', 'kaf-connector'); ?>">
                        <span class="dashicons dashicons-no-alt"></span>
                    </button>
                    <div class="kaf-upsell-content">
                        <span class="kaf-upsell-badge">
                            <span class="dashicons dashicons-star-filled"></span>
                            KAF PANEL
                        </span>
                        <h2 class="kaf-upsell-title">SEO Hata Düzeltme, KAF Panel'in <strong>tek bir parçası</strong></h2>
                        <p class="kaf-upsell-sub">
                            Bu plugin sayfanın HTML'ini iyileştiriyor. KAF Panel arkada sıralama takibi, içerik üretimi, rakip analizi ve daha fazlasını çalıştırıyor.
                        </p>
                        <div class="kaf-upsell-features">
                            <div class="kaf-upsell-feature">
                                <span class="dashicons dashicons-edit-large"></span>
                                <div>
                                    <strong>AI İçerik Üreticisi</strong>
                                    <span>Otomatik SEO blog yazıları, şablon değil</span>
                                </div>
                            </div>
                            <div class="kaf-upsell-feature">
                                <span class="dashicons dashicons-chart-area"></span>
                                <div>
                                    <strong>Rakip Anahtar Kelime Analizi</strong>
                                    <span>Rakiplerinin sıralandığı her kelime</span>
                                </div>
                            </div>
                            <div class="kaf-upsell-feature">
                                <span class="dashicons dashicons-search"></span>
                                <div>
                                    <strong>Search Console Entegrasyonu</strong>
                                    <span>Performans + impressions akışı</span>
                                </div>
                            </div>
                            <div class="kaf-upsell-feature">
                                <span class="dashicons dashicons-clipboard"></span>
                                <div>
                                    <strong>Teknik SEO Analizi</strong>
                                    <span>200+ kriter, sayfa sayfa</span>
                                </div>
                            </div>
                            <div class="kaf-upsell-feature">
                                <span class="dashicons dashicons-networking"></span>
                                <div>
                                    <strong>Backlink Market</strong>
                                    <span>Yayıncı ağıyla doğal backlink</span>
                                </div>
                            </div>
                            <div class="kaf-upsell-feature">
                                <span class="dashicons dashicons-bell"></span>
                                <div>
                                    <strong>Uptime + Sıralama Takibi</strong>
                                    <span>Erişilebilirlik + anlık sıra</span>
                                </div>
                            </div>
                        </div>
                        <div class="kaf-upsell-cta-row">
                            <a class="kaf-btn kaf-btn-primary kaf-upsell-cta"
                               href="https://kaf.simur.org/account/plans"
                               target="_blank" rel="noopener">
                                <span class="dashicons dashicons-arrow-up-alt"></span>
                                <?php echo $upsell_target_label
                                    ? esc_html($upsell_target_label . ' paketine geç')
                                    : 'Planını yükselt'; ?>
                            </a>
                            <span class="kaf-upsell-hint"><?php
                                echo $upsell_plan_label
                                    ? esc_html('Şu an ' . $upsell_plan_label . ' paketindesin — daha fazlası için yükselt.')
                                    : 'Mevcut hesabınla giriş yap, yükseltme tek tıkla.';
                            ?></span>
                        </div>
                    </div>
                </div>
                <?php endif; // $show_upsell ?>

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

        // KAF backend'e read-only handshake — anahtar geçerli mi + bu site uygun mu?
        // Backend OK demeden anahtarı kaydetme; aksi halde rastgele KAF_xxx string'i veya
        // başka bir projeye ait anahtar plugin'de yalancı yeşil mesaj üretir.
        // NOT: backend route mount path /api/wordpress + route path /wordpress/plugin/handshake
        // → final URL'de double-prefix var (mevcut /verify ile aynı konvansiyon).
        $handshake = wp_remote_post('https://kaf.simur.org/api/wordpress/wordpress/plugin/handshake', array(
            'method'  => 'POST',
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array(
                'apiKey'  => $code,
                'siteUrl' => home_url(),
            )),
            'timeout' => 10,
        ));

        if (is_wp_error($handshake)) {
            wp_send_json_error('KAF Panel\'e ulaşılamadı. İnternet bağlantını kontrol et.');
            return;
        }

        $status = wp_remote_retrieve_response_code($handshake);
        $body   = json_decode(wp_remote_retrieve_body($handshake), true);
        if (!is_array($body)) $body = array();

        if ($status === 200 && !empty($body['ok'])) {
            update_option($this->main->option_name, $code);
            update_option('kaf_connected_at', gmdate('c'));
            delete_transient('kaf_account_meta'); // plan cache'i yeni bağlantıda taze çekilsin
            $this->append_connection_log('connected', 'Bağlantı kuruldu (KAF Panel doğruladı).');
            // v1.4.4 — bağlantı sonrası plugin kendisini WP auto-update listesine ekler.
            // Activation hook yeni kurulumda zaten tetiklenir; bu çağrı eski kurulu ama
            // henüz bağlanmamış olanları yakalar. Idempotent.
            if (function_exists('kaf_self_enable_auto_update')) {
                kaf_self_enable_auto_update();
            }
            wp_send_json_success(array('message' => 'Anahtar doğrulandı ve kaydedildi.'));
            return;
        }

        $reason = isset($body['reason']) ? $body['reason'] : 'unknown';
        $messages = array(
            'invalid_key'      => 'Bu anahtar KAF Panel\'de bulunamadı. KAF Panel\'den yeni bir anahtar oluştur ve buraya yapıştır.',
            'domain_mismatch'  => sprintf(
                'Bu anahtar farklı bir proje için oluşturuldu (proje domain\'i: %s). Bu site için KAF Panel\'de ilgili projeyi açıp ayrı bir anahtar al.',
                isset($body['expectedDomain']) ? $body['expectedDomain'] : '?'
            ),
            'invalid_url'      => 'Site URL\'si geçersiz görünüyor.',
            'missing'          => 'Eksik parametre.',
            'server_error'     => 'KAF Panel sunucusunda hata oluştu. Birkaç dakika sonra tekrar dene.',
        );
        $msg = isset($messages[$reason]) ? $messages[$reason] : 'Anahtar doğrulanamadı.';
        wp_send_json_error($msg);
    }

    public function disconnect() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Yetkiniz yok.');
            return;
        }

        delete_option($this->main->option_name);
        delete_option('kaf_connected_at');
        delete_transient('kaf_account_meta');
        $this->append_connection_log('disconnected', 'Bağlantı kesildi.');
        wp_send_json_success();
    }

    public function upsell_dismiss() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Yetkiniz yok.');
            return;
        }

        $version = isset($_POST['version']) ? sanitize_text_field(wp_unslash($_POST['version'])) : '';
        if (!preg_match('/^v[0-9]+$/', $version)) {
            wp_send_json_error('Geçersiz versiyon.');
            return;
        }

        update_user_meta(get_current_user_id(), 'kaf_upsell_dismissed_' . $version, time());
        wp_send_json_success();
    }

    /**
     * KAF sayfaları DIŞINDAKİ admin sayfalarında (dashboard, diğer eklenti sayfaları)
     * plana göre cross-sell bildirimi. Diğer eklentilerin admin_notices üzerinden global
     * reklam göstermesiyle aynı mekanizma. Plan kararı backend'de (account-meta.crossSell):
     * ücretsiz paket → üst pakete yükselt; ücretli paket → kullanmadığı özellikleri rotasyonla.
     * KAF kendi sayfalarında 3. parti notice'leri temizliyor (suppress_third_party_notices),
     * orada zaten cross-sell kartı var — bu yüzden burada KAF ekranlarını atlıyoruz.
     */
    public function render_cross_sell_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen = get_current_screen();
        if ($screen && !empty($screen->id) && strpos($screen->id, 'kaf-connector') !== false) {
            return; // KAF sayfasında kart zaten var — çiftleme yok
        }
        if (empty(get_option($this->main->option_name))) {
            return; // bağlı değil
        }
        $dismissed_at = (int) get_user_meta(get_current_user_id(), 'kaf_crosssell_dismissed_' . self::CROSS_SELL_VERSION, true);
        if (($dismissed_at + self::CROSS_SELL_HIDE_DAYS * DAY_IN_SECONDS) > time()) {
            return; // bu kullanıcı kapatmış (CROSS_SELL_HIDE_DAYS gün)
        }

        $acct = $this->get_account_meta();
        if (!$acct || empty($acct['crossSell']) || !is_array($acct['crossSell'])) {
            return; // en üst paket, backend erişilemez veya eski backend
        }
        $cs   = $acct['crossSell'];
        $mode = isset($cs['mode']) ? $cs['mode'] : '';

        $title = ''; $body = ''; $cta_label = ''; $cta_url = '';
        $coupon_code = ''; $coupon_rate = 0; $eyebrow = 'KAF PANEL';
        if ($mode === 'upgrade') {
            $plan      = isset($cs['planName']) ? (string) $cs['planName'] : '';
            $title     = 'KAF AI ile Otomatik SEO’nun keyfini çıkartın';
            $body      = $plan !== ''
                ? sprintf('%s paketi sitenizdeki SEO hatalarını otomatik tespit edip kendiliğinden düzeltir; üstüne otomatik içerik üretimi, rakip anahtar kelime analizi ve backlink araçları tek panelde.', $plan)
                : 'Üst pakette SEO hataları otomatik tespit edilip düzeltilir; tüm SEO otomasyon araçları açılır.';
            // Kampanya kuponu (backend coupon + couponRate) — kart üstünde indirim rozeti + kod olarak gösterilir.
            if (!empty($cs['coupon']) && !empty($cs['couponRate'])) {
                $coupon_code = (string) $cs['coupon'];
                $coupon_rate = (int) $cs['couponRate'];
            }
            $eyebrow   = 'SİZE ÖZEL TEKLİF';
            $cta_label = isset($cs['ctaLabel']) ? (string) $cs['ctaLabel'] : 'Paketi yükselt';
            $cta_url   = isset($cs['ctaUrl']) ? (string) $cs['ctaUrl'] : '';
        } elseif ($mode === 'feature') {
            $features = (isset($cs['features']) && is_array($cs['features'])) ? array_values($cs['features']) : array();
            if (empty($features)) {
                return;
            }
            // Günlük rotasyon — hep aynısını gösterme, özellikleri sırayla dolaş.
            $idx       = ((int) gmdate('z')) % count($features);
            $f         = is_array($features[$idx]) ? $features[$idx] : array();
            $title     = isset($f['title']) ? (string) $f['title'] : 'KAF AI';
            $body      = isset($f['body']) ? (string) $f['body'] : '';
            $cta_label = isset($f['ctaLabel']) ? (string) $f['ctaLabel'] : 'Keşfet';
            $cta_url   = isset($f['ctaUrl']) ? (string) $f['ctaUrl'] : '';
        } else {
            return;
        }

        if ($cta_url === '' || !preg_match('#^https?://#', $cta_url)) {
            return; // CTA olmadan bildirim gösterme
        }
        $nonce = wp_create_nonce('kaf_connector_nonce');
        $logo  = plugins_url('assets/kaf-logo.png', dirname(__FILE__));
        ?>
        <div class="kaf-xsell"
             data-kaf-xsell-version="<?php echo esc_attr(self::CROSS_SELL_VERSION); ?>"
             data-kaf-xsell-nonce="<?php echo esc_attr($nonce); ?>">
            <button type="button" class="kaf-xsell-x" aria-label="Kapat">&times;</button>
            <div class="kaf-xsell-inner">
                <div class="kaf-xsell-logo"><img src="<?php echo esc_url($logo); ?>" alt="KAF AI" /></div>
                <div class="kaf-xsell-main">
                    <div class="kaf-xsell-eyebrow"><?php echo esc_html($eyebrow); ?></div>
                    <div class="kaf-xsell-title"><?php echo esc_html($title); ?></div>
                    <div class="kaf-xsell-sub"><?php echo esc_html($body); ?></div>
                    <div class="kaf-xsell-actions">
                        <a class="kaf-xsell-cta" href="<?php echo esc_url($cta_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($cta_label); ?> <span aria-hidden="true">&rarr;</span></a>
                        <?php if ($coupon_code !== ''): ?>
                        <span class="kaf-xsell-coupon"><span class="kaf-xsell-code"><?php echo esc_html($coupon_code); ?></span> ödemede otomatik uygulanır</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($coupon_code !== '' && $coupon_rate > 0): ?>
                <div class="kaf-xsell-badge" aria-hidden="true">
                    <span class="kaf-xsell-badge-num">%<?php echo (int) $coupon_rate; ?></span>
                    <span class="kaf-xsell-badge-txt">İNDİRİM</span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <style>
        .kaf-xsell{position:relative;margin:16px 20px 18px 0;border-radius:14px;color:#fff;overflow:hidden;
            background:linear-gradient(120deg,#3730a3 0%,#6d28d9 52%,#7c3aed 100%);box-shadow:0 10px 28px rgba(79,70,229,.28)}
        .kaf-xsell:before{content:"";position:absolute;inset:0;pointer-events:none;
            background:radial-gradient(circle at 90% -30%,rgba(255,255,255,.20),transparent 42%)}
        .kaf-xsell-inner{position:relative;display:flex;align-items:center;gap:18px;padding:18px 24px}
        .kaf-xsell-logo{flex:0 0 auto;width:88px;height:88px;display:flex;align-items:center;justify-content:center}
        .kaf-xsell-logo img{width:88px;height:88px;display:block;border-radius:50%;filter:drop-shadow(0 3px 10px rgba(0,0,0,.32))}
        .kaf-xsell-main{flex:1 1 auto;min-width:0}
        .kaf-xsell-eyebrow{font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:#c7d2fe;margin-bottom:5px}
        .kaf-xsell-title{font-size:19px;font-weight:800;line-height:1.25;margin:0 0 5px;color:#fff}
        .kaf-xsell-sub{font-size:13.5px;line-height:1.5;color:#e5e7fb;margin:0 0 13px;max-width:680px}
        .kaf-xsell-actions{display:flex;align-items:center;gap:15px;flex-wrap:wrap}
        .kaf-xsell-cta{display:inline-flex;align-items:center;gap:8px;background:#fff;color:#4338ca!important;
            font-weight:700;font-size:14px;padding:10px 20px;border-radius:9px;text-decoration:none;
            box-shadow:0 5px 14px rgba(0,0,0,.20);transition:transform .12s,box-shadow .12s}
        .kaf-xsell-cta:hover{transform:translateY(-1px);box-shadow:0 8px 20px rgba(0,0,0,.28);color:#3730a3!important}
        .kaf-xsell-coupon{font-size:12px;color:#e5e7fb}
        .kaf-xsell-code{display:inline-block;font-weight:800;letter-spacing:.05em;color:#fff;
            background:rgba(255,255,255,.16);border:1px dashed rgba(255,255,255,.55);border-radius:6px;padding:3px 10px;margin-right:6px}
        .kaf-xsell-badge{flex:0 0 auto;width:88px;height:88px;border-radius:50%;
            background:radial-gradient(circle at 35% 30%,#fde047,#f59e0b);color:#7c2d12;display:flex;flex-direction:column;
            align-items:center;justify-content:center;transform:rotate(9deg);box-shadow:0 6px 16px rgba(0,0,0,.30);border:3px solid #fff}
        .kaf-xsell-badge-num{font-size:25px;font-weight:900;line-height:1}
        .kaf-xsell-badge-txt{font-size:10px;font-weight:800;letter-spacing:.10em;margin-top:1px}
        .kaf-xsell-x{position:absolute;top:11px;right:13px;z-index:2;width:27px;height:27px;border:0;border-radius:50%;
            background:rgba(255,255,255,.16);color:#fff;font-size:19px;line-height:1;cursor:pointer;transition:background .12s}
        .kaf-xsell-x:hover{background:rgba(255,255,255,.32)}
        @media (max-width:782px){.kaf-xsell-badge{display:none}.kaf-xsell-inner{flex-wrap:wrap;gap:14px}.kaf-xsell-sub{max-width:none}}
        </style>
        <script>
        (function () {
            if (window.__kafXsellBound) { return; }
            window.__kafXsellBound = true;
            document.addEventListener('click', function (e) {
                var x = e.target && e.target.closest ? e.target.closest('.kaf-xsell-x') : null;
                if (!x) { return; }
                var card = x.closest('.kaf-xsell');
                if (!card) { return; }
                var b = new URLSearchParams();
                b.append('action', 'kaf_crosssell_dismiss');
                b.append('nonce', card.getAttribute('data-kaf-xsell-nonce'));
                b.append('version', card.getAttribute('data-kaf-xsell-version'));
                fetch(window.ajaxurl, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: b.toString()
                });
                card.style.display = 'none';
            });
        })();
        </script>
        <?php
    }

    public function crosssell_dismiss() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Yetkiniz yok.');
            return;
        }
        $version = isset($_POST['version']) ? sanitize_text_field(wp_unslash($_POST['version'])) : '';
        if (!preg_match('/^v[0-9]+$/', $version)) {
            wp_send_json_error('Geçersiz versiyon.');
            return;
        }
        update_user_meta(get_current_user_id(), 'kaf_crosssell_dismissed_' . $version, time());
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
