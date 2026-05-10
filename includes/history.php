<?php
// wp-plugins/kaf-wp-connector/includes/history.php
// KAF Connector — Düzeltme Geçmişi alt-menü sayfası.
// İki görünüm:
//   - URL bazlı (varsayılan): her URL bir satır, uygulanan kategoriler + son düzenleme
//   - Kategori bazlı: kategori seç → o kategorinin uygulandığı URL listesi
// Veri kaynağı: `kaf_mutation_history` (autoload=false, KAF_SEO_Repair_Apply::record_history yazıyor).

if (!defined('ABSPATH')) {
    exit;
}

class KAF_History {
    private $main;

    // Kategori → Türkçe etiket. apply-batch'in kategori isimleriyle birebir eşleşir.
    public static $category_labels = array(
        'titles'               => 'Title',
        'descriptions'         => 'Meta Description',
        'og_titles'            => 'Open Graph Başlık',
        'og_descriptions'      => 'Open Graph Açıklama',
        'canonicals'           => 'Canonical URL',
        'meta_robots'          => 'Meta Robots',
        'headings'             => 'Başlıklar (H1-H6)',
        'image_alts'           => 'Görsel ALT',
        'schemas'              => 'JSON-LD Şema',
        'removals'             => 'Eleman Kaldırma',
        'image_loading'        => 'Lazy Loading',
        'meta_injects'         => 'Meta Tag Injection',
        'lang_code'            => 'Dil Kodu',
        'hreflang_self'        => 'Hreflang',
        'image_alt_by_src'     => 'Görsel ALT (URL)',
        'image_loading_by_src' => 'Image Loading (URL)',
        'url_redirects'        => 'URL Redirect',
        'business_info'        => 'İşletme Bilgisi',
        'post_slug'            => 'Slug Yeniden Yazma',
        'content_body'         => 'İçerik Yeniden Yazımı',
        'page_create'          => 'Yeni Sayfa Oluşturma',
        'security_headers'     => 'Güvenlik Header\'ları',
        'custom_css'           => 'Özel CSS',
    );

    // Kategori başına "manuel olsaydı kaç dakika harcardın" tahmini.
    // backend/services/seo-repair/time-estimates.js'deki code-bazlı tahminlerin kategori
    // ortalamasıyla hizalı. Backend `_meta.totalMinutesSaved` gönderirse onu kullanırız;
    // göndermezse bu mapping ile lokal hesap yapılır.
    public static $category_minutes = array(
        'titles'               => 18,
        'descriptions'         => 14,
        'og_titles'            => 10,
        'og_descriptions'      => 10,
        'canonicals'           => 12,
        'meta_robots'          => 10,
        'headings'             => 18,
        'image_alts'           => 5,
        'schemas'              => 35,
        'removals'             => 5,
        'image_loading'        => 8,
        'meta_injects'         => 5,
        'lang_code'            => 5,
        'hreflang_self'        => 30,
        'image_alt_by_src'     => 5,
        'image_loading_by_src' => 8,
        'url_redirects'        => 8,
        'business_info'        => 15,
        'post_slug'            => 5,
        'content_body'         => 90,
        'page_create'          => 120,
        'security_headers'     => 10,
        'custom_css'           => 15,
    );

    public static function category_minutes($cat) {
        return isset(self::$category_minutes[$cat]) ? (int) self::$category_minutes[$cat] : 10;
    }

    // KAF Panel'deki LiveFixCoverageCard ile aynı format: "5 saat 12 dk" / "2 gün 4 saat" / "32 dakika".
    public static function format_duration($mins) {
        $mins = (int) $mins;
        if ($mins < 1) return '0 dakika';
        if ($mins < 60) return $mins . ' dakika';
        $hours = intdiv($mins, 60);
        $rem   = $mins % 60;
        if ($hours < 24) {
            return $rem === 0 ? ($hours . ' saat') : ($hours . ' saat ' . $rem . ' dk');
        }
        $days = intdiv($hours, 24);
        $rh   = $hours % 24;
        return $rh === 0 ? ($days . ' gün') : ($days . ' gün ' . $rh . ' saat');
    }

