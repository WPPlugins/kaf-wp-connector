<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Content {
    private $main;
    private $post_operations;
    private $category_operations;
    private $meta_operations;
    private $headings_operations;

    public static function aioseo_model_field($category) {
        $map = array(
            'descriptions'    => 'description',
            'titles'          => 'title',
            'canonicals'      => 'canonical_url',
            'og_titles'       => 'og_title',
            'og_descriptions' => 'og_description',
        );
        return isset($map[$category]) ? $map[$category] : '';
    }

    // wp-plugin.md#R28
    public static function robots_allowed_tokens() {
        return array('index', 'noindex', 'follow', 'nofollow', 'noarchive', 'nosnippet', 'noimageindex', 'max-snippet', 'max-image-preview', 'max-video-preview');
    }

    // wp-plugin.md#R28
    public static function robots_framework_meta($value) {
        $tokens = array();
        foreach (array_map('trim', explode(',', (string) $value)) as $t) {
            $t = strtolower(explode(':', $t)[0]);
            if ($t !== '') $tokens[] = $t;
        }
        $noindex  = in_array('noindex', $tokens, true);
        $nofollow = in_array('nofollow', $tokens, true);
        return array(
            '_yoast_wpseo_meta-robots-noindex'  => $noindex ? '1' : '2',
            '_yoast_wpseo_meta-robots-nofollow' => $nofollow ? '1' : '0',
            'rank_math_robots'                  => array_values(array_intersect($tokens, self::robots_allowed_tokens())),
            '_seopress_robots_index'            => $noindex ? 'yes' : '',
            '_seopress_robots_follow'           => $nofollow ? 'yes' : '',
        );
    }

    public static function seo_framework_array_filters($category) {
        $map = array(
            'og_titles'       => array('aioseo_facebook_tags' => 'og:title'),
            'og_descriptions' => array('aioseo_facebook_tags' => 'og:description'),
        );
        return isset($map[$category]) ? $map[$category] : array();
    }

    public static function seo_framework_filters($category) {
        $map = array(
            'canonicals' => array(
                'wpseo_canonical', 'rank_math/frontend/canonical',
                'aioseo_canonical_url', 'seopress_titles_canonical',
            ),
            'og_titles' => array(
                'wpseo_opengraph_title', 'rank_math/opengraph/facebook/og_title',
                'seopress_social_og_title',
            ),
            'og_descriptions' => array(
                'wpseo_opengraph_desc', 'rank_math/opengraph/facebook/og_description',
                'seopress_social_og_desc',
            ),
            'descriptions' => array(
                'wpseo_metadesc', 'rank_math/frontend/description',
                'aioseo_description', 'seopress_titles_desc',
            ),
            'titles' => array(
                'wpseo_title', 'rank_math/frontend/title',
                'aioseo_title', 'seopress_titles_title',
            ),
        );
        return isset($map[$category]) ? $map[$category] : array();
    }

    public static function seo_framework_mirror_fields($category) {
        $map = array(
            'titles'           => array('_yoast_wpseo_title', 'rank_math_title', '_aioseo_title', '_seopress_titles_title'),
            'descriptions'     => array('_yoast_wpseo_metadesc', 'rank_math_description', '_seopress_titles_desc'),
            'canonicals'       => array('_yoast_wpseo_canonical', 'rank_math_canonical_url', '_seopress_robots_canonical'),
            'og_titles'        => array('_yoast_wpseo_opengraph-title', 'rank_math_facebook_title', '_seopress_social_fb_title'),
            'og_descriptions'  => array('_yoast_wpseo_opengraph-description', 'rank_math_facebook_description', '_seopress_social_fb_desc'),
        );
        return isset($map[$category]) ? $map[$category] : array();
    }

    public static function active_seo_framework() {
        $info = self::seo_framework_info();
        return $info['slug'];
    }

    public static function seo_framework_info() {
        $candidates = array(
            'yoast'    => array('const' => 'WPSEO_VERSION',    'class' => null,                              'pro' => 'WPSEO_PREMIUM_VERSION'),
            'rankmath' => array('const' => 'RANK_MATH_VERSION', 'class' => 'RankMath',                        'pro' => 'RANK_MATH_PRO_VERSION'),
            'aioseo'   => array('const' => 'AIOSEO_VERSION',    'class' => 'AIOSEO\Plugin\Common\Main',     'pro' => 'AIOSEO_PRO_VERSION'),
            'seopress' => array('const' => 'SEOPRESS_VERSION',  'class' => null,                              'pro' => 'SEOPRESS_PRO_VERSION'),
        );
        foreach ($candidates as $slug => $c) {
            $found = defined($c['const']) || ($c['class'] && class_exists($c['class']));
            if (!$found) continue;
            return array(
                'slug'    => $slug,
                'version' => defined($c['const']) ? (string) constant($c['const']) : '',
                'pro'     => (bool) defined($c['pro']),
            );
        }
        return array('slug' => null, 'version' => null, 'pro' => false);
    }

    public function __construct($main) {
        $this->main = $main;

        remove_action('wp_head', '_wp_render_title_tag', 1);

        add_action('wp_head', array($this, 'add_meta_tags'), 1);

        add_filter('pre_get_document_title', array($this, 'filter_document_title'), 999);
        add_filter('document_title_parts', array($this, 'filter_document_title_parts'), 999);
        add_filter('wp_title', array($this, 'filter_wp_title'), 999, 3);

        add_filter('pre_get_document_title', array($this, 'aioseo_title_delivery'), 100000);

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
        $path = wp_parse_url((string) $url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') { $path = '/'; }
        $path = strtolower(rtrim($path, '/'));
        return $path === '' ? '/' : $path;
    }

    const RELATED_BLOCK_PATTERN = '/\n?(?:<!-- kaf-related-links -->\s*)?<div class="kaf-related-links">.*?<\/div>(?:\s*<!-- \/kaf-related-links -->)?/s';

    public static function strip_related_block($html) {
        return (string) preg_replace(self::RELATED_BLOCK_PATTERN, '', (string) $html);
    }

    // wp-plugin.md#R56
    public static function update_post($postarr, $wp_error = false) {
        $priority = has_filter('content_save_pre', 'wp_filter_post_kses');
        if ($priority !== false) {
            remove_filter('content_save_pre', 'wp_filter_post_kses', $priority);
            remove_filter('content_filtered_save_pre', 'wp_filter_post_kses', $priority);
        }
        $result = wp_update_post($postarr, $wp_error);
        if ($priority !== false) {
            add_filter('content_save_pre', 'wp_filter_post_kses', $priority);
            add_filter('content_filtered_save_pre', 'wp_filter_post_kses', $priority);
        }
        return $result;
    }

    // wp-plugin.md#R44
    public static function keep_related_block($body, $current) {
        $body = self::strip_related_block($body);
        if (!preg_match(self::RELATED_BLOCK_PATTERN, (string) $current, $m)) return $body;
        return rtrim($body) . "\n" . $m[0];
    }

    public static function site_href($value) {
        // wp-plugin.md#R36
        $value = trim((string) $value);
        if ($value === '') return '';
        $parts = wp_parse_url($value);
        if (is_array($parts) && !empty($parts['host'])) return $value;
        return home_url($value);
    }

    public static function multilingual_plugin() {
        if (defined('ICL_SITEPRESS_VERSION') || class_exists('SitePress')) return 'wpml';
        if (function_exists('pll_languages_list')) return 'polylang';
        return '';
    }

    public static function active_languages() {
        $ml = self::multilingual_plugin();
        if ($ml === 'wpml') {
            $langs = apply_filters('wpml_active_languages', null, array('skip_missing' => 0));
            if (!is_array($langs)) return array();
            return array_values(array_map('strtolower', array_keys($langs)));
        }
        if ($ml === 'polylang') {
            $langs = pll_languages_list();
            if (!is_array($langs)) return array();
            return array_values(array_map('strtolower', $langs));
        }
        return array();
    }

    public static function default_language() {
        $ml = self::multilingual_plugin();
        if ($ml === 'wpml') {
            $d = apply_filters('wpml_default_language', null);
            return is_string($d) ? strtolower($d) : '';
        }
        if ($ml === 'polylang' && function_exists('pll_default_language')) {
            $d = pll_default_language();
            return is_string($d) ? strtolower($d) : '';
        }
        return '';
    }

    public static function url_language($url) {
        $langs = self::active_languages();
        if (empty($langs)) return '';
        $query = wp_parse_url((string) $url, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $args);
            if (!empty($args['lang']) && in_array(strtolower($args['lang']), $langs, true)) {
                return strtolower($args['lang']);
            }
        }
        $path = self::normalize_kaf_path($url);
        $segments = explode('/', trim($path, '/'));
        $first = isset($segments[0]) ? $segments[0] : '';
        if ($first !== '' && in_array($first, $langs, true)) return $first;
        return self::default_language();
    }

    public static function site_host() {
        $host = wp_parse_url(get_site_url(), PHP_URL_HOST);
        return is_string($host) ? $host : '';
    }

    public static function site_is_https() {
        return wp_parse_url(get_site_url(), PHP_URL_SCHEME) === 'https';
    }

    public static function request_is_https() {
        if (is_ssl() || self::site_is_https()) return true;
        if (strtolower(self::server_var('HTTP_X_FORWARDED_PROTO')) === 'https') return true;
        return strpos(self::server_var('HTTP_CF_VISITOR'), '"https"') !== false;
    }

    public static function server_var($key) {
        if (!isset($_SERVER[$key]) || !is_scalar($_SERVER[$key])) return '';
        return sanitize_text_field(wp_unslash((string) $_SERVER[$key]));
    }

    public static function request_uri() {
        if (!isset($_SERVER['REQUEST_URI']) || !is_scalar($_SERVER['REQUEST_URI'])) return '';
        $uri = wp_unslash((string) $_SERVER['REQUEST_URI']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        return (string) preg_replace('/[\x00-\x20\x7f<>"]/', '', $uri);
    }

    public static function root_file_path($name) {
        return trailingslashit(ABSPATH) . ltrim((string) $name, '/');
    }

    public static function write_root_file($name, $content) {
        $path = self::root_file_path($name);
        if (!function_exists('WP_Filesystem')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        global $wp_filesystem;
        if (get_filesystem_method(array(), dirname($path)) === 'direct' && WP_Filesystem(false, dirname($path))) {
            return (bool) $wp_filesystem->put_contents($path, (string) $content, defined('FS_CHMOD_FILE') ? FS_CHMOD_FILE : 0644);
        }
        if (!wp_is_writable(file_exists($path) ? $path : dirname($path))) {
            return false;
        }
        return @file_put_contents($path, (string) $content) !== false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    }

    public static function query_arg($key, $default = '') {
        if (!isset($_GET[$key]) || !is_scalar($_GET[$key])) return $default; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return sanitize_text_field(wp_unslash((string) $_GET[$key])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    }

    const BUILDER_RENDERED = 'builder_rendered_page';

    // wp-plugin.md#R26
    const PRISTINE_PREFIX = '_kaf_pristine_';
    const PRISTINE_OPTION_PREFIX = 'kaf_pristine_';

    public static function pristine_key($category) {
        return self::PRISTINE_PREFIX . preg_replace('/[^a-z0-9_]/', '', strtolower((string) $category));
    }

    // wp-plugin.md#R26
    public static function capture_pristine($post_id, $category, $value) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || $value === null) return false;
        $key = self::pristine_key($category);
        if ($key === self::PRISTINE_PREFIX) return false;
        if (metadata_exists('post', $post_id, $key)) return false;
        return (bool) add_post_meta($post_id, $key, $value, true);
    }

    public static function capture_pristine_batch($category, $snapshot) {
        if (!is_array($snapshot)) return 0;
        $n = 0;
        foreach ($snapshot as $post_id => $value) {
            if (self::capture_pristine($post_id, $category, $value)) $n++;
        }
        return $n;
    }

    // wp-plugin.md#R26
    public static function capture_pristine_option($option) {
        $option = (string) $option;
        if ($option === '') return false;
        $key = self::PRISTINE_OPTION_PREFIX . $option;
        if (get_option($key, null) !== null) return false;
        return (bool) add_option($key, get_option($option, ''), '', false);
    }

    public static function read_pristine($post_id, $category) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) return null;
        $key = self::pristine_key($category);
        if (!metadata_exists('post', $post_id, $key)) return null;
        return get_post_meta($post_id, $key, true);
    }

    public static function pristine_categories($post_id) {
        $out = array();
        foreach (get_post_meta((int) $post_id) as $key => $_v) {
            if (strpos($key, self::PRISTINE_PREFIX) === 0) {
                $out[] = substr($key, strlen(self::PRISTINE_PREFIX));
            }
        }
        return $out;
    }

    // wp-plugin.md#R25
    public static function post_builder_kind($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) return '';
        if (get_post_meta($post_id, '_elementor_edit_mode', true) === 'builder' && self::elementor_has_data($post_id)) return 'elementor';
        if (get_post_meta($post_id, '_et_pb_use_builder', true) === 'on') return 'divi';
        if (get_post_meta($post_id, '_fl_builder_enabled', true)) return 'beaver';
        if ((string) get_post_meta($post_id, '_oxygen_lock_post_edit_mode', true) !== '') return 'oxygen';
        if ((string) get_post_meta($post_id, '_brizy', true) !== '') return 'brizy';
        return '';
    }

    // wp-plugin.md#R46
    private static function elementor_has_data($post_id) {
        $raw = get_post_meta((int) $post_id, '_elementor_data', true);
        if (is_array($raw)) return !empty($raw);
        if (!is_string($raw) || trim($raw) === '') return false;
        $data = json_decode($raw, true);
        return !is_array($data) || !empty($data);
    }

    // wp-plugin.md#R25
    public static function post_is_builder_rendered($post_id) {
        return self::post_builder_kind($post_id) !== '';
    }

    public static function url_host_is_foreign($url) {
        $host = wp_parse_url((string) $url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') return false;
        // wp-plugin.md#R18
        $home = self::site_host();
        if ($home === '') return false;
        $strip = function ($h) { return preg_replace('/^www\./i', '', strtolower($h)); };
        return $strip($host) !== $strip($home);
    }

    // wp-plugin.md#R57
    public static function wp_renders_path($url) {
        if (!is_string($url) || $url === '' || self::url_host_is_foreign($url)) return false;
        $path = '/' . trim((string) wp_parse_url($url, PHP_URL_PATH), '/');
        $base = '/' . trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base !== '/') {
            if ($path !== $base && strpos($path . '/', $base . '/') !== 0) return false;
            $path = substr($path, strlen($base));
        }
        $rel = trim((string) $path, '/');
        if ($rel === '') return true;
        if (KAF_Term_Target::resolve_term_id_for_url($url) > 0) return true;

        global $wp_rewrite;
        if (!isset($wp_rewrite) || !is_object($wp_rewrite)) return false;
        $rules = $wp_rewrite->wp_rewrite_rules();
        if (empty($rules) || !is_array($rules)) return false;
        foreach ($rules as $match => $query) {
            if (!preg_match("#^$match#", $rel, $matches)) continue;
            $query = preg_replace('!^.+\?!', '', $query);
            $qv = array();
            parse_str(WP_MatchesMapRegex::apply($query, $matches), $qv);
            if (!is_array($qv)) return false;
            if (!empty($qv['author_name'])) return (bool) get_user_by('slug', (string) $qv['author_name']);
            if (!empty($qv['year']) && empty($qv['name']) && empty($qv['p'])) return true;
            if (!empty($qv['post_type']) && is_string($qv['post_type'])) {
                $type = get_post_type_object($qv['post_type']);
                $singular_var = ($type && !empty($type->query_var)) ? (string) $type->query_var : '';
                return $type && !empty($type->has_archive) && empty($qv['name'])
                    && ($singular_var === '' || empty($qv[$singular_var]));
            }
            return false;
        }
        return false;
    }

    public static function post_language($post_id) {
        $ml = self::multilingual_plugin();
        if ($ml === 'wpml') {
            $d = apply_filters('wpml_post_language_details', null, intval($post_id));
            return (is_array($d) && !empty($d['language_code'])) ? strtolower($d['language_code']) : '';
        }
        if ($ml === 'polylang' && function_exists('pll_get_post_language')) {
            $l = pll_get_post_language(intval($post_id));
            return is_string($l) ? strtolower($l) : '';
        }
        return '';
    }

    public static function switch_language($lang) {
        if (self::multilingual_plugin() !== 'wpml' || !is_string($lang) || $lang === '') return '';
        $prev = apply_filters('wpml_current_language', null);
        do_action('wpml_switch_language', $lang);
        return is_string($prev) ? $prev : '';
    }

    public static function resolve_post_id_for_url($url) {
        if (!is_string($url) || $url === '') return 0;
        $lang = self::url_language($url);
        $prev = self::switch_language($lang);

        $id = url_to_postid($url);
        if ($id <= 0) {
            $incoming_path = wp_parse_url($url, PHP_URL_PATH);
            if ($incoming_path) {
                $id = url_to_postid(home_url($incoming_path));
            }
        }
        // wp-plugin.md#R12
        if ($id > 0 && !self::post_matches_url($id, $url, $lang)) {
            $id = 0;
        }

        if ($prev !== '') self::switch_language($prev);

        return $id > 0 ? $id : 0;
    }

    public static function post_matches_url($post_id, $url, $lang = '') {
        $post_id = intval($post_id);
        if ($post_id <= 0) return false;
        $permalink = get_permalink($post_id);
        if (!is_string($permalink) || $permalink === '') return false;
        $query = wp_parse_url((string) $url, PHP_URL_QUERY);
        $by_id = false;
        if (is_string($query) && $query !== '') {
            parse_str($query, $args);
            $by_id = !empty($args['p']) || !empty($args['page_id']);
            // wp-plugin.md#R23
            if (!$by_id) {
                $identity = array('p', 'page_id', 'post', 'product', 'attachment_id', 'lang');
                foreach (array_keys($args) as $key) {
                    if (!in_array(strtolower((string) $key), $identity, true)) return false;
                }
            }
        }
        if (!$by_id && self::normalize_kaf_path($permalink) !== self::normalize_kaf_path($url)) return false;
        if ($lang !== '') {
            $post_lang = self::post_language($post_id);
            if ($post_lang !== '' && $post_lang !== $lang) return false;
        }
        return true;
    }

    public static function current_request_path() {
        return self::normalize_kaf_path(self::request_uri());
    }

    public static function canonical_belongs_here($value) {
        if (!is_string($value) || $value === '') return false;
        // wp-plugin.md#R15
        if (self::url_host_is_foreign($value)) return false;
        return self::normalize_kaf_path($value) === self::current_request_path();
    }

    public static function canonical_site_form($value) {
        // wp-plugin.md#R34
        if (!is_string($value) || $value === '') return $value;
        $parts = wp_parse_url($value);
        if (!is_array($parts) || empty($parts['path'])) return $value;
        $path = $parts['path'];
        if ($path === '/' || preg_match('#\.[a-z0-9]{2,5}$#i', $path)) return $value;
        $wanted = user_trailingslashit($path);
        if (!is_string($wanted) || $wanted === '' || $wanted === $path) return $value;
        $out = '';
        if (!empty($parts['scheme'])) $out .= $parts['scheme'] . '://';
        if (!empty($parts['host'])) $out .= $parts['host'];
        if (!empty($parts['port'])) $out .= ':' . $parts['port'];
        $out .= $wanted;
        if (isset($parts['query']) && $parts['query'] !== '') $out .= '?' . $parts['query'];
        if (isset($parts['fragment']) && $parts['fragment'] !== '') $out .= '#' . $parts['fragment'];
        return $out;
    }

    public static function self_canonical_url($post_id = 0) {
        // wp-plugin.md#R37
        $post_id = intval($post_id);
        if ($post_id > 0) {
            $url = function_exists('wp_get_canonical_url') ? wp_get_canonical_url($post_id) : false;
            if (!is_string($url) || $url === '') $url = get_permalink($post_id);
            return is_string($url) ? $url : '';
        }
        $req = self::request_uri();
        $path = wp_parse_url($req !== '' ? $req : '/', PHP_URL_PATH);
        if (!is_string($path) || $path === '') $path = '/';
        $home = wp_parse_url(home_url('/'));
        if (!is_array($home) || empty($home['host'])) return '';
        $base = (!empty($home['scheme']) ? $home['scheme'] : 'https') . '://' . $home['host'];
        if (!empty($home['port'])) $base .= ':' . $home['port'];
        return self::canonical_site_form($base . $path);
    }

    public static function post_meta_belongs_here($post_id) {
        $post_id = intval($post_id);
        $source = get_post_meta($post_id, '_kaf_source_path', true);
        if (is_string($source) && $source !== '') {
            return $source === self::current_request_path();
        }
        // wp-plugin.md#R15
        $canonical = get_post_meta($post_id, '_kaf_canonical', true);
        if (is_string($canonical) && $canonical !== '' && !self::canonical_belongs_here($canonical)) {
            return false;
        }
        return true;
    }

    public static function get_url_map_value($option_key) {
        $path = self::current_request_path();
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

	// wp-plugin.md#R30
	public function list_backups($request) {
	    return $this->post_operations->list_backups($request);
	}

	public function restore_content_from_backup($request) {
	    return $this->post_operations->restore_content_from_backup($request);
	}

	public function get_content($request) {
	    return $this->post_operations->get_content($request);
	}

	public function get_content_status($request) {
	    return $this->post_operations->get_content_status($request);
	}
}
