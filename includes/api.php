<?php
// Direkt erişimi engelle
if (!defined('ABSPATH')) {
    exit;
}

class KAF_API {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
        
        // REST API endpoint'leri için action
        add_action('rest_api_init', array($this, 'register_rest_routes'));
    }
    
    // REST API rotalarını kaydet
    public function register_rest_routes() {
        // İçerik oluşturma endpoint'i
        register_rest_route('kaf/v1', '/content/create', array(
            'methods' => 'POST',
            'callback' => array($this->main->content, 'create_content'),
            'permission_callback' => array($this, 'check_api_permission'),
            'args' => array(
                'title' => array(
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field'
                ),
                'content' => array(
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'wp_kses_post'
                ),
                'status' => array(
                    'required' => false,
                    'type' => 'string',
                    'default' => 'draft',
                    'enum' => array('draft', 'publish', 'private')
                ),
                'post_type' => array(
                    'required' => false,
                    'type' => 'string',
                    'default' => 'post',
                    'enum' => array('post', 'page')
                ),
                'featured_image_id' => array(  
                    'required' => false,
                    'type' => 'integer'
                ),
                'categories' => array(
                    'required' => false,
                    'type' => 'array',
                    'items' => array(
                        'type' => 'integer'
                    ),
                    'default' => array()
                )
            )
        ));

		// İçerik güncelleme endpoint'i (ID veya URL ile çalışır)
		register_rest_route('kaf/v1', '/content/update', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->content, 'update_content'),
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'id' => array(
		            'required' => false, // Zorunlu değil
		            'type' => 'integer',
		            'description' => 'Güncellenecek içeriğin IDsi. ID veya URLden biri gereklidir.'
		        ),
		        'url' => array(
		            'required' => false, // Zorunlu değil
		            'type' => 'string',
		            'format' => 'uri',
		            'description' => 'Güncellenecek içeriğin tam URLsi. ID veya URLden biri gereklidir.'
		        ),
		        'title' => array(
		            'required' => false,
		            'type' => 'string',
		            'sanitize_callback' => 'sanitize_text_field'
		        ),
		        'content' => array(
		            'required' => false,
		            'type' => 'string',
		            'sanitize_callback' => 'wp_kses_post'
		        ),
		        'status' => array(
		            'required' => false,
		            'type' => 'string',
		            'enum' => array('draft', 'publish', 'private')
		        )
		    )
		));
		
		// Yedekten içerik geri yükleme endpoint'i (spesifik anahtar destekli)
		register_rest_route('kaf/v1', '/content/restore-backup', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->content, 'restore_content_from_backup'),
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'post_id' => array(
		            'required' => true,
		            'type' => 'integer',
		            'description' => 'İçeriği geri yüklenecek yazının ID\'si.'
		        ),
		        'backup_key' => array(
		            'required' => false, // Bu parametre isteğe bağlı
		            'type' => 'string',
		            'description' => 'Geri yüklenecek spesifik yedek anahtarı. Gönderilmezse en son yedek geri yüklenir.'
		        )
		    )
		));

        // Yayın durumu değiştirme endpoint'i
        register_rest_route('kaf/v1', '/content/publish', array(
            'methods' => 'POST',
            'callback' => array($this->main->content, 'change_status'),
            'permission_callback' => array($this, 'check_api_permission'),
            'args' => array(
                'id' => array(
                    'required' => true,
                    'type' => 'integer'
                ),
                'status' => array(
                    'required' => true,
                    'type' => 'string',
                    'enum' => array('draft', 'publish', 'private')
                )
            )
        ));
        
        // İçerik getirme endpoint'i (ID veya URL ile çalışır)
		register_rest_route('kaf/v1', '/content/get', array(
		    'methods' => 'GET',
		    'callback' => array($this->main->content, 'get_content'),
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'post_id' => array(
		            'required' => false,
		            'type' => 'integer',
		            'description' => 'İçeriği getirilecek yazının ID\'si. ID veya URL\'den biri gereklidir.'
		        ),
		        'url' => array(
		            'required' => false,
		            'type' => 'string',
		            'format' => 'uri',
		            'description' => 'İçeriği getirilecek yazının tam URL\'si. ID veya URL\'den biri gereklidir.'
		        )
		    )
		));

        // Medya yükleme endpoint'i
        register_rest_route('kaf/v1', '/media/upload', array(
            'methods' => 'POST',
            'callback' => array($this->main->media, 'upload_media'),
            'permission_callback' => array($this, 'check_api_permission')
        ));
        
        // Kategori listeleme endpoint'i
        register_rest_route('kaf/v1', '/categories', array(
            'methods' => 'GET',
            'callback' => array($this->main->content, 'get_categories'),
            'permission_callback' => array($this, 'check_api_permission')
        ));
        
        // Kategori oluşturma endpoint'i
        register_rest_route('kaf/v1', '/categories/create', array(
            'methods' => 'POST',
            'callback' => array($this->main->content, 'create_category'),
            'permission_callback' => array($this, 'check_api_permission'),
            'args' => array(
                'name' => array(
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field'
                ),
                'description' => array(
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field'
                ),
                'slug' => array(
                    'required' => false,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_title'
                ),
                'parent' => array(
                    'required' => false,
                    'type' => 'integer',
                    'default' => 0
                )
            )
        ));

        // KAF Bağlantı doğrulama endpoint'i
        register_rest_route('kaf/v1', '/verify', array(
            'methods' => 'GET',
            'callback' => array($this, 'verify_api_connection'),
            'permission_callback' => array($this, 'check_api_permission')
        ));

        // KAF Site bilgilerini döndüren endpoint
        register_rest_route('kaf/v1', '/site-info', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_site_info'),
            'permission_callback' => array($this, 'check_api_permission')
        ));

        // Başlık güncelleme endpoint'i
        register_rest_route('kaf/v1', '/content/update-title', array(
            'methods' => 'POST',
            'callback' => array($this->main->content, 'update_title'),
            'permission_callback' => array($this, 'check_api_permission'),
            'args' => array(
                'url' => array(
                    'required' => true,
                    'type' => 'string'
                ),
                'new_title' => array(
                    'required' => true,
                    'type' => 'string',
                    'sanitize_callback' => 'sanitize_text_field'
                )
            )
        ));
        
		// Meta açıklama güncelleme endpoint'i
		register_rest_route('kaf/v1', '/content/update-description', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->content, 'update_description'),
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'url' => array(
		            'required' => true,
		            'type' => 'string'
		        ),
		        'new_description' => array(
		            'required' => true,
		            'type' => 'string',
		            'sanitize_callback' => 'sanitize_text_field'
		        )
		    )
		));
		
		// H etiketleri güncelleme endpoint'i
		register_rest_route('kaf/v1', '/content/update-headings', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->content, 'update_headings'),
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'url' => array(
		            'required' => true,
		            'type' => 'string'
		        ),
		        'headings' => array(
		            'required' => true,
		            'type' => 'object'
		        )
		    )
		));
		
		// Sitemap oluşturma endpoint
		register_rest_route('kaf/v1', '/sitemap/generate', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->sitemap, 'generate_sitemap'),
		    'permission_callback' => array($this, 'check_api_permission')
		));
		
		// Sitemap URL ekleme endpoint'i
		register_rest_route('kaf/v1', '/sitemap/add-url', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->sitemap, 'add_url_to_sitemap'),
		    'permission_callback' => array($this, 'check_api_permission')
		));
		
		// Robots.txt ile ilgili endpoint'ler
		register_rest_route('kaf/v1', '/robots/update', array(
		    'methods' => 'POST',
		    'callback' => function($request) {
		        $content = $request->get_param('content');
		        if (empty($content)) {
		            return new WP_Error('invalid_content', 'robots.txt içeriği boş olamaz.', array('status' => 400));
		        }
		        
		        $result = $this->main->robots->update_robots_txt($content);
		        if (is_wp_error($result)) {
		            return $result;
		        }
		        
		        return array(
		            'success' => true,
		            'message' => 'robots.txt içeriği güncellendi'
		        );
		    },
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'content' => array(
		            'required' => true,
		            'type' => 'string'
		        )
		    )
		));
		
		register_rest_route('kaf/v1', '/robots/get', array(
		    'methods' => 'GET',
		    'callback' => function() {
		        $content = $this->main->robots->get_robots_txt_content();
		        
		        return array(
		            'success' => true,
		            'content' => $content
		        );
		    },
		    'permission_callback' => array($this, 'check_api_permission')
		));
		
		register_rest_route('kaf/v1', '/robots/update-sitemaps', array(
		    'methods' => 'POST',
		    'callback' => function($request) {
		        $sitemap_urls = $request->get_param('sitemap_urls');
		        if (!is_array($sitemap_urls)) {
		            return new WP_Error('invalid_sitemaps', 'Sitemap URL\'leri dizi olmalıdır.', array('status' => 400));
		        }
		        
		        $result = $this->main->robots->update_sitemap_urls($sitemap_urls);
		        if (is_wp_error($result)) {
		            return $result;
		        }
		        
		        return array(
		            'success' => true,
		            'message' => 'Sitemap URL\'leri güncellendi',
		            'sitemap_urls' => $this->main->robots->get_sitemap_urls()
		        );
		    },
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'sitemap_urls' => array(
		            'required' => true,
		            'type' => 'array',
		            'items' => array(
		                'type' => 'string'
		            )
		        )
		    )
		));
		
		register_rest_route('kaf/v1', '/robots/get-sitemaps', array(
		    'methods' => 'GET',
		    'callback' => function() {
		        $sitemap_urls = $this->main->robots->get_sitemap_urls();
		        
		        return array(
		            'success' => true,
		            'sitemap_urls' => $sitemap_urls
		        );
		    },
		    'permission_callback' => array($this, 'check_api_permission')
		));
		
		// Robots.txt dosyası oluşturma endpoint'i
		register_rest_route('kaf/v1', '/robots/create-file', array(
		    'methods' => 'POST',
		    'callback' => function($request) {
		        // KAF_Robots sınıfındaki create_physical_robots_txt metodunu çağır
		        $result = $this->main->robots->create_physical_robots_txt();
		        
		        if ($result) {
		            return array(
		                'success' => true,
		                'message' => 'robots.txt dosyası başarıyla oluşturuldu'
		            );
		        } else {
		            return new WP_Error(
		                'file_creation_failed', 
		                'robots.txt dosyası oluşturulamadı. Dosya izinlerini kontrol edin.', 
		                array('status' => 500)
		            );
		        }
		    },
		    'permission_callback' => array($this, 'check_api_permission')
		));
		
		
    }
    
    // API izin kontrolü
    public function check_api_permission($request) {
        $connection_code = get_option($this->main->option_name);
        $auth_header = $request->get_header('X-KAF-Auth');
        
        if (empty($connection_code) || empty($auth_header)) {
            return false;
        }
        
        return $connection_code === $auth_header;
    }
    
    // Bağlantı doğrulama fonksiyonu
    public function verify_api_connection() {
        return new WP_REST_Response(array(
            'success' => true,
            'message' => 'Bağlantı başarılı',
            'site_name' => get_bloginfo('name'),
            'site_url' => get_site_url(),
            'wordpress_version' => get_bloginfo('version')
        ), 200);
    }

    // Site bilgilerini döndüren fonksiyon
    public function get_site_info() {
        return new WP_REST_Response(array(
            'success' => true,
            'site_name' => get_bloginfo('name'),
            'site_url' => get_site_url(),
            'wordpress_version' => get_bloginfo('version'),
            'theme' => wp_get_theme()->get('Name'),
            'post_count' => wp_count_posts()->publish,
            'page_count' => wp_count_posts('page')->publish,
            'category_count' => wp_count_terms('category'),
            'plugin_version' => '1.0.0'
        ), 200);
    }
}