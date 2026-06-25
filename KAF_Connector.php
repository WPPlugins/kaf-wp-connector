<?php
/*
Plugin Name: KAF WP Connector
Plugin URI: https://kaf.simur.org/wordpress-connector
Description: WordPress sitelerinizi KAF Panel ile yönetin
Version: 1.4.11
Author: KAF - Danq3R
License: GPL2
Text Domain: kaf-wp-connector
Domain Path: /languages
*/

// Direkt erişimi engelle
if (!defined('ABSPATH')) {
    exit;
}

// Gerekli dosyaları dahil et
require_once plugin_dir_path(__FILE__) . 'includes/api.php';
require_once plugin_dir_path(__FILE__) . 'includes/content.php';
require_once plugin_dir_path(__FILE__) . 'includes/media.php';
require_once plugin_dir_path(__FILE__) . 'includes/admin.php';
require_once plugin_dir_path(__FILE__) . 'includes/sitemap.php';
require_once plugin_dir_path(__FILE__) . 'includes/robots.php';
require_once plugin_dir_path(__FILE__) . 'includes/crawler_bypass.php';
require_once plugin_dir_path(__FILE__) . 'includes/seo_repair_apply.php';
require_once plugin_dir_path(__FILE__) . 'includes/parse_time_filters.php';
require_once plugin_dir_path(__FILE__) . 'includes/indexation_control.php';
require_once plugin_dir_path(__FILE__) . 'includes/link_rel_policy.php';
require_once plugin_dir_path(__FILE__) . 'includes/hreflang_extensions.php';
require_once plugin_dir_path(__FILE__) . 'includes/image_attrs.php';
require_once plugin_dir_path(__FILE__) . 'includes/redirect_rules.php';
require_once plugin_dir_path(__FILE__) . 'includes/health.php';
require_once plugin_dir_path(__FILE__) . 'includes/history.php';
require_once plugin_dir_path(__FILE__) . 'includes/policies.php';
require_once plugin_dir_path(__FILE__) . 'includes/kaf_ai_content_list.php';
require_once plugin_dir_path(__FILE__) . 'includes/rollback.php';
require_once plugin_dir_path(__FILE__) . 'includes/site_mutation_log.php';
require_once plugin_dir_path(__FILE__) . 'includes/redirect_list.php';
require_once plugin_dir_path(__FILE__) . 'includes/internal_links_list.php';
// Website Management (Plugin v1.4.0+) — kaf-wp-connector-v2.md
// Faz A canlı (SSO + Users); Faz B/C/D stub (501 NOT_IMPLEMENTED_IN_THIS_VERSION).
require_once plugin_dir_path(__FILE__) . 'includes/website-management/_stub.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/sso.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/users.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/plugins.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/themes.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/core.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/snippets.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/content.php';
require_once plugin_dir_path(__FILE__) . 'includes/website-management/backup.php';

class KAF_Connector {

    public $option_name = 'kaf_connection_code';
    public $api;
    public $content;
    public $media;
    public $admin;
    public $sitemap;
    public $crawler_bypass;
    public $seo_repair_apply;
    public $parse_time_filters;
    public $indexation_control;
    public $link_rel_policy;
    public $hreflang_extensions;
    public $image_attrs;
    public $redirect_rules;
    public $health;
    public $history;
    public $policies;
    public $ai_content_list;
    public $rollback;
    public $site_mutation_log;
    public $redirect_list;
    public $internal_links_list;
    // Website Management — kaf-wp-connector-v2.md
    public $manage_sso;
    public $manage_users;
    public $manage_plugins;
    public $manage_themes;
    public $manage_core;
    public $manage_snippets;
    public $manage_content;
    public $manage_backup;

