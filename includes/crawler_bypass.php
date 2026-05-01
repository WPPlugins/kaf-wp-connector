<?php
// wp-plugins/kaf-wp-connector/includes/crawler_bypass.php
// KAF crawler bypass altyapısı.
// Backend crawler (single_crawler.engine.js) her request'e `X-KAF-Project-Token`
// header'ı enjekte eder. Plugin'in mutation filter'ları bu request geldiğinde
// is_crawler_request() = true görür ve raw içeriği döndürür; böylece audit
// skoru pixel/WP mutation'larıyla maskelenmeden kök nedeni ölçer
// (development-rules.md §7.2 Health Score + KAF Koruması).

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Crawler_Bypass {
    private $main;
    public $token_option = 'kaf_project_token';

    public function __construct($main) {
        $this->main = $main;
    }

    public function is_crawler_request() {
        $expected = get_option($this->token_option);
        if (empty($expected)) {
            return false;
        }
        $header = isset($_SERVER['HTTP_X_KAF_PROJECT_TOKEN'])
            ? $_SERVER['HTTP_X_KAF_PROJECT_TOKEN']
            : '';
        if (empty($header)) {
            return false;
        }
        return hash_equals((string) $expected, (string) $header);
    }

    public function set_token($request) {
        $token = sanitize_text_field($request->get_param('token'));
        if (empty($token)) {
            return new WP_Error('invalid_token', 'Token boş olamaz.', array('status' => 400));
        }
        update_option($this->token_option, $token);
        return array(
            'success' => true,
            'message' => 'Crawler bypass token güncellendi.',
        );
    }

    public function clear_token($request) {
        delete_option($this->token_option);
        return array(
            'success' => true,
            'message' => 'Crawler bypass token silindi.',
        );
    }

    public function get_status($request) {
        return array(
            'success' => true,
            'token_configured' => !empty(get_option($this->token_option)),
            'bypass_active_for_this_request' => $this->is_crawler_request(),
        );
    }
}
