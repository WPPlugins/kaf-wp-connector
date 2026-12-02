<?php

if (!defined('ABSPATH')) {
    exit;
}

// wp-plugin.md#R41
class KAF_Uninstall_Choice {

    const OPTION = 'kaf_uninstall_mode';
    const KEEP = 'keep';
    const DELETE_DATA = 'delete_data';
    const RESTORE_AND_DELETE = 'restore_and_delete';

    public function __construct() {
        add_action('admin_footer-plugins.php', array($this, 'render_modal'));
        add_action('wp_ajax_kaf_uninstall_choice', array($this, 'save_choice'));
    }

    public static function modes() {
        return array(self::KEEP, self::DELETE_DATA, self::RESTORE_AND_DELETE);
    }

    public static function mode() {
        $mode = get_option(self::OPTION, self::KEEP);
        return in_array($mode, self::modes(), true) ? $mode : self::KEEP;
    }

    public function save_choice() {
        check_ajax_referer('kaf_uninstall_choice', 'nonce');
        if (!current_user_can('activate_plugins')) {
            wp_send_json_error(__('Yetkiniz yok.', 'kaf-wp-connector'), 403);
        }
        $mode = isset($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : '';
        if (!in_array($mode, self::modes(), true)) {
            wp_send_json_error(__('Geçersiz seçim.', 'kaf-wp-connector'), 400);
        }
        update_option(self::OPTION, $mode, false);
        wp_send_json_success(array('mode' => $mode));
    }

    public static function run_uninstall() {
        $mode = self::mode();
        if ($mode === self::KEEP) {
            return;
        }
        if ($mode === self::RESTORE_AND_DELETE) {
            self::restore_all();
        }
        self::delete_all();
    }

    public static function restore_all() {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like(KAF_Content::PRISTINE_PREFIX) . '%'
        ));
        $restored = 0;
        foreach ((array) $ids as $post_id) {
            $result = KAF_SEO_Repair_Apply::restore_post_pristine((int) $post_id);
            $restored += count($result['restored']);
        }
        return $restored;
    }

    public static function delete_all() {
        global $wpdb;
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like('_kaf_') . '%'
        ));
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s",
            $wpdb->esc_like('_kaf_') . '%'
        ));
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('kaf_') . '%',
            $wpdb->esc_like('_transient_kaf_') . '%',
            $wpdb->esc_like('_transient_timeout_kaf_') . '%'
        ));
        $snippet_files = glob(trailingslashit(WP_CONTENT_DIR) . 'kaf-snippets/{*.php,.htaccess}', GLOB_BRACE);
        foreach (is_array($snippet_files) ? $snippet_files : array() as $file) {
            wp_delete_file($file);
        }
        wp_cache_flush();
    }

    public function render_modal() {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        $basename = plugin_basename(dirname(__DIR__) . '/KAF_Connector.php');
        $current = self::mode();
        $options = array(
            self::KEEP => array(
                __('Kalsın (önerilen)', 'kaf-wp-connector'),
                __('KAF AI\'ın yaptığı düzeltmeler ve kayıtları sitede kalır. Eklentiyi yeniden kurarsanız kaldığı yerden devam eder.', 'kaf-wp-connector'),
            ),
            self::DELETE_DATA => array(
                __('KAF kayıtlarını sil', 'kaf-wp-connector'),
                __('Düzeltme geçmişi, yedekler, kod parçacıkları ve KAF ayarları silinir. KAF\'ın sayfa içeriğine yazdığı değişiklikler olduğu gibi kalır.', 'kaf-wp-connector'),
            ),
            self::RESTORE_AND_DELETE => array(
                __('İçeriği KAF öncesine döndür ve sil', 'kaf-wp-connector'),
                __('Orijinali saklanan sayfa içerikleri, adresler ve görsel açıklamaları KAF öncesi hâline döndürülür, ardından tüm KAF kayıtları silinir. Orijinali saklanmayan değişiklikler geri alınamaz.', 'kaf-wp-connector'),
            ),
        );
        ?>
        <div id="kaf-uninstall-modal" style="display:none;position:fixed;inset:0;z-index:100100;background:rgba(0,0,0,.55);align-items:center;justify-content:center">
            <div role="dialog" aria-modal="true" aria-labelledby="kaf-uninstall-title" style="background:#fff;max-width:560px;width:calc(100% - 32px);border-radius:8px;padding:24px;box-shadow:0 10px 30px rgba(0,0,0,.25)">
                <h2 id="kaf-uninstall-title" style="margin:0 0 6px"><?php echo esc_html__('KAF AI\'ı devre dışı bırakıyorsunuz', 'kaf-wp-connector'); ?></h2>
                <p style="margin:0 0 14px"><?php echo esc_html__('Eklenti silindiğinde KAF AI\'ın sitenizde yaptığı düzenlemeler ne olsun?', 'kaf-wp-connector'); ?></p>
                <?php foreach ($options as $value => $texts) : ?>
                    <label style="display:block;border:1px solid #dcdcde;border-radius:6px;padding:10px 12px;margin-bottom:8px;cursor:pointer">
                        <input type="radio" name="kaf_uninstall_mode" value="<?php echo esc_attr($value); ?>" <?php checked($current, $value); ?>>
                        <strong><?php echo esc_html($texts[0]); ?></strong>
                        <span style="display:block;margin:4px 0 0 24px;color:#50575e"><?php echo esc_html($texts[1]); ?></span>
                    </label>
                <?php endforeach; ?>
                <p style="margin:10px 0 16px;color:#50575e"><?php echo esc_html__('Seçiminiz eklenti silindiğinde uygulanır; yalnız devre dışı bırakmak hiçbir şeyi silmez.', 'kaf-wp-connector'); ?></p>
                <div style="display:flex;gap:8px;justify-content:flex-end">
                    <button type="button" class="button" data-kaf-uninstall="cancel"><?php echo esc_html__('Vazgeç', 'kaf-wp-connector'); ?></button>
                    <button type="button" class="button button-primary" data-kaf-uninstall="confirm"><?php echo esc_html__('Devre dışı bırak', 'kaf-wp-connector'); ?></button>
                </div>
            </div>
        </div>
        <script>
            (function () {
                var row = document.querySelector('tr[data-plugin="<?php echo esc_js($basename); ?>"]');
                var link = row ? row.querySelector('.deactivate a') : null;
                var modal = document.getElementById('kaf-uninstall-modal');
                if (!link || !modal) { return; }
                var close = function () { modal.style.display = 'none'; };
                link.addEventListener('click', function (e) {
                    e.preventDefault();
                    modal.style.display = 'flex';
                });
                modal.addEventListener('click', function (e) {
                    var action = e.target && e.target.getAttribute ? e.target.getAttribute('data-kaf-uninstall') : null;
                    if (e.target === modal || action === 'cancel') { close(); return; }
                    if (action !== 'confirm') { return; }
                    var picked = modal.querySelector('input[name="kaf_uninstall_mode"]:checked');
                    var body = new URLSearchParams();
                    body.append('action', 'kaf_uninstall_choice');
                    body.append('nonce', '<?php echo esc_js(wp_create_nonce('kaf_uninstall_choice')); ?>');
                    body.append('mode', picked ? picked.value : '<?php echo esc_js(self::KEEP); ?>');
                    e.target.disabled = true;
                    fetch(window.ajaxurl, {
                        method: 'POST', credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: body.toString()
                    }).finally(function () { window.location.href = link.href; });
                });
            })();
        </script>
        <?php
    }
}
