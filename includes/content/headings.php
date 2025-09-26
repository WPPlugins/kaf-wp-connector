<?php
// includes/content/headings.php
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Headings_Operations {
    private static $instance = null;
    private $main;
    
    private function __construct($main) {
        $this->main = $main;
    }
    
    public static function get_instance($main) {
        if (self::$instance === null) {
            self::$instance = new self($main);
        }
        return self::$instance;
    }
    
    // H etiketlerini güncelleme fonksiyonu
    public function update_headings($request) {
        $params = $request->get_params();
        $url = isset($params['url']) ? sanitize_text_field($params['url']) : '';
        $headings = isset($params['headings']) ? $params['headings'] : array();
        
        if (empty($url) || empty($headings) || !is_array($headings)) {
            return new WP_Error('missing_params', 'URL ve H etiketleri gereklidir', array('status' => 400));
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
        error_log("Gelen H etiketleri: " . json_encode($headings));
        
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
                // En son yazılar anasayfa olarak ayarlanmış, bu durumda H etiketleri güncellenemez
                return new WP_Error('home_page_posts', 'En son yazılar anasayfası için H etiketleri güncellenemez', array('status' => 400));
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
        
        // İçeriği al
        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('post_not_found', 'İçerik bulunamadı', array('status' => 404));
        }
        
        $content = $post->post_content;
        $original_content = $content;
        
		// Mevcut H etiketlerini bul ve güncelle
		$result = $this->update_heading_tags($content, $headings, $post_id);
		$updated_content = $result['content'];
		$changes_made = $result['changes_made'];
		$h1_updated = $result['h1_updated'];
		
		// İçerik değişmediyse ve H1 güncellenmemişse hata döndür
		if (!$changes_made && !$h1_updated) {
		    error_log("İçerik değişmedi. Mevcut içerik: " . substr($original_content, 0, 100) . "...");
		    error_log("Gelen H etiketleri: " . json_encode($headings));
		    return new WP_Error('no_changes', 'H etiketleri güncellenemedi veya değişiklik yapılmadı', array('status' => 400));
		}
		
		// İçeriği güncelle
		$post_data = array(
		    'ID' => $post_id,
		    'post_content' => $updated_content
		);
		
		// Eğer H1 etiketi varsa, post_title'ı da güncelle
		if (isset($headings['HEADING001']) && !is_array($headings['HEADING001'])) {
		    $post_data['post_title'] = $headings['HEADING001'];
		    error_log("Post başlığı da güncelleniyor: " . $headings['HEADING001']);
		}
		
		$result = wp_update_post($post_data);
        
        
        if (is_wp_error($result)) {
            return new WP_Error('update_failed', 'İçerik güncellenirken bir hata oluştu: ' . $result->get_error_message(), array('status' => 500));
        }
        
        return array(
            'success' => true,
            'message' => 'H etiketleri başarıyla güncellendi',
            'post_id' => $post_id,
            'updated_headings' => $headings
        );
    }
    
	// H etiketlerini içerikte güncelleme yardımcı fonksiyonu
	private function update_heading_tags($content, $headings, $post_id) {
	    $updated_content = $content;
	    $changes_made = false;
	    $h1_updated = false;
	    $post_title_is_h1 = false;
	        
	    // Sayfanın URL'sini al
	    $url = get_permalink($post_id);
	    
	    // Sayfanın HTML içeriğini al
	    $response = wp_remote_get($url);
	    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
	        $html = wp_remote_retrieve_body($response);
	        
	        // Basit bir DOM kontrolü
	        if (function_exists('libxml_use_internal_errors')) {
	            // Hataları bastır
	            libxml_use_internal_errors(true);
	            
	            $dom = new DOMDocument();
	            @$dom->loadHTML($html);
	            $xpath = new DOMXPath($dom);
	            
	            // Başlık metnini al
	            $post_title = get_the_title($post_id);
	            
	            // Sayfadaki tüm H1 etiketlerini bul
	            $h1_elements = $xpath->query('//h1');
	            
	            // H1 etiketlerini kontrol et
	            foreach ($h1_elements as $h1) {
	                // Eğer H1 içeriği başlık ile aynıysa, başlık H1 olarak render edilmiş demektir
	                if (trim($h1->textContent) === trim($post_title)) {
	                    $post_title_is_h1 = true;
	                    break;
	                }
	            }
	            
	            // Hata bastırmayı kapat
	            libxml_clear_errors();
	        }
	    }
	    
	    error_log("Sayfa başlığı H1 olarak görüntüleniyor mu: " . ($post_title_is_h1 ? "Evet" : "Hayır"));
	    
	    // Geri kalan kod aynı kalacak...
	    
	    // Her bir H etiketi seviyesi için güncelleme yap
	    foreach ($headings as $level => $heading_texts) {
	        if (!is_array($heading_texts)) {
	            $heading_texts = array($heading_texts);
	        }
	        
	        // H etiketi seviyesini belirle (örn: HEADING001 -> h1)
	        $h_level = substr($level, -1);
	        if (!in_array($h_level, array('1', '2', '3', '4', '5', '6'))) {
	            continue; // Geçersiz H etiketi seviyesi
	        }
	        
	        // H1 için özel işlem
	        if ($h_level === '1') {
	            // İçerikteki tüm h1 etiketlerini bul (class olup olmamasına bakılmaksızın)
	            $pattern = "/<h1[^>]*>(.*?)<\/h1>/is";
	            preg_match_all($pattern, $updated_content, $matches, PREG_SET_ORDER);
	            
	            error_log("H1 etiketleri bulundu: " . count($matches) . " adet");
	            
	            // Sayfa başlığı H1 olarak görüntüleniyorsa
	            if ($post_title_is_h1) {
	                // İçerikte H1 varsa, sil
	                if (count($matches) > 0) {
	                    foreach ($matches as $match) {
	                        $updated_content = str_replace($match[0], '', $updated_content);
	                        $changes_made = true;
	                        error_log("İçerikteki H1 etiketi silindi: " . $match[0]);
	                    }
	                }
	                // Post title güncellemesi için flag'i set et
	                $h1_updated = true;
	            } else {
	                // Sayfa başlığı H1 olarak görüntülenmiyorsa
	                if (count($matches) > 0) {
	                    // İlk H1 etiketini güncelle
	                    $old_heading_tag = $matches[0][0];
	                    $old_heading_content = $matches[0][1];
	                    $new_heading_content = $heading_texts[0];
	                    
	                    // Eğer içerik aynıysa, değişiklik yapma
	                    if (trim($old_heading_content) !== trim($new_heading_content)) {
	                        // Etiketin açılış kısmını bul (<h1 class="...">)
	                        if (preg_match("/<h1[^>]*>/i", $old_heading_tag, $opening_tag)) {
	                            $opening_tag = $opening_tag[0];
	                            
	                            // Yeni etiketi oluştur (açılış etiketi + yeni içerik + kapanış etiketi)
	                            $new_heading_tag = $opening_tag . $new_heading_content . "</h1>";
	                            
	                            // İçerikte değişiklik yap
	                            $updated_content = str_replace($old_heading_tag, $new_heading_tag, $updated_content);
	                            $changes_made = true;
	                            $h1_updated = true;
	                            
	                            error_log("H1 etiketi güncellendi: " . $old_heading_content . " -> " . $new_heading_content);
	                        }
	                    } else {
	                        error_log("H1 etiketi zaten aynı içeriğe sahip: " . $old_heading_content);
	                        $h1_updated = true;
	                    }
	                    
	                    // Diğer H1 etiketlerini sil
	                    if (count($matches) > 1) {
	                        for ($i = 1; $i < count($matches); $i++) {
	                            $updated_content = str_replace($matches[$i][0], '', $updated_content);
	                            $changes_made = true;
	                            error_log("Fazladan H1 etiketi silindi: " . $matches[$i][0]);
	                        }
	                    }
	                } else {
	                    // İçerikte H1 yoksa, ekle
	                    $new_heading = "<h1>" . $heading_texts[0] . "</h1>";
	                    
	                    // İçeriğin başına ekle
	                    if (!empty(trim($updated_content))) {
	                        $updated_content = $new_heading . "\n\n" . $updated_content;
	                    } else {
	                        $updated_content = $new_heading;
	                    }
	                    
	                    $changes_made = true;
	                    $h1_updated = true;
	                    
	                    error_log("Yeni H1 etiketi eklendi: " . $heading_texts[0]);
	                }
	            }
	            
	            continue; // H1 için özel işlem yaptık, diğer H etiketleri için normal işleme devam et
	        }
	        
	        // H2-H6 etiketleri için normal işlem
	        $pattern = "/<h{$h_level}[^>]*>(.*?)<\/h{$h_level}>/is";
	        preg_match_all($pattern, $updated_content, $matches, PREG_SET_ORDER);
	        
	        error_log("H{$h_level} etiketleri bulundu: " . count($matches) . " adet");
	        
	        // Bulunan etiketlerin detaylarını logla
	        foreach ($matches as $index => $match) {
	            error_log("Bulunan H{$h_level} etiketi #{$index}: " . $match[0]);
	        }
	        
	        // Eşleşen etiketleri güncelle
	        for ($i = 0; $i < count($matches) && $i < count($heading_texts); $i++) {
	            $old_heading_tag = $matches[$i][0];
	            $old_heading_content = $matches[$i][1];
	            $new_heading_content = $heading_texts[$i];
	            
	            // Eğer içerik aynıysa, değişiklik yapma
	            if (trim($old_heading_content) === trim($new_heading_content)) {
	                error_log("H{$h_level} etiketi #{$i} zaten aynı içeriğe sahip: " . $old_heading_content);
	                continue;
	            }
	            
	            // Etiketin açılış kısmını bul (<h2 class="...">)
	            if (preg_match("/<h{$h_level}[^>]*>/i", $old_heading_tag, $opening_tag)) {
	                $opening_tag = $opening_tag[0];
	                
	                // Yeni etiketi oluştur (açılış etiketi + yeni içerik + kapanış etiketi)
	                $new_heading_tag = $opening_tag . $new_heading_content . "</h{$h_level}>";
	                
	                // İçerikte değişiklik yap
	                $updated_content = str_replace($old_heading_tag, $new_heading_tag, $updated_content);
	                $changes_made = true;
	                
	                error_log("H{$h_level} etiketi #{$i} güncellendi: " . $old_heading_content . " -> " . $new_heading_content);
	            } else {
	                error_log("H{$h_level} etiketinin açılış kısmı bulunamadı: " . $old_heading_tag);
	            }
	        }
	        
	        // Eğer yeterli sayıda H etiketi yoksa, yeni etiketler ekle
	        if (count($matches) < count($heading_texts)) {
	            error_log("Yeterli sayıda H{$h_level} etiketi yok. " . count($matches) . " adet var, " . count($heading_texts) . " adet olmalı. Yeni etiketler ekleniyor.");
	            
	            // İçeriğin sonuna yeni H etiketleri ekle
	            for ($i = count($matches); $i < count($heading_texts); $i++) {
	                $new_heading = "<h{$h_level}>" . $heading_texts[$i] . "</h{$h_level}>";
	                
	                // İçeriğin sonuna ekle
	                if (strpos($updated_content, '</p>') !== false) {
	                    // Son </p> etiketinden sonra ekle
	                    $updated_content = preg_replace('/<\/p>(?!.*<\/p>)/s', "</p>\n\n" . $new_heading, $updated_content);
	                } else {
	                    // İçeriğin sonuna ekle
	                    $updated_content .= "\n\n" . $new_heading;
	                }
	                
	                $changes_made = true;
	                
	                error_log("Yeni H{$h_level} etiketi #{$i} eklendi: " . $heading_texts[$i]);
	            }
	        }
	    }
	    
	    return array(
	        'content' => $updated_content,
	        'changes_made' => $changes_made,
	        'h1_updated' => $h1_updated
	    );
	}
}