    public function __construct() {
        // Alt sınıfları başlat — crawler_bypass önce instantiate edilmeli
        // çünkü diğer filter'lar is_crawler_request() çağırır.
        $this->crawler_bypass = new KAF_Crawler_Bypass($this);
        $this->api = new KAF_API($this);
        $this->content = new KAF_Content($this);
        $this->media = new KAF_Media($this);
        $this->admin = new KAF_Admin($this);
        $this->sitemap = new KAF_Sitemap($this);
        $this->robots = new KAF_Robots($this);
        $this->seo_repair_apply = new KAF_SEO_Repair_Apply($this);
        // FAZ 2.6 — §8.3/8.5/8.6/8.7/8.8/8.9 filter'lar
        $this->parse_time_filters = new KAF_Parse_Time_Filters($this);
        $this->indexation_control = new KAF_Indexation_Control($this);
        $this->link_rel_policy = new KAF_Link_Rel_Policy($this);
        $this->hreflang_extensions = new KAF_Hreflang_Extensions($this);
        $this->image_attrs = new KAF_Image_Attrs($this);
        $this->redirect_rules = new KAF_Redirect_Rules($this);
        $this->health = new KAF_Health($this);
        $this->history = new KAF_History($this);
        $this->ai_content_list = new KAF_AI_Content_List($this);
        $this->policies = new KAF_Policies($this);
        $this->rollback = new KAF_Rollback($this);
        $this->site_mutation_log = new KAF_Site_Mutation_Log($this);
        $this->redirect_list = new KAF_Redirect_List($this);
        $this->internal_links_list = new KAF_Internal_Links_List($this);
        // Website Management handler'ları — kaf-wp-connector-v2.md
        // Routes: includes/api.php (kaf/v1/manage/* prefix)
        $this->manage_sso      = new KAF_Manage_SSO($this);
        $this->manage_users    = new KAF_Manage_Users($this);
        $this->manage_plugins  = new KAF_Manage_Plugins($this);
        $this->manage_themes   = new KAF_Manage_Themes($this);
        $this->manage_core     = new KAF_Manage_Core($this);
        $this->manage_snippets = new KAF_Manage_Snippets($this);
        $this->manage_content  = new KAF_Manage_Content($this);
        $this->manage_backup   = new KAF_Manage_Backup($this);
        
        // Temel hook'ları ekle
        add_action('init', array($this, 'load_textdomain'));
        // v1.4.5 — silent update'te de self-enable garantili: `init` her admin page
        // load'da çalışır, idempotent (zaten listede ise dokunmaz). Activation hook
        // sadece deactivate→activate'te tetiklendiği için manuel "Update Now" veya
        // WP auto-update sonrası tetiklenmiyordu — bu satır o boşluğu kapatır.
        add_action('init', 'kaf_self_enable_auto_update');
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_theme_support('post-thumbnails');
    }

    public function load_textdomain() {
        load_plugin_textdomain(
            'kaf-wp-connector',
            false,
            dirname(plugin_basename(__FILE__)) . '/languages/'
        );
    }

    // Ayarları kaydetme
    public function register_settings() {
        register_setting(
            'kaf_connector_options',
            $this->option_name,
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            )
        );
    }

    // JavaScript & CSS dosyalarını yükleme
    public function enqueue_scripts($hook) {
        // KAF Connector ana sayfa + alt menü sayfaları
        $kaf_hooks = array(
            'toplevel_page_kaf-connector',
            'kaf-connector_page_kaf-connector-history',
            'kaf-connector_page_kaf-connector-policies',
            'kaf-connector_page_kaf-connector-site-log',
            'kaf-connector_page_kaf-connector-redirects',
            'kaf-connector_page_kaf-connector-internal-links',
            'kaf-connector_page_kaf-connector-ai-content',
        );
        if (!in_array($hook, $kaf_hooks, true)) {
            return;
        }
        $css_path = plugin_dir_path(__FILE__) . 'css/kaf-connector.css';
        $js_path  = plugin_dir_path(__FILE__) . 'js/kaf-connector.js';
        $css_ver  = file_exists($css_path) ? filemtime($css_path) : '1.0';
        $js_ver   = file_exists($js_path)  ? filemtime($js_path)  : '1.0';

        wp_enqueue_style('dashicons');
        wp_enqueue_style('kaf-connector', plugins_url('css/kaf-connector.css', __FILE__), array(), $css_ver);
        wp_enqueue_script('kaf-connector', plugins_url('js/kaf-connector.js', __FILE__), array('jquery'), $js_ver, true);
        wp_localize_script('kaf-connector', 'kafConnector', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('kaf_connector_nonce')
        ));
    }
}

// Plugin'i başlat
$kaf_connector = new KAF_Connector();

/**
 * v1.4.4 — KAF Connector kendisini WP'nin native auto-update listesine ekler.
 * Bu sayede gelecek SVN release'lerinde site sahibi elle "Enable auto-updates"
 * tıklamasa bile plugin otomatik güncellenir. Kullanıcı WP-admin → Plugins
 * sayfasından her zaman "Disable auto-updates" linki ile kapatabilir.
 *
 * Idempotent: zaten listede ise dokunmaz. Activation hook (yeni kurulum) +
 * verify_connection success (mevcut kurulum) iki noktada çağrılır.
 */
function kaf_self_enable_auto_update() {
    $self = plugin_basename(__FILE__); // örn. "kaf-wp-connector/KAF_Connector.php"
    $list = (array) get_site_option('auto_update_plugins', array());
    if (!in_array($self, $list, true)) {
        $list[] = $self;
        update_site_option('auto_update_plugins', $list);
    }
}

register_activation_hook(__FILE__, 'kaf_self_enable_auto_update');