<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Media {
    const OPTIMIZED_SUBDIR = 'kaf-optimized';

    private $main;

    public function __construct($main) {
        $this->main = $main;
    }

    public static function local_path_for_url($src) {
        if (!is_string($src) || $src === '') return '';
        $upload = wp_upload_dir();
        if (empty($upload['baseurl']) || empty($upload['basedir'])) return '';
        $normalized = preg_replace('#^https?://#i', '//', $src);
        $baseurl = preg_replace('#^https?://#i', '//', $upload['baseurl']);
        if (strpos($normalized, $baseurl) !== 0) return '';
        $relative = ltrim(substr($normalized, strlen($baseurl)), '/');
        $relative = explode('?', $relative);
        $relative = $relative[0];
        if ($relative === '' || strpos($relative, '..') !== false) return '';
        if (strpos($relative, self::OPTIMIZED_SUBDIR . '/') === 0) return '';
        $path = trailingslashit($upload['basedir']) . $relative;
        return file_exists($path) ? $path : '';
    }

    public static function build_optimized($src, $max_w, $max_h) {
        $max_w = (int) $max_w;
        $max_h = (int) $max_h;
        if ($max_w <= 0 || $max_h <= 0) return false;

        $file = self::local_path_for_url($src);
        if ($file === '') return false;

        $upload = wp_upload_dir();
        $dir = trailingslashit($upload['basedir']) . self::OPTIMIZED_SUBDIR;
        if (!wp_mkdir_p($dir)) return false;

        $editor = wp_get_image_editor($file);
        if (is_wp_error($editor)) return false;

        $mime = 'image/webp';
        if (!method_exists($editor, 'supports_mime_type') || !$editor->supports_mime_type($mime)) {
            $mime = (string) wp_check_filetype(basename($file))['type'];
            if ($mime === '') return false;
        }
        $ext = $mime === 'image/webp' ? 'webp' : pathinfo($file, PATHINFO_EXTENSION);
        if ($ext === '') return false;

        $name = 'kaf-' . md5($file . '|' . $max_w . 'x' . $max_h . '|' . $mime) . '.' . $ext;
        $target = trailingslashit($dir) . $name;
        $url = trailingslashit($upload['baseurl']) . self::OPTIMIZED_SUBDIR . '/' . $name;

        if (file_exists($target)) {
            $size = @getimagesize($target);
            if (is_array($size)) {
                return array('url' => $url, 'width' => (int) $size[0], 'height' => (int) $size[1]);
            }
            wp_delete_file($target);
        }

        $resized = $editor->resize($max_w, $max_h, false);
        if (is_wp_error($resized)) return false;

        $saved = $editor->save($target, $mime);
        if (is_wp_error($saved) || empty($saved['path']) || !file_exists($saved['path'])) return false;

        if (filesize($saved['path']) >= filesize($file)) {
            wp_delete_file($saved['path']);
            return false;
        }

        return array(
            'url'    => trailingslashit($upload['baseurl']) . self::OPTIMIZED_SUBDIR . '/' . basename($saved['path']),
            'width'  => (int) $saved['width'],
            'height' => (int) $saved['height'],
        );
    }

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

        $upload = wp_handle_upload($files['file'], array('test_form' => false));

        if (isset($upload['error'])) {
            return new WP_Error(
                'upload_error',
                $upload['error'],
                array('status' => 400)
            );
        }

        $attachment = array(
            'post_mime_type' => $upload['type'],
            'post_title' => sanitize_file_name($files['file']['name']),
            'post_content' => '',
            'post_status' => 'inherit'
        );

        $attach_id = wp_insert_attachment($attachment, $upload['file']);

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
