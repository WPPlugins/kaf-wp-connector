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

        // Başka bir eklenti veya functions.php REST API'yi tamamen kapattıysa
        // KAF kendi namespace'ini (kaf/v1) bu engellemeden muaf tutar.
        // PHP_INT_MAX önceliği: diğer tüm hook'lardan SONRA çalışır.
        // Sadece /wp-json/kaf/ yolunu etkiler, sitenin geri kalanına dokunmaz.
        add_filter('rest_authentication_errors', array($this, 'allow_kaf_namespace_through'), PHP_INT_MAX);
    }

    /**
     * REST API genel olarak kapalı olsa bile KAF namespace'ine izin ver.
     * Siteye gelen isteğin /wp-json/kaf/ için olup olmadığını kontrol eder;
     * evet ise rest_disabled hatasını null (geç) ile geçersiz kılar.
     */
    public function allow_kaf_namespace_through($result) {
        if (!is_wp_error($result)) {
            return $result;
        }
        $request_uri = $_SERVER['REQUEST_URI'] ?? '';
        if (strpos($request_uri, '/wp-json/kaf/') !== false) {
            return null; // KAF isteği — engeli kaldır
        }
        return $result; // KAF değil — diğer engelleme kararlarına dokunma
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

        // Yazar listeleme endpoint'i — Auto SEO Blog publisher author_id seçicisi için
        register_rest_route('kaf/v1', '/users', array(
            'methods' => 'GET',
            'callback' => array($this, 'get_eligible_authors'),
            'permission_callback' => array($this, 'check_api_permission')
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

		// KAF Crawler Bypass — proje token set (backend apiKey ile çağırır)
		register_rest_route('kaf/v1', '/seo-repair/project-token', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->crawler_bypass, 'set_token'),
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array(
		        'token' => array(
		            'required' => true,
		            'type' => 'string',
		            'sanitize_callback' => 'sanitize_text_field',
		            'description' => 'Backend crawler\'ın X-KAF-Project-Token header\'ına enjekte edeceği değer.'
		        )
		    )
		));

		// KAF Crawler Bypass — token temizle
		register_rest_route('kaf/v1', '/seo-repair/project-token', array(
		    'methods' => 'DELETE',
		    'callback' => array($this->main->crawler_bypass, 'clear_token'),
		    'permission_callback' => array($this, 'check_api_permission')
		));

		// KAF Crawler Bypass — durum kontrolü (bu request bypass tetikliyor mu?)
		register_rest_route('kaf/v1', '/seo-repair/crawler-bypass-check', array(
		    'methods' => 'GET',
		    'callback' => array($this->main->crawler_bypass, 'get_status'),
		    'permission_callback' => array($this, 'check_api_permission')
		));

		// KAF SEO Repair — apply-batch (9 kategori fan-out, §6.2)
		register_rest_route('kaf/v1', '/seo-repair/apply-batch', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->seo_repair_apply, 'apply_batch'),
		    'permission_callback' => array($this, 'check_api_permission')
		));

		// T15 — restore-batch: backend rollback isteğiyle batchId'ye ait mutation'ların
		// "before" değerini kaf_mutation_history'den okuyup post_meta/post_content'e geri yazar.
		// 7-gün retention: >7gün entry'ler restore edilmez, inline temizlenir.
		register_rest_route('kaf/v1', '/seo-repair/restore-batch', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->seo_repair_apply, 'restore_batch'),
		    'permission_callback' => array($this, 'check_api_permission')
		));

		// === FAZ 2.6 ===

		// §8.3 Parse-time filter config (defer/preload/mixed-content)
		register_rest_route('kaf/v1', '/seo-repair/parse-time-config', array(
		    array(
		        'methods' => 'POST',
		        'callback' => array($this->main->parse_time_filters, 'set_policy'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		    array(
		        'methods' => 'GET',
		        'callback' => array($this->main->parse_time_filters, 'get_policy'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		));

		// §8.5 Indexation control (wp_robots filter kuralları)
		register_rest_route('kaf/v1', '/seo-repair/indexation-rules', array(
		    array(
		        'methods' => 'POST',
		        'callback' => array($this->main->indexation_control, 'set_rules'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		    array(
		        'methods' => 'GET',
		        'callback' => array($this->main->indexation_control, 'get_rules'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		));

		// §8.6 Link rel policy (external nofollow / internal strip nofollow)
		register_rest_route('kaf/v1', '/seo-repair/link-rel-policy', array(
		    array(
		        'methods' => 'POST',
		        'callback' => array($this->main->link_rel_policy, 'set_policy'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		    array(
		        'methods' => 'GET',
		        'callback' => array($this->main->link_rel_policy, 'get_policy'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		));

		// §8.7 Hreflang map + lang-code
		register_rest_route('kaf/v1', '/seo-repair/hreflang-map', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->hreflang_extensions, 'set_map'),
		    'permission_callback' => array($this, 'check_api_permission')
		));
		register_rest_route('kaf/v1', '/seo-repair/lang-code', array(
		    'methods' => 'POST',
		    'callback' => array($this->main->hreflang_extensions, 'set_lang'),
		    'permission_callback' => array($this, 'check_api_permission'),
		    'args' => array('lang' => array('required' => true, 'type' => 'string'))
		));
		register_rest_route('kaf/v1', '/seo-repair/hreflang-config', array(
		    'methods' => 'GET',
		    'callback' => array($this->main->hreflang_extensions, 'get_config'),
		    'permission_callback' => array($this, 'check_api_permission')
		));

		// §8.8 Image attrs (fetchpriority + preload critical)
		register_rest_route('kaf/v1', '/seo-repair/image-attrs', array(
		    array(
		        'methods' => 'POST',
		        'callback' => array($this->main->image_attrs, 'set_policy'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		    array(
		        'methods' => 'GET',
		        'callback' => array($this->main->image_attrs, 'get_policy'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		));

		// §8.9 Redirect rules (trailing slash + custom)
		register_rest_route('kaf/v1', '/seo-repair/redirect-rules', array(
		    array(
		        'methods' => 'POST',
		        'callback' => array($this->main->redirect_rules, 'set_rules'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		    array(
		        'methods' => 'GET',
		        'callback' => array($this->main->redirect_rules, 'get_rules'),
		        'permission_callback' => array($this, 'check_api_permission')
		    ),
		));

		// §8.4 Health endpoint (FAZ 2.7)
		register_rest_route('kaf/v1', '/seo-repair/health', array(
		    'methods' => 'GET',
		    'callback' => array($this->main->health, 'get_health'),
		    'permission_callback' => array($this, 'check_api_permission')
		));

		// ── Website Management (Plugin v1.4.0+) ───────────────────────────
		// Roadmap: kaf-wp-connector-v2.md
		// Handler dosyaları: includes/website-management/{sso,users,plugins,themes,core,snippets,content,backup}.php
		// Faz A canlı (SSO + Users), Faz B/C/D stub (501 NOT_IMPLEMENTED_IN_THIS_VERSION).
		$auth = array($this, 'check_api_permission');
		$sso  = $this->main->manage_sso;
		$usr  = $this->main->manage_users;
		$plg  = $this->main->manage_plugins;
		$thm  = $this->main->manage_themes;
		$cor  = $this->main->manage_core;
		$snp  = $this->main->manage_snippets;
		$cnt  = $this->main->manage_content;
		$bkp  = $this->main->manage_backup;

		// §1 SSO — public route, token query'de doğrulanır (HMAC + nonce + 60s TTL)
		register_rest_route('kaf/v1', '/manage/sso/login', array(
		    'methods' => 'GET',
		    'callback' => array($sso, 'login'),
		    'permission_callback' => array($sso, 'check_permission')
		));

		// §1 Users CRUD (Faz A — real impl)
		// Not: kaf/v1/users (line ~198) Auto SEO Blog yazar seçicisi için ayrı bir endpoint;
		// site management user CRUD'u /manage/users altında ayrı yaşar (çakışmamak için).
		register_rest_route('kaf/v1', '/manage/users', array(
		    array('methods' => 'GET',  'callback' => array($usr, 'list_users'),   'permission_callback' => $auth),
		    array('methods' => 'POST', 'callback' => array($usr, 'create_user'),  'permission_callback' => $auth)
		));
		register_rest_route('kaf/v1', '/manage/users/(?P<id>\d+)', array(
		    array('methods' => 'PATCH',  'callback' => array($usr, 'update_user'), 'permission_callback' => $auth),
		    array('methods' => 'DELETE', 'callback' => array($usr, 'delete_user'), 'permission_callback' => $auth)
		));
		register_rest_route('kaf/v1', '/manage/users/(?P<id>\d+)/reset-password', array(
		    'methods' => 'POST',
		    'callback' => array($usr, 'reset_password'),
		    'permission_callback' => $auth
		));

		// §2 Plugins (Faz B — stub, plugin v1.5.0+'da gerçek)
		register_rest_route('kaf/v1', '/manage/plugins',           array('methods' => 'GET',  'callback' => array($plg, 'list_plugins'),    'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/plugins/abandoned', array('methods' => 'GET',  'callback' => array($plg, 'list_abandoned'),  'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/plugins/install',   array('methods' => 'POST', 'callback' => array($plg, 'install_plugin'),  'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/plugins/(?P<slug>[A-Za-z0-9_\-\/.]+)/(?P<action>activate|deactivate)', array('methods' => 'POST',   'callback' => array($plg, 'toggle_plugin'),     'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/plugins/(?P<slug>[A-Za-z0-9_\-\/.]+)',              array('methods' => 'DELETE', 'callback' => array($plg, 'delete_plugin'),     'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/plugins/(?P<slug>[A-Za-z0-9_\-\/.]+)/update',       array('methods' => 'POST',   'callback' => array($plg, 'update_plugin'),     'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/plugins/(?P<slug>[A-Za-z0-9_\-\/.]+)/auto-update',  array('methods' => 'POST',   'callback' => array($plg, 'set_auto_update'),   'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/plugins/(?P<slug>[A-Za-z0-9_\-\/.]+)/lock',         array('methods' => 'POST',   'callback' => array($plg, 'set_version_lock'),  'permission_callback' => $auth));

		// §2 Themes (Faz B — stub)
		register_rest_route('kaf/v1', '/manage/themes',                                            array('methods' => 'GET',    'callback' => array($thm, 'list_themes'),    'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/themes/install',                                    array('methods' => 'POST',   'callback' => array($thm, 'install_theme'),  'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/themes/(?P<slug>[A-Za-z0-9_\-]+)/activate',         array('methods' => 'POST',   'callback' => array($thm, 'activate_theme'), 'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/themes/(?P<slug>[A-Za-z0-9_\-]+)',                  array('methods' => 'DELETE', 'callback' => array($thm, 'delete_theme'),   'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/themes/(?P<slug>[A-Za-z0-9_\-]+)/update',           array('methods' => 'POST',   'callback' => array($thm, 'update_theme'),   'permission_callback' => $auth));

		// §3 WP Core + Snippets (Faz C — stub)
		register_rest_route('kaf/v1', '/manage/core/info',                  array('methods' => 'GET',  'callback' => array($cor, 'get_info'),             'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/core/update',                array('methods' => 'POST', 'callback' => array($cor, 'update_core'),          'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/core/translations/update',   array('methods' => 'POST', 'callback' => array($cor, 'update_translations'),  'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/core/db-upgrade',            array('methods' => 'POST', 'callback' => array($cor, 'db_upgrade'),           'permission_callback' => $auth));

		register_rest_route('kaf/v1', '/manage/snippets', array(
		    array('methods' => 'GET',  'callback' => array($snp, 'list_snippets'),  'permission_callback' => $auth),
		    array('methods' => 'POST', 'callback' => array($snp, 'create_snippet'), 'permission_callback' => $auth)
		));
		register_rest_route('kaf/v1', '/manage/snippets/(?P<id>\d+)', array(
		    array('methods' => 'PATCH',  'callback' => array($snp, 'update_snippet'), 'permission_callback' => $auth),
		    array('methods' => 'DELETE', 'callback' => array($snp, 'delete_snippet'), 'permission_callback' => $auth)
		));

		// §5 İçerik + Yedekleme (Faz D — stub)
		register_rest_route('kaf/v1', '/manage/content/posts',                  array('methods' => 'GET',   'callback' => array($cnt, 'list_posts'),         'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/content/posts/(?P<id>\d+)',      array('methods' => 'PATCH', 'callback' => array($cnt, 'update_post_status'), 'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/content/posts/bulk-delete',      array('methods' => 'POST',  'callback' => array($cnt, 'bulk_delete_posts'),  'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/backup/status',                  array('methods' => 'GET',   'callback' => array($bkp, 'get_status'),         'permission_callback' => $auth));
		register_rest_route('kaf/v1', '/manage/backup/trigger',                 array('methods' => 'POST',  'callback' => array($bkp, 'trigger'),            'permission_callback' => $auth));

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
    
    // Auto SEO Blog publisher post_author seçicisi için yayınlayabilen kullanıcılar.
    // Capability: 'publish_posts' → administrator, editor, author rolleri (subscriber/contributor hariç).
    public function get_eligible_authors() {
        $users = get_users(array(
            'capability__in' => array('administrator', 'editor', 'author'),
            'orderby' => 'display_name',
            'order' => 'ASC',
            'number' => 200, // sağlık sınırı
            'fields' => array('ID', 'user_login', 'display_name', 'user_email')
        ));

        $data = array();
        foreach ($users as $u) {
            $data[] = array(
                'id' => (int) $u->ID,
                'login' => $u->user_login,
                'display_name' => $u->display_name,
                'email' => $u->user_email
            );
        }

        return new WP_REST_Response($data, 200);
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
        // FAZ 2.8 E2E fix: plugin_version dinamik (get_plugin_data) — önceden hardcoded '1.0.0'
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugin_data = get_plugin_data(plugin_dir_path(__FILE__) . '../KAF_Connector.php', false, false);
        return new WP_REST_Response(array(
            'success' => true,
            'site_name' => get_bloginfo('name'),
            'site_url' => get_site_url(),
            'wordpress_version' => get_bloginfo('version'),
            'theme' => wp_get_theme()->get('Name'),
            'post_count' => wp_count_posts()->publish,
            'page_count' => wp_count_posts('page')->publish,
            'category_count' => wp_count_terms('category'),
            'plugin_version' => isset($plugin_data['Version']) ? $plugin_data['Version'] : 'unknown'
        ), 200);
    }
}