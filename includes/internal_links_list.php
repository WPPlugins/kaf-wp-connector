<?php
// wp-plugins/kaf-wp-connector/includes/internal_links_list.php
// KAF Connector — "İç Linkler" alt-menüsü.
// kaf_internal_links option'ındaki (url → [{anchor, target}]) eklenmiş "İlgili Sayfalar"
// linklerinin TAM listesini ayrı bir admin sayfasında render eder (redirect_list pattern'i).
// Veri kaynağı: backend cluster-link-resolver -> apply_related_links -> kaf_internal_links.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Internal_Links_List {
    private $main;

    public function __construct($main) {
        $this->main = $main;
        add_action('admin_menu', array($this, 'add_submenu'), 14);
    }

    public function add_submenu() {
        if (empty(get_option('kaf_connection_code'))) return;
        add_submenu_page(
            'kaf-connector',
            'İç Linkler',
            'İç Linkler',
            'manage_options',
            'kaf-connector-internal-links',
            array($this, 'render_page')
        );
    }

    private function entries() {
        $raw = get_option('kaf_internal_links', '');
        $map = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($map)) return array();
        $out = array();
        foreach ($map as $url => $links) {
            if (!is_array($links) || empty($links)) continue;
            $clean = array();
            foreach ($links as $l) {
                if (is_array($l) && !empty($l['anchor']) && !empty($l['target'])) $clean[] = $l;
            }
            if (!empty($clean)) $out[] = array('url' => (string) $url, 'links' => $clean);
        }
        return $out;
    }

    public function render_page() {
        if (!current_user_can('manage_options')) wp_die('Yetkiniz yok.');
        $back_url = admin_url('admin.php?page=kaf-connector');
        $entries = $this->entries();
        $total_links = 0;
        foreach ($entries as $e) { $total_links += count($e['links']); }
        // Pagination — yüzlerce iç-link sayfası tek sayfada basılmasın.
        $per_page = 50;
        $total = count($entries);
        $total_pages = (int) max(1, ceil($total / $per_page));
        $paged = min($total_pages, max(1, (int) ($_GET['paged'] ?? 1)));
        $slice = array_slice($entries, ($paged - 1) * $per_page, $per_page);
        $page_base = admin_url('admin.php?page=kaf-connector-internal-links');
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-history-head">
                <div>
                    <a href="<?php echo esc_url($back_url); ?>" class="kaf-back">
                        <span class="dashicons dashicons-arrow-left-alt2"></span> KAF Connector
                    </a>
                    <h1>İç Linkler</h1>
                    <p class="kaf-history-sub">
                        KAF AI'nın konu olarak ilişkili sayfalar arasında kurduğu
                        <strong><?php echo (int) $total_links; ?></strong> iç link
                        (<strong><?php echo count($entries); ?></strong> sayfada). İç linkleme arama motorlarının
                        siteyi daha iyi anlamasını sağlar ve link değerini güçlü sayfalara dağıtır.
                    </p>
                </div>
            </div>

            <?php if (empty($entries)): ?>
                <div class="kaf-card"><div class="kaf-card-body">
                    <p class="kaf-empty kaf-empty-lg">
                        <span class="dashicons dashicons-info-outline"></span>
                        Henüz iç link eklenmemiş. KAF AI bir sonraki taramada konu-bazlı ilişkili sayfaları
                        tespit edip "İlgili Sayfalar" bloğu olarak ekleyecek.
                    </p>
                </div></div>
            <?php else: ?>
                <div class="kaf-card">
                    <div class="kaf-card-head">
                        <h3><span class="dashicons dashicons-admin-links"></span> İç Linkler</h3>
                        <span class="kaf-impact-meta"><?php echo (int) $total_links; ?> link · <?php echo count($entries); ?> sayfa</span>
                    </div>
                    <div class="kaf-card-body">
                        <ol class="kaf-top-pages" start="<?php echo (($paged - 1) * $per_page) + 1; ?>">
                            <?php foreach ($slice as $e):
                                $src = (string) $e['url'];
                            ?>
                                <li>
                                    <div class="kaf-top-page-info">
                                        <a class="kaf-top-url" href="<?php echo esc_url(home_url($src)); ?>" target="_blank" rel="noopener"><?php echo esc_html($src); ?></a>
                                        <div class="kaf-top-title">
                                            <?php foreach ($e['links'] as $l):
                                                $anchor = (string) $l['anchor'];
                                                $target = (string) $l['target'];
                                            ?>
                                                <span class="dashicons dashicons-arrow-right-alt2" style="color:#9ca3af;font-size:14px;vertical-align:middle;"></span> <a href="<?php echo esc_url(home_url($target)); ?>" target="_blank" rel="noopener"><?php echo esc_html($anchor); ?></a>&nbsp;&nbsp;
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <span class="kaf-top-count" title="<?php echo count($e['links']); ?> iç link"><strong><?php echo count($e['links']); ?></strong></span>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                        <?php if ($total_pages > 1): ?>
                            <div class="kaf-pagination" style="display:flex;align-items:center;gap:10px;justify-content:flex-end;margin-top:14px;">
                                <?php if ($paged > 1): ?>
                                    <a class="button" href="<?php echo esc_url($page_base . '&paged=' . ($paged - 1)); ?>">‹ Önceki</a>
                                <?php endif; ?>
                                <span class="kaf-impact-meta">Sayfa <?php echo (int) $paged; ?> / <?php echo (int) $total_pages; ?> · <?php echo (int) $total; ?> sayfa</span>
                                <?php if ($paged < $total_pages): ?>
                                    <a class="button" href="<?php echo esc_url($page_base . '&paged=' . ($paged + 1)); ?>">Sonraki ›</a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
