<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Parse_Time_Filters {
    private $main;
    const OPTION = 'kaf_parse_time_config';
    public $option_name = self::OPTION;

    public function __construct($main) {
        $this->main = $main;
        add_filter('script_loader_tag', array($this, 'filter_script_tag'), 10, 3);
        add_filter('style_loader_tag', array($this, 'filter_style_tag'), 10, 4);
        add_filter('the_content', array($this, 'filter_mixed_content'), 999);
        add_action('template_redirect', array($this, 'start_mixed_buffer'), PHP_INT_MIN);
        add_action('wp_enqueue_scripts', array($this, 'move_scripts_to_footer'), PHP_INT_MAX);
        add_filter('the_content', array($this, 'filter_content_repairs'), 998);
        add_action('wp_footer', array($this, 'render_social_links'));
        add_action('woocommerce_single_product_summary', array($this, 'render_trust_block'), 35);
        add_action('woocommerce_before_cart', array($this, 'render_trust_block'));
        add_action('woocommerce_before_checkout_form', array($this, 'render_trust_block'));
        add_filter('render_block', array($this, 'filter_cart_blocks'), 10, 2);
        add_action('woocommerce_before_shop_loop', array($this, 'render_term_proof'), 5);
    }

    public static function settings() {
        $raw = get_option(self::OPTION, '');
        if (empty($raw)) return array();
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : array();
    }

    private function front_request() {
        return !$this->bypass_active() && !is_admin() && !is_feed() && !wp_doing_ajax() && !(defined('REST_REQUEST') && REST_REQUEST);
    }

    private static function request_path() {
        $uri = KAF_Content::request_uri();
        $path = wp_parse_url($uri !== '' ? $uri : '/', PHP_URL_PATH);
        return is_string($path) ? rtrim($path, '/') : '';
    }

    public function filter_content_repairs($content) {
        if (!$this->front_request() || !in_the_loop() || !is_main_query()) return $content;
        $cfg = $this->config();
        if (!empty($cfg['empty_headings'])) $content = KAF_Page_Repairs::drop_empty_headings($content);
        $contact = isset($cfg['contact_block']) && is_array($cfg['contact_block']) ? $cfg['contact_block'] : null;
        if ($contact && is_singular() && !empty($contact['path']) && rtrim((string) $contact['path'], '/') === self::request_path()) {
            $content .= KAF_Page_Repairs::contact_block($contact);
        }
        return $content;
    }

    public function render_social_links() {
        if (!$this->front_request() || !is_front_page()) return;
        $cfg = $this->config();
        if (empty($cfg['social_links'])) return;
        echo wp_kses_post(KAF_Page_Repairs::social_block());
    }

    private $trust_done = false;

    private function trust_html() {
        if ($this->trust_done || !$this->front_request()) return '';
        $cfg = $this->config();
        if (empty($cfg['trust_block'])) return '';
        $this->trust_done = true;
        return KAF_Page_Repairs::trust_block();
    }

    public function render_trust_block() {
        echo wp_kses_post($this->trust_html());
    }

    public function filter_cart_blocks($html, $block) {
        if (!in_array(isset($block['blockName']) ? $block['blockName'] : '', array('woocommerce/cart', 'woocommerce/checkout'), true)) return $html;
        return $this->trust_html() . $html;
    }

    public function render_term_proof() {
        if (!$this->front_request() || !is_tax(array('product_cat', 'product_tag'))) return;
        $cfg = $this->config();
        if (empty($cfg['social_proof'])) return;
        $term = get_queried_object();
        if ($term && isset($term->term_id, $term->taxonomy)) echo wp_kses_post(KAF_Page_Repairs::term_proof($term->term_id, $term->taxonomy));
    }

    public function move_scripts_to_footer() {
        if ($this->bypass_active() || is_admin()) return;
        $cfg = $this->config();
        if (empty($cfg['footer_scripts'])) return;
        $scripts = wp_scripts();
        $exclude = isset($cfg['footer_exclude']) && is_array($cfg['footer_exclude']) ? $cfg['footer_exclude'] : array();
        foreach ($scripts->registered as $handle => $dep) {
            if (in_array($handle, $exclude, true)) continue;
            if (!empty($dep->extra['group'])) continue;
            $scripts->add_data($handle, 'group', 1);
        }
    }

    public function start_mixed_buffer() {
        if ($this->bypass_active() || is_admin() || is_feed() || wp_doing_ajax() || (defined('REST_REQUEST') && REST_REQUEST)) return;
        $cfg = $this->config();
        $mixed = !empty($cfg['mixed_content_swap']) && is_ssl();
        $doctype = !empty($cfg['doctype_fix']);
        $inline = !empty($cfg['inline_assets']) && !is_user_logged_in();
        $embedded = !empty($cfg['embedded_images']);
        $jsonld = !empty($cfg['jsonld_fix']);
        $hreflang = !empty($cfg['hreflang_fix']);
        $structure = (string) get_option('permalink_structure', '');
        $canonical = !empty($cfg['canonical_slash']) && $structure !== '';
        $with_slash = substr($structure, -1) === '/';
        $author = !empty($cfg['author_link']) && is_singular() ? KAF_Page_Repairs::author_archive(get_queried_object()) : null;
        if (!$mixed && !$doctype && !$inline && !$embedded && !$jsonld && !$hreflang && !$author && !$canonical) return;
        $request_uri = KAF_Content::request_uri();
        $current = $hreflang ? home_url($request_uri !== '' ? $request_uri : '/') : '';
        ob_start(function ($html) use ($mixed, $doctype, $inline, $embedded, $jsonld, $hreflang, $author, $canonical, $with_slash, $current) {
            if (!is_string($html) || stripos($html, '<html') === false) return $html;
            if ($embedded) $html = KAF_Page_Repairs::embed_images($html, array(__CLASS__, 'asset_url'));
            if ($inline) $html = self::externalize_inline($html);
            if ($mixed) $html = self::swap_own_http($html);
            if ($jsonld) $html = KAF_Page_Repairs::repair_jsonld($html);
            if ($author) $html = KAF_Page_Repairs::link_author($html, $author['name'], $author['url']);
            if ($canonical) $html = KAF_Page_Repairs::align_canonical_slash($html, $with_slash);
            if ($hreflang) $html = KAF_Page_Repairs::repair_hreflang($html, $current);
            if ($doctype) $html = self::ensure_doctype($html);
            return $html;
        });
    }

    const ASSET_DIR = 'kaf-assets';
    const ASSET_CAP = 2000;
    const STYLE_MIN = 2048;

    public static function asset_url($body, $ext, $stem = '') {
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return '';
        $dir = trailingslashit($upload['basedir']) . self::ASSET_DIR;
        $name = ($stem !== '' ? $stem . '-' . substr(md5($body), 0, 8) : md5($body)) . '.' . $ext;
        $file = $dir . '/' . $name;
        if (!file_exists($file)) {
            if (!is_dir($dir) && !wp_mkdir_p($dir)) return '';
            $count = count((array) glob($dir . '/*.' . $ext));
            if ($count >= self::ASSET_CAP) return '';
            if (file_put_contents($file, $body, LOCK_EX) === false) return '';
        }
        return trailingslashit($upload['baseurl']) . self::ASSET_DIR . '/' . $name;
    }

    public static function externalize_inline($html) {
        $html = preg_replace_callback('#<script(?![^>]*\bsrc=)([^>]*)>(.*?)</script>#is', function ($m) {
            if (preg_match('#\btype=["\']?([^"\'\s>]+)#i', $m[1], $tm) && !preg_match('#^(text/javascript|application/javascript|module)$#i', $tm[1])) return $m[0];
            $body = trim($m[2]);
            if ($body === '' || preg_match('#nonce|document\.write|document\.currentScript#i', $body)) return $m[0];
            $url = self::asset_url($body, 'js');
            if ($url === '') return $m[0];
            $attrs = preg_replace('#\s+type=["\']?(text|application)/javascript["\']?#i', '', $m[1]);
            return '<script' . $attrs . ' src="' . esc_url($url) . '"></script>';
        }, $html);
        $html = preg_replace_callback('#<style\b([^>]*)>(.*?)</style>#is', function ($m) {
            $body = trim($m[2]);
            if (strlen($body) < self::STYLE_MIN) return $m[0];
            $url = self::asset_url($body, 'css');
            if ($url === '') return $m[0];
            $media = preg_match('#\bmedia=["\']([^"\']+)["\']#i', $m[1], $mm) ? ' media="' . esc_attr($mm[1]) . '"' : '';
            $id = preg_match('#\bid=["\']([^"\']+)["\']#i', $m[1], $im) ? ' id="' . esc_attr($im[1]) . '"' : '';
            return '<link rel="stylesheet"' . $id . ' href="' . esc_url($url) . '"' . $media . '>'; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet
        }, $html);
        return $html;
    }

    public static function ensure_doctype($html) {
        if (preg_match('/^\s*<!doctype\s/i', $html)) return $html;
        return "<!DOCTYPE html>\n" . ltrim($html);
    }

    public static function swap_own_http($html) {
        $site_host = KAF_Content::site_host();
        if (empty($site_host)) return $html;
        $bare = preg_replace('/^www\./i', '', $site_host);
        $pattern = '#(["\'(,\s=])http://((?:www\.)?' . preg_quote($bare, '#') . ')(?=[/"\'\s)?:]|$)#i';
        $replaced = preg_replace($pattern, '$1https://$2', $html);
        return $replaced === null ? $html : $replaced;
    }

    private function config() {
        return self::settings();
    }

    private function bypass_active() {
        return isset($this->main->crawler_bypass) && $this->main->crawler_bypass->is_crawler_request();
    }

    public function filter_script_tag($tag, $handle, $src) {
        if ($this->bypass_active()) return $tag;
        if (is_admin()) return $tag;
        $cfg = $this->config();
        if (empty($cfg['defer_scripts'])) return $tag;
        $exclude = isset($cfg['defer_exclude']) && is_array($cfg['defer_exclude']) ? $cfg['defer_exclude'] : array();
        if (in_array($handle, $exclude, true)) return $tag;

        if (strpos($tag, ' defer') !== false || strpos($tag, ' async') !== false) return $tag;
        return str_replace('<script ', '<script defer ', $tag);
    }

    public function filter_style_tag($tag, $handle, $href, $media) {
        if ($this->bypass_active()) return $tag;
        if (is_admin()) return $tag;
        $cfg = $this->config();
        if (empty($cfg['preload_non_critical_css'])) return $tag;
        $critical = isset($cfg['critical_css_handles']) && is_array($cfg['critical_css_handles']) ? $cfg['critical_css_handles'] : array();
        if (in_array($handle, $critical, true)) return $tag;

        if (strpos($tag, "rel='stylesheet'") === false && strpos($tag, 'rel="stylesheet"') === false) {
            return $tag;
        }
        $swapped = preg_replace(
            '/rel=([\'"])stylesheet\1/',
            'rel="preload" as="style" onload="this.onload=null;this.rel=\'stylesheet\'"',
            $tag,
            1
        );
        $noscript = "<noscript>" . $tag . "</noscript>";
        return $swapped . $noscript;
    }

    public function filter_mixed_content($content) {
        if ($this->bypass_active()) return $content;
        $cfg = $this->config();
        if (empty($cfg['mixed_content_swap'])) return $content;
        return self::swap_own_http($content);
    }

    public function set_policy($request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return new WP_Error('invalid_body', 'JSON body bekleniyor.', array('status' => 400));
        }
        update_option(self::OPTION, wp_json_encode($body));
        return array('success' => true, 'policy' => $body);
    }

    public function get_policy($request) {
        return array('success' => true, 'policy' => $this->config());
    }
}
