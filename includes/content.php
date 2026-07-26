<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Content {
    private $main;

    public static function active_seo_framework() {
        if (defined('WPSEO_VERSION')) return 'yoast';
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath')) return 'rankmath';
        if (defined('AIOSEO_VERSION') || class_exists('AIOSEO\Plugin\Common\Main')) return 'aioseo';
        if (defined('SEOPRESS_VERSION')) return 'seopress';
        return null;
    }

    public function __construct($main) {
        $this->main = $main;

        remove_action('wp_head', '_wp_render_title_tag', 1);

        add_action('wp_head', array($this, 'add_meta_tags'), 1);

        add_filter('pre_get_document_title', array($this, 'filter_document_title'), 999);
        add_filter('document_title_parts', array($this, 'filter_document_title_parts'), 999);
        add_filter('wp_title', array($this, 'filter_wp_title'), 999, 3);

        add_filter('pre_get_document_title', array($this, 'aioseo_title_delivery'), 100000);

        require_once plugin_dir_path(__FILE__) . 'content/post_operations.php';
        require_once plugin_dir_path(__FILE__) . 'content/category_operations.php';
        require_once plugin_dir_path(__FILE__) . 'content/meta_operations.php';
        require_once plugin_dir_path(__FILE__) . 'content/headings.php';

        $this->post_operations = new KAF_Post_Operations($this->main);
        $this->category_operations = new KAF_Category_Operations($this->main);
        $this->meta_operations = new KAF_Meta_Operations($this->main);
        $this->headings_operations = KAF_Headings_Operations::get_instance($this->main);

    }

    public function aioseo_title_delivery($title) {
        if (self::active_seo_framework() !== 'aioseo' || !is_singular()) {
            return $title;
        }
        global $post;
        if (!$post) {
            return $title;
        }
        $kaf = get_post_meta($post->ID, '_kaf_seo_title', true);
        return ($kaf !== '' && $kaf !== null) ? $kaf : $title;
    }

    public function add_meta_tags() {
        global $post;

        if (self::active_seo_framework()) {
            return;
        }

        if (!is_singular() && !is_home() && !is_front_page()) {
            $url_desc = self::get_url_map_value('_kaf_url_descriptions');
            if ($url_desc !== '') {
                echo '<meta name="description" content="' . esc_attr($url_desc) . '" />' . "\n";
            }
            return;
        }

        if (is_home() || is_front_page()) {
            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');

            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
            } else {

                $url_desc = self::get_url_map_value('_kaf_url_descriptions');
                $description = $url_desc !== '' ? $url_desc : get_bloginfo('description');
                if (!empty($description)) {
                    echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
                }
                return;
            }
        } else {
            $post_id = $post->ID;
        }

        $description = $this->get_meta_description($post_id);
        if (!empty($description)) {
            echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
        }
    }

    public static function normalize_kaf_path($url) {
        $path = parse_url((string) $url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') { $path = '/'; }
        $path = strtolower(rtrim($path, '/'));
        return $path === '' ? '/' : $path;
    }

    public static function get_url_map_value($option_key) {
        $req = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $path = self::normalize_kaf_path($req);
        $map = get_option($option_key);
        if (!is_array($map) || empty($map) || !isset($map[$path])) { return ''; }
        return (string) $map[$path];
    }

    private function get_url_title() {
        return self::get_url_map_value('_kaf_url_titles');
    }

    public function filter_document_title($title) {
        global $post;

        if (self::active_seo_framework()) {
            return $title;
        }

        $url_title = $this->get_url_title();
        if ($url_title !== '') { return $url_title; }

        if (!is_singular() && !is_home() && !is_front_page()) {
            return $title;
        }

        if (is_home() || is_front_page()) {

            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');

            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
            } else {

                return get_bloginfo('name');
            }
        } else {

            $post_id = $post->ID;
        }

        $custom_title = $this->get_meta_title($post_id);

        if (!empty($custom_title)) {
            return $custom_title;
        }

        return $title;
    }

    public function filter_document_title_parts($title_parts) {
        global $post;

        if (self::active_seo_framework()) {
            return $title_parts;
        }

        $url_title = $this->get_url_title();
        if ($url_title !== '') {
            $title_parts['title'] = $url_title;
            unset($title_parts['tagline']);
            unset($title_parts['site']);
            return $title_parts;
        }

        if (!is_singular() && !is_home() && !is_front_page()) {
            return $title_parts;
        }

        if (is_home() || is_front_page()) {

            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');

            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
            } else {

                $title_parts['title'] = get_bloginfo('name');
                return $title_parts;
            }
        } else {

            $post_id = $post->ID;
        }

        $custom_title = $this->get_meta_title($post_id);

        if (!empty($custom_title)) {
            $title_parts['title'] = $custom_title;

            unset($title_parts['tagline']);
            unset($title_parts['site']);
        }

        return $title_parts;
    }

    public function filter_wp_title($title, $sep, $seplocation) {
        global $post;

        if (self::active_seo_framework()) {
            return $title;
        }

        $url_title = $this->get_url_title();
        if ($url_title !== '') { return $url_title; }

        if (!is_singular() && !is_home() && !is_front_page()) {
            return $title;
        }

        if (is_home() || is_front_page()) {

            $show_on_front = get_option('show_on_front');
            $page_on_front = get_option('page_on_front');

            if ($show_on_front === 'page' && $page_on_front > 0) {
                $post_id = $page_on_front;
            } else {

                return get_bloginfo('name');
            }
        } else {

            $post_id = $post->ID;
        }

        $custom_title = $this->get_meta_title($post_id);

        if (!empty($custom_title)) {
            return $custom_title;
        }

        return $title;
    }

    private function get_meta_title($post_id) {

        $title = get_post_meta($post_id, '_yoast_wpseo_title', true);
        if (empty($title)) $title = get_post_meta($post_id, 'rank_math_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_aioseop_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_aioseo_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_seopress_titles_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_genesis_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_tsf_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_su_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_wp_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_meta_title', true);
        if (empty($title)) $title = get_post_meta($post_id, 'meta_title', true);
        if (empty($title)) $title = get_post_meta($post_id, '_title', true);
        if (empty($title)) $title = get_post_meta($post_id, 'seo_title', true);

        if (empty($title)) {
            $post = get_post($post_id);
            if ($post) {
                $title = $post->post_title;
            }
        }

        return $title;
    }

    private function get_meta_description($post_id) {

        $description = get_post_meta($post_id, '_yoast_wpseo_metadesc', true);
        if (empty($description)) $description = get_post_meta($post_id, 'rank_math_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_aioseop_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_aioseo_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_seopress_titles_desc', true);
        if (empty($description)) $description = get_post_meta($post_id, '_genesis_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_tsf_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_su_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_wp_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_meta_description', true);
        if (empty($description)) $description = get_post_meta($post_id, 'meta_description', true);
        if (empty($description)) $description = get_post_meta($post_id, '_description', true);
        if (empty($description)) $description = get_post_meta($post_id, 'seo_description', true);

        if (empty($description)) {
            $post = get_post($post_id);
            if ($post) {
                $description = $post->post_excerpt;
            }
        }

        return $description;
    }

    public function create_content($request) {
        return $this->post_operations->create_content($request);
    }

    public function update_content($request) {
        return $this->post_operations->update_content($request);
    }

    public function change_status($request) {
        return $this->post_operations->change_status($request);
    }

    public function get_categories() {
        return $this->category_operations->get_categories();
    }

    public function create_category($request) {
        return $this->category_operations->create_category($request);
    }

    public function update_title($request) {
        return $this->meta_operations->update_title($request);
    }

    public function update_description($request) {
        return $this->meta_operations->update_description($request);
    }

    public function update_headings($request) {
    return $this->headings_operations->update_headings($request);
	}

	public function restore_content_from_backup($request) {
	    return $this->post_operations->restore_content_from_backup($request);
	}

	public function get_content($request) {
	    return $this->post_operations->get_content($request);
	}
}