    public function __construct($main) {
        $this->main = $main;
        add_action('admin_menu', array($this, 'add_submenu'), 11);
    }

    public function add_submenu() {
        // Bağlantı yoksa alt menü görünmesin — bağlanmamış sitede içerik boş zaten,
        // user-facing menüde dolaşmak kafa karıştırıcı (admin.php ana sayfaya bağlanma akışı).
        if (empty(get_option('kaf_connection_code'))) return;
        add_submenu_page(
            'kaf-connector',
            'Düzeltme Geçmişi',
            'Düzeltme Geçmişi',
            'manage_options',
            'kaf-connector-history',
            array($this, 'render_page')
        );
    }

    public static function category_label($cat) {
        return isset(self::$category_labels[$cat]) ? self::$category_labels[$cat] : $cat;
    }

    private static function relative_time($iso) {
        if (empty($iso)) return '—';
        $ts = strtotime($iso);
        if (!$ts) return '—';
        $diff = time() - $ts;
        if ($diff < 60)        return $diff . ' sn önce';
        if ($diff < 3600)      return floor($diff / 60) . ' dk önce';
        if ($diff < 86400)     return floor($diff / 3600) . ' sa önce';
        if ($diff < 86400 * 7) return floor($diff / 86400) . ' gün önce';
        return date_i18n('d M Y', $ts);
    }

    // History option'undan iki yönlü aggregate üretir:
    //   by_url[url]      = { post_id, title, post_type, categories: {cat:lastAt}, total_changes, last_at, batch_count }
    //   by_category[cat] = { url => lastAt }
    const CACHE_KEY = 'kaf_history_aggregate';
    const CACHE_TTL = 60; // sn

    public static function invalidate_cache() {
        delete_transient(self::CACHE_KEY);
    }

    public static function aggregate() {
        // 60sn cache — record_history her batch sonunda invalidate eder
        $cached = get_transient(self::CACHE_KEY);
        if (is_array($cached) && isset($cached['by_url'])) return $cached;

        $raw  = get_option('kaf_mutation_history', '');
        $hist = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($hist)) {
            $empty = array(
                'by_url' => array(), 'by_category' => array(),
                'total_batches' => 0, 'total_changes' => 0,
                'total_minutes_saved' => 0, 'minutes_source' => 'local',
            );
            set_transient(self::CACHE_KEY, $empty, self::CACHE_TTL);
            return $empty;
        }

        $by_url      = array();
        $by_category = array();
        $total_changes_all = 0;
        $total_minutes_all = 0;

        foreach ($hist as $batch) {
            $batch_at = isset($batch['at']) ? $batch['at'] : '';
            $pages    = isset($batch['pages']) && is_array($batch['pages']) ? $batch['pages'] : array();
            foreach ($pages as $page) {
                $url = isset($page['url']) ? $page['url'] : '';
                if (empty($url)) {
                    $pid = isset($page['post_id']) ? (int) $page['post_id'] : 0;
                    $url = $pid > 0 ? '#' . $pid : '';
                    if (empty($url)) continue;
                }
                if (!isset($by_url[$url])) {
                    $by_url[$url] = array(
                        'post_id'       => isset($page['post_id']) ? (int) $page['post_id'] : 0,
                        'title'         => isset($page['title']) ? $page['title'] : '',
                        'post_type'     => isset($page['post_type']) ? $page['post_type'] : '',
                        'categories'    => array(),
                        'total_changes' => 0,
                        'minutes_saved' => 0,
                        'last_at'       => $batch_at,
                        'batch_count'   => 0,
                    );
                }
                $by_url[$url]['batch_count']++;
                $cats = isset($page['categories']) && is_array($page['categories']) ? $page['categories'] : array();
                $by_url[$url]['total_changes'] += count($cats);
                if (strcmp($batch_at, $by_url[$url]['last_at']) > 0) {
                    $by_url[$url]['last_at'] = $batch_at;
                }
                foreach ($cats as $cat) {
                    $mins = self::category_minutes($cat);
                    $by_url[$url]['minutes_saved'] += $mins;
                    $total_minutes_all             += $mins;
                    $total_changes_all++;

                    $existing = isset($by_url[$url]['categories'][$cat]) ? $by_url[$url]['categories'][$cat] : '';
                    if (strcmp($batch_at, $existing) > 0) {
                        $by_url[$url]['categories'][$cat] = $batch_at;
                    }
                    if (!isset($by_category[$cat])) $by_category[$cat] = array();
                    $existing_cat = isset($by_category[$cat][$url]) ? $by_category[$cat][$url] : '';
                    if (strcmp($batch_at, $existing_cat) > 0) {
                        $by_category[$cat][$url] = $batch_at;
                    }
                }
            }
        }

