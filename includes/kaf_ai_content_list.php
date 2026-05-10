<?php
// wp-plugins/kaf-wp-connector/includes/kaf_ai_content_list.php
// KAF Connector — KAF AI İçerikleri alt-menü sayfası.
// KAF tarafından oluşturulan tüm post'ları listeler. Site sahibi WP admin'den
// "KAF AI hangi içerikleri yazdı, hangi statüde, hangi batch'ten geldi?" sorusunu
// tek sayfada görür. Read-only — KAF panel zaten edit/delete sunuyor.
//
// Veri kaynağı: WP_Query meta_query _kaf_auto_created=1
// (apply_page_create wp_insert_post sonrası post_meta yazıyor — seo_repair_apply.php).
// Opsiyonel marker: _kaf_batch_id (her post hangi apply-batch'ten geldi — sayfada
// "auto-seo-blog-XYZ" gösterilir).
//
// Filtreler: status (all/publish/draft/pending/trash), tarih aralığı (7gün/30gün/tümü).
// Pagination: 20 satır/sayfa.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_AI_Content_List {
    private $main;

    /** Pagination — sabit. Daha büyük site varsa filter ile kullanıcı daraltır. */
    const PER_PAGE = 20;

    public function __construct($main) {
        $this->main = $main;
        add_action('admin_menu', array($this, 'add_submenu'), 13);
    }

    public function add_submenu() {
        if (empty(get_option('kaf_connection_code'))) return;
        add_submenu_page(
            'kaf-connector',
            'KAF AI İçerikleri',
            'KAF AI İçerikleri',
            'manage_options',
            'kaf-connector-ai-content',
            array($this, 'render_page')
        );
    }

    /** Status → renkli pill (history/policies sayfalarındaki kaf-pill stiline uyumlu). */
    private static function status_pill($status) {
        $map = array(
            'publish' => array('label' => 'Yayında',     'cls' => 'kaf-pill-connected'),
            'draft'   => array('label' => 'Taslak',      'cls' => 'kaf-pill-idle'),
            'pending' => array('label' => 'İnceleniyor', 'cls' => 'kaf-pill-warn'),
            'private' => array('label' => 'Özel',        'cls' => 'kaf-pill-info'),
            'future'  => array('label' => 'Zamanlı',     'cls' => 'kaf-pill-info'),
            'trash'   => array('label' => 'Çöp',         'cls' => 'kaf-pill-error'),
        );
        $entry = isset($map[$status]) ? $map[$status] : array('label' => $status, 'cls' => 'kaf-pill-idle');
        return '<span class="kaf-pill ' . esc_attr($entry['cls']) . '"><span class="kaf-dot"></span> ' . esc_html($entry['label']) . '</span>';
    }

    /** Filter ile gelen status'ı validate; bilinmeyen değerleri 'all' olarak normalize. */
    private static function sanitize_status($status) {
        $allowed = array('all', 'publish', 'draft', 'pending', 'private', 'future', 'trash');
        return in_array($status, $allowed, true) ? $status : 'all';
    }

    private static function sanitize_range($range) {
        $allowed = array('all', '7d', '30d');
        return in_array($range, $allowed, true) ? $range : 'all';
    }

    /**
     * WP_Query oluşturur. _kaf_auto_created=1 marker'lı tüm post'lar.
     * Sıralama: _kaf_auto_created_at desc (bu post_meta yoksa fallback post_date desc).
     */
    private function build_query($status, $range, $page) {
        $args = array(
            'post_type'      => 'any',
            'post_status'    => ($status === 'all') ? array('publish', 'draft', 'pending', 'private', 'future', 'trash') : $status,
            'posts_per_page' => self::PER_PAGE,
            'paged'          => max(1, (int) $page),
            'orderby'        => 'meta_value',
            'meta_key'       => '_kaf_auto_created_at',
            'order'          => 'DESC',
            'meta_query'     => array(
                array(
                    'key'   => '_kaf_auto_created',
                    'value' => '1',
                ),
            ),
        );

        if ($range === '7d') {
            $args['date_query'] = array(array('after' => '7 days ago'));
        } elseif ($range === '30d') {
            $args['date_query'] = array(array('after' => '30 days ago'));
        }

        return new WP_Query($args);
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Yetkiniz yok.');
        }

        $status = self::sanitize_status(isset($_GET['status']) ? $_GET['status'] : 'all');
        $range  = self::sanitize_range(isset($_GET['range']) ? $_GET['range'] : 'all');
        $page   = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $query  = $this->build_query($status, $range, $page);
        $total  = (int) $query->found_posts;
        $pages  = (int) $query->max_num_pages;

        $back_url = admin_url('admin.php?page=kaf-connector');
        $base_url = admin_url('admin.php?page=kaf-connector-ai-content');

        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-history-head">
                <div>
                    <a href="<?php echo esc_url($back_url); ?>" class="kaf-back">
                        <span class="dashicons dashicons-arrow-left-alt2"></span> KAF Connector
                    </a>
                    <h1>KAF AI İçerikleri</h1>
                    <p class="kaf-history-sub">
                        KAF AI tarafından otomatik oluşturulan tüm sayfa ve yazılar (Otomatik SEO Blog ve AI içerik üretimi sonuçları).
                        Düzenleme ve silme işlemleri KAF Panel üzerinden yapılır; bu sayfa yalnızca görüntülemeye yöneliktir.
                    </p>
                </div>
            </div>

            <form method="get" class="kaf-filter-bar" style="display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
                <input type="hidden" name="page" value="kaf-connector-ai-content" />

                <label style="display:inline-flex; align-items:center; gap:6px; font-size:13px; margin:0;">
                    Durum
                    <select name="status" class="kaf-filter-select">
                        <option value="all"     <?php selected($status, 'all'); ?>>Tümü</option>
                        <option value="publish" <?php selected($status, 'publish'); ?>>Yayında</option>
                        <option value="draft"   <?php selected($status, 'draft'); ?>>Taslak</option>
                        <option value="pending" <?php selected($status, 'pending'); ?>>İnceleniyor</option>
                        <option value="private" <?php selected($status, 'private'); ?>>Özel</option>
                        <option value="future"  <?php selected($status, 'future'); ?>>Zamanlı</option>
                        <option value="trash"   <?php selected($status, 'trash'); ?>>Çöp</option>
                    </select>
                </label>

                <label style="display:inline-flex; align-items:center; gap:6px; font-size:13px; margin:0;">
                    Tarih
                    <select name="range" class="kaf-filter-select">
                        <option value="all" <?php selected($range, 'all'); ?>>Tümü</option>
                        <option value="7d"  <?php selected($range, '7d'); ?>>Son 7 gün</option>
                        <option value="30d" <?php selected($range, '30d'); ?>>Son 30 gün</option>
                    </select>
                </label>

                <button type="submit" class="kaf-btn kaf-btn-primary">
                    <span class="dashicons dashicons-filter"></span> Filtrele
                </button>
                <?php if ($status !== 'all' || $range !== 'all'): ?>
                    <a class="kaf-btn-mini kaf-btn-mini-soft" href="<?php echo esc_url($base_url); ?>">
                        <span class="dashicons dashicons-no-alt"></span> Temizle
                    </a>
                <?php endif; ?>
            </form>

            <div class="kaf-card">
                <div class="kaf-card-body">
                    <?php if ($total === 0): ?>
                        <p class="kaf-empty kaf-empty-lg">
                            <span class="dashicons dashicons-info-outline"></span>
                            KAF AI henüz bu filtrelerle eşleşen bir post oluşturmadı. KAF Panel
                            <strong>Otomatik SEO Blog</strong> üzerinden yeni içerik üretildikçe burada görünür.
                        </p>
                    <?php else: ?>
                        <p class="kaf-history-sub" style="margin-top:0;">
                            Toplam <strong><?php echo (int) $total; ?></strong> post
                            <?php if ($pages > 1): ?>
                                — sayfa <strong><?php echo (int) $page; ?></strong> / <?php echo (int) $pages; ?>
                            <?php endif; ?>
                        </p>

                        <table class="widefat striped kaf-table">
                            <thead>
                                <tr>
                                    <th style="width:30%;">Başlık</th>
                                    <th style="width:10%;">Tip</th>
                                    <th style="width:10%;">Durum</th>
                                    <th style="width:15%;">Oluşturma</th>
                                    <th style="width:10%;">Yazar</th>
                                    <th style="width:15%;">Çalıştırma / Kaynak</th>
                                    <th style="width:10%;">İşlem</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($query->have_posts()): $query->the_post();
                                    $pid       = get_the_ID();
                                    $title     = get_the_title();
                                    $created   = get_post_meta($pid, '_kaf_auto_created_at', true);
                                    $batch_id  = get_post_meta($pid, '_kaf_batch_id', true);
                                    $author    = get_the_author();
                                    $post_type = get_post_type();
                                    $status_v  = get_post_status();
                                    $edit_url  = admin_url('post.php?post=' . $pid . '&action=edit');
                                    $view_url  = ($status_v === 'publish') ? get_permalink($pid) : '';
                                ?>
                                    <tr>
                                        <td>
                                            <strong>
                                                <a href="<?php echo esc_url($edit_url); ?>"><?php echo esc_html($title ?: '(başlıksız)'); ?></a>
                                            </strong>
                                            <div class="row-actions">
                                                <span class="edit"><a href="<?php echo esc_url($edit_url); ?>">Düzenle</a></span>
                                                <?php if ($view_url): ?>
                                                    | <span class="view"><a href="<?php echo esc_url($view_url); ?>" target="_blank" rel="noreferrer">Görüntüle</a></span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td><?php echo esc_html($post_type); ?></td>
                                        <td><?php echo self::status_pill($status_v); ?></td>
                                        <td>
                                            <?php
                                            if (!empty($created)) {
                                                echo esc_html(mysql2date('d M Y H:i', $created));
                                            } else {
                                                echo esc_html(get_the_date('d M Y H:i', $pid));
                                            }
                                            ?>
                                        </td>
                                        <td><?php echo esc_html($author ?: '—'); ?></td>
                                        <td>
                                            <?php if (!empty($batch_id)): ?>
                                                <code style="font-size:11px;"><?php echo esc_html($batch_id); ?></code>
                                            <?php else: ?>
                                                <span class="kaf-inline-soft">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a class="kaf-btn-mini kaf-btn-mini-soft" href="<?php echo esc_url($edit_url); ?>">
                                                <span class="dashicons dashicons-edit"></span> Düzenle
                                            </a>
                                        </td>
                                    </tr>
                                <?php endwhile; wp_reset_postdata(); ?>
                            </tbody>
                        </table>

                        <?php if ($pages > 1): ?>
                            <div class="kaf-pagination" style="margin-top:16px; display:flex; gap:8px; align-items:center;">
                                <?php
                                $page_link = function ($p) use ($base_url, $status, $range) {
                                    $args = array('paged' => $p);
                                    if ($status !== 'all') $args['status'] = $status;
                                    if ($range !== 'all')  $args['range']  = $range;
                                    return esc_url(add_query_arg($args, $base_url));
                                };
                                if ($page > 1): ?>
                                    <a class="kaf-btn-mini kaf-btn-mini-soft" href="<?php echo $page_link($page - 1); ?>">← Önceki</a>
                                <?php endif; ?>
                                <span class="kaf-inline-soft" style="font-size:13px;">Sayfa <?php echo (int) $page; ?> / <?php echo (int) $pages; ?></span>
                                <?php if ($page < $pages): ?>
                                    <a class="kaf-btn-mini kaf-btn-mini-soft" href="<?php echo $page_link($page + 1); ?>">Sonraki →</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
    }
}
