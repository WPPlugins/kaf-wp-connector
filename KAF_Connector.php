<?php
/*
Plugin Name: KAF WP Connector
Plugin URI: https://kaf.simur.org/plugins/wordpress
Description: WordPress sitelerinizi KAF Panel ile yönetin
Version: 1.3.0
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
require_once plugin_dir_path(__FILE__) . 'includes/rollback.php';
require_once plugin_dir_path(__FILE__) . 'includes/site_mutation_log.php';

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
    public $rollback;
    public $site_mutation_log;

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
        $this->policies = new KAF_Policies($this);
        $this->rollback = new KAF_Rollback($this);
        $this->site_mutation_log = new KAF_Site_Mutation_Log($this);
        
        // Temel hook'ları ekle
        add_action('init', array($this, 'load_textdomain'));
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