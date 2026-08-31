<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Post_Operations {
    private $main;

    public function __construct($main) {
        $this->main = $main;
    }

    public function create_content($request) {
        $params = $request->get_params();

        $image_html = '';
        if (isset($params['featured_image_id']) && !empty($params['featured_image_id'])) {
            $image_url = wp_get_attachment_url($params['featured_image_id']);
            $image_alt = get_post_meta($params['featured_image_id'], '_wp_attachment_image_alt', true);
            if ($image_url) {
                $image_html = sprintf(
                    '<figure class="wp-block-image size-large"><img src="%s" alt="%s" class="wp-image-%d"/></figure>',
                    esc_url($image_url),
                    esc_attr($image_alt ? $image_alt : $params['title']),
                    $params['featured_image_id']
                );
            }
        }

        $post_data = array(
            'post_title' => $params['title'],
            'post_content' => $image_html . $params['content'],
            'post_status' => isset($params['status']) ? $params['status'] : 'draft',
            'post_type' => isset($params['post_type']) ? $params['post_type'] : 'post'
        );

        $post_id = wp_insert_post($post_data);

        if (is_wp_error($post_id)) {
            return new WP_Error(
                'content_creation_failed',
                'İçerik oluşturulamadı',
                array('status' => 500)
            );
        }

        if (isset($params['categories']) && is_array($params['categories'])) {
            wp_set_post_categories($post_id, $params['categories'], false);
        }

        if (isset($params['featured_image_id']) && !empty($params['featured_image_id'])) {
            $attachment = get_post($params['featured_image_id']);
            if ($attachment && $attachment->post_type === 'attachment') {
                $result = set_post_thumbnail($post_id, $params['featured_image_id']);
            }
        }

        return new WP_REST_Response(array(
            'success' => true,
            'post_id' => $post_id,
            'message' => 'İçerik başarıyla oluşturuldu',
            'featured_image_set' => isset($params['featured_image_id']) ? true : false,
            'categories_set' => isset($params['categories']) ? $params['categories'] : []
        ), 201);
    }

	public function update_content($request) {
	    error_log("KAF_Post_Operations: update_content çağrıldı.");
	    $params = $request->get_params();
	    $post_id = 0;

	    if (!empty($params['url'])) {
	        error_log("KAF_Post_Operations: URL parametresi ile post ID aranıyor: " . $params['url']);
	        $post_id = KAF_Content::resolve_post_id_for_url($params['url']);
	    }
	    elseif (!empty($params['id'])) {
	        error_log("KAF_Post_Operations: ID parametresi ile post ID alınıyor: " . $params['id']);
	        $post_id = (int)$params['id'];
	    }

	    if ($post_id === 0) {
	        $identifier = isset($params['url']) ? $params['url'] : (isset($params['id']) ? $params['id'] : 'yok');
	        error_log("KAF_Post_Operations: Geçerli bir post ID bulunamadı. Gönderilen URL/ID: " . $identifier);

	        return new WP_Error(
	            'post_not_found',
	            'Belirtilen URL veya ID ile eşleşen bir içerik bulunamadı.',
	            array('status' => 404)
	        );
	    }

	    error_log("KAF_Post_Operations: İçerik güncellenecek. Post ID: " . $post_id);

	    // wp-plugin.md#R25.1
	    $repair_builder = !empty($params['repair_builder_body']);

	    // wp-plugin.md#R29.2
	    if (isset($params['content']) && !$repair_builder) {
	        $kind = KAF_Content::post_builder_kind($post_id);
	        if ($kind !== '' && KAF_BuilderBody::supports($kind)) {
	            $res = KAF_BuilderBody::write($post_id, $kind, (string) $params['content']);
	            if (!empty($res['ok'])) {
	                return new WP_REST_Response(array(
	                    'success'   => true,
	                    'post_id'   => $post_id,
	                    'target'    => 'builder',
	                    'widget_id' => $res['widget_id'],
	                ), 200);
	            }
	            if (!$repair_builder) {
	                return new WP_Error(
	                    KAF_Content::BUILDER_RENDERED,
	                    'Bu içerik bir sayfa oluşturucu ile kurulmuş; gövdesi dışarıdan değiştirilmez.',
	                    array('status' => 409)
	                );
	            }
	        }
	    }

	    // wp-plugin.md#R25
	    if (isset($params['content']) && !$repair_builder && KAF_Content::post_is_builder_rendered($post_id)) {
	        return new WP_Error(
	            KAF_Content::BUILDER_RENDERED,
	            'Bu içerik bir sayfa oluşturucu ile kurulmuş; gövdesi dışarıdan değiştirilmez.',
	            array('status' => 409)
	        );
	    }

	    // wp-plugin.md#R26
	    if (isset($params['content'])) {
	        $mevcut = get_post($post_id);
	        if ($mevcut) KAF_Content::capture_pristine($post_id, 'content_body', (string) $mevcut->post_content);
	    }

	    $post_data = array('ID' => $post_id);

	    if (isset($params['title'])) {
	        $post_data['post_title'] = $params['title'];
	        error_log("KAF_Post_Operations: Post ID " . $post_id . " için yeni başlık ayarlandı.");
	    }
	    if (isset($params['content'])) {
	        $post_data['post_content'] = $params['content'];
	        error_log("KAF_Post_Operations: Post ID " . $post_id . " için yeni içerik ayarlandı.");
	    }
	    if (isset($params['status'])) {
	        $post_data['post_status'] = $params['status'];
	        error_log("KAF_Post_Operations: Post ID " . $post_id . " için yeni durum ayarlandı: " . $params['status']);
	    }

	    if (isset($params['slug']) && !empty($params['slug'])) {
	        $clean_slug = sanitize_title($params['slug']);
	        if (!empty($clean_slug)) {
	            $post_data['post_name'] = $clean_slug;
	            error_log("KAF_Post_Operations: Post ID " . $post_id . " için yeni slug ayarlandı: " . $clean_slug);
	        }
	    }

		$backup_key = null;

	    if (isset($params['content'])) {

	        global $wpdb;
	        $backup_limit = 5;
	        $meta_key_pattern = '_kaf_ai_backup_%';

	        $existing_backups = $wpdb->get_col($wpdb->prepare(
	            "SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key ASC",
	            $post_id,
	            $meta_key_pattern
	        ));

	        if (count($existing_backups) >= $backup_limit) {
	            $oldest_backup_key = $existing_backups[0];
	            delete_post_meta($post_id, $oldest_backup_key);
	            error_log("KAF_Post_Operations: Yedek limiti aşıldı. En eski yedek silindi: " . $oldest_backup_key);
	        }

	        $original_post = get_post($post_id);
	        // wp-plugin.md#R26
	        $backup_key = self::next_backup_key($post_id);
	        update_post_meta($post_id, $backup_key, $original_post->post_content);
	        error_log("KAF_Post_Operations: Orijinal içerik yedeklendi. Post ID: " . $post_id . " - Yedek Anahtarı: " . $backup_key);
	    }

	    if (isset($params['categories']) && is_array($params['categories'])) {
	        $valid_cats = array();
	        foreach ($params['categories'] as $cid) {
	            $cid = (int) $cid;
	            if ($cid > 0 && term_exists($cid, 'category')) {
	                $valid_cats[] = $cid;
	            }
	        }
	        if (!empty($valid_cats)) {
	            wp_set_post_categories($post_id, $valid_cats, false);
	            error_log("KAF_Post_Operations: Post ID " . $post_id . " kategorileri guncellendi.");
	        }
	    }

	    $updated = wp_update_post($post_data, true);

	    if (is_wp_error($updated)) {
	        error_log("KAF_Post_Operations: wp_update_post hata döndürdü. Post ID: " . $post_id . " - Hata: " . $updated->get_error_message());
	        return new WP_Error(
	            'content_update_failed',
	            'İçerik güncellenirken bir WordPress hatası oluştu.',
	            array('status' => 500)
	        );
	    }

	    error_log("KAF_Post_Operations: İçerik başarıyla güncellendi. Post ID: " . $post_id);
	    return new WP_REST_Response(array(
	        'success' => true,
	        'post_id' => $post_id,
	        'message' => 'İçerik başarıyla güncellendi.',
	        'backup_key'   => $backup_key
	    ), 200);
	}

	public function restore_content_from_backup($request) {
	    error_log("KAF_Post_Operations: restore_content_from_backup çağrıldı.");
	    $params = $request->get_params();
	    $post_id = (int)$params['post_id'];
	    $specific_backup_key = isset($params['backup_key']) ? $params['backup_key'] : null;

	    if ($post_id <= 0 || !get_post($post_id)) {
	        error_log("KAF_Post_Operations: Geçersiz veya bulunamayan Post ID: " . $post_id);
	        return new WP_Error('invalid_post_id', 'Geçersiz veya bulunamayan bir yazı ID\'si gönderildi.', array('status' => 404));
	    }

	    $backup_key = null;
	    $backup_content = null;

	    if ($specific_backup_key) {

	        error_log("KAF_Post_Operations: Spesifik yedek aranıyor. Anahtar: " . $specific_backup_key . ", Post ID: " . $post_id);

	        $content = get_post_meta($post_id, $specific_backup_key, true);
	        if (!empty($content)) {
	            $backup_key = $specific_backup_key;
	            $backup_content = $content;
	        }
	    } else {

	        error_log("KAF_Post_Operations: En son yedek aranıyor. Post ID: " . $post_id);
	        global $wpdb;
	        $meta_key_pattern = '_kaf_ai_backup_%';

	        $latest_backup = $wpdb->get_row($wpdb->prepare(
	            "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key DESC LIMIT 1",
	            $post_id,
	            $meta_key_pattern
	        ));

	        if (!empty($latest_backup)) {
	            $backup_key = $latest_backup->meta_key;
	            $backup_content = $latest_backup->meta_value;
	        }
	    }

	    if (empty($backup_key)) {
	        error_log("KAF_Post_Operations: Geri yüklenecek yedek bulunamadı. Post ID: " . $post_id);
	        return new WP_Error('backup_not_found', 'Geri yüklenecek bir yedek bulunamadı.', array('status' => 404));
	    }

	    error_log("KAF_Post_Operations: Yedek bulundu. Anahtar: " . $backup_key . ", Post ID: " . $post_id);

	    $post_data = array(
	        'ID' => $post_id,
	        'post_content' => $backup_content,
	    );
	    $updated = wp_update_post($post_data, true);

	    if (is_wp_error($updated)) {
	        error_log("KAF_Post_Operations: Yedek geri yüklenirken hata. Post ID: " . $post_id . " - Hata: " . $updated->get_error_message());
	        return new WP_Error('restore_failed', 'Yedek geri yüklenirken bir hata oluştu.', array('status' => 500));
	    }

	    delete_post_meta($post_id, $backup_key);
	    error_log("KAF_Post_Operations: Kullanılan yedek silindi. Anahtar: " . $backup_key);

	    error_log("KAF_Post_Operations: İçerik başarıyla yedekten geri yüklendi. Post ID: " . $post_id);
	    return new WP_REST_Response(array(
	        'success' => true,
	        'post_id' => $post_id,
	        'message' => 'İçerik yedekten başarıyla geri yüklendi.'
	    ), 200);
	}

	// wp-plugin.md#R26
	private static function next_backup_key($post_id) {
		list($usec, $sec) = explode(' ', microtime());
		$taban = sprintf('%010d%06d', (int) $sec, (int) round(((float) $usec) * 1000000));
		for ($i = 0; $i < 100; $i++) {
			$key = '_kaf_ai_backup_' . $taban . sprintf('%02d', $i);
			if (!metadata_exists('post', $post_id, $key)) return $key;
		}
		return '_kaf_ai_backup_' . $taban . '99';
	}

	// wp-plugin.md#R32
	public function get_content_status($request) {
	    $post_id = (int) $request->get_param('post_id');
	    if ($post_id <= 0) {
	        return new WP_Error('invalid_post_id', 'Geçersiz yazı kimliği.', array('status' => 400));
	    }

	    $post = get_post($post_id);
	    if (!$post || $post->post_type === 'revision') {
	        return new WP_REST_Response(array(
	            'success' => true,
	            'post_id' => $post_id,
	            'exists'  => false,
	            'status'  => null,
	        ), 200);
	    }

	    $gmt = get_post_time('Y-m-d\\TH:i:s', true, $post);

	    return new WP_REST_Response(array(
	        'success'   => true,
	        'post_id'   => $post_id,
	        'exists'    => true,
	        'status'    => $post->post_status,
	        'post_type' => $post->post_type,
	        'slug'      => $post->post_name,
	        'date_gmt'  => $gmt ? $gmt : null,
	        'permalink' => get_permalink($post_id) ?: null,
	    ), 200);
	}

	public function get_content($request) {
	    error_log("KAF_Post_Operations: get_content çağrıldı.");
	    $params = $request->get_params();
	    $post_id = 0;

	    if (!empty($params['url'])) {
	        error_log("KAF_Post_Operations: URL ile post ID aranıyor: " . $params['url']);
	        $post_id = KAF_Content::resolve_post_id_for_url($params['url']);
	    }
	    elseif (!empty($params['post_id'])) {
	        error_log("KAF_Post_Operations: ID ile post ID alınıyor: " . $params['post_id']);
	        $post_id = (int)$params['post_id'];
	    }

	    if ($post_id === 0) {
	        $identifier = isset($params['url']) ? $params['url'] : (isset($params['post_id']) ? $params['post_id'] : 'yok');
	        error_log("KAF_Post_Operations: İçerik getirilemedi. Geçerli post ID bulunamadı. Gönderilen: " . $identifier);
	        return new WP_Error('post_not_found', 'Belirtilen URL veya ID ile eşleşen bir içerik bulunamadı.', array('status' => 404));
	    }

	    $post = get_post($post_id);
	    if (!$post) {
	        return new WP_Error('post_not_found', 'Belirtilen ID ile eşleşen bir içerik bulunamadı.', array('status' => 404));
	    }
	    $raw_content = $post->post_content;

	    $page_builder = 'standard';
	    $builder_data = null;

	    // wp-plugin.md#R25
	    if (KAF_Content::post_builder_kind($post_id) === 'elementor') {
	        error_log("KAF_Post_Operations: Elementor sayfası tespit edildi. Post ID: " . $post_id);
	        $page_builder = 'elementor';
	        $elementor_json = get_post_meta($post_id, '_elementor_data', true);
	        if (!empty($elementor_json)) {

	            $builder_data = json_decode($elementor_json, true);
	        }
	    }

	    error_log("KAF_Post_Operations: İçerik başarıyla bulundu ve getirildi. Post ID: " . $post_id);

	    $categories = array();
	    foreach (wp_get_post_categories($post_id) as $cid) {
	        $term = get_term($cid, 'category');
	        if ($term && !is_wp_error($term)) {
	            $categories[] = array('id' => (int) $term->term_id, 'name' => $term->name);
	        }
	    }

	    return new WP_REST_Response(array(
	        'success'          => true,
	        'post_id'          => $post_id,
	        'content'          => $raw_content,
	        'page_builder'     => $page_builder,
	        // wp-plugin.md#R25
	        'builder_rendered' => KAF_Content::post_is_builder_rendered($post_id),
	        // wp-plugin.md#R29
	        'builder_body'     => KAF_BuilderBody::read_body($post_id, KAF_Content::post_builder_kind($post_id)),
	        'builder_data'     => $builder_data,
	        'categories'       => $categories
	    ), 200);
	}

    // wp-plugin.md#R30
    public function list_backups($request) {
        $params = $request->get_params();
        $post_id = 0;
        if (!empty($params['url'])) {
            $post_id = KAF_Content::resolve_post_id_for_url($params['url']);
        } elseif (!empty($params['id'])) {
            $post_id = (int) $params['id'];
        }
        if ($post_id <= 0) {
            return new WP_Error(
                'post_not_found',
                'Belirtilen URL veya ID ile eşleşen bir içerik bulunamadı.',
                array('status' => 404)
            );
        }

        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key ASC",
            $post_id,
            '_kaf_ai_backup_%'
        ));

        $backups = array();
        foreach ((array) $rows as $r) {
            $backups[] = array(
                'key'     => $r->meta_key,
                'content' => $r->meta_value,
            );
        }

        return new WP_REST_Response(array(
            'success'  => true,
            'post_id'  => $post_id,
            'backups'  => $backups,
        ), 200);
    }

    public function change_status($request) {
        $params = $request->get_params();

        $post = get_post($params['id']);
        if (!$post) {
            return new WP_Error(
                'post_not_found',
                'İçerik bulunamadı',
                array('status' => 404)
            );
        }

        $updated = wp_update_post(array(
            'ID' => $params['id'],
            'post_status' => $params['status']
        ));

        if (is_wp_error($updated)) {
            return new WP_Error(
                'status_update_failed',
                'Durum güncellenemedi',
                array('status' => 500)
            );
        }

        return new WP_REST_Response(array(
            'success' => true,
            'post_id' => $params['id'],
            'message' => 'Yayın durumu başarıyla güncellendi'
        ), 200);
    }
}
