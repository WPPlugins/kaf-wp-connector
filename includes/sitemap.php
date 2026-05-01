<?php
// Direkt erişimi engelle
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Sitemap {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
    }
    
    /**
     * Aktif üçüncü parti SEO plugin'i (Yoast / RankMath / AIOSEO) var mı tespit et.
     * generate_sitemap bu pluginler aktifken fiziksel sitemap.xml yazmamalı — onların
     * dynamic sitemap'leri (sitemap_index.xml / sitemap.xml rewrite) çakışır.
     *
     * @return string|null Plugin slug'ı ('yoast'|'rankmath'|'aioseo') veya yok ise null
     */
    private function detect_active_seo_plugin() {
        if (defined('WPSEO_VERSION')) return 'yoast';
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) return 'rankmath';
        if (class_exists('AIOSEO\Plugin\Common\Main')) return 'aioseo';
        return null;
    }

    /**
     * Sitemap oluştur ve kaydet
     */
    public function generate_sitemap($request) {
        // Başka bir SEO plugin aktifse fiziksel sitemap yazmaktan vazgeç — çakışma riski.
        // Response `skipped:true` ile döner ki backend site-level autofix cooldown'a yazmasın.
        $active_seo_plugin = $this->detect_active_seo_plugin();
        if ($active_seo_plugin) {
            return array(
                'success' => true,
                'skipped' => true,
                'skipped_reason' => 'seo_plugin_active',
                'plugin' => $active_seo_plugin,
                'message' => "SEO plugin '{$active_seo_plugin}' aktif, sitemap yönetimi ona bırakıldı."
            );
        }

        try {
            // Sitemap dizini oluştur
            $sitemap_index = $this->create_sitemap_index();
            $sitemap_index_path = ABSPATH . 'sitemap.xml';
            $index_saved = file_put_contents($sitemap_index_path, $sitemap_index);
            
            // Sayfa sitemap'i oluştur
            $pages_sitemap = $this->create_pages_sitemap();
            $pages_sitemap_path = ABSPATH . 'sitemap-pages.xml';
            $pages_saved = file_put_contents($pages_sitemap_path, $pages_sitemap);
            
            // Yazı sitemap'i oluştur
            $posts_sitemap = $this->create_posts_sitemap();
            $posts_sitemap_path = ABSPATH . 'sitemap-posts.xml';
            $posts_saved = file_put_contents($posts_sitemap_path, $posts_sitemap);
            
            // Kategori sitemap'i oluştur
            $categories_sitemap = $this->create_categories_sitemap();
            $categories_sitemap_path = ABSPATH . 'sitemap-categories.xml';
            $categories_saved = file_put_contents($categories_sitemap_path, $categories_sitemap);
            
            // WooCommerce kontrolü
            $products_saved = true;
            if (class_exists('WooCommerce')) {
                $products_sitemap = $this->create_products_sitemap();
                $products_sitemap_path = ABSPATH . 'sitemap-products.xml';
                $products_saved = file_put_contents($products_sitemap_path, $products_sitemap);
            }
            
            if ($index_saved && $pages_saved && $posts_saved && $categories_saved && $products_saved) {
                // Sitemap URL'sini oluştur
                $sitemap_url = home_url('/sitemap.xml');
                
                // Başarılı yanıt döndür
                return array(
                    'success' => true,
                    'message' => 'Sitemap başarıyla oluşturuldu ve kaydedildi.',
                    'sitemap_url' => $sitemap_url
                );
            } else {
                // Hata yanıtı döndür
                return new WP_Error('save_failed', 'Sitemap dosyaları kaydedilemedi. Dosya izinlerini kontrol edin.', array('status' => 500));
            }
        } catch (Exception $e) {
            // Hata durumunda
            return new WP_Error('sitemap_error', 'Sitemap oluşturulurken hata oluştu: ' . $e->getMessage(), array('status' => 500));
        }
    }
    
    /**
     * Belirtilen URL'yi sitemap'e ekle
     */
    public function add_url_to_sitemap($request) {
        try {
            // İstek parametrelerini al
            $params = $request->get_json_params();
            $url_to_add = isset($params['url']) ? esc_url_raw($params['url']) : '';
            $priority = isset($params['priority']) ? sanitize_text_field($params['priority']) : '0.7';
            $changefreq = isset($params['changefreq']) ? sanitize_text_field($params['changefreq']) : 'weekly';
            
            if (empty($url_to_add)) {
                return new WP_Error('missing_url', 'URL parametresi gereklidir', array('status' => 400));
            }
            
            // URL'nin site domain'ine ait olup olmadığını kontrol et
            $site_url = home_url();
            $site_domain = parse_url($site_url, PHP_URL_HOST);
            $url_domain = parse_url($url_to_add, PHP_URL_HOST);
            
            if ($site_domain !== $url_domain) {
                return new WP_Error('invalid_domain', 'URL, site domain\'ine ait olmalıdır', array('status' => 400));
            }
            
            // URL'nin erişilebilir olup olmadığını kontrol et
            $response = wp_remote_head($url_to_add, array('timeout' => 5));
            
            // HTTP hatası veya 404 durumu kontrolü
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) != 200) {
                return new WP_Error(
                    'url_not_accessible', 
                    'URL erişilebilir değil veya 404 hatası veriyor', 
                    array(
                        'status' => 400,
                        'status_code' => is_wp_error($response) ? 'error' : wp_remote_retrieve_response_code($response)
                    )
                );
            }
            
            // URL'nin türünü belirle
            $url_type = $this->determine_url_type($url_to_add);
            
            // URL türü belirlenemezse ve URL gerçekten sitede yoksa
            if ($url_type === 'post' && !$this->url_exists_in_site($url_to_add)) {
                return new WP_Error('url_not_found', 'URL sitede bulunamadı', array('status' => 400));
            }
            
            // İlgili sitemap dosyasını belirle
            $sitemap_file = '';
            switch ($url_type) {
                case 'page':
                    $sitemap_file = 'sitemap-pages.xml';
                    break;
                case 'post':
                    $sitemap_file = 'sitemap-posts.xml';
                    break;
                case 'category':
                    $sitemap_file = 'sitemap-categories.xml';
                    break;
                case 'product':
                    $sitemap_file = 'sitemap-products.xml';
                    break;
                default:
                    $sitemap_file = 'sitemap-posts.xml'; // Varsayılan olarak yazı sitemap'ine ekle
            }
            
            // Sitemap dosyasının tam yolunu oluştur
            $sitemap_path = ABSPATH . $sitemap_file;
            
            // Sitemap dosyası yoksa oluştur
            if (!file_exists($sitemap_path)) {
                $this->generate_sitemap($request);
            }
            
            // Sitemap dosyasını oku
            $sitemap_content = file_get_contents($sitemap_path);
            
            if ($sitemap_content === false) {
                return new WP_Error('read_failed', 'Sitemap dosyası okunamadı', array('status' => 500));
            }
            
            // URL'nin sitemap'te olup olmadığını kontrol et
            if (strpos($sitemap_content, '<loc>' . esc_url($url_to_add) . '</loc>') !== false) {
                return array(
                    'success' => true,
                    'message' => 'URL zaten sitemap\'te mevcut',
                    'sitemap_url' => home_url('/' . $sitemap_file)
                );
            }
            
            // XML'i parse et
            $xml = simplexml_load_string($sitemap_content);
            
            if (!$xml) {
                return new WP_Error('parse_failed', 'Sitemap XML\'i parse edilemedi', array('status' => 500));
            }
            
            // Yeni URL girdisi oluştur
            $url_entry = $this->get_url_entry($url_to_add, $priority, $changefreq, date('c'));
            
            // URL girdisini XML'e ekle (</urlset> etiketinden önce)
            $new_content = str_replace('</urlset>', $url_entry . '</urlset>', $sitemap_content);
            
            // Güncellenmiş sitemap'i kaydet
            $saved = file_put_contents($sitemap_path, $new_content);
            
            if ($saved === false) {
                return new WP_Error('save_failed', 'Güncellenmiş sitemap kaydedilemedi', array('status' => 500));
            }
            
            // Başarılı yanıt döndür
            return array(
                'success' => true,
                'message' => 'URL sitemap\'e başarıyla eklendi',
                'sitemap_url' => home_url('/' . $sitemap_file),
                'url_type' => $url_type
            );
            
        } catch (Exception $e) {
            // Hata durumunda
            return new WP_Error('add_url_error', 'URL sitemap\'e eklenirken hata oluştu: ' . $e->getMessage(), array('status' => 500));
        }
    }

    /**
     * URL'nin sitede var olup olmadığını kontrol et
     */
    private function url_exists_in_site($url) {
        // URL'nin site içinde var olup olmadığını kontrol et
        
        // URL'yi WordPress veritabanındaki içeriklerle karşılaştır
        $url_path = parse_url($url, PHP_URL_PATH);
        
        // Sayfa veya yazı slug'ını çıkar
        $slug = basename(untrailingslashit($url_path));
        
        // Slug ile sayfa veya yazı ara
        $args = array(
            'name' => $slug,
            'post_type' => array('post', 'page', 'product'),
            'post_status' => 'publish',
            'numberposts' => 1
        );
        
        $posts = get_posts($args);
        
        if (!empty($posts)) {
            return true;
        }
        
        // Kategori veya etiket kontrolü
        $term = get_term_by('slug', $slug, 'category');
        if ($term) {
            return true;
        }
        
        $term = get_term_by('slug', $slug, 'post_tag');
        if ($term) {
            return true;
        }
        
        // WooCommerce ürün kategorisi kontrolü
        if (class_exists('WooCommerce')) {
            $term = get_term_by('slug', $slug, 'product_cat');
            if ($term) {
                return true;
            }
        }
        
        // URL'nin erişilebilir olup olmadığını kontrol et
        $response = wp_remote_head($url, array('timeout' => 5));
        
        // HTTP hatası veya 404 durumu kontrolü
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) == 200) {
            return true;
        }
        
        return false;
    }
    
    /**
     * Sitemap index oluştur
     */
    private function create_sitemap_index() {
        // XML başlangıcı
        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        
        // Sayfa sitemap'i ekle
        $sitemap .= $this->get_sitemap_entry('sitemap-pages.xml');
        
        // Yazı sitemap'i ekle
        $sitemap .= $this->get_sitemap_entry('sitemap-posts.xml');
        
        // Kategori sitemap'i ekle
        $sitemap .= $this->get_sitemap_entry('sitemap-categories.xml');
        
        // WooCommerce kontrolü
        if (class_exists('WooCommerce')) {
            $sitemap .= $this->get_sitemap_entry('sitemap-products.xml');
        }
        
        // XML sonlandır
        $sitemap .= '</sitemapindex>';
        
        return $sitemap;
    }
    
    /**
     * Sayfa sitemap'i oluştur
     */
    private function create_pages_sitemap() {
        // XML başlangıcı
        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        
        // Ana sayfa ekle
        $sitemap .= $this->get_url_entry(home_url('/'), '1.0', 'daily');
        
        // Sayfaları ekle
        $pages = get_pages(array('status' => 'publish'));
        foreach ($pages as $page) {
            $sitemap .= $this->get_url_entry(get_permalink($page->ID), '0.8', 'weekly', get_the_modified_date('c', $page->ID));
        }
        
        // XML sonlandır
        $sitemap .= '</urlset>';
        
        return $sitemap;
    }
    
    /**
     * Yazı sitemap'i oluştur
     */
    private function create_posts_sitemap() {
        // XML başlangıcı
        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        
        // Yazıları ekle
        $posts = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'numberposts' => -1
        ));
        
        foreach ($posts as $post) {
            $sitemap .= $this->get_url_entry(get_permalink($post->ID), '0.6', 'monthly', get_the_modified_date('c', $post->ID));
        }
        
        // XML sonlandır
        $sitemap .= '</urlset>';
        
        return $sitemap;
    }
    
    /**
     * Kategori sitemap'i oluştur
     */
    private function create_categories_sitemap() {
        // XML başlangıcı
        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        
        // Kategorileri ekle
        $categories = get_categories(array('hide_empty' => true));
        foreach ($categories as $category) {
            $sitemap .= $this->get_url_entry(get_category_link($category->term_id), '0.5', 'monthly');
        }
        
        // XML sonlandır
        $sitemap .= '</urlset>';
        
        return $sitemap;
    }
    
    /**
     * Ürün sitemap'i oluştur (WooCommerce için)
     */
    private function create_products_sitemap() {
        // XML başlangıcı
        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        
        // Ürünleri ekle
        $products = get_posts(array(
            'post_type' => 'product',
            'post_status' => 'publish',
            'numberposts' => -1
        ));
        
        foreach ($products as $product) {
            $sitemap .= $this->get_url_entry(get_permalink($product->ID), '0.7', 'weekly', get_the_modified_date('c', $product->ID));
        }
        
        // Ürün kategorilerini ekle
        $product_categories = get_terms(array(
            'taxonomy' => 'product_cat',
            'hide_empty' => true
        ));
        
        foreach ($product_categories as $category) {
            $sitemap .= $this->get_url_entry(get_term_link($category), '0.5', 'weekly');
        }
        
        // XML sonlandır
        $sitemap .= '</urlset>';
        
        return $sitemap;
    }
    
    /**
     * Sitemap girdisi oluştur (index için)
     */
    private function get_sitemap_entry($sitemap_file) {
        $entry = "\t<sitemap>\n";
        $entry .= "\t\t<loc>" . esc_url(home_url('/' . $sitemap_file)) . "</loc>\n";
        $entry .= "\t\t<lastmod>" . date('c') . "</lastmod>\n";
        $entry .= "\t</sitemap>\n";
        
        return $entry;
    }
    
    /**
     * URL girdisi oluştur
     */
    private function get_url_entry($url, $priority = '0.5', $changefreq = 'monthly', $lastmod = '') {
        $entry = "\t<url>\n";
        $entry .= "\t\t<loc>" . esc_url($url) . "</loc>\n";
        
        if (!empty($lastmod)) {
            $entry .= "\t\t<lastmod>" . esc_html($lastmod) . "</lastmod>\n";
        }
        
        $entry .= "\t\t<changefreq>" . esc_html($changefreq) . "</changefreq>\n";
        $entry .= "\t\t<priority>" . esc_html($priority) . "</priority>\n";
        $entry .= "\t</url>\n";
        
        return $entry;
    }
    
    /**
     * URL'nin türünü belirle
     */
    private function determine_url_type($url) {
        // URL'yi WordPress veritabanındaki içeriklerle karşılaştır
        
        // Sayfa kontrolü
        $pages = get_pages(array('status' => 'publish'));
        foreach ($pages as $page) {
            if (get_permalink($page->ID) === $url) {
                return 'page';
            }
        }
        
        // Yazı kontrolü
        $posts = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'numberposts' => -1
        ));
        
        foreach ($posts as $post) {
            if (get_permalink($post->ID) === $url) {
                return 'post';
            }
        }
        
        // Kategori kontrolü
        $categories = get_categories(array('hide_empty' => true));
        foreach ($categories as $category) {
            if (get_category_link($category->term_id) === $url) {
                return 'category';
            }
        }
        
        // WooCommerce ürün kontrolü
        if (class_exists('WooCommerce')) {
            $products = get_posts(array(
                'post_type' => 'product',
                'post_status' => 'publish',
                'numberposts' => -1
            ));
            
            foreach ($products as $product) {
                if (get_permalink($product->ID) === $url) {
                    return 'product';
                }
            }
            
            // Ürün kategorisi kontrolü
            $product_categories = get_terms(array(
                'taxonomy' => 'product_cat',
                'hide_empty' => true
            ));
            
            foreach ($product_categories as $category) {
                if (get_term_link($category) === $url) {
                    return 'product';
                }
            }
        }
        
        // Varsayılan olarak yazı türünü döndür
        return 'post';
    }
}