<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Term_Target {

    const META_H1     = '_kaf_term_h1';
    const META_BODY   = '_kaf_term_body';
    const META_ROBOTS = '_kaf_term_meta_robots';

    public function __construct() {
        add_filter('get_the_archive_title', array($this, 'filter_archive_title'), 99);
        add_filter('get_the_archive_description', array($this, 'filter_archive_description'), 99);
        add_filter('term_description', array($this, 'filter_term_description'), 99, 2);
        add_filter('wp_robots', array($this, 'filter_robots'), 20);
    }

    // wp-plugin.md#R31
    public static function resolve_term_id_for_url($url) {
        if (!is_string($url) || $url === '') return 0;
        if (!preg_match('#^https?://#i', $url)) return 0;

        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $path = trim($path, '/');
        if ($path === '') return 0;

        global $wp_rewrite;
        if (!isset($wp_rewrite) || !is_object($wp_rewrite)) return 0;
        $rules = $wp_rewrite->wp_rewrite_rules();
        if (empty($rules) || !is_array($rules)) return 0;

        foreach ($rules as $match => $query) {
            if (!preg_match("#^$match#", $path, $matches)) continue;

            $query = preg_replace('!^.+\?!', '', $query);
            $query = addslashes(WP_MatchesMapRegex::apply($query, $matches));
            $qv = array();
            parse_str($query, $qv);
            if (!is_array($qv) || empty($qv)) continue;

            $term_id = self::term_id_from_query_vars($qv);
            if ($term_id > 0) return $term_id;
        }
        return 0;
    }

    private static function term_id_from_query_vars($qv) {
        $pairs = array(
            'category_name' => 'category',
            'tag'           => 'post_tag',
        );
        foreach ($pairs as $var => $taxonomy) {
            if (empty($qv[$var])) continue;
            $term = get_term_by('slug', self::last_segment($qv[$var]), $taxonomy);
            if ($term && !is_wp_error($term)) return (int) $term->term_id;
        }

        if (!empty($qv['taxonomy']) && !empty($qv['term'])) {
            $term = get_term_by('slug', self::last_segment($qv['term']), (string) $qv['taxonomy']);
            if ($term && !is_wp_error($term)) return (int) $term->term_id;
        }

        foreach (get_taxonomies(array('public' => true), 'objects') as $taxonomy) {
            $var = isset($taxonomy->query_var) ? (string) $taxonomy->query_var : '';
            if ($var === '' || empty($qv[$var])) continue;
            $term = get_term_by('slug', self::last_segment($qv[$var]), $taxonomy->name);
            if ($term && !is_wp_error($term)) return (int) $term->term_id;
        }
        return 0;
    }

    private static function last_segment($value) {
        $value = trim((string) $value, '/');
        $parts = explode('/', $value);
        return (string) end($parts);
    }

    public static function write_h1($term_id, $value) {
        return self::store($term_id, self::META_H1, $value);
    }

    public static function write_body($term_id, $value) {
        return self::store($term_id, self::META_BODY, $value);
    }

    // wp-plugin.md#R28
    public static function write_robots($term_id, $value) {
        if (!self::store($term_id, self::META_ROBOTS, $value)) return false;

        $mirror = KAF_Content::robots_framework_meta($value);
        foreach ($mirror as $key => $mirror_value) {
            if (strpos($key, '_yoast_') === 0) continue;
            update_term_meta($term_id, $key, $mirror_value);
        }
        self::write_yoast_taxonomy_meta($term_id, $mirror);
        return true;
    }

    private static function write_yoast_taxonomy_meta($term_id, $mirror) {
        $term = get_term($term_id);
        if (!$term || is_wp_error($term)) return;

        $option = get_option('wpseo_taxonomy_meta');
        if (!is_array($option)) $option = array();
        $taxonomy = (string) $term->taxonomy;
        if (!isset($option[$taxonomy]) || !is_array($option[$taxonomy])) $option[$taxonomy] = array();
        if (!isset($option[$taxonomy][$term_id]) || !is_array($option[$taxonomy][$term_id])) {
            $option[$taxonomy][$term_id] = array();
        }
        $option[$taxonomy][$term_id]['wpseo_noindex'] =
            (isset($mirror['_yoast_wpseo_meta-robots-noindex']) && $mirror['_yoast_wpseo_meta-robots-noindex'] === '1')
                ? 'noindex' : 'index';
        update_option('wpseo_taxonomy_meta', $option, false);
    }

    // wp-plugin.md#R26
    private static function store($term_id, $key, $value) {
        $term_id = (int) $term_id;
        if ($term_id <= 0) return false;
        $term = get_term($term_id);
        if (!$term || is_wp_error($term)) return false;

        $pristine_key = '_kaf_pristine_term_' . ltrim($key, '_');
        if (get_term_meta($term_id, $pristine_key, true) === '') {
            $existing = get_term_meta($term_id, $key, true);
            if ($key === self::META_BODY && $existing === '') {
                $existing = (string) $term->description;
            }
            update_term_meta($term_id, $pristine_key, $existing === '' ? '__kaf_empty__' : $existing);
        }

        update_term_meta($term_id, $key, $value);
        return true;
    }

    private function queried_term_id() {
        if (!is_category() && !is_tag() && !is_tax()) return 0;
        $id = get_queried_object_id();
        return $id > 0 ? (int) $id : 0;
    }

    public function filter_archive_title($title) {
        $term_id = $this->queried_term_id();
        if ($term_id <= 0) return $title;
        $value = get_term_meta($term_id, self::META_H1, true);
        return (is_string($value) && $value !== '') ? $value : $title;
    }

    public function filter_archive_description($description) {
        $term_id = $this->queried_term_id();
        if ($term_id <= 0) return $description;
        $value = get_term_meta($term_id, self::META_BODY, true);
        return (is_string($value) && $value !== '') ? $value : $description;
    }

    public function filter_term_description($description, $term_id = 0) {
        $term_id = (int) $term_id;
        if ($term_id <= 0) $term_id = $this->queried_term_id();
        if ($term_id <= 0) return $description;
        $value = get_term_meta($term_id, self::META_BODY, true);
        return (is_string($value) && $value !== '') ? $value : $description;
    }

    // wp-plugin.md#R28
    public function filter_robots($robots) {
        $term_id = $this->queried_term_id();
        if ($term_id <= 0) return $robots;
        $value = get_term_meta($term_id, self::META_ROBOTS, true);
        if (!is_string($value) || $value === '') return $robots;

        $out = is_array($robots) ? $robots : array();
        foreach (array('index', 'noindex', 'follow', 'nofollow') as $token) {
            unset($out[$token]);
        }
        foreach (array_map('trim', explode(',', $value)) as $token) {
            if ($token === '') continue;
            $parts = explode(':', $token, 2);
            $name = strtolower($parts[0]);
            $out[$name] = count($parts) > 1 ? $parts[1] : true;
        }
        return $out;
    }
}
