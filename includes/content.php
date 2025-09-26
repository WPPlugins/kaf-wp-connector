<?php
// includes/content.php - Ana sınıf
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Content {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
        
        // WordPress'in varsayılan title etiketini kaldır
        remove_action('wp_head', '_wp_render_title_tag', 1);
        
        // Meta etiketlerini HTML'e eklemek için hook ekleyelim
        add_action('wp_head', array($this, 'add_meta_tags'), 1);
        
        // Title filtresini ekleyelim
        add_filter('pre_get_document_title', array($this, 'filter_document_title'), 999);
        add_filter('document_title_parts', array($this, 'filter_document_title_parts'), 999);
        add_filter('wp_title', array($this, 'filter_wp_title'), 999, 3);
        
        // Alt sınıfları yükleyelim
        require_once plugin_dir_path(__FILE__) . 'content/post_operations.php';
        require_once plugin_dir_path(__FILE__) . 'content/category_operations.php';
        require_once plugin_dir_path(__FILE__) . 'content/meta_operations.php';
        require_once plugin_dir_path(__FILE__) . 'content/headings.php';
        
        // Alt sınıfları başlatalım
        $this->post_operations = new KAF_Post_Operations($this->main);
        $this->category_operations = new KAF_Category_Operations($this->main);
        $this->meta_operations = new KAF_Meta_Operations($this->main);
        $this->headings_operations = KAF_Headings_Operations::get_instance($this->main);
        
    }
    
    // Meta etiketlerini HTML'e ekleyen fonksiyon
    public function add_meta_tags() {
        global $post;
        
        if (!is_singular() && !is_home() && !is_front_page()) {
            return;
        }
        
        // Anasayfa için
        if (is_home() || is_front_page()) {
            // Anasayfa statik bir sayfa mı?
            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');
            
            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
                
                // Özel başlık varsa onu kullan
                $title = $this->get_meta_title($post_id);
                if (!empty($title)) {
                    echo '<title>' . esc_html($title) . '</title>' . "\n";
                }
            } else {
                // Meta description için site açıklamasını kullan
                $description = get_bloginfo('description');
                if (!empty($description)) {
                    echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
                }
                
                // Site başlığını kullan
                $title = get_bloginfo('name');
                if (!empty($title)) {
                    echo '<title>' . esc_html($title) . '</title>' . "\n";
                }
                return;
            }
        } else {
            // Tekil sayfalar için
            $post_id = $post->ID;
            
            // Özel başlık varsa onu kullan
            $title = $this->get_meta_title($post_id);
            if (!empty($title)) {
                echo '<title>' . esc_html($title) . '</title>' . "\n";
            }
        }
        
        // Meta description'ı al
        $description = $this->get_meta_description($post_id);
        
        // Eğer description varsa, meta etiketini ekle
        if (!empty($description)) {
            echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
        }
    }
    
    // Title filtreleri
    public function filter_document_title($title) {
        global $post;
        
        if (!is_singular() && !is_home() && !is_front_page()) {
            return $title;
        }
        
        // Anasayfa için
        if (is_home() || is_front_page()) {
            // Anasayfa statik bir sayfa mı?
            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');
            
            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
            } else {
                // Site başlığını kullan
                return get_bloginfo('name');
            }
        } else {
            // Tekil sayfalar için
            $post_id = $post->ID;
        }
        
        // Meta title'ı al
        $custom_title = $this->get_meta_title($post_id);
        
        // Eğer özel title varsa, onu kullan
        if (!empty($custom_title)) {
            return $custom_title;
        }
        
        return $title;
    }

    public function filter_document_title_parts($title_parts) {
        global $post;
        
        if (!is_singular() && !is_home() && !is_front_page()) {
            return $title_parts;
        }
        
        // Anasayfa için
        if (is_home() || is_front_page()) {
            // Anasayfa statik bir sayfa mı?
            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');
            
            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
            } else {
                // Site başlığını kullan
                $title_parts['title'] = get_bloginfo('name');
                return $title_parts;
            }
        } else {
            // Tekil sayfalar için
            $post_id = $post->ID;
        }
        
        // Meta title'ı al
        $custom_title = $this->get_meta_title($post_id);
        
        // Eğer özel title varsa, onu kullan
        if (!empty($custom_title)) {
            $title_parts['title'] = $custom_title;
            // Diğer kısımları temizle
            unset($title_parts['tagline']);
            unset($title_parts['site']);
        }
        
        return $title_parts;
    }

    public function filter_wp_title($title, $sep, $seplocation) {
        global $post;
        
        if (!is_singular() && !is_home() && !is_front_page()) {
            return $title;
        }
        
        // Anasayfa için
        if (is_home() || is_front_page()) {
            // Anasayfa statik bir sayfa mı?
            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');
            
            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
            } else {
                // Site başlığını kullan
                return get_bloginfo('name');
            }
        } else {
            // Tekil sayfalar için
            $post_id = $post->ID;
        }
        
        // Meta title'ı al
        $custom_title = $this->get_meta_title($post_id);
        
        // Eğer özel title varsa, onu kullan
        if (!empty($custom_title)) {
            return $custom_title;
        }
        
        return $title;
    }
    
    // Meta title'ı getiren yardımcı fonksiyon
    private function get_meta_title($post_id) {
        // Sırayla tüm olası meta title alanlarını kontrol et
        $title = get_post_meta($post_id, '_yoast_wpseo_title', true);
        if (empty($title)) $title = get_post_meta($post_id, 'rank_math_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_aioseop_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_aioseo_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_seopress_titles_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_genesis_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_tsf_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_su_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_wp_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_meta_title', true);
        if (empty($title)) $title = get_post_meta($post_id, 'meta_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_title', true);
        if (empty($title)) $title = get_post_meta($post_id, 'seo_title', true);
        
        // Hala boşsa, post_title'ı kullan
        if (empty($title)) {
            $post = get_post($post_id);
            if ($post) {
                $title = $post->post_title;
            }
        }
        
        return $title;
    }
    
    // Meta description'ı getiren yardımcı fonksiyon
    private function get_meta_description($post_id) {
        // Sırayla tüm olası meta description alanlarını kontrol et
        $description = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        if (empty($description)) $description = get_post_meta($post_id, 'rank_math_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_aioseop_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_aioseo_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_seopress_titles_desc', true);
        if (empty($description)) $description = get_post_meta($post_id, '_genesis_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_tsf_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_su_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_wp_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_meta_description', true);
        if (empty($description)) $description = get_post_meta($post_id, 'meta_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_description', true);
        if (empty($description)) $description = get_post_meta($post_id, 'seo_description', true);
        
        // Hala boşsa, post_excerpt'i kullan
        if (empty($description)) {
            $post = get_post($post_id);
            if ($post) {
                $description = $post->post_excerpt;
            }
        }
        
        return $description;
    }
    
    // API için proxy metodlar
    public function create_content($request) {
        return $this->post_operations->create_content($request);
    }
    
    public function update_content($request) {
        return $this->post_operations->update_content($request);
    }
    
    public function change_status($request) {
        return $this->post_operations->change_status($request);
    }
    
    public function get_categories() {
        return $this->category_operations->get_categories();
    }
    
    public function create_category($request) {
        return $this->category_operations->create_category($request);
    }
    
    public function update_title($request) {
        return $this->meta_operations->update_title($request);
    }
    
    public function update_description($request) {
        return $this->meta_operations->update_description($request);
    }
    
    public function update_headings($request) {
    return $this->headings_operations->update_headings($request);
	}
	
	// Yedekten geri yükleme için proxy metod
	public function restore_content_from_backup($request) {
	    return $this->post_operations->restore_content_from_backup($request);
	}
	
	// İçerik getirme için proxy metod
	public function get_content($request) {
	    return $this->post_operations->get_content($request);
	}
}