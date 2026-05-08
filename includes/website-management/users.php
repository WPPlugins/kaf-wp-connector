<?php
/**
 * KAF WP Connector — Website Management: WP Kullanıcı Yönetimi
 * Roadmap: MD-Files/kaf-wp-connector-v2.md §1
 *
 * Site WP kullanıcılarını KAF panelden listele/oluştur/güncelle/şifre sıfırla/sil.
 * Plugin v1.4.0+ ile aktif (Faz A).
 *
 * Endpoint: kaf/v1/manage/users (route registration: includes/api.php)
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Users {
    private $main;

    public function __construct($main) {
        $this->main = $main;
    }

    public function list_users(WP_REST_Request $request) {
        $page    = max(1, intval($request->get_param('page') ?: 1));
        $perPage = min(200, max(10, intval($request->get_param('per_page') ?: 50)));
        $search  = trim((string)($request->get_param('search') ?: ''));

        $args = array(
            'number' => $perPage,
            'paged'  => $page,
            'orderby'=> 'registered',
            'order'  => 'DESC',
        );
        if ($search !== '') $args['search'] = '*' . $search . '*';
        $users = get_users($args);
        $total = count_users();

        $data = array();
        foreach ($users as $u) {
            $data[] = $this->user_to_array($u);
        }
        return new WP_REST_Response(array(
            'users' => $data,
            'pagination' => array(
                'page' => $page,
                'per_page' => $perPage,
                'total' => intval($total['total_users'] ?? count($data)),
                'roles_summary' => array_map('intval', $total['avail_roles'] ?? array())
            )
        ), 200);
    }

    public function create_user(WP_REST_Request $request) {
        $body = $request->get_json_params() ?: $request->get_params();
        $login = sanitize_user($body['user_login'] ?? $body['username'] ?? '', true);
        $email = sanitize_email($body['user_email'] ?? $body['email'] ?? '');
        $role  = sanitize_text_field($body['role'] ?? 'subscriber');
        $password = isset($body['password']) ? (string)$body['password'] : wp_generate_password(20, true, true);

        if (!$login || !$email) {
            return new WP_REST_Response(array('error' => 'login_email_required'), 400);
        }
        if (username_exists($login) || email_exists($email)) {
            return new WP_REST_Response(array('error' => 'user_exists'), 409);
        }

        $user_id = wp_insert_user(array(
            'user_login' => $login,
            'user_email' => $email,
            'user_pass'  => $password,
            'role'       => $role,
            'first_name' => sanitize_text_field($body['first_name'] ?? ''),
            'last_name'  => sanitize_text_field($body['last_name'] ?? '')
        ));
        if (is_wp_error($user_id)) {
            return new WP_REST_Response(array('error' => 'wp_insert_user_failed', 'detail' => $user_id->get_error_message()), 500);
        }

        $user = get_user_by('id', $user_id);
        return new WP_REST_Response(array(
            'user' => $this->user_to_array($user),
            'generated_password' => empty($body['password']) ? $password : null
        ), 201);
    }

    public function update_user(WP_REST_Request $request) {
        $id = intval($request['id']);
        $user = get_user_by('id', $id);
        if (!$user) return new WP_REST_Response(array('error' => 'user_not_found'), 404);

        $body = $request->get_json_params() ?: $request->get_params();
        $update = array('ID' => $id);
        if (!empty($body['user_email']))   $update['user_email']   = sanitize_email($body['user_email']);
        if (!empty($body['first_name']))   $update['first_name']   = sanitize_text_field($body['first_name']);
        if (!empty($body['last_name']))    $update['last_name']    = sanitize_text_field($body['last_name']);
        if (!empty($body['display_name'])) $update['display_name'] = sanitize_text_field($body['display_name']);

        if (!empty($body['role'])) {
            $user->set_role(sanitize_text_field($body['role']));
        }

        $res = wp_update_user($update);
        if (is_wp_error($res)) {
            return new WP_REST_Response(array('error' => 'wp_update_user_failed', 'detail' => $res->get_error_message()), 500);
        }
        $user = get_user_by('id', $id);
        return new WP_REST_Response(array('user' => $this->user_to_array($user)), 200);
    }

    public function reset_password(WP_REST_Request $request) {
        $id = intval($request['id']);
        $user = get_user_by('id', $id);
        if (!$user) return new WP_REST_Response(array('error' => 'user_not_found'), 404);

        $body = $request->get_json_params() ?: $request->get_params();

        // Mod 1: KAF panelden yeni şifre direkt gönderildiyse
        if (!empty($body['new_password'])) {
            wp_set_password((string)$body['new_password'], $id);
            return new WP_REST_Response(array('mode' => 'direct_set'), 200);
        }

        // Mod 2: Standart "şifremi unuttum" mailini tetikle
        if (!function_exists('retrieve_password')) {
            require_once ABSPATH . 'wp-login.php';
        }
        $key = get_password_reset_key($user);
        if (is_wp_error($key)) {
            return new WP_REST_Response(array('error' => 'reset_key_failed', 'detail' => $key->get_error_message()), 500);
        }
        $message  = __('Şifrenizi sıfırlamak için aşağıdaki linke tıklayın:', 'kaf-wp-connector') . "\r\n\r\n";
        $message .= network_site_url("wp-login.php?action=rp&key=$key&login=" . rawurlencode($user->user_login), 'login') . "\r\n";
        wp_mail($user->user_email, sprintf('[%s] Şifre sıfırlama', wp_specialchars_decode(get_option('blogname'), ENT_QUOTES)), $message);
        return new WP_REST_Response(array('mode' => 'reset_email_sent'), 200);
    }

    public function delete_user(WP_REST_Request $request) {
        if (!function_exists('wp_delete_user')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }
        $id = intval($request['id']);
        $reassign = $request->get_param('reassign');
        $reassign = $reassign ? intval($reassign) : null;

        if ($id === get_current_user_id()) {
            return new WP_REST_Response(array('error' => 'cannot_delete_self_via_sso'), 400);
        }
        $user = get_user_by('id', $id);
        if (!$user) return new WP_REST_Response(array('error' => 'user_not_found'), 404);

        $ok = wp_delete_user($id, $reassign);
        if (!$ok) return new WP_REST_Response(array('error' => 'delete_failed'), 500);
        return new WP_REST_Response(array('deleted' => $id, 'reassigned_to' => $reassign), 200);
    }

    private function user_to_array($u) {
        return array(
            'id' => intval($u->ID),
            'user_login' => $u->user_login,
            'user_email' => $u->user_email,
            'display_name' => $u->display_name,
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'roles' => array_values((array)$u->roles),
            'user_registered' => $u->user_registered,
        );
    }
}
