<?php

// includes/content/post_operations.php
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Post_Operations {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
    }
    
    // İçerik oluşturma
    public function create_content($request) {
        $params = $request->get_params();
        
        // Eğer featured_image_id varsa, görsel HTML'ini oluşturalım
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
            'post_content' => $image_html . $params['content'], // Görseli içeriğin başına ekledik
            'post_status' => isset($params['status']) ? $params['status'] : 'draft',
            'post_type' => isset($params['post_type']) ? $params['post_type'] : 'post'
        );
        
        // Önce post'u oluşturalım
        $post_id = wp_insert_post($post_data);
        
        if (is_wp_error($post_id)) {
            return new WP_Error(
                'content_creation_failed',
                'İçerik oluşturulamadı',
                array('status' => 500)
            );
        }
        
        // Kategorileri ata
        if (isset($params['categories']) && is_array($params['categories'])) {
            wp_set_post_categories($post_id, $params['categories'], false);
        }

        // Öne çıkan görsel atama kısmı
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

	/**
	 * Bir içeriği URL veya ID kullanarak günceller.
	 * Sadece gönderilen parametreleri (title, content, status) günceller.
	 *
	 * @param WP_REST_Request $request API isteği nesnesi
	 * @return WP_REST_Response|WP_Error Başarılı ise Response, başarısız ise Error nesnesi
	 */
	public function update_content($request) {
	    error_log("KAF_Post_Operations: update_content çağrıldı.");
	    $params = $request->get_params();
	    $post_id = 0;
	
	    // Adım 1: URL veya ID'den post_id'yi bul
	    if (!empty($params['url'])) {
	        error_log("KAF_Post_Operations: URL parametresi ile post ID aranıyor: " . $params['url']);
	        $post_id = url_to_postid($params['url']);
	    } 
	    elseif (!empty($params['id'])) {
	        error_log("KAF_Post_Operations: ID parametresi ile post ID alınıyor: " . $params['id']);
	        $post_id = (int)$params['id'];
	    }
	
	    // Adım 2: Geçerli bir post ID bulunamazsa hata döndür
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
	
	    // Adım 3: Güncellenecek verileri hazırla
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
	    // FAZ 2.9 — META.URL_TOO_LONG: slug (post_name) güncelleme desteği
	    if (isset($params['slug']) && !empty($params['slug'])) {
	        $clean_slug = sanitize_title($params['slug']);
	        if (!empty($clean_slug)) {
	            $post_data['post_name'] = $clean_slug;
	            error_log("KAF_Post_Operations: Post ID " . $post_id . " için yeni slug ayarlandı: " . $clean_slug);
	        }
	    }
	    
        // Yedek anahtarı için varsayılan bir değer ata
		$backup_key = null;
	    
	    // Sadece 'content' parametresi gönderildiyse yedekleme yap
	    if (isset($params['content'])) {
	        // YEDEKLEME MANTIĞI BURADA BAŞLIYOR
	        
	        // 1. Mevcut yedekleri bul ve en eskisini sil (eğer limite ulaşıldıysa)
	        global $wpdb;
	        $backup_limit = 5; // En fazla kaç yedek tutulacağı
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
	
	        // 2. Yeni yedeği oluştur
	        $original_post = get_post($post_id);
	        $backup_key = '_kaf_ai_backup_' . time();
	        update_post_meta($post_id, $backup_key, $original_post->post_content);
	        error_log("KAF_Post_Operations: Orijinal içerik yedeklendi. Post ID: " . $post_id . " - Yedek Anahtarı: " . $backup_key);
	    }
	
	    // Adım 4: Veritabanını güncelle
	    $updated = wp_update_post($post_data, true); // `true` parametresi hata durumunda WP_Error nesnesi döndürmesini sağlar
	    
	    if (is_wp_error($updated)) {
	        error_log("KAF_Post_Operations: wp_update_post hata döndürdü. Post ID: " . $post_id . " - Hata: " . $updated->get_error_message());
	        return new WP_Error(
	            'content_update_failed',
	            'İçerik güncellenirken bir WordPress hatası oluştu.',
	            array('status' => 500)
	        );
	    }
	
	    // Adım 5: Başarılı yanıtı döndür
	    error_log("KAF_Post_Operations: İçerik başarıyla güncellendi. Post ID: " . $post_id);
	    return new WP_REST_Response(array(
	        'success' => true,
	        'post_id' => $post_id,
	        'message' => 'İçerik başarıyla güncellendi.',
	        'backup_key'   => $backup_key // OLUŞTURULAN YEDEK ANAHTARI
	    ), 200);
	}
	
	/**
	 * Bir içeriği yedeğinden geri yükler.
	 * Eğer bir backup_key belirtilirse o yedeği, belirtilmezse en son yedeği yükler.
	 *
	 * @param WP_REST_Request $request API isteği nesnesi
	 * @return WP_REST_Response|WP_Error Başarılı ise Response, başarısız ise Error nesnesi
	 */
	public function restore_content_from_backup($request) {
	    error_log("KAF_Post_Operations: restore_content_from_backup çağrıldı.");
	    $params = $request->get_params();
	    $post_id = (int)$params['post_id'];
	    $specific_backup_key = isset($params['backup_key']) ? $params['backup_key'] : null;
	
	    // Post ID'sinin geçerli olup olmadığını kontrol et
	    if ($post_id <= 0 || !get_post($post_id)) {
	        error_log("KAF_Post_Operations: Geçersiz veya bulunamayan Post ID: " . $post_id);
	        return new WP_Error('invalid_post_id', 'Geçersiz veya bulunamayan bir yazı ID\'si gönderildi.', array('status' => 404));
	    }
	
	    $backup_key = null;
	    $backup_content = null;
	
	    // Adım 1: Yedeği bul (Spesifik veya En Son)
	    if ($specific_backup_key) {
	        // --- EĞER SPESİFİK BİR YEDEK İSTENİRSE ---
	        error_log("KAF_Post_Operations: Spesifik yedek aranıyor. Anahtar: " . $specific_backup_key . ", Post ID: " . $post_id);
	        
	        $content = get_post_meta($post_id, $specific_backup_key, true);
	        if (!empty($content)) {
	            $backup_key = $specific_backup_key;
	            $backup_content = $content;
	        }
	    } else {
	        // --- EĞER SPESİFİK BİR YEDEK İSTENMEZSE (EN SON YEDEĞİ BUL) ---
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
	
	    // Adım 2: Yedek bulunamazsa hata döndür
	    if (empty($backup_key)) {
	        error_log("KAF_Post_Operations: Geri yüklenecek yedek bulunamadı. Post ID: " . $post_id);
	        return new WP_Error('backup_not_found', 'Geri yüklenecek bir yedek bulunamadı.', array('status' => 404));
	    }
	
	    error_log("KAF_Post_Operations: Yedek bulundu. Anahtar: " . $backup_key . ", Post ID: " . $post_id);
	
	    // Adım 3: Geri yüklenecek içeriği hazırla ve güncelle
	    $post_data = array(
	        'ID' => $post_id,
	        'post_content' => $backup_content,
	    );
	    $updated = wp_update_post($post_data, true);
	
	    if (is_wp_error($updated)) {
	        error_log("KAF_Post_Operations: Yedek geri yüklenirken hata. Post ID: " . $post_id . " - Hata: " . $updated->get_error_message());
	        return new WP_Error('restore_failed', 'Yedek geri yüklenirken bir hata oluştu.', array('status' => 500));
	    }
	
	    // Adım 4: Kullanılan yedeği silerek veritabanını temiz tut
	    delete_post_meta($post_id, $backup_key);
	    error_log("KAF_Post_Operations: Kullanılan yedek silindi. Anahtar: " . $backup_key);
	
	    // Adım 5: Başarılı yanıtı döndür
	    error_log("KAF_Post_Operations: İçerik başarıyla yedekten geri yüklendi. Post ID: " . $post_id);
	    return new WP_REST_Response(array(
	        'success' => true,
	        'post_id' => $post_id,
	        'message' => 'İçerik yedekten başarıyla geri yüklendi.'
	    ), 200);
	}
	
	/**
	 * Bir içeriği, sayfa oluşturucu verileriyle birlikte getirir.
	 *
	 * @param WP_REST_Request $request API isteği nesnesi
	 * @return WP_REST_Response|WP_Error Başarılı ise Response, başarısız ise Error nesnesi
	 */
	public function get_content($request) {
	    error_log("KAF_Post_Operations: get_content çağrıldı.");
	    $params = $request->get_params();
	    $post_id = 0;
	
	    // Adım 1: URL veya ID'den post_id'yi bul
	    if (!empty($params['url'])) {
	        error_log("KAF_Post_Operations: URL ile post ID aranıyor: " . $params['url']);
	        $post_id = url_to_postid($params['url']);
	    } 
	    elseif (!empty($params['post_id'])) {
	        error_log("KAF_Post_Operations: ID ile post ID alınıyor: " . $params['post_id']);
	        $post_id = (int)$params['post_id'];
	    }
	
	    // Adım 2: Geçerli bir post ID bulunamazsa hata döndür
	    if ($post_id === 0) {
	        $identifier = isset($params['url']) ? $params['url'] : (isset($params['post_id']) ? $params['post_id'] : 'yok');
	        error_log("KAF_Post_Operations: İçerik getirilemedi. Geçerli post ID bulunamadı. Gönderilen: " . $identifier);
	        return new WP_Error('post_not_found', 'Belirtilen URL veya ID ile eşleşen bir içerik bulunamadı.', array('status' => 404));
	    }
	    
	    // Adım 3: Yazıyı bul ve standart içeriğini al
	    $post = get_post($post_id);
	    if (!$post) {
	        return new WP_Error('post_not_found', 'Belirtilen ID ile eşleşen bir içerik bulunamadı.', array('status' => 404));
	    }
	    $raw_content = $post->post_content;
	    
	    // YENİ: Adım 4: Sayfa oluşturucu verilerini tespit et ve ekle
	    $page_builder = 'standard'; // Varsayılan
	    $builder_data = null;     // Varsayılan
	
	    // Elementor kontrolü
	    if (get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder') {
	        error_log("KAF_Post_Operations: Elementor sayfası tespit edildi. Post ID: " . $post_id);
	        $page_builder = 'elementor';
	        $elementor_json = get_post_meta($post_id, '_elementor_data', true);
	        if (!empty($elementor_json)) {
	            // JSON'ı PHP dizisine çevirerek daha kullanışlı hale getir
	            $builder_data = json_decode($elementor_json, true);
	        }
	    }
	    // Gelecekte buraya Divi, Beaver Builder gibi başka kontroller de eklenebilir.
	
	    error_log("KAF_Post_Operations: İçerik başarıyla bulundu ve getirildi. Post ID: " . $post_id);
	
	    // Adım 5: Tüm verileri içeren başarılı yanıtı döndür
	    return new WP_REST_Response(array(
	        'success'       => true,
	        'post_id'       => $post_id,
	        'content'       => $raw_content,  // Standart içerik (shortcode'lar veya metin)
	        'page_builder'  => $page_builder, // Hangi oluşturucu kullanılıyor ('standard', 'elementor' vb.)
	        'builder_data'  => $builder_data  // Özel oluşturucu verisi (Elementor için JSON)
	    ), 200);
	}
    
    // Yayın durumu değiştirme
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