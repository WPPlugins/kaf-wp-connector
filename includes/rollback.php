<?php
// wp-plugins/kaf-wp-connector/includes/rollback.php
// KAF Connector — Mutation Rollback handler.
// Admin tarafından "Geri Al" butonuna tıklandığında: history'den before değerini bul,
// ilgili post_meta/post field'ı eski değere geri yaz, history entry'sini rolled_back işaretle.
//
// NOT: Bu rollback yalnız WP tarafında local mutation'ı geri alır. Backend SeoMutation
// aynen kalır → bir sonraki KAF crawl'ında tekrar deploy edebilir. Tam entegrasyon için
// kullanıcıya KAF Panel'de de mutation'ı devre dışı bırakması gerektiğini hint olarak göster.

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Rollback {
    private $main;

    public function __construct($main) {
        $this->main = $main;
        add_action('wp_ajax_kaf_rollback_mutation', array($this, 'handle'));
    }

    public function handle() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Yetkiniz yok.');
        }

        $post_id  = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        $batch_id = isset($_POST['batch_id']) ? sanitize_text_field(wp_unslash($_POST['batch_id'])) : '';
        $idx      = isset($_POST['mutation_index']) ? (int) $_POST['mutation_index'] : -1;

        if ($post_id <= 0 || empty($batch_id) || $idx < 0) {
            wp_send_json_error('Geçersiz parametreler.');
        }

        $raw  = get_option('kaf_mutation_history', '');
        $hist = !empty($raw) ? (json_decode($raw, true) ?: array()) : array();
        if (!is_array($hist)) {
            wp_send_json_error('History okunamadı.');
        }

        $batch_idx = -1;
        foreach ($hist as $bi => $batch) {
            if (isset($batch['batchId']) && $batch['batchId'] === $batch_id) {
                $batch_idx = $bi;
                break;
            }
        }
        if ($batch_idx < 0) wp_send_json_error('Batch bulunamadı.');

        $page_idx = -1;
        $pages = isset($hist[$batch_idx]['pages']) && is_array($hist[$batch_idx]['pages']) ? $hist[$batch_idx]['pages'] : array();
        foreach ($pages as $pi => $page) {
            if ((int) ($page['post_id'] ?? 0) === $post_id) {
                $page_idx = $pi;
                break;
            }
        }
        if ($page_idx < 0) wp_send_json_error('Sayfa bulunamadı.');

        $muts = isset($hist[$batch_idx]['pages'][$page_idx]['mutations']) ? $hist[$batch_idx]['pages'][$page_idx]['mutations'] : array();
        if (!is_array($muts) || !isset($muts[$idx])) {
            wp_send_json_error('Mutation bulunamadı.');
        }
        $mut = $muts[$idx];
        if (!empty($mut['rolled_back'])) {
            wp_send_json_error('Bu mutation zaten geri alınmış.');
        }

        $applied = $this->apply_rollback($post_id, $mut['category'] ?? '', $mut['before'] ?? null);
        if (!$applied['ok']) {
            wp_send_json_error($applied['error']);
        }

        // History'de mutation'ı işaretle
        $hist[$batch_idx]['pages'][$page_idx]['mutations'][$idx]['rolled_back']    = true;
        $hist[$batch_idx]['pages'][$page_idx]['mutations'][$idx]['rolled_back_at'] = gmdate('c');
        update_option('kaf_mutation_history', wp_json_encode($hist), false);

        // Cache invalidation — Phase 6 ile transient eklenecek
        delete_transient('kaf_history_aggregate');

        wp_send_json_success(array(
            'rolled_back_at' => $hist[$batch_idx]['pages'][$page_idx]['mutations'][$idx]['rolled_back_at'],
            'message'        => 'Geri alındı. Önceki değer geri yüklendi.',
        ));
    }

    private function apply_rollback($post_id, $category, $before) {
        // Post-meta tabanlı kategoriler
        $meta_map = array(
            'titles'           => '_kaf_seo_title',
            'descriptions'     => '_kaf_seo_description',
            'og_titles'        => '_kaf_og_title',
            'og_descriptions'  => '_kaf_og_description',
            'canonicals'       => '_kaf_canonical',
            'meta_robots'      => '_kaf_meta_robots',
            'headings'         => '_kaf_headings_override',
            'schemas'          => '_kaf_schema_jsonld',
            'image_alts'       => '_wp_attachment_image_alt',
        );

        // SEO plugin mirror'ları (apply-batch yazıyorsa rollback'de de geri al)
        $mirror_map = array(
            'titles' => array('_yoast_wpseo_title', 'rank_math_title', '_aioseo_title'),
            'descriptions' => array('_yoast_wpseo_metadesc', 'rank_math_description', '_aioseo_description'),
        );

        if (isset($meta_map[$category])) {
            $key = $meta_map[$category];
            $this->write_or_clear_meta($post_id, $key, $before);
            if (isset($mirror_map[$category])) {
                foreach ($mirror_map[$category] as $mirror_key) {
                    $this->write_or_clear_meta($post_id, $mirror_key, $before);
                }
            }
            return array('ok' => true);
        }

        if ($category === 'post_slug') {
            $r = wp_update_post(array('ID' => $post_id, 'post_name' => $before !== null ? (string) $before : ''), true);
            if (is_wp_error($r)) return array('ok' => false, 'error' => $r->get_error_message());
            return array('ok' => true);
        }

        if ($category === 'content_body') {
            $r = wp_update_post(array('ID' => $post_id, 'post_content' => $before !== null ? (string) $before : ''), true);
            if (is_wp_error($r)) return array('ok' => false, 'error' => $r->get_error_message());
            return array('ok' => true);
        }

        return array('ok' => false, 'error' => 'Bu kategori için rollback desteklenmiyor (' . $category . ').');
    }

    private function write_or_clear_meta($post_id, $key, $value) {
        if ($value === null || $value === '') {
            delete_post_meta($post_id, $key);
        } else {
            update_post_meta($post_id, $key, $value);
        }
    }
}
