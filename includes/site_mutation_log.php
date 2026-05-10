<?php
// wp-plugins/kaf-wp-connector/includes/site_mutation_log.php
// KAF Connector — Site-level Mutation Log.
// `kaf_*` option'larındaki değişiklikleri (redirect_rules, security_headers, custom_css,
// hreflang_map, indexation_rules, link_rel_policy, parse_time_config, image_attrs,
// image_loading_policy, lang_code, robots_txt_content, sitemap_urls, removals) before/after
// olarak yakalar ve `kaf_site_mutation_log` option'a yazar. Kural Değişiklikleri alt-menüsü
// bu log'u render eder.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Site_Mutation_Log {
    private $main;

    // İzlenen option key'leri ve insan-okur etiketleri
    public static $watched_options = array(
        'kaf_redirect_rules'      => array('label' => 'Redirect Kuralları', 'icon' => 'randomize'),
        'kaf_security_headers'    => array('label' => 'Güvenlik Header\'ları', 'icon' => 'lock'),
        'kaf_custom_css'          => array('label' => 'Özel CSS', 'icon' => 'art'),
        'kaf_hreflang_map'        => array('label' => 'Hreflang', 'icon' => 'translation'),
        'kaf_indexation_rules'    => array('label' => 'Indexation Kuralları', 'icon' => 'filter'),
        'kaf_link_rel_policy'     => array('label' => 'Link Rel Politikası', 'icon' => 'admin-links'),
        'kaf_parse_time_config'   => array('label' => 'Parse-Time Filter', 'icon' => 'controls-forward'),
        'kaf_image_attrs'         => array('label' => 'Görsel Politikaları', 'icon' => 'format-image'),
        'kaf_image_loading_policy'=> array('label' => 'Görsel Loading', 'icon' => 'format-image'),
        'kaf_lang_code'           => array('label' => 'Dil Kodu', 'icon' => 'admin-site-alt3'),
        'kaf_robots_txt_content'  => array('label' => 'Robots.txt', 'icon' => 'shield-alt'),
        'kaf_sitemap_urls'        => array('label' => 'Sitemap', 'icon' => 'networking'),
        'kaf_removals'            => array('label' => 'Eleman Kaldırma', 'icon' => 'trash'),
    );

    public function __construct($main) {
        $this->main = $main;
        add_action('admin_menu', array($this, 'add_submenu'), 13);
        // Her izlenen key için update + add hook'u
        foreach (array_keys(self::$watched_options) as $key) {
            add_action("update_option_{$key}", array($this, 'on_update'), 10, 3);
            add_action("add_option_{$key}",    array($this, 'on_add'),    10, 2);
        }
    }

    public function add_submenu() {
        if (empty(get_option('kaf_connection_code'))) return;
        add_submenu_page(
            'kaf-connector',
            'Kural Değişiklikleri',
            'Kural Değişiklikleri',
            'manage_options',
            'kaf-connector-site-log',
            array($this, 'render_page')
        );
    }

    public function on_update($old_value, $value, $option) {
        $this->record($option, $old_value, $value);
    }

    public function on_add($option, $value) {
        $this->record($option, null, $value);
    }

    private function record($option, $before, $after) {
        // Aynı değer ise atla (WP bazen $before === $after ile çağırır)
        $before_str = self::stringify($before);
        $after_str  = self::stringify($after);
        if ($before_str === $after_str) return;

        $raw = get_option('kaf_site_mutation_log', '');
        $log = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($log)) $log = array();

        array_unshift($log, array(
            'option' => $option,
            'before' => $before_str,
            'after'  => $after_str,
            'at'     => gmdate('c'),
        ));
        update_option('kaf_site_mutation_log', wp_json_encode($log), false);
    }

    public static function stringify($v) {
        if ($v === null || $v === false) return '';
        if (is_string($v)) {
            // JSON ise pretty-print
            $decoded = json_decode($v, true);
            if (is_array($decoded)) {
                return wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            return $v;
        }
        if (is_array($v) || is_object($v)) {
            return wp_json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return (string) $v;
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

    public function render_page() {
        if (!current_user_can('manage_options')) wp_die('Yetkiniz yok.');
        $back_url = admin_url('admin.php?page=kaf-connector');

        $raw = get_option('kaf_site_mutation_log', '');
        $log = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($log)) $log = array();

        // Filtre
        $opt_filter = isset($_GET['opt']) ? sanitize_text_field(wp_unslash($_GET['opt'])) : '';
        if (!empty($opt_filter)) {
            $log = array_values(array_filter($log, function ($e) use ($opt_filter) {
                return ($e['option'] ?? '') === $opt_filter;
            }));
        }

        // Group by option for sidebar
        $by_option = array();
        $log_full_raw = get_option('kaf_site_mutation_log', '');
        $log_full = !empty($log_full_raw) ? (json_decode($log_full_raw, true) ?: array()) : array();
        if (!is_array($log_full)) $log_full = array();
        foreach ($log_full as $e) {
            $opt = $e['option'] ?? '?';
            if (!isset($by_option[$opt])) $by_option[$opt] = 0;
            $by_option[$opt]++;
        }
        ?>
        <div class="wrap kaf-wrap">
            <div class="kaf-history-head">
                <div>
                    <a href="<?php echo esc_url($back_url); ?>" class="kaf-back">
                        <span class="dashicons dashicons-arrow-left-alt2"></span> KAF Connector
                    </a>
                    <h1>Kural Değişiklikleri</h1>
                    <p class="kaf-history-sub">
                        Site genelindeki KAF kural değişikliklerinin <strong><?php echo count($log_full); ?></strong> kayıtlı olayı.
                        Sayfa bazlı düzeltmelerden farklı olarak burada robots.txt, sitemap, yönlendirme kuralları gibi <strong>tüm siteyi etkileyen</strong> değişiklikler kronolojik öncesi/sonrası karşılaştırmasıyla listelenir.
                    </p>
                </div>
            </div>

            <?php if (empty($log_full)): ?>
                <div class="kaf-card"><div class="kaf-card-body">
                    <p class="kaf-empty kaf-empty-lg">
                        <span class="dashicons dashicons-info-outline"></span>
                        Henüz site geneli kural değişikliği kaydedilmemiş.
                    </p>
                </div></div>
            <?php else: ?>
                <div class="kaf-site-log-layout">
                    <aside class="kaf-site-log-side">
                        <div class="kaf-site-log-side-title">Filtrele</div>
                        <a class="kaf-site-log-link <?php echo empty($opt_filter) ? 'is-active' : ''; ?>"
                           href="<?php echo esc_url(admin_url('admin.php?page=kaf-connector-site-log')); ?>">
                            <span>Tümü</span><span class="kaf-site-log-count"><?php echo count($log_full); ?></span>
                        </a>
                        <?php foreach ($by_option as $opt => $n):
                            $meta = self::$watched_options[$opt] ?? array('label' => $opt, 'icon' => 'admin-generic');
                        ?>
                            <a class="kaf-site-log-link <?php echo $opt_filter === $opt ? 'is-active' : ''; ?>"
                               href="<?php echo esc_url(admin_url('admin.php?page=kaf-connector-site-log&opt=' . urlencode($opt))); ?>">
                                <span><span class="dashicons dashicons-<?php echo esc_attr($meta['icon']); ?>"></span> <?php echo esc_html($meta['label']); ?></span>
                                <span class="kaf-site-log-count"><?php echo (int) $n; ?></span>
                            </a>
                        <?php endforeach; ?>
                    </aside>

                    <div class="kaf-site-log-main">
                        <?php if (empty($log)): ?>
                            <div class="kaf-card"><div class="kaf-card-body">
                                <p class="kaf-empty">Bu filtre için kayıt yok.</p>
                            </div></div>
                        <?php else: ?>
                            <div class="kaf-events">
                                <?php foreach ($log as $entry):
                                    $opt  = $entry['option'] ?? '?';
                                    $meta = self::$watched_options[$opt] ?? array('label' => $opt, 'icon' => 'admin-generic');
                                    $is_first = empty($entry['before']);
                                ?>
                                    <div class="kaf-event">
                                        <div class="kaf-event-meta">
                                            <span class="kaf-event-cat">
                                                <span class="dashicons dashicons-<?php echo esc_attr($meta['icon']); ?>"></span>
                                                <?php echo esc_html($meta['label']); ?>
                                            </span>
                                            <span class="kaf-event-time"><span class="dashicons dashicons-clock"></span> <?php echo esc_html(self::relative_time($entry['at'] ?? '')); ?></span>
                                            <span class="kaf-event-batch"><code><?php echo esc_html($opt); ?></code></span>
                                            <?php if ($is_first): ?>
                                                <span class="kaf-event-rolled-tag" style="background:#dcfce7;color:#166534;border-color:#86efac">
                                                    <span class="dashicons dashicons-plus"></span> İlk yazım
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="kaf-diff <?php echo $is_first ? '' : ''; ?>">
                                            <div class="kaf-diff-side kaf-diff-before">
                                                <div class="kaf-diff-head"><span class="dashicons dashicons-arrow-left-alt2"></span>
                                                    <?php echo $is_first ? 'Önce <em>(yoktu)</em>' : 'Önce'; ?>
                                                </div>
                                                <pre class="kaf-diff-body"><?php
                                                    if ($is_first) {
                                                        echo '<span class="kaf-diff-placeholder">— değer yoktu —</span>';
                                                    } else {
                                                        echo esc_html($entry['before']);
                                                    }
                                                ?></pre>
                                            </div>
                                            <div class="kaf-diff-side kaf-diff-after">
                                                <div class="kaf-diff-head"><span class="dashicons dashicons-arrow-right-alt2"></span> Sonra</div>
                                                <pre class="kaf-diff-body"><?php
                                                    if ($entry['after'] === '' || $entry['after'] === null) {
                                                        echo '<span class="kaf-diff-placeholder">— silindi —</span>';
                                                    } else {
                                                        echo esc_html($entry['after']);
                                                    }
                                                ?></pre>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
