<?php
// Direkt erişimi engelle
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Admin {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
        
        // Admin menüsü ve AJAX işlemleri için hook'lar
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('wp_ajax_kaf_verify_connection', array($this, 'verify_connection'));
        add_action('wp_ajax_kaf_disconnect', array($this, 'disconnect'));
    }
    
    // Admin menüsü ekleme
    public function add_admin_menu() {
        add_menu_page(
            'KAF Connector', // Sayfa başlığı
            'KAF Connector', // Menü başlığı
            'manage_options', // Gerekli yetki
            'kaf-connector', // Menü slug
            array($this, 'admin_page'), // İçerik fonksiyonu
            'dashicons-admin-plugins' // İkon
        );
    }
    
    // Admin sayfası içeriği
    public function admin_page() {
        $connection_code = get_option($this->main->option_name);
        $is_connected = !empty($connection_code);
        ?>
        <div class="wrap">
            <h1>KAF Connector</h1>
            <div class="kaf-connector-content">
                <?php if($is_connected): ?>
                    <div class="notice notice-success">
                        <p>KAF Panel ile bağlantı kuruldu!</p>
                    </div>
                    <button class="button button-secondary" id="kaf-disconnect">Bağlantıyı Kes</button>
                <?php else: ?>
                    <p>KAF Panel ile bağlantı kurmak için eşleştirme kodunu giriniz:</p>
                    <input type="text" id="kaf_connection_code" name="kaf_connection_code">
                    <button class="button button-primary" id="kaf-connect">Bağlan</button>
                <?php endif; ?>
                <div id="kaf-message"></div>
            </div>
        </div>
        <?php
    }
    
    // Bağlantı doğrulama fonksiyonu
    public function verify_connection() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');
        
        $code = sanitize_text_field($_POST['code']);
        
        if(empty($code)) {
            wp_send_json_error('Kod boş olamaz.');
            return;
        }

        // Kodu kaydet
        update_option($this->main->option_name, $code);
        wp_send_json_success();
    }

    // Bağlantıyı kesme fonksiyonu
    public function disconnect() {
        check_ajax_referer('kaf_connector_nonce', 'nonce');
        delete_option($this->main->option_name);
        wp_send_json_success();
    }
}