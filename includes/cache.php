<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Cache {

    const BULK_THRESHOLD = 50;
    const LAST_PURGE_OPTION = 'kaf_last_purge';

    private static $armed = false;
    private static $flush_all = false;
    private static $posts = array();
    private static $urls = array();

    private static $site_wide_options = array(
        'kaf_custom_css',
        'kaf_removals',
        'kaf_lang_code',
        'kaf_image_loading_policy',
        'kaf_security_headers',
        'kaf_internal_links',
        'kaf_redirect_rules',
        'kaf_indexation_rules',
        'kaf_link_rel_policy',
        'kaf_parse_time_config',
        'kaf_hreflang_map',
        'kaf_image_attrs',
        'kaf_image_alt_site_map',
        'kaf_snippets',
        'kaf_robots_txt_content',
        'kaf_llms_txt_content',
        'kaf_indexnow_key',
        'kaf_sitemap_urls',
        'blogname',
        'blogdescription',
        'wpseo_titles',
        'wpseo_taxonomy_meta',
    );

    private static $ignored_meta_prefixes = array(
        '_kaf_ai_backup_',
        '_kaf_batch_id',
        '_kaf_auto_created',
        '_kaf_source_path',
        '_kaf_pristine_',
        '_kaf_rollback_mutation',
        '_kaf_upsell_dismiss',
        '_kaf_crosssell_dismiss',
        '_edit_lock',
        '_edit_last',
    );

    public static function boot() {
        add_filter('rest_pre_dispatch', array(__CLASS__, 'maybe_arm'), 10, 3);
    }

    public static function maybe_arm($result, $server, $request) {
        if (self::$armed) return $result;
        if (!is_object($request) || !method_exists($request, 'get_route')) return $result;
        if (strpos((string) $request->get_route(), '/kaf/v1/') !== 0) return $result;
        if (strtoupper((string) $request->get_method()) === 'GET') return $result;
        self::arm();
        return $result;
    }

    public static function arm() {
        if (self::$armed) return;
        self::$armed = true;

        add_action('added_post_meta', array(__CLASS__, 'on_meta'), 10, 3);
        add_action('updated_post_meta', array(__CLASS__, 'on_meta'), 10, 3);
        add_action('deleted_post_meta', array(__CLASS__, 'on_meta'), 10, 3);
        add_action('save_post', array(__CLASS__, 'record_post'), 10, 1);
        add_action('added_option', array(__CLASS__, 'on_option'), 10, 1);
        add_action('updated_option', array(__CLASS__, 'on_option'), 10, 1);
        add_action('shutdown', array(__CLASS__, 'flush'), 5);
    }

    public static function on_meta($unused, $object_id, $meta_key) {
        if (!self::$armed) return;
        $key = (string) $meta_key;

        if ($key === '_wp_attachment_image_alt') {
            self::record_all();
            return;
        }
        foreach (self::$ignored_meta_prefixes as $prefix) {
            if (strpos($key, $prefix) === 0) return;
        }
        self::record_post($object_id);
    }

    public static function on_option($option) {
        if (!self::$armed) return;
        if (in_array((string) $option, self::$site_wide_options, true)) {
            self::record_all();
        }
    }

    public static function record_post($post_id) {
        if (!self::$armed) return;
        $post_id = (int) $post_id;
        if ($post_id <= 0) return;
        if (function_exists('wp_is_post_revision') && wp_is_post_revision($post_id)) return;
        if (function_exists('wp_is_post_autosave') && wp_is_post_autosave($post_id)) return;
        self::$posts[$post_id] = true;
    }

    public static function record_url($url) {
        if (!self::$armed) return;
        $url = (string) $url;
        if ($url === '') return;
        self::$urls[$url] = true;
    }

    public static function record_all() {
        if (!self::$armed) return;
        self::$flush_all = true;
    }

    public static function flush() {
        if (!self::$armed) return;

        $posts = array_keys(self::$posts);
        $urls  = array_keys(self::$urls);
        $all   = self::$flush_all || (count($posts) + count($urls)) > self::BULK_THRESHOLD;

        self::$posts = array();
        self::$urls = array();
        self::$flush_all = false;

        if ($all) {
            self::purge_all();
            self::record_flush('all', 0, 0);
            return;
        }
        foreach ($posts as $post_id) {
            self::purge_post($post_id);
        }
        foreach ($urls as $url) {
            self::purge_url($url);
        }
        self::record_flush(($posts || $urls) ? 'targeted' : 'none', count($posts), count($urls));
    }

    private static function record_flush($scope, $posts, $urls) {
        update_option(self::LAST_PURGE_OPTION, wp_json_encode(array(
            'at'      => gmdate('c'),
            'scope'   => $scope,
            'posts'   => (int) $posts,
            'urls'    => (int) $urls,
            'engines' => self::detected_engines(),
        )), false);
    }

    public static function detected_engines() {
        $found = array();
        if (defined('LSCWP_V') || defined('LSCWP_CONTENT_DIR')) $found[] = 'litespeed';
        if (function_exists('rocket_clean_post')) $found[] = 'wp-rocket';
        if (function_exists('w3tc_flush_post')) $found[] = 'w3-total-cache';
        if (function_exists('wp_cache_post_change')) $found[] = 'wp-super-cache';
        if (is_callable(array('WPO_Page_Cache', 'delete_single_post_cache'))) $found[] = 'wp-optimize';
        if (function_exists('sg_cachepress_purge_cache')) $found[] = 'sg-optimizer';
        if (is_callable(array('autoptimizeCache', 'clearall'))) $found[] = 'autoptimize';
        return $found;
    }

    public static function purge_post($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) return;

        if (function_exists('clean_post_cache')) clean_post_cache($post_id);

        do_action('litespeed_purge_post', $post_id);

        if (function_exists('rocket_clean_post')) rocket_clean_post($post_id);
        if (function_exists('w3tc_flush_post')) w3tc_flush_post($post_id);
        if (function_exists('wp_cache_post_change')) wp_cache_post_change($post_id);
        if (is_callable(array('WPO_Page_Cache', 'delete_single_post_cache'))) {
            call_user_func(array('WPO_Page_Cache', 'delete_single_post_cache'), $post_id);
        }
        if (function_exists('sg_cachepress_purge_cache') && function_exists('get_permalink')) {
            $permalink = get_permalink($post_id);
            if (is_string($permalink) && $permalink !== '') sg_cachepress_purge_cache($permalink);
        }

        do_action('kaf_purge_post', $post_id);
    }

    public static function purge_url($url) {
        $url = (string) $url;
        if ($url === '') return;

        do_action('litespeed_purge_url', $url);

        if (function_exists('rocket_clean_files')) rocket_clean_files(array($url));
        if (function_exists('w3tc_flush_url')) w3tc_flush_url($url);
        if (function_exists('sg_cachepress_purge_cache')) sg_cachepress_purge_cache($url);

        if (function_exists('wpo_cache_flush')) wpo_cache_flush();
        if (function_exists('wp_cache_clear_cache')) wp_cache_clear_cache();

        do_action('kaf_purge_url', $url);
    }

    public static function purge_all() {
        do_action('litespeed_purge_all');

        if (function_exists('rocket_clean_domain')) rocket_clean_domain();
        if (function_exists('w3tc_flush_all')) w3tc_flush_all();
        if (function_exists('wp_cache_clear_cache')) wp_cache_clear_cache();
        if (function_exists('wpo_cache_flush')) wpo_cache_flush();
        if (is_callable(array('autoptimizeCache', 'clearall'))) {
            call_user_func(array('autoptimizeCache', 'clearall'));
        }

        do_action('cache_enabler_clear_complete_cache');
        do_action('rt_nginx_helper_purge_all');
        do_action('breeze_clear_all_cache');
        do_action('wphb_clear_page_cache');
        do_action('siteground_optimizer_flush_cache');

        do_action('kaf_purge_all');
    }
}
