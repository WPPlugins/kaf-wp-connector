<?php
/*
Plugin Name: KAF WP Connector
Plugin URI: https://kaf.simur.org/plugins/wordpress
Description: WordPress sitelerinizi KAF Panel ile yönetin
Version: 1.1.0
Author: KAF - Danq3R
License: GPL2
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

class KAF_Connector {
    
    public $option_name = 'kaf_connection_code';
    public $api;
    public $content;
    public $media;
    public $admin;
    public $sitemap;

    public function __construct() {
        // Alt sınıfları başlat
        $this->api = new KAF_API($this);
        $this->content = new KAF_Content($this);
        $this->media = new KAF_Media($this);
        $this->admin = new KAF_Admin($this);
        $this->sitemap = new KAF_Sitemap($this);
        $this->robots = new KAF_Robots($this);
        
        // Temel hook'ları ekle
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_theme_support('post-thumbnails');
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

    // JavaScript dosyasını yükleme
    public function enqueue_scripts($hook) {
        if('toplevel_page_kaf-connector' !== $hook) {
            return;
        }
        wp_enqueue_script('kaf-connector', plugins_url('js/kaf-connector.js', __FILE__), array('jquery'), '1.0', true);
        wp_localize_script('kaf-connector', 'kafConnector', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('kaf_connector_nonce')
        ));
    }
}

// Plugin'i başlat
$kaf_connector = new KAF_Connector();