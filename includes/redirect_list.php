<?php
// wp-plugins/kaf-wp-connector/includes/redirect_list.php
// KAF Connector — "404 Yönlendirmeleri" alt-menüsü.
// kaf_redirect_rules.custom[] içindeki {from,to,status} 404→301 kurallarının TAM listesini
// ayrı bir admin sayfasında render eder (ana panele band eklemek yerine — site_mutation_log
// pattern'i). Veri kaynağı backend redirect-resolver -> apply_url_redirects -> kaf_redirect_rules.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Redirect_List {
    private $main;

    public function __construct($main) {
        $this->main = $main;
        add_action('admin_menu', array($this, 'add_submenu'), 14);
    }

    public function add_submenu() {
        if (empty(get_option('kaf_connection_code'))) return;
        add_submenu_page(
            'kaf-connector',
            '404 Yönlendirmeleri',
            '404 Yönlendirmeleri',
            'manage_options',
            'kaf-connector-redirects',
            array($this, 'render_page')
        );
    }

    private function custom_rules() {
        $raw = get_option('kaf_redirect_rules', '');
        $rules = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        $custom = (isset($rules['custom']) && is_array($rules['custom'])) ? $rules['custom'] : array();
        return array_values(array_filter($custom, function ($r) {
            return is_array($r) && !empty($r['from']) && !empty($r['to']);
        }));
    }

    public function render_page() {
        if (!current_user_can('manage_options')) wp_die('Yetkiniz yok.');
        $back_url = admin_url('admin.php?page=kaf-connector');
        $rules = $this->custom_rules();
        // Pagination — 442+ redirect tek sayfada basılmasın.
        $per_page = 50;
        $total = count($rules);
        $total_pages = (int) max(1, ceil($total / $per_page));
        $paged = min($total_pages, max(1, (int) ($_GET['paged'] ?? 1)));
        $slice = array_slice($rules, ($paged - 1) * $per_page, $per_page);
        $page_base = admin_url('admin.php?page=kaf-connector-redirects');
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-history-head">
                <div>
                    <a href="<?php echo esc_url($back_url); ?>" class="kaf-back">
                        <span class="dashicons dashicons-arrow-left-alt2"></span> KAF Connector
                    </a>
                    <h1>404 → 301 Yönlendirmeler</h1>
                    <p class="kaf-history-sub">
                        KAF AI'nın ölü (404) sayfaları en yakın canlı sayfaya kalıcı <strong>301</strong> ile taşıdığı
                        <strong><?php echo count($rules); ?></strong> aktif kural. Ziyaretçi veya arama motoru ölü bir URL'e
                        geldiğinde otomatik olarak hedefe yönlendirilir — link değeri ve trafik kaybolmaz.
                    </p>
                </div>
            </div>

            <?php if (empty($rules)): ?>
                <div class="kaf-card"><div class="kaf-card-body">
                    <p class="kaf-empty kaf-empty-lg">
                        <span class="dashicons dashicons-info-outline"></span>
                        Henüz 404 → 301 yönlendirme kuralı yok. KAF AI bir sonraki taramada ölü sayfaları tespit edip
                        en yakın canlı hedefe taşıyacak.
                    </p>
                </div></div>
            <?php else: ?>
                <div class="kaf-card">
                    <div class="kaf-card-head">
                        <h3><span class="dashicons dashicons-randomize"></span> 404 → 301 Yönlendirmeler</h3>
                        <span class="kaf-impact-meta"><?php echo count($rules); ?> aktif kural</span>
                    </div>
                    <div class="kaf-card-body">
                        <ol class="kaf-top-pages" start="<?php echo (($paged - 1) * $per_page) + 1; ?>">
                            <?php foreach ($slice as $r):
                                $from   = (string) $r['from'];
                                $to     = (string) $r['to'];
                                $status = (int) ($r['status'] ?? 301);
                            ?>
                                <li>
                                    <div class="kaf-top-page-info">
                                        <a class="kaf-top-url" href="<?php echo esc_url(home_url($from)); ?>" target="_blank" rel="noopener"><?php echo esc_html($from); ?></a>
                                        <div class="kaf-top-title"><span class="dashicons dashicons-arrow-right-alt2" style="color:#9ca3af;font-size:14px;vertical-align:middle;"></span> <?php echo esc_html($to); ?></div>
                                    </div>
                                    <span class="kaf-top-count" title="HTTP <?php echo $status; ?>"><strong><?php echo $status; ?></strong></span>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                        <?php if ($total_pages > 1): ?>
                            <div class="kaf-pagination" style="display:flex;align-items:center;gap:10px;justify-content:flex-end;margin-top:14px;">
                                <?php if ($paged > 1): ?>
                                    <a class="button" href="<?php echo esc_url($page_base . '&paged=' . ($paged - 1)); ?>">‹ Önceki</a>
                                <?php endif; ?>
                                <span class="kaf-impact-meta">Sayfa <?php echo (int) $paged; ?> / <?php echo (int) $total_pages; ?> · <?php echo (int) $total; ?> kural</span>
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
