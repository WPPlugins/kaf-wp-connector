<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Sitemap {
    private $main;

    public function __construct($main) {
        $this->main = $main;
        add_filter('wp_sitemaps_posts_query_args', array($this, 'exclude_core_posts'));
        add_filter('wpseo_exclude_from_sitemap_by_post_ids', array($this, 'merge_excluded_ids'));
        add_filter('rank_math/sitemap/posts_to_exclude', array($this, 'merge_excluded_ids'));
        add_action('wp_sitemaps_init', array($this, 'register_included_provider'));
        add_filter('wpseo_sitemap_page_content', array($this, 'yoast_included_entries'));
    }

    public static function included_urls() {
        $cfg = class_exists('KAF_Parse_Time_Filters') ? KAF_Parse_Time_Filters::settings() : array();
        $paths = isset($cfg['sitemap_include']) && is_array($cfg['sitemap_include']) ? $cfg['sitemap_include'] : array();
        $out = array();
        foreach ($paths as $p) {
            if (!is_string($p) || $p === '' || $p[0] !== '/' || self::is_excluded_url($p)) continue;
            $out[] = home_url($p);
        }
        return array_values(array_unique($out));
    }

    public function register_included_provider($server) {
        if (empty(self::included_urls()) || !class_exists('WP_Sitemaps_Provider')) return;
        $server->registry->add_provider('kafextra', new KAF_Sitemap_Included_Provider());
    }

    public function yoast_included_entries($content) {
        foreach (self::included_urls() as $url) {
            $content .= '<url><loc>' . esc_url($url) . '</loc></url>' . "\n";
        }
        return $content;
    }

    private static $excluded_ids = null;

    public static function excluded_paths() {
        $cfg = class_exists('KAF_Parse_Time_Filters') ? KAF_Parse_Time_Filters::settings() : array();
        $paths = isset($cfg['sitemap_exclude']) && is_array($cfg['sitemap_exclude']) ? $cfg['sitemap_exclude'] : array();
        $out = array();
        foreach ($paths as $p) {
            if (is_string($p) && $p !== '') $out[rtrim($p, '/')] = true;
        }
        return $out;
    }

    private static function is_excluded_url($url) {
        $paths = self::excluded_paths();
        if (empty($paths)) return false;
        $path = wp_parse_url((string) $url, PHP_URL_PATH);
        return is_string($path) && isset($paths[rtrim($path, '/')]);
    }

    public static function excluded_ids() {
        if (self::$excluded_ids !== null) return self::$excluded_ids;
        $ids = array();
        foreach (array_keys(self::excluded_paths()) as $path) {
            $id = url_to_postid(home_url($path === '' ? '/' : $path . '/'));
            if ($id > 0) $ids[] = (int) $id;
        }
        self::$excluded_ids = array_values(array_unique($ids));
        return self::$excluded_ids;
    }

    public function exclude_core_posts($args) {
        $ids = self::excluded_ids();
        if (empty($ids)) return $args;
        $args['post__not_in'] = array_values(array_unique(array_merge(isset($args['post__not_in']) ? (array) $args['post__not_in'] : array(), $ids))); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
        return $args;
    }

    public function merge_excluded_ids($ids) {
        $own = self::excluded_ids();
        if (empty($own)) return $ids;
        return array_values(array_unique(array_merge(is_array($ids) ? $ids : array(), $own)));
    }

    private function detect_active_seo_plugin() {
        return KAF_Content::active_seo_framework();
    }

    public function generate_sitemap($request) {

        $active_seo_plugin = $this->detect_active_seo_plugin();
        if ($active_seo_plugin) {
            return array(
                'success' => true,
                'skipped' => true,
                'skipped_reason' => 'seo_plugin_active',
                'plugin' => $active_seo_plugin,
                'message' => "SEO plugin '{$active_seo_plugin}' aktif, sitemap yönetimi ona bırakıldı."
            );
        }

        try {

            $index_saved = KAF_Content::write_root_file('sitemap.xml', $this->create_sitemap_index());
            $pages_saved = KAF_Content::write_root_file('sitemap-pages.xml', $this->create_pages_sitemap());
            $posts_saved = KAF_Content::write_root_file('sitemap-posts.xml', $this->create_posts_sitemap());
            $categories_saved = KAF_Content::write_root_file('sitemap-categories.xml', $this->create_categories_sitemap());

            $products_saved = true;
            if (class_exists('WooCommerce')) {
                $products_saved = KAF_Content::write_root_file('sitemap-products.xml', $this->create_products_sitemap());
            }

            if ($index_saved && $pages_saved && $posts_saved && $categories_saved && $products_saved) {

                $sitemap_url = home_url('/sitemap.xml');

                return array(
                    'success' => true,
                    'message' => 'Sitemap başarıyla oluşturuldu ve kaydedildi.',
                    'sitemap_url' => $sitemap_url
                );
            } else {

                return new WP_Error('save_failed', 'Sitemap dosyaları kaydedilemedi. Dosya izinlerini kontrol edin.', array('status' => 500));
            }
        } catch (Exception $e) {

            return new WP_Error('sitemap_error', 'Sitemap oluşturulurken hata oluştu: ' . $e->getMessage(), array('status' => 500));
        }
    }

    public function add_url_to_sitemap($request) {
        try {

            $params = $request->get_json_params();
            $url_to_add = isset($params['url']) ? esc_url_raw($params['url']) : '';
            $priority = isset($params['priority']) ? sanitize_text_field($params['priority']) : '0.7';
            $changefreq = isset($params['changefreq']) ? sanitize_text_field($params['changefreq']) : 'weekly';

            if (empty($url_to_add)) {
                return new WP_Error('missing_url', 'URL parametresi gereklidir', array('status' => 400));
            }

            $site_url = home_url();
            $site_domain = wp_parse_url($site_url, PHP_URL_HOST);
            $url_domain = wp_parse_url($url_to_add, PHP_URL_HOST);

            if ($site_domain !== $url_domain) {
                return new WP_Error('invalid_domain', 'URL, site domain\'ine ait olmalıdır', array('status' => 400));
            }

            $response = wp_remote_head($url_to_add, array('timeout' => 5));

            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) != 200) {
                return new WP_Error(
                    'url_not_accessible',
                    'URL erişilebilir değil veya 404 hatası veriyor',
                    array(
                        'status' => 400,
                        'status_code' => is_wp_error($response) ? 'error' : wp_remote_retrieve_response_code($response)
                    )
                );
            }

            $url_type = $this->determine_url_type($url_to_add);

            if ($url_type === 'post' && !$this->url_exists_in_site($url_to_add)) {
                return new WP_Error('url_not_found', 'URL sitede bulunamadı', array('status' => 400));
            }

            $sitemap_file = '';
            switch ($url_type) {
                case 'page':
                    $sitemap_file = 'sitemap-pages.xml';
                    break;
                case 'post':
                    $sitemap_file = 'sitemap-posts.xml';
                    break;
                case 'category':
                    $sitemap_file = 'sitemap-categories.xml';
                    break;
                case 'product':
                    $sitemap_file = 'sitemap-products.xml';
                    break;
                default:
                    $sitemap_file = 'sitemap-posts.xml';
            }

            $sitemap_path = KAF_Content::root_file_path($sitemap_file);

            if (!file_exists($sitemap_path)) {
                $this->generate_sitemap($request);
            }

            $sitemap_content = file_get_contents($sitemap_path);

            if ($sitemap_content === false) {
                return new WP_Error('read_failed', 'Sitemap dosyası okunamadı', array('status' => 500));
            }

            if (strpos($sitemap_content, '<loc>' . esc_url($url_to_add) . '</loc>') !== false) {
                return array(
                    'success' => true,
                    'message' => 'URL zaten sitemap\'te mevcut',
                    'sitemap_url' => home_url('/' . $sitemap_file)
                );
            }

            $xml = simplexml_load_string($sitemap_content);

            if (!$xml) {
                return new WP_Error('parse_failed', 'Sitemap XML\'i parse edilemedi', array('status' => 500));
            }

            $url_entry = $this->get_url_entry($url_to_add, $priority, $changefreq, gmdate('c'));

            $new_content = str_replace('</urlset>', $url_entry . '</urlset>', $sitemap_content);

            if (!KAF_Content::write_root_file($sitemap_file, $new_content)) {
                return new WP_Error('save_failed', 'Güncellenmiş sitemap kaydedilemedi', array('status' => 500));
            }

            return array(
                'success' => true,
                'message' => 'URL sitemap\'e başarıyla eklendi',
                'sitemap_url' => home_url('/' . $sitemap_file),
                'url_type' => $url_type
            );

        } catch (Exception $e) {

            return new WP_Error('add_url_error', 'URL sitemap\'e eklenirken hata oluştu: ' . $e->getMessage(), array('status' => 500));
        }
    }

    private function url_exists_in_site($url) {

        $url_path = wp_parse_url($url, PHP_URL_PATH);

        $slug = basename(untrailingslashit($url_path));

        $args = array(
            'name' => $slug,
            'post_type' => array('post', 'page', 'product'),
            'post_status' => 'publish',
            'numberposts' => 1
        );

        $posts = get_posts($args);

        if (!empty($posts)) {
            return true;
        }

        $term = get_term_by('slug', $slug, 'category');
        if ($term) {
            return true;
        }

        $term = get_term_by('slug', $slug, 'post_tag');
        if ($term) {
            return true;
        }

        if (class_exists('WooCommerce')) {
            $term = get_term_by('slug', $slug, 'product_cat');
            if ($term) {
                return true;
            }
        }

        $response = wp_remote_head($url, array('timeout' => 5));

        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) == 200) {
            return true;
        }

        return false;
    }

    private function create_sitemap_index() {

        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        $sitemap .= $this->get_sitemap_entry('sitemap-pages.xml');

        $sitemap .= $this->get_sitemap_entry('sitemap-posts.xml');

        $sitemap .= $this->get_sitemap_entry('sitemap-categories.xml');

        if (class_exists('WooCommerce')) {
            $sitemap .= $this->get_sitemap_entry('sitemap-products.xml');
        }

        $sitemap .= '</sitemapindex>';

        return $sitemap;
    }

    private function create_pages_sitemap() {

        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        $sitemap .= $this->get_url_entry(home_url('/'), '1.0', 'daily');

        $pages = get_pages(array('status' => 'publish'));
        foreach ($pages as $page) {
            $sitemap .= $this->get_url_entry(get_permalink($page->ID), '0.8', 'weekly', get_the_modified_date('c', $page->ID));
        }
        foreach (self::included_urls() as $url) {
            $sitemap .= $this->get_url_entry($url, '0.5', 'weekly');
        }

        $sitemap .= '</urlset>';

        return $sitemap;
    }

    private function create_posts_sitemap() {

        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        $posts = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'numberposts' => -1
        ));

        foreach ($posts as $post) {
            $sitemap .= $this->get_url_entry(get_permalink($post->ID), '0.6', 'monthly', get_the_modified_date('c', $post->ID));
        }

        $sitemap .= '</urlset>';

        return $sitemap;
    }

    private function create_categories_sitemap() {

        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        $categories = get_categories(array('hide_empty' => true));
        foreach ($categories as $category) {
            $sitemap .= $this->get_url_entry(get_category_link($category->term_id), '0.5', 'monthly');
        }

        $sitemap .= '</urlset>';

        return $sitemap;
    }

    private function create_products_sitemap() {

        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $sitemap .= '<!-- Generated by AI SEO Tool - KAF-AI -> https://kaf.simur.org -->' . "\n";
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        $products = get_posts(array(
            'post_type' => 'product',
            'post_status' => 'publish',
            'numberposts' => -1
        ));

        foreach ($products as $product) {
            $sitemap .= $this->get_url_entry(get_permalink($product->ID), '0.7', 'weekly', get_the_modified_date('c', $product->ID));
        }

        $product_categories = get_terms(array(
            'taxonomy' => 'product_cat',
            'hide_empty' => true
        ));

        foreach ($product_categories as $category) {
            $sitemap .= $this->get_url_entry(get_term_link($category), '0.5', 'weekly');
        }

        $sitemap .= '</urlset>';

        return $sitemap;
    }

    private function get_sitemap_entry($sitemap_file) {
        $entry = "\t<sitemap>\n";
        $entry .= "\t\t<loc>" . esc_url(home_url('/' . $sitemap_file)) . "</loc>\n";
        $entry .= "\t\t<lastmod>" . gmdate('c') . "</lastmod>\n";
        $entry .= "\t</sitemap>\n";

        return $entry;
    }

    private function get_url_entry($url, $priority = '0.5', $changefreq = 'monthly', $lastmod = '') {
        if (self::is_excluded_url($url)) return '';
        $entry = "\t<url>\n";
        $entry .= "\t\t<loc>" . esc_url($url) . "</loc>\n";

        if (!empty($lastmod)) {
            $entry .= "\t\t<lastmod>" . esc_html($lastmod) . "</lastmod>\n";
        }

        $entry .= "\t\t<changefreq>" . esc_html($changefreq) . "</changefreq>\n";
        $entry .= "\t\t<priority>" . esc_html($priority) . "</priority>\n";
        $entry .= "\t</url>\n";

        return $entry;
    }

    private function determine_url_type($url) {

        $pages = get_pages(array('status' => 'publish'));
        foreach ($pages as $page) {
            if (get_permalink($page->ID) === $url) {
                return 'page';
            }
        }

        $posts = get_posts(array(
            'post_type' => 'post',
            'post_status' => 'publish',
            'numberposts' => -1
        ));

        foreach ($posts as $post) {
            if (get_permalink($post->ID) === $url) {
                return 'post';
            }
        }

        $categories = get_categories(array('hide_empty' => true));
        foreach ($categories as $category) {
            if (get_category_link($category->term_id) === $url) {
                return 'category';
            }
        }

        if (class_exists('WooCommerce')) {
            $products = get_posts(array(
                'post_type' => 'product',
                'post_status' => 'publish',
                'numberposts' => -1
            ));

            foreach ($products as $product) {
                if (get_permalink($product->ID) === $url) {
                    return 'product';
                }
            }

            $product_categories = get_terms(array(
                'taxonomy' => 'product_cat',
                'hide_empty' => true
            ));

            foreach ($product_categories as $category) {
                if (get_term_link($category) === $url) {
                    return 'product';
                }
            }
        }

        return 'post';
    }
}

if (class_exists('WP_Sitemaps_Provider')) {
    class KAF_Sitemap_Included_Provider extends WP_Sitemaps_Provider {
        public function __construct() {
            $this->name = 'kafextra';
            $this->object_type = 'kafextra';
        }

        public function get_url_list($page_num, $object_subtype = '') {
            return array_map(function ($url) { return array('loc' => $url); }, KAF_Sitemap::included_urls());
        }

        public function get_max_num_pages($object_subtype = '') {
            return empty(KAF_Sitemap::included_urls()) ? 0 : 1;
        }
    }
}
