<?php
// Direkt erişimi engelle
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Media {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
    }
    
    // Medya yükleme
    public function upload_media($request) {
        if (!function_exists('wp_handle_upload')) {
            require_once(ABSPATH . 'wp-admin/includes/file.php');
        }
        if (!function_exists('wp_generate_attachment_metadata')) {
            require_once(ABSPATH . 'wp-admin/includes/image.php');
        }
        if (!function_exists('media_handle_upload')) {
            require_once(ABSPATH . 'wp-admin/includes/media.php');
        }

        $files = $request->get_file_params();
        
        if (empty($files['file'])) {
            return new WP_Error(
                'no_file',
                'Dosya yüklenemedi',
                array('status' => 400)
            );
        }

        // Dosya yükleme işlemi
        $upload = wp_handle_upload($files['file'], array('test_form' => false));

        if (isset($upload['error'])) {
            return new WP_Error(
                'upload_error',
                $upload['error'],
                array('status' => 400)
            );
        }

        // Medya kütüphanesine ekleme
        $attachment = array(
            'post_mime_type' => $upload['type'],
            'post_title' => sanitize_file_name($files['file']['name']),
            'post_content' => '',
            'post_status' => 'inherit'
        );

        $attach_id = wp_insert_attachment($attachment, $upload['file']);

        // Resim boyutlarını oluştur
        $attach_data = wp_generate_attachment_metadata($attach_id, $upload['file']);
        wp_update_attachment_metadata($attach_id, $attach_data);

        return new WP_REST_Response(array(
            'success' => true,
            'media_id' => $attach_id,
            'url' => wp_get_attachment_url($attach_id),
            'message' => 'Medya başarıyla yüklendi'
        ), 201);
    }
}