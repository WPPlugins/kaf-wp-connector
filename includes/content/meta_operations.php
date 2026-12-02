<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Meta_Operations {
    private $main;

    public function __construct($main) {
        $this->main = $main;
    }

    public static function is_home_url($url) {
        $home = home_url();
        $with = trailingslashit($url);
        $without = untrailingslashit($url);
        return $with === trailingslashit($home)
            || $without === untrailingslashit($home)
            || $with === untrailingslashit($home) . '/'
            || $without === rtrim(trailingslashit($home), '/');
    }

    public static function find_post_by_path($url) {
        $parsed_url = wp_parse_url($url);
        $path = isset($parsed_url['path']) ? $parsed_url['path'] : '';
        if (empty($path)) return 0;
        global $wpdb;
        return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND (post_name = %s OR post_name = %s)",
                trim($path, '/'),
                basename($path)
            )
        );
    }

    public static function front_page_id() {
        if (get_option('show_on_front') === 'page' && (int) get_option('page_on_front') > 0) {
            return (int) get_option('page_on_front');
        }
        return 0;
    }

    public function update_title($request) {
        $params = $request->get_params();
        $url = isset($params['url']) ? esc_url_raw((string) $params['url']) : '';
        $new_title = isset($params['new_title']) ? KAF_SEO_Repair_Apply::clean_text($params['new_title']) : '';

        if (empty($url) || empty($new_title)) {
            return new WP_Error('missing_params', 'URL ve yeni başlık gereklidir', array('status' => 400));
        }

        $url = trailingslashit($url);
        $post_id = KAF_Content::resolve_post_id_for_url($url);

        if (!$post_id && self::is_home_url($url)) {
            $post_id = self::front_page_id();
            if (!$post_id) {
                update_option('blogname', $new_title);

                if (defined('WPSEO_VERSION')) {
                    update_option('wpseo_titles', array_merge(
                        (array) get_option('wpseo_titles'),
                        array('title-home-wpseo' => $new_title)
                    ));
                }

                return array(
                    'success' => true,
                    'message' => 'Site başlığı başarıyla güncellendi',
                    'post_id' => 0,
                    'post_title' => get_bloginfo('name'),
                    'new_meta_title' => $new_title,
                    'seo_plugins_updated' => array('WordPress Site Title')
                );
            }
        }

        if (!$post_id) {
            $post_id = self::find_post_by_path($url);
        }

        if (!$post_id) {
            return new WP_Error('post_not_found', 'Bu URL ile eşleşen bir içerik bulunamadı', array('status' => 404));
        }

        $current_title = get_the_title($post_id);
        $updated = false;
        $seo_plugins_updated = array();

        if (defined('WPSEO_VERSION')) {
            update_post_meta($post_id, '_yoast_wpseo_title', $new_title);
            $seo_plugins_updated[] = 'Yoast SEO';
            $updated = true;
        }

        if (class_exists('RankMath')) {
            update_post_meta($post_id, 'rank_math_title', $new_title);
            $seo_plugins_updated[] = 'Rank Math';
            $updated = true;
        }

        if (class_exists('AIOSEO\Plugin\Common\Main')) {
            update_post_meta($post_id, '_aioseop_title', $new_title);
            update_post_meta($post_id, '_aioseo_title', $new_title);
            $seo_plugins_updated[] = 'All in One SEO';
            $updated = true;
        }

        if (defined('SEOPRESS_VERSION')) {
            update_post_meta($post_id, '_seopress_titles_title', $new_title);
            $seo_plugins_updated[] = 'SEOPress';
            $updated = true;
        }

        if (class_exists('The_SEO_Framework')) {
            update_post_meta($post_id, '_genesis_title', $new_title);
            update_post_meta($post_id, '_tsf_title', $new_title);
            $seo_plugins_updated[] = 'The SEO Framework';
            $updated = true;
        }

        if (defined('SU_PLUGIN_NAME')) {
            update_post_meta($post_id, '_su_title', $new_title);
            $seo_plugins_updated[] = 'SEO Ultimate';
            $updated = true;
        }

        if (!$updated) {
            $any = false;
            foreach (array('_wp_title', '_meta_title', 'meta_title', '_title', 'seo_title') as $key) {
                if (update_post_meta($post_id, $key, $new_title) !== false) $any = true;
            }
            if ($any) {
                $seo_plugins_updated[] = 'WordPress Meta';
                $updated = true;
            }
        }

        if (!$updated) {
            $result = KAF_Content::update_post(array(
                'ID' => $post_id,
                'post_title' => $new_title
            ));
            if ($result) {
                $seo_plugins_updated[] = 'Doğrudan WordPress Post Title';
                $updated = true;
            }
        }

        if (!$updated) {
            return new WP_Error('update_failed', 'Meta başlık güncellenemedi', array('status' => 500));
        }

        return array(
            'success' => true,
            'message' => 'Meta başlık başarıyla güncellendi',
            'post_id' => $post_id,
            'post_title' => $current_title,
            'new_meta_title' => $new_title,
            'seo_plugins_updated' => $seo_plugins_updated
        );
    }

    public function update_description($request) {
        $params = $request->get_params();
        $url = isset($params['url']) ? esc_url_raw((string) $params['url']) : '';
        $new_description = isset($params['new_description']) ? KAF_SEO_Repair_Apply::clean_text($params['new_description']) : '';

        if (empty($url) || empty($new_description)) {
            return new WP_Error('missing_params', 'URL ve yeni açıklama gereklidir', array('status' => 400));
        }

        $url = trailingslashit($url);
        $post_id = KAF_Content::resolve_post_id_for_url($url);

        if (!$post_id && self::is_home_url($url)) {
            $post_id = self::front_page_id();
            if (!$post_id) {
                update_option('blogdescription', $new_description);

                if (defined('WPSEO_VERSION')) {
                    update_option('wpseo_titles', array_merge(
                        (array) get_option('wpseo_titles'),
                        array('metadesc-home-wpseo' => $new_description)
                    ));
                }

                return array(
                    'success' => true,
                    'message' => 'Site açıklaması başarıyla güncellendi',
                    'post_id' => 0,
                    'post_description' => get_bloginfo('description'),
                    'new_meta_description' => $new_description,
                    'seo_plugins_updated' => array('WordPress Site Description')
                );
            }
        }

        if (!$post_id) {
            $post_id = self::find_post_by_path($url);
        }

        if (!$post_id) {
            return new WP_Error('post_not_found', 'Bu URL ile eşleşen bir içerik bulunamadı', array('status' => 404));
        }

        $current_description = '';
        foreach (array('_yoast_wpseo_metadesc', 'rank_math_description', '_aioseop_description', '_seopress_titles_desc', '_meta_description', 'meta_description') as $key) {
            $current_description = get_post_meta($post_id, $key, true);
            if (!empty($current_description)) break;
        }
        if (empty($current_description)) {
            $current_description = get_the_excerpt($post_id);
        }

        $updated = false;
        $seo_plugins_updated = array();

        if (defined('WPSEO_VERSION')) {
            update_post_meta($post_id, '_yoast_wpseo_metadesc', $new_description);
            $seo_plugins_updated[] = 'Yoast SEO';
            $updated = true;
        }

        if (class_exists('RankMath')) {
            update_post_meta($post_id, 'rank_math_description', $new_description);
            $seo_plugins_updated[] = 'Rank Math';
            $updated = true;
        }

        if (class_exists('AIOSEO\Plugin\Common\Main')) {
            update_post_meta($post_id, '_aioseop_description', $new_description);
            update_post_meta($post_id, '_aioseo_description', $new_description);
            $seo_plugins_updated[] = 'All in One SEO';
            $updated = true;
        }

        if (defined('SEOPRESS_VERSION')) {
            update_post_meta($post_id, '_seopress_titles_desc', $new_description);
            $seo_plugins_updated[] = 'SEOPress';
            $updated = true;
        }

        if (class_exists('The_SEO_Framework')) {
            update_post_meta($post_id, '_genesis_description', $new_description);
            update_post_meta($post_id, '_tsf_description', $new_description);
            $seo_plugins_updated[] = 'The SEO Framework';
            $updated = true;
        }

        if (defined('SU_PLUGIN_NAME')) {
            update_post_meta($post_id, '_su_description', $new_description);
            $seo_plugins_updated[] = 'SEO Ultimate';
            $updated = true;
        }

        if (!$updated) {
            $any = false;
            foreach (array('_wp_description', '_meta_description', 'meta_description', '_description', 'seo_description') as $key) {
                if (update_post_meta($post_id, $key, $new_description) !== false) $any = true;
            }
            if ($any) {
                $seo_plugins_updated[] = 'WordPress Meta';
                $updated = true;
            }
        }

        if (!$updated) {
            $result = KAF_Content::update_post(array(
                'ID' => $post_id,
                'post_excerpt' => $new_description
            ));
            if ($result) {
                $seo_plugins_updated[] = 'WordPress Post Excerpt';
                $updated = true;
            }
        }

        if (!$updated) {
            return new WP_Error('update_failed', 'Meta açıklama güncellenemedi', array('status' => 500));
        }

        return array(
            'success' => true,
            'message' => 'Meta açıklama başarıyla güncellendi',
            'post_id' => $post_id,
            'old_description' => $current_description,
            'new_description' => $new_description,
            'seo_plugins_updated' => $seo_plugins_updated
        );
    }
}
