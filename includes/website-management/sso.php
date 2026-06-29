<?php
/**
 * KAF WP Connector — Website Management: SSO (One-Click WP Admin Login)
 * Roadmap: MD-Files/kaf-wp-connector-v2.md §1
 *
 * KAF panelinden "WP Admin'e Git" tıklandığında HMAC-imzalı tek kullanımlık token ile
 * WordPress yönetici paneline şifresiz giriş. Token TTL 60s + nonce replay koruma.
 * Backend: backend/services/wordpress-manage.service.js#buildSsoRedirectUrl
 *
 * Plugin v1.4.0+ ile aktif.
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_SSO {
    private $main;

    const NONCE_TTL_SECONDS = 60;
    const NONCE_STORE_KEY = 'kaf_used_sso_nonces';

    public function __construct($main) {
        $this->main = $main;
    }

    /** SSO route public; token query'de doğrulanır. */
    public function check_permission() { return true; }

    public function login(WP_REST_Request $request) {
        $token = $request->get_param('token');
        if (empty($token)) return $this->fail('missing_token');

        $code = get_option($this->main->option_name);
        if (empty($code)) return $this->fail('plugin_not_connected');

        $parts = explode('.', $token);
        if (count($parts) !== 2) return $this->fail('malformed_token');
        list($payload_b64, $sig_b64) = $parts;

        // HMAC doğrula
        $expected = $this->base64url_encode(hash_hmac('sha256', $payload_b64, $code, true));
        if (!hash_equals($expected, $sig_b64)) return $this->fail('signature_invalid');

        // Payload decode + validate
        $raw = $this->base64url_decode($payload_b64);
        $payload = json_decode($raw, true);
        if (!is_array($payload)) return $this->fail('malformed_payload');

        $now = time();
        if (empty($payload['exp']) || $payload['exp'] < $now) return $this->fail('token_expired');
        if (empty($payload['iat']) || $payload['iat'] > $now + 30) return $this->fail('token_iat_in_future');
        if (empty($payload['nonce']) || !preg_match('/^[A-Za-z0-9]{8,64}$/', $payload['nonce'])) {
            return $this->fail('nonce_invalid');
        }

        // Replay koruma
        if ($this->is_nonce_used($payload['nonce'])) return $this->fail('nonce_replay');
        $this->mark_nonce_used($payload['nonce'], $now);

        // Kullanıcı seç — KAF panelinden gelen her yönetim oturumu TAM YETKİYLE açar.
        // Token'daki email ile WP user eşlemesi YAPILMAZ: o email WP'de düşük yetkili bir
        // kullanıcıya (örn. subscriber) denk gelebilir ve kısıtlı admin paneli açardı.
        // Her zaman site'ın ilk administrator'ı ile giriş yapılır.
        // payload.sub yalnızca HMAC imza doğrulaması için taşınır; rol kararını etkilemez.
        $admins = get_users(array(
            'role'    => 'administrator',
            'number'  => 1,
            'orderby' => 'ID',
            'order'   => 'ASC',
        ));
        $user = !empty($admins) ? $admins[0] : null;
        if (!$user) return $this->fail('no_admin_user');

        // Cookie set + redirect
        wp_clear_auth_cookie();
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, false, is_ssl());
        do_action('wp_login', $user->user_login, $user);

        wp_safe_redirect(admin_url());
        exit;
    }

    private function fail($reason) {
        return new WP_REST_Response(
            array('success' => false, 'reason' => $reason),
            401
        );
    }

    private function base64url_encode($raw) {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function base64url_decode($s) {
        $pad = strlen($s) % 4;
        if ($pad) $s .= str_repeat('=', 4 - $pad);
        return base64_decode(strtr($s, '-_', '+/'));
    }

    private function load_used_nonces() {
        $store = get_option(self::NONCE_STORE_KEY, array());
        if (!is_array($store)) return array();
        $now = time();
        return array_filter($store, function($t) use ($now) {
            return ($now - intval($t)) <= self::NONCE_TTL_SECONDS;
        });
    }

    private function is_nonce_used($nonce) {
        $store = $this->load_used_nonces();
        return isset($store[$nonce]);
    }

    private function mark_nonce_used($nonce, $time) {
        $store = $this->load_used_nonces();
        $store[$nonce] = $time;
        update_option(self::NONCE_STORE_KEY, $store, false);
    }
}
