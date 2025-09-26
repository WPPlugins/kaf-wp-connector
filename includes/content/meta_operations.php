<?php
// includes/content/meta_operations.php
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Meta_Operations {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
    }
    
    // Başlık güncelleme fonksiyonu
    public function update_title($request) {
        $params = $request->get_params();
        $url = isset($params['url']) ? sanitize_text_field($params['url']) : '';
        $new_title = isset($params['new_title']) ? sanitize_text_field($params['new_title']) : '';
        
        if (empty($url) || empty($new_title)) {
            return new WP_Error('missing_params', 'URL ve yeni başlık gereklidir', array('status' => 400));
        }
        
        // URL'yi normalize et (sonunda slash olsun veya olmasın tutarlı olması için)
        $url = trailingslashit($url);
        
        // URL'den post ID'sini bul
        $post_id = url_to_postid($url);
        
        // Anasayfa kontrolü - daha esnek karşılaştırma
        $home_url = home_url();
        $home_url_with_slash = trailingslashit($home_url);
        $home_url_without_slash = untrailingslashit($home_url);
        $url_with_slash = trailingslashit($url);
        $url_without_slash = untrailingslashit($url);
        
        // Hata ayıklama
        error_log("Gelen URL: " . $url);
        error_log("Home URL: " . $home_url);
        error_log("URL to PostID sonucu: " . $post_id);
        
        // Daha esnek anasayfa kontrolü
        if (!$post_id && (
            $url_with_slash === $home_url_with_slash || 
            $url_without_slash === $home_url_without_slash ||
            $url_with_slash === $home_url_without_slash . '/' ||
            $url_without_slash === rtrim($home_url_with_slash, '/')
        )) {
            // WordPress'in okuma ayarlarını kontrol et
            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');
            error_log("Anasayfa kontrolü: show_on_front=" . $show_on_front . ", page_on_front=" . $page_on_front);
            
            if ($show_on_front === 'page' && $page_on_front > 0) {
                // Statik bir sayfa anasayfa olarak ayarlanmış
                $post_id = $page_on_front;
                error_log("Anasayfa statik sayfa, post_id=" . $post_id);
            } else {
                // En son yazılar anasayfa olarak ayarlanmış, site başlığını güncelle
                update_option('blogname', $new_title);
                
                // SEO eklentileri için site başlığını güncelle
                if (defined('WPSEO_VERSION')) {
                    update_option('wpseo_titles', array_merge(
                        (array) get_option('wpseo_titles'),
                        array('title-home-wpseo' => $new_title)
                    ));
                }
                
                return array(
                    'success' => true,
                    'message' => 'Site başlığı başarıyla güncellendi',
                    'post_id' => 0,
                    'post_title' => get_bloginfo('name'),
                    'new_meta_title' => $new_title,
                    'seo_plugins_updated' => array('WordPress Site Title')
                );
            }
        }
        
        if (!$post_id) {
            // URL tam eşleşmiyorsa, path'i kontrol et
            $parsed_url = parse_url($url);
            $path = isset($parsed_url['path']) ? $parsed_url['path'] : '';
            
            if (!empty($path)) {
                global $wpdb;
                $sql = $wpdb->prepare(
                    "SELECT ID FROM $wpdb->posts WHERE post_status = 'publish' AND (post_name = %s OR post_name = %s)",
                    trim($path, '/'),
                    basename($path)
                );
                $post_id = $wpdb->get_var($sql);
            }
        }
        
        if (!$post_id) {
            return new WP_Error('post_not_found', 'Bu URL ile eşleşen bir içerik bulunamadı', array('status' => 404));
        }
        
        // Mevcut başlığı al
        $current_title = get_the_title($post_id);
        $updated = false;
        $seo_plugins_updated = array();
        
        error_log("Post ID: " . $post_id . " için meta başlık güncelleme başlıyor");
        
        // 1. Yoast SEO için
        if (defined('WPSEO_VERSION')) {
            error_log("Yoast SEO bulundu");
            update_post_meta($post_id, '_yoast_wpseo_title', $new_title);
            error_log("Yoast SEO update result: " . var_export($result, true));
            $seo_plugins_updated[] = 'Yoast SEO';
            $updated = true;
        }
        
        // 2. Rank Math SEO için
        if (class_exists('RankMath')) {
            error_log("Rank Math bulundu");
            update_post_meta($post_id, 'rank_math_title', $new_title);
            $seo_plugins_updated[] = 'Rank Math';
            $updated = true;
        }
        
        // 3. All in One SEO Pack için
        if (class_exists('AIOSEO\Plugin\Common\Main')) {
            error_log("AIOSEO bulundu");
            update_post_meta($post_id, '_aioseop_title', $new_title);
            update_post_meta($post_id, '_aioseo_title', $new_title);
            $seo_plugins_updated[] = 'All in One SEO';
            $updated = true;
        }
        
        // 4. SEOPress için
        if (defined('SEOPRESS_VERSION')) {
            error_log("SEOPRESS_VERSION bulundu");
            update_post_meta($post_id, '_seopress_titles_title', $new_title);
            $seo_plugins_updated[] = 'SEOPress';
            $updated = true;
        }
        
        // 5. The SEO Framework için
        if (class_exists('The_SEO_Framework')) {
            error_log("The_SEO_Framework bulundu");
            update_post_meta($post_id, '_genesis_title', $new_title);
            update_post_meta($post_id, '_tsf_title', $new_title);
            $seo_plugins_updated[] = 'The SEO Framework';
            $updated = true;
        }
        
        // 6. SEO Ultimate için
        if (defined('SU_PLUGIN_NAME')) {
            error_log("SU_PLUGIN_NAME bulundu");
            update_post_meta($post_id, '_su_title', $new_title);
            $seo_plugins_updated[] = 'SEO Ultimate';
            $updated = true;
        }
        
        // 7. Hiçbir SEO eklentisi bulunamadıysa, WordPress'in kendi meta title'ını güncelle
        if (!$updated) {
            error_log("SEO eklentisi bulunamadı, WordPress ve tema meta alanları güncelleniyor");
            
            // WordPress'in kendi meta title'ı için
            $result1 = update_post_meta($post_id, '_wp_title', $new_title);
            error_log("_wp_title güncelleme sonucu: " . var_export($result1, true));
            
            // Tema özel alanları için yaygın kullanılan meta title alanları
            $result2 = update_post_meta($post_id, '_meta_title', $new_title);
            error_log("_meta_title güncelleme sonucu: " . var_export($result2, true));
            
            $result3 = update_post_meta($post_id, 'meta_title', $new_title);
            error_log("meta_title güncelleme sonucu: " . var_export($result3, true));
            
            $result4 = update_post_meta($post_id, '_title', $new_title);
            error_log("_title güncelleme sonucu: " . var_export($result4, true));
            
            $result5 = update_post_meta($post_id, 'seo_title', $new_title);
            error_log("seo_title güncelleme sonucu: " . var_export($result5, true));
            
            // En az bir meta alan başarıyla güncellendiyse
            if ($result1 !== false || $result2 !== false || $result3 !== false || $result4 !== false || $result5 !== false) {
                $seo_plugins_updated[] = 'WordPress Meta';
                $updated = true;
                error_log("En az bir WordPress meta alanı başarıyla güncellendi");
            } else {
                error_log("Hiçbir WordPress meta alanı güncellenemedi");
            }
        }
        
        // Hiçbir meta alan güncellenemezse, doğrudan post_title'ı güncelle
        if (!$updated) {
            // Post başlığını doğrudan güncelle
            $post_data = array(
                'ID' => $post_id,
                'post_title' => $new_title
            );
            $result = wp_update_post($post_data);
            
            error_log("wp_update_post sonucu: " . var_export($result, true));
            
            if ($result) {
                $seo_plugins_updated[] = 'Doğrudan WordPress Post Title';
                $updated = true;
                error_log("Doğrudan WordPress post_title başarıyla güncellendi: " . $new_title);
            } else {
                error_log("Doğrudan WordPress post_title güncellenemedi");
            }
        }
        
        // Güncelleme başarılı mı kontrol et
        if (!$updated) {
            error_log("Hiçbir meta alan güncellenemedi");
            return new WP_Error('update_failed', 'Meta başlık güncellenemedi', array('status' => 500));
        }
        
        return array(
            'success' => true,
            'message' => 'Meta başlık başarıyla güncellendi',
            'post_id' => $post_id,
            'post_title' => $current_title,
            'new_meta_title' => $new_title,
            'seo_plugins_updated' => $seo_plugins_updated
        );
    }
    
	// Açıklama güncelleme fonksiyonu
	public function update_description($request) {
	    $params = $request->get_params();
	    $url = isset($params['url']) ? sanitize_text_field($params['url']) : '';
	    $new_description = isset($params['new_description']) ? sanitize_text_field($params['new_description']) : '';
	    
	    if (empty($url) || empty($new_description)) {
	        return new WP_Error('missing_params', 'URL ve yeni açıklama gereklidir', array('status' => 400));
	    }
	    
	    // URL'yi normalize et (sonunda slash olsun veya olmasın tutarlı olması için)
	    $url = trailingslashit($url);
	    
	    // URL'den post ID'sini bul
	    $post_id = url_to_postid($url);
	    
	    // Anasayfa kontrolü - daha esnek karşılaştırma
	    $home_url = home_url();
	    $home_url_with_slash = trailingslashit($home_url);
	    $home_url_without_slash = untrailingslashit($home_url);
	    $url_with_slash = trailingslashit($url);
	    $url_without_slash = untrailingslashit($url);
	    
	    // Hata ayıklama
	    error_log("Gelen URL: " . $url);
	    error_log("Home URL: " . $home_url);
	    error_log("URL to PostID sonucu: " . $post_id);
	    
	    // Daha esnek anasayfa kontrolü
	    if (!$post_id && (
	        $url_with_slash === $home_url_with_slash || 
	        $url_without_slash === $home_url_without_slash ||
	        $url_with_slash === $home_url_without_slash . '/' ||
	        $url_without_slash === rtrim($home_url_with_slash, '/')
	    )) {
	        // WordPress'in okuma ayarlarını kontrol et
	        $show_on_front = get_option('show_on_front');
	        $page_on_front = get_option('page_on_front');
	        error_log("Anasayfa kontrolü: show_on_front=" . $show_on_front . ", page_on_front=" . $page_on_front);
	        
	        if ($show_on_front === 'page' && $page_on_front > 0) {
	            // Statik bir sayfa anasayfa olarak ayarlanmış
	            $post_id = $page_on_front;
	            error_log("Anasayfa statik sayfa, post_id=" . $post_id);
	        } else {
	            // En son yazılar anasayfa olarak ayarlanmış, site açıklamasını güncelle
	            update_option('blogdescription', $new_description);
	            
	            // SEO eklentileri için site açıklamasını güncelle
	            if (defined('WPSEO_VERSION')) {
	                update_option('wpseo_titles', array_merge(
	                    (array) get_option('wpseo_titles'),
	                    array('metadesc-home-wpseo' => $new_description)
	                ));
	            }
	            
	            return array(
	                'success' => true,
	                'message' => 'Site açıklaması başarıyla güncellendi',
	                'post_id' => 0,
	                'post_description' => get_bloginfo('description'),
	                'new_meta_description' => $new_description,
	                'seo_plugins_updated' => array('WordPress Site Description')
	            );
	        }
	    }
	    
	    if (!$post_id) {
	        // URL tam eşleşmiyorsa, path'i kontrol et
	        $parsed_url = parse_url($url);
	        $path = isset($parsed_url['path']) ? $parsed_url['path'] : '';
	        
	        if (!empty($path)) {
	            global $wpdb;
	            $sql = $wpdb->prepare(
	                "SELECT ID FROM $wpdb->posts WHERE post_status = 'publish' AND (post_name = %s OR post_name = %s)",
	                trim($path, '/'),
	                basename($path)
	            );
	            $post_id = $wpdb->get_var($sql);
	        }
	    }
	    
	    if (!$post_id) {
	        return new WP_Error('post_not_found', 'Bu URL ile eşleşen bir içerik bulunamadı', array('status' => 404));
	    }
	    
	    // Mevcut açıklamayı al (varsa)
	    $current_description = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
	    if (empty($current_description)) {
	        $current_description = get_post_meta($post_id, 'rank_math_description', true);
	    }
	    if (empty($current_description)) {
	        $current_description = get_post_meta($post_id, '_aioseop_description', true);
	    }
	    if (empty($current_description)) {
	        $current_description = get_post_meta($post_id, '_seopress_titles_desc', true);
	    }
	    if (empty($current_description)) {
	        $current_description = get_post_meta($post_id, '_meta_description', true);
	    }
	    if (empty($current_description)) {
	        $current_description = get_post_meta($post_id, 'meta_description', true);
	    }
	    if (empty($current_description)) {
	        $current_description = get_the_excerpt($post_id);
	    }
	    
	    $updated = false;
	    $seo_plugins_updated = array();
	    
	    error_log("Post ID: " . $post_id . " için meta açıklama güncelleme başlıyor");
	    
	    // 1. Yoast SEO için
	    if (defined('WPSEO_VERSION')) {
	        error_log("Yoast SEO bulundu");
	        $result = update_post_meta($post_id, '_yoast_wpseo_metadesc', $new_description);
	        error_log("Yoast SEO update result: " . var_export($result, true));
	        $seo_plugins_updated[] = 'Yoast SEO';
	        $updated = true;
	    }
	    
	    // 2. Rank Math SEO için
	    if (class_exists('RankMath')) {
	        error_log("Rank Math bulundu");
	        $result = update_post_meta($post_id, 'rank_math_description', $new_description);
	        error_log("Rank Math update result: " . var_export($result, true));
	        $seo_plugins_updated[] = 'Rank Math';
	        $updated = true;
	    }
	    
	    // 3. All in One SEO Pack için
	    if (class_exists('AIOSEO\Plugin\Common\Main')) {
	        error_log("AIOSEO bulundu");
	        $result1 = update_post_meta($post_id, '_aioseop_description', $new_description);
	        $result2 = update_post_meta($post_id, '_aioseo_description', $new_description);
	        error_log("AIOSEO update result: " . var_export($result1, true) . ", " . var_export($result2, true));
	        $seo_plugins_updated[] = 'All in One SEO';
	        $updated = true;
	    }
	    
	    // 4. SEOPress için
	    if (defined('SEOPRESS_VERSION')) {
	        error_log("SEOPRESS_VERSION bulundu");
	        $result = update_post_meta($post_id, '_seopress_titles_desc', $new_description);
	        error_log("SEOPress update result: " . var_export($result, true));
	        $seo_plugins_updated[] = 'SEOPress';
	        $updated = true;
	    }
	    
	    // 5. The SEO Framework için
	    if (class_exists('The_SEO_Framework')) {
	        error_log("The_SEO_Framework bulundu");
	        $result1 = update_post_meta($post_id, '_genesis_description', $new_description);
	        $result2 = update_post_meta($post_id, '_tsf_description', $new_description);
	        error_log("The SEO Framework update result: " . var_export($result1, true) . ", " . var_export($result2, true));
	        $seo_plugins_updated[] = 'The SEO Framework';
	        $updated = true;
	    }
	    
	    // 6. SEO Ultimate için
	    if (defined('SU_PLUGIN_NAME')) {
	        error_log("SU_PLUGIN_NAME bulundu");
	        $result = update_post_meta($post_id, '_su_description', $new_description);
	        error_log("SEO Ultimate update result: " . var_export($result, true));
	        $seo_plugins_updated[] = 'SEO Ultimate';
	        $updated = true;
	    }
	    
	    // 7. Hiçbir SEO eklentisi bulunamadıysa, WordPress'in kendi meta description'ını güncelle
	    if (!$updated) {
	        error_log("SEO eklentisi bulunamadı, WordPress ve tema meta alanları güncelleniyor");
	        
	        // WordPress'in kendi meta description'ı için
	        $result1 = update_post_meta($post_id, '_wp_description', $new_description);
	        error_log("_wp_description güncelleme sonucu: " . var_export($result1, true));
	        
	        // Tema özel alanları için yaygın kullanılan meta description alanları
	        $result2 = update_post_meta($post_id, '_meta_description', $new_description);
	        error_log("_meta_description güncelleme sonucu: " . var_export($result2, true));
	        
	        $result3 = update_post_meta($post_id, 'meta_description', $new_description);
	        error_log("meta_description güncelleme sonucu: " . var_export($result3, true));
	        
	        $result4 = update_post_meta($post_id, '_description', $new_description);
	        error_log("_description güncelleme sonucu: " . var_export($result4, true));
	        
	        $result5 = update_post_meta($post_id, 'seo_description', $new_description);
	        error_log("seo_description güncelleme sonucu: " . var_export($result5, true));
	        
	        // En az bir meta alan başarıyla güncellendiyse
	        if ($result1 !== false || $result2 !== false || $result3 !== false || $result4 !== false || $result5 !== false) {
	            $seo_plugins_updated[] = 'WordPress Meta';
	            $updated = true;
	            error_log("En az bir WordPress meta alanı başarıyla güncellendi");
	        } else {
	            error_log("Hiçbir WordPress meta alanı güncellenemedi");
	        }
	    }
	    
	    // Hiçbir meta alan güncellenemezse, post excerpt'i güncelle
		if (!$updated) {
		    // Post excerpt'i doğrudan güncelle
		    $post_data = array(
		        'ID' => $post_id,
		        'post_excerpt' => $new_description
		    );
		    $result = wp_update_post($post_data);
		    
		    error_log("wp_update_post (excerpt) sonucu: " . var_export($result, true));
		    
		    if ($result) {
		        $seo_plugins_updated[] = 'WordPress Post Excerpt';
		        $updated = true;
		        error_log("WordPress post_excerpt başarıyla güncellendi: " . $new_description);
		    } else {
		        error_log("WordPress post_excerpt güncellenemedi");
		    }
		}
	    
	    // Güncelleme başarılı mı kontrol et
		if (!$updated) {
		    error_log("Hiçbir meta alan güncellenemedi");
		    return new WP_Error('update_failed', 'Meta açıklama güncellenemedi', array('status' => 500));
		}
	    
	    return array(
		    'success' => true,
		    'message' => 'Meta açıklama başarıyla güncellendi',
		    'post_id' => $post_id,
		    'old_description' => $current_description,
		    'new_description' => $new_description,
		    'seo_plugins_updated' => $seo_plugins_updated
		);
	}

}