        uasort($by_url, function ($a, $b) { return strcmp($b['last_at'], $a['last_at']); });
        foreach ($by_category as $cat => &$urls) {
            arsort($urls);
        }
        unset($urls);

        // Backend `_meta.totalMinutesSaved` gönderdiyse onu otoriter kabul et — daha doğru
        // (gerçek issue code'larına göre hesaplanmış); göndermediyse lokal kategori bazlı tahmin.
        $authoritative_minutes = null;
        $repair_state_raw = get_option('kaf_repair_state', '');
        if (!empty($repair_state_raw)) {
            $rs = json_decode($repair_state_raw, true);
            if (is_array($rs) && isset($rs['totalMinutesSaved'])) {
                $authoritative_minutes = (int) $rs['totalMinutesSaved'];
            }
        }

        $result = array(
            'by_url'                => $by_url,
            'by_category'           => $by_category,
            'total_batches'         => count($hist),
            'total_changes'         => $total_changes_all,
            'total_minutes_saved'   => $authoritative_minutes !== null ? $authoritative_minutes : $total_minutes_all,
            'minutes_source'        => $authoritative_minutes !== null ? 'backend' : 'local',
        );
        set_transient(self::CACHE_KEY, $result, self::CACHE_TTL);
        return $result;
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Yetkiniz yok.');
        }

        $agg            = self::aggregate();
        $by_url         = $agg['by_url'];
        $by_category    = $agg['by_category'];
        $total_batches  = $agg['total_batches'];
        $total_urls     = count($by_url);
        $total_cats     = count($by_category);
        $total_changes  = (int) $agg['total_changes'];
        $total_minutes  = (int) $agg['total_minutes_saved'];

        $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'url';
        if (!in_array($view, array('url', 'category', 'url-detail'), true)) $view = 'url';

        // url-detail erken çıkış — kendi sayfası, head + tabs gösterilmez
        if ($view === 'url-detail') {
            $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;
            $this->render_url_detail_page($post_id);
            return;
        }

        $selected_cat = isset($_GET['cat']) ? sanitize_text_field(wp_unslash($_GET['cat'])) : '';
        if (!isset($by_category[$selected_cat])) $selected_cat = '';

        $base_url    = admin_url('admin.php?page=kaf-connector-history');
        $url_view_url   = $base_url . '&view=url';
        $cat_view_url   = $base_url . '&view=category';
        $back_url    = admin_url('admin.php?page=kaf-connector');
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-history-head">
                <div>
                    <a href="<?php echo esc_url($back_url); ?>" class="kaf-back">
                        <span class="dashicons dashicons-arrow-left-alt2"></span> KAF Connector
                    </a>
                    <h1>Düzeltme Geçmişi</h1>
                    <p class="kaf-history-sub">
                        KAF AI bu siteye <strong><?php echo (int) $total_changes; ?></strong> düzeltme uyguladı —
                        <strong><?php echo (int) $total_urls; ?></strong> sayfa ·
                        <strong><?php echo (int) $total_cats; ?></strong> kategori ·
                        <strong><?php echo (int) $total_batches; ?></strong> çalıştırma.
                        Bunu elle yapmak <strong><?php echo esc_html(self::format_duration($total_minutes)); ?></strong> sürerdi.
                    </p>
                </div>
                <div class="kaf-history-tabs" role="tablist">
                    <a class="kaf-tab <?php echo $view === 'url' ? 'is-active' : ''; ?>"
                       href="<?php echo esc_url($url_view_url); ?>" role="tab">
                        <span class="dashicons dashicons-admin-links"></span> URL Bazlı
                        <span class="kaf-tab-count"><?php echo (int) $total_urls; ?></span>
                    </a>
                    <a class="kaf-tab <?php echo $view === 'category' ? 'is-active' : ''; ?>"
                       href="<?php echo esc_url($cat_view_url); ?>" role="tab">
                        <span class="dashicons dashicons-category"></span> Kategori Bazlı
                        <span class="kaf-tab-count"><?php echo (int) $total_cats; ?></span>
                    </a>
                </div>
            </div>

            <?php if ($total_urls === 0): ?>
                <div class="kaf-card">
                    <div class="kaf-card-body">
                        <p class="kaf-empty kaf-empty-lg">
                            <span class="dashicons dashicons-info-outline"></span>
                            Henüz düzeltme uygulanmamış. KAF Panel'de SEO Hata Düzeltme'yi başlattığında düzenlenen sayfalar burada görünür.
                        </p>
                    </div>
                </div>
            <?php elseif ($view === 'url'): ?>
                <?php $this->render_url_view($by_url); ?>
            <?php else: ?>
                <?php $this->render_category_view($by_category, $selected_cat); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_url_view($by_url) {
        // Filtre query param'ları
        $q          = isset($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
        $cat_filter = isset($_GET['cat']) ? sanitize_text_field(wp_unslash($_GET['cat'])) : '';
        $base       = admin_url('admin.php?page=kaf-connector-history&view=url');

        // Filtre uygula
        $filtered = array();
        $q_lower = mb_strtolower($q);
        foreach ($by_url as $url => $row) {
            if (!empty($q)) {
                $haystack = mb_strtolower($url . ' ' . ($row['title'] ?? ''));
                if (mb_strpos($haystack, $q_lower) === false) continue;
            }
            if (!empty($cat_filter) && !isset($row['categories'][$cat_filter])) continue;
            $filtered[$url] = $row;
        }

        // Kategori dropdown — yalnız mevcut kategorilere göre
        $available_cats = array();
        foreach ($by_url as $row) {
            foreach (array_keys($row['categories']) as $c) $available_cats[$c] = true;
        }
        $available_cats = array_keys($available_cats);
        sort($available_cats);
        ?>
        <form method="get" class="kaf-filter-bar">
            <input type="hidden" name="page" value="kaf-connector-history" />
            <input type="hidden" name="view" value="url" />
            <div class="kaf-filter-input">
                <span class="dashicons dashicons-search"></span>
                <input type="search" name="q" value="<?php echo esc_attr($q); ?>"
                       placeholder="URL veya başlıkta ara..." autocomplete="off" />
            </div>
            <select name="cat" class="kaf-filter-select">
                <option value="">Tüm kategoriler</option>
                <?php foreach ($available_cats as $c): ?>
                    <option value="<?php echo esc_attr($c); ?>" <?php selected($cat_filter, $c); ?>>
                        <?php echo esc_html(self::category_label($c)); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="kaf-btn kaf-btn-primary">
                <span class="dashicons dashicons-filter"></span> Filtrele
            </button>
            <?php if (!empty($q) || !empty($cat_filter)): ?>
                <a class="kaf-btn-mini kaf-btn-mini-soft" href="<?php echo esc_url($base); ?>">
                    <span class="dashicons dashicons-no-alt"></span> Temizle
                </a>
            <?php endif; ?>
            <span class="kaf-filter-count">
                <?php if (count($filtered) !== count($by_url)): ?>
                    <strong><?php echo count($filtered); ?></strong> / <?php echo count($by_url); ?> sayfa
                <?php else: ?>
                    <strong><?php echo count($by_url); ?></strong> sayfa
                <?php endif; ?>
            </span>
        </form>

        <?php if (empty($filtered)): ?>
            <div class="kaf-card"><div class="kaf-card-body">
                <p class="kaf-empty kaf-empty-lg">
                    <span class="dashicons dashicons-search"></span>
                    Filtreyle eşleşen sayfa yok.
                </p>
            </div></div>
            <?php return; ?>
        <?php endif; ?>

        <?php $by_url = $filtered; ?>
        <div class="kaf-card kaf-table-card">
            <table class="kaf-table">
                <thead>
                    <tr>
                        <th class="kaf-col-page kaf-th-tip" data-tooltip="WordPress'teki sayfanın veya yazının başlığı ve URL'i. Linke tıklayınca canlıda açılır.">Sayfa</th>
                        <th class="kaf-col-cats kaf-th-tip" data-tooltip="KAF AI'nın bu sayfada uyguladığı SEO düzeltme kategorileri. Her etiket bir kategori — örneğin Title, Meta Açıklama, Schema gibi.">Uygulanan Kategoriler</th>
                        <th class="kaf-col-stats kaf-th-tip" data-tooltip="Bu sayfada bugüne kadar uygulanmış toplam düzeltme sayısı ve bu sayfanın yer aldığı çalıştırma sayısı.">Toplam</th>
                        <th class="kaf-col-saved kaf-th-tip" data-tooltip="Aynı düzeltmeleri elle yapsaydınız bir SEO uzmanının yaklaşık ne kadar zamanını alırdı. Kategori başına ortalama iş yükü tahmininden hesaplanır.">Kazandırdığı Süre</th>
                        <th class="kaf-col-time kaf-th-tip" data-tooltip="KAF AI'nın bu sayfaya en son ne zaman düzeltme uyguladığı. Aşağıda kesin tarih ve saat de yer alır.">Son Düzenleme</th>
                        <th class="kaf-col-detail"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($by_url as $url => $row):
                        $title = !empty($row['title']) ? $row['title'] : '(başlıksız)';
                        $cats  = $row['categories'];
                        // Son uygulanma → en üstte
                        uasort($cats, function ($a, $b) { return strcmp($b, $a); });
                    ?>
                        <tr>
                            <td class="kaf-col-page">
                                <div class="kaf-page-title"><?php echo esc_html($title); ?></div>
                                <a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener" class="kaf-page-url">
                                    <span class="dashicons dashicons-external"></span>
                                    <?php echo esc_html($url); ?>
                                </a>
                                <?php if (!empty($row['post_type'])): ?>
                                    <span class="kaf-post-type"><?php echo esc_html($row['post_type']); ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="kaf-col-cats">
                                <div class="kaf-cat-list">
                                    <?php foreach ($cats as $cat => $cat_at): ?>
                                        <span class="kaf-cat-chip" title="<?php echo esc_attr(self::relative_time($cat_at)); ?>">
                                            <?php echo esc_html(self::category_label($cat)); ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td class="kaf-col-stats">
                                <div class="kaf-stat-num"><?php echo (int) $row['total_changes']; ?></div>
                                <div class="kaf-stat-sub"><?php echo (int) $row['batch_count']; ?> çalıştırma</div>
                            </td>
                            <td class="kaf-col-saved">
                                <div class="kaf-saved-num"><?php echo esc_html(self::format_duration((int) $row['minutes_saved'])); ?></div>
                                <div class="kaf-saved-sub">manuel</div>
                            </td>
                            <td class="kaf-col-time">
                                <div class="kaf-time-rel"><?php echo esc_html(self::relative_time($row['last_at'])); ?></div>
                                <div class="kaf-time-abs"><?php echo esc_html(date_i18n('d M Y H:i', strtotime($row['last_at']))); ?></div>
                            </td>
                            <td class="kaf-col-detail">
                                <?php if (!empty($row['post_id'])):
                                    $detail_url = admin_url('admin.php?page=kaf-connector-history&view=url-detail&post=' . (int) $row['post_id']);
                                ?>
                                    <a class="kaf-btn-mini" href="<?php echo esc_url($detail_url); ?>">
                                        Diff'i Gör <span class="dashicons dashicons-arrow-right-alt2"></span>
                                    </a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function render_category_view($by_category, $selected) {
        $base_url = admin_url('admin.php?page=kaf-connector-history&view=category');

        // Kategori kart grid — kullanıcı bir kategori seçer
        ?>
        <div class="kaf-section-title">
            <h2>Kategori seç</h2>
            <p>Her kart, KAF AI'nın bu siteye uyguladığı bir düzeltme kategorisini gösterir.</p>
        </div>
        <div class="kaf-cat-grid">
            <?php foreach ($by_category as $cat => $urls):
                $count = count($urls);
                $is_active = $cat === $selected;
                $href = $base_url . '&cat=' . urlencode($cat);
            ?>
                <a class="kaf-cat-card <?php echo $is_active ? 'is-active' : ''; ?>" href="<?php echo esc_url($href); ?>">
                    <div class="kaf-cat-card-label"><?php echo esc_html(self::category_label($cat)); ?></div>
                    <div class="kaf-cat-card-count"><?php echo (int) $count; ?></div>
                    <div class="kaf-cat-card-foot">
                        <?php echo (int) $count; ?> sayfa
                        <span class="dashicons dashicons-arrow-right-alt2"></span>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($selected) && isset($by_category[$selected])):
            $urls = $by_category[$selected]; ?>
            <div class="kaf-section-title kaf-section-title-tight">
                <h2><?php echo esc_html(self::category_label($selected)); ?> uygulanan sayfalar</h2>
                <p><?php echo count($urls); ?> sayfa</p>
            </div>
            <div class="kaf-card kaf-table-card">
                <table class="kaf-table">
                    <thead>
                        <tr>
                            <th class="kaf-col-page kaf-th-tip" data-tooltip="Bu kategorinin (yukarıda seçili) uygulandığı sayfanın URL'i. Linke tıklayınca canlıda açılır.">Sayfa</th>
                            <th class="kaf-col-time kaf-th-tip" data-tooltip="Bu sayfada seçili kategorinin (örn. Title, Schema) en son ne zaman uygulandığı.">Bu kategorinin uygulanma tarihi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($urls as $url => $at): ?>
                            <tr>
                                <td class="kaf-col-page">
                                    <a href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener" class="kaf-page-url-strong">
                                        <span class="dashicons dashicons-external"></span>
                                        <?php echo esc_html($url); ?>
                                    </a>
                                </td>
                                <td class="kaf-col-time">
                                    <div class="kaf-time-rel"><?php echo esc_html(self::relative_time($at)); ?></div>
                                    <div class="kaf-time-abs"><?php echo esc_html(date_i18n('d M Y H:i', strtotime($at))); ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php
    }

    /* ============================================================
       URL DETAIL — bir post için tüm mutation'ların kronolojik before/after diff'i
       ============================================================ */
    private function render_url_detail_page($post_id) {
        $back_url = admin_url('admin.php?page=kaf-connector-history');

        // Tüm history'yi tara, $post_id ile ilgili batch'leri topla
        $raw  = get_option('kaf_mutation_history', '');
        $hist = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($hist)) $hist = array();

        $events = array(); // chronological — her bir mutation entry
        $page_meta = null;

        foreach ($hist as $batch) {
            $at    = isset($batch['at']) ? $batch['at'] : '';
            $bid   = isset($batch['batchId']) ? $batch['batchId'] : '';
            $pages = isset($batch['pages']) && is_array($batch['pages']) ? $batch['pages'] : array();
            foreach ($pages as $page) {
                if ((int) ($page['post_id'] ?? 0) !== (int) $post_id) continue;
                if ($page_meta === null) $page_meta = $page;
                $muts = isset($page['mutations']) && is_array($page['mutations']) ? $page['mutations'] : array();
                if (empty($muts)) {
                    foreach (($page['categories'] ?? array()) as $cat) {
                        $events[] = array(
                            'at'             => $at,
                            'batchId'        => $bid,
                            'category'       => $cat,
                            'before'         => null,
                            'after'          => null,
                            'no_diff'        => true,
                            'mutation_index' => -1,
                            'rolled_back'    => false,
                            'rolled_back_at' => '',
                        );
                    }
                } else {
                    foreach ($muts as $mi => $m) {
                        $events[] = array(
                            'at'             => $at,
                            'batchId'        => $bid,
                            'category'       => $m['category'] ?? '?',
                            'before'         => array_key_exists('before', $m) ? $m['before'] : null,
                            'after'          => array_key_exists('after', $m) ? $m['after'] : null,
                            'no_diff'        => false,
                            'mutation_index' => (int) $mi,
                            'rolled_back'    => !empty($m['rolled_back']),
                            'rolled_back_at' => $m['rolled_back_at'] ?? '',
                        );
                    }
                }
            }
        }

        // En yeni → en eski sırasında zaten gelir (history prepend ile yazılıyor)
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-history-head">
                <div>
                    <a href="<?php echo esc_url($back_url); ?>" class="kaf-back">
                        <span class="dashicons dashicons-arrow-left-alt2"></span> Düzeltme Geçmişi
                    </a>
                    <?php if ($page_meta): ?>
                        <h1><?php echo esc_html($page_meta['title'] ?: '#' . $post_id); ?></h1>
                        <p class="kaf-history-sub">
                            <?php if (!empty($page_meta['url'])): ?>
                                <a href="<?php echo esc_url($page_meta['url']); ?>" target="_blank" rel="noopener" class="kaf-page-url-strong">
                                    <span class="dashicons dashicons-external"></span><?php echo esc_html($page_meta['url']); ?>
                                </a> ·
                            <?php endif; ?>
                            <strong><?php echo count($events); ?></strong> düzeltme kaydı
                        </p>
                    <?php else: ?>
                        <h1>Sayfa #<?php echo (int) $post_id; ?></h1>
                        <p class="kaf-history-sub">Bu sayfa için kayıt bulunamadı.</p>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (empty($events)): ?>
                <div class="kaf-card"><div class="kaf-card-body">
                    <p class="kaf-empty kaf-empty-lg">
                        <span class="dashicons dashicons-info-outline"></span>
                        Bu sayfa için henüz düzeltme kaydı yok.
                    </p>
                </div></div>
            <?php else:
                $wp_edit_url = get_edit_post_link($post_id, '');
            ?>
                <div class="kaf-events">
                    <?php foreach ($events as $idx => $ev):
                        $cat_label    = self::category_label($ev['category']);
                        $rel_time     = self::relative_time($ev['at']);
                        $is_rolled    = !empty($ev['rolled_back']);
                        $can_rollback = !$ev['no_diff'] && !$is_rolled && !empty($ev['mutation_index']) !== null;
                    ?>
                        <div class="kaf-event <?php echo $is_rolled ? 'is-rolled-back' : ''; ?>"
                             data-post-id="<?php echo (int) $post_id; ?>"
                             data-batch-id="<?php echo esc_attr($ev['batchId']); ?>"
                             data-mutation-index="<?php echo (int) $ev['mutation_index']; ?>">
                            <div class="kaf-event-meta">
                                <span class="kaf-event-cat"><?php echo esc_html($cat_label); ?></span>
                                <span class="kaf-event-time" title="<?php echo esc_attr($ev['at']); ?>">
                                    <span class="dashicons dashicons-clock"></span>
                                    <?php echo esc_html($rel_time); ?>
                                </span>
                                <?php if (!empty($ev['batchId'])): ?>
                                    <span class="kaf-event-batch">çalıştırma <code><?php echo esc_html($ev['batchId']); ?></code></span>
                                <?php endif; ?>
                                <span class="kaf-event-actions">
                                    <?php if ($wp_edit_url): ?>
                                        <a class="kaf-btn-mini kaf-btn-mini-soft" href="<?php echo esc_url($wp_edit_url); ?>" target="_blank" rel="noopener">
                                            <span class="dashicons dashicons-edit"></span> WP'de Düzenle
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($is_rolled): ?>
                                        <span class="kaf-event-rolled-tag">
                                            <span class="dashicons dashicons-undo"></span>
                                            Geri Alındı <em><?php echo esc_html(self::relative_time($ev['rolled_back_at'] ?? '')); ?></em>
                                        </span>
                                    <?php elseif (!$ev['no_diff']): ?>
                                        <button type="button" class="kaf-btn-mini kaf-btn-mini-danger kaf-rollback-btn">
                                            <span class="dashicons dashicons-undo"></span> Geri Al
                                        </button>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <?php if ($ev['no_diff']): ?>
                                <div class="kaf-event-empty">
                                    <span class="dashicons dashicons-info-outline"></span>
                                    Bu düzeltme eski plugin sürümünde uygulandığı için öncesi/sonrası kaydı yok.
                                    Yeni düzeltmeler otomatik diff'le gelecek.
                                </div>
                            <?php else: ?>
                                <?php $this->render_diff($ev['category'], $ev['before'], $ev['after']); ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    // before/after değerleri kategoriye göre formatlayıp side-by-side render eder.
    private function render_diff($category, $before, $after) {
        $is_json = in_array($category, array('headings', 'schemas'), true);
        $is_long = in_array($category, array('content_body'), true);

        $before_str = $this->stringify_value($before, $is_json);
        $after_str  = $this->stringify_value($after, $is_json);

        $unchanged = $before_str === $after_str;
        $was_empty = ($before === null || $before === '');
        ?>
        <div class="kaf-diff <?php echo $unchanged ? 'kaf-diff-unchanged' : ''; ?> <?php echo $is_long ? 'kaf-diff-long' : ''; ?>">
            <div class="kaf-diff-side kaf-diff-before">
                <div class="kaf-diff-head">
                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                    <?php echo $was_empty ? 'Önce <em>(boş)</em>' : 'Önce'; ?>
                </div>
                <pre class="kaf-diff-body"><?php
                    if ($was_empty) {
                        echo '<span class="kaf-diff-placeholder">— değer yoktu —</span>';
                    } else {
                        echo esc_html($before_str);
                    }
                ?></pre>
            </div>
            <div class="kaf-diff-side kaf-diff-after">
                <div class="kaf-diff-head">
                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                    Sonra
                </div>
                <pre class="kaf-diff-body"><?php
                    if ($after === null || $after === '') {
                        echo '<span class="kaf-diff-placeholder">— silindi —</span>';
                    } else {
                        echo esc_html($after_str);
                    }
                ?></pre>
            </div>
        </div>
        <?php if ($unchanged): ?>
            <div class="kaf-diff-note">Değer değişmedi (mevcut değer KAF tarafından doğrulandı).</div>
        <?php endif; ?>
        <?php
    }

    private function stringify_value($v, $pretty_json = false) {
        if ($v === null) return '';
        if (is_string($v)) {
            if ($pretty_json) {
                $decoded = json_decode($v, true);
                if (is_array($decoded)) {
                    return wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
            return $v;
        }
        if (is_scalar($v)) return (string) $v;
        return wp_json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
