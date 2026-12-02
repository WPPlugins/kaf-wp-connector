<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Page_Repairs {
    const EMBED_MAX = 2097152;
    const LOST_ESCAPE = '/(?<![\\\\%])u(00[89a-f][0-9a-f]|01[0-7][0-9a-f])/';

    public static function embed_images($html, $store) {
        if (stripos($html, 'data:image/') === false) return $html;
        $out = preg_replace_callback('#<img\b[^>]*>#i', function ($t) use ($store) {
            $tag = $t[0];
            if (stripos($tag, 'data:image/') === false || preg_match('#\bdata-(?:lazy-)?src\s*=#i', $tag)) return $tag;
            $alt = preg_match('#\balt\s*=\s*(["\'])(.*?)\1#is', $tag, $am) ? html_entity_decode($am[2], ENT_QUOTES) : '';
            $stem = function_exists('sanitize_title') ? substr(sanitize_title($alt), 0, 60) : '';
            if ($stem === '' || strlen(str_replace('-', '', $stem)) <= 3) $stem = 'gorsel';
            return preg_replace_callback('#(?<![-\w])src=(["\'])data:image/(png|jpe?g|gif|webp|svg\+xml);base64,([A-Za-z0-9+/=\s]+)\1#i', function ($m) use ($store, $stem) {
                $body = base64_decode(preg_replace('#\s+#', '', $m[3]), true);
                if ($body === false || $body === '' || strlen($body) > self::EMBED_MAX) return $m[0];
                $ext = strtolower($m[2]);
                if ($ext === 'svg+xml') {
                    if (preg_match('#<script|\bon[a-z]+\s*=|javascript:|<foreignObject|<!ENTITY#i', $body)) return $m[0];
                    $ext = 'svg';
                } elseif ($ext === 'jpeg') {
                    $ext = 'jpg';
                }
                $url = call_user_func($store, $body, $ext, $stem);
                if (!is_string($url) || $url === '') return $m[0];
                return 'src=' . $m[1] . esc_url($url) . $m[1];
            }, $tag, 1);
        }, $html);
        return $out === null ? $html : $out;
    }

    private static function is_prose($v) {
        if (strpos($v, '://') !== false || stripos($v, 'data:') === 0 || strpos($v, '/') === 0 || strpos($v, '@') !== false) return false;
        if (strpos($v, ' ') === false && strlen($v) > 40) return false;
        return true;
    }

    public static function restore_escapes($text) {
        if (!self::is_prose($text)) return $text;
        $out = preg_replace_callback(self::LOST_ESCAPE, function ($m) {
            return html_entity_decode('&#' . hexdec($m[1]) . ';', ENT_QUOTES, 'UTF-8');
        }, $text);
        return $out === null ? $text : $out;
    }

    private static function map_jsonld($html, $fn) {
        $out = preg_replace_callback('#(<script\b[^>]*\btype=["\']application/ld\+json["\'][^>]*>)(.*?)(</script>)#is', function ($m) use ($fn) {
            $data = json_decode(trim($m[2]), true);
            if (!is_array($data)) return $m[0];
            $changed = false;
            $data = call_user_func_array($fn, array($data, &$changed));
            if (!$changed) return $m[0];
            $json = wp_json_encode($data, JSON_UNESCAPED_UNICODE);
            return $json ? $m[1] . $json . $m[3] : $m[0];
        }, $html);
        return $out === null ? $html : $out;
    }

    public static function repair_jsonld($html) {
        if (stripos($html, 'application/ld+json') === false) return $html;
        return self::map_jsonld($html, function ($data, &$changed) {
            array_walk_recursive($data, function (&$v) use (&$changed) {
                if (!is_string($v)) return;
                $fixed = KAF_Page_Repairs::restore_escapes($v);
                if ($fixed !== $v) { $v = $fixed; $changed = true; }
            });
            return $data;
        });
    }

    private static function attr($tag, $name) {
        return preg_match('#\b' . $name . '\s*=\s*(["\'])(.*?)\1#is', $tag, $m) ? html_entity_decode($m[2], ENT_QUOTES) : null;
    }

    public static function normalize_lang($code) {
        $code = str_replace('_', '-', trim((string) $code));
        if (strcasecmp($code, 'x-default') === 0) return 'x-default';
        $parts = explode('-', $code);
        $parts[0] = strtolower($parts[0]);
        if (isset($parts[1]) && strlen($parts[1]) === 2) $parts[1] = strtoupper($parts[1]);
        return implode('-', $parts);
    }

    private static function same_url($a, $b) {
        $na = rtrim(preg_replace('#^https?://#i', '', (string) $a), '/');
        $nb = rtrim(preg_replace('#^https?://#i', '', (string) $b), '/');
        return strcasecmp($na, $nb) === 0;
    }

    public static function repair_hreflang($html, $current_url) {
        if (stripos($html, 'hreflang') === false) return $html;
        $canonical = null;
        if (preg_match_all('#<link\b[^>]*>#i', $html, $links)) {
            foreach ($links[0] as $tag) {
                if (strcasecmp((string) self::attr($tag, 'rel'), 'canonical') === 0) { $canonical = self::attr($tag, 'href'); break; }
            }
        }
        $drop = $canonical !== null && $canonical !== '' && $current_url !== '' && !self::same_url($canonical, $current_url);
        $out = preg_replace_callback('#<link\b[^>]*>\s*#i', function ($m) use ($drop) {
            $tag = $m[0];
            $lang = self::attr($tag, 'hreflang');
            if ($lang === null || strcasecmp((string) self::attr($tag, 'rel'), 'alternate') !== 0) return $tag;
            if ($drop) return '';
            $norm = self::normalize_lang($lang);
            if ($norm === $lang) return $tag;
            return preg_replace('#\bhreflang\s*=\s*(["\'])(.*?)\1#i', 'hreflang="' . esc_attr($norm) . '"', $tag, 1);
        }, $html);
        return $out === null ? $html : $out;
    }

    public static function align_canonical_slash($html, $with_slash) {
        $home_host = preg_replace('/^www\./i', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
        $out = preg_replace_callback('#<link\b[^>]*>#i', function ($m) use ($with_slash, $home_host) {
            $tag = $m[0];
            if (strcasecmp((string) self::attr($tag, 'rel'), 'canonical') !== 0) return $tag;
            $href = (string) self::attr($tag, 'href');
            $parts = wp_parse_url($href);
            $path = isset($parts['path']) ? $parts['path'] : '';
            if ($path === '' || $path === '/' || preg_match('/\.[a-z0-9]{2,5}$/i', $path)) return $tag;
            if (!empty($parts['host']) && strcasecmp(preg_replace('/^www\./i', '', $parts['host']), $home_host) !== 0) return $tag;
            $want = $with_slash ? rtrim($path, '/') . '/' : rtrim($path, '/');
            if ($want === $path) return $tag;
            $at = strpos($href, $path);
            $fixed = substr($href, 0, $at) . $want . substr($href, $at + strlen($path));
            return preg_replace('#\bhref\s*=\s*(["\'])(.*?)\1#i', 'href="' . esc_url($fixed) . '"', $tag, 1);
        }, $html);
        return $out === null ? $html : $out;
    }

    public static function link_author($html, $name, $url) {
        if ($name === '' || $url === '' || stripos($html, 'application/ld+json') === false) return $html;
        $walk = function ($node, &$changed) use (&$walk, $name, $url) {
            if (!is_array($node)) return $node;
            $type = isset($node['@type']) ? (array) $node['@type'] : array();
            if (in_array('Person', $type, true) && isset($node['name']) && is_string($node['name']) && strcasecmp(trim($node['name']), $name) === 0 && empty($node['url'])) {
                $node['url'] = $url;
                $changed = true;
            }
            foreach ($node as $k => $v) {
                if (is_array($v)) $node[$k] = $walk($v, $changed);
            }
            return $node;
        };
        return self::map_jsonld($html, function ($data, &$changed) use ($walk) {
            return $walk($data, $changed);
        });
    }

    public static function author_archive($post) {
        if (!$post || empty($post->post_author) || !post_type_supports($post->post_type, 'author')) return null;
        if (class_exists('WPSEO_Options') && WPSEO_Options::get('disable-author')) return null;
        $rm = get_option('rank-math-options-titles', array());
        if (is_array($rm) && !empty($rm['disable_author_archives']) && $rm['disable_author_archives'] !== 'off') return null;
        if (!count_user_posts((int) $post->post_author, $post->post_type, true)) return null;
        $name = get_the_author_meta('display_name', (int) $post->post_author);
        $url = get_author_posts_url((int) $post->post_author);
        if (!is_string($name) || $name === '' || !is_string($url) || $url === '') return null;
        return array('name' => $name, 'url' => $url);
    }

    private static function turkish() {
        return stripos((string) get_locale(), 'tr') === 0;
    }

    public static function store_address() {
        if (!class_exists('WooCommerce')) return '';
        $parts = array_filter(array_map('trim', array(
            (string) get_option('woocommerce_store_address', ''),
            (string) get_option('woocommerce_store_address_2', ''),
            trim((string) get_option('woocommerce_store_postcode', '') . ' ' . (string) get_option('woocommerce_store_city', '')),
        )));
        return implode(', ', $parts);
    }

    public static function contact_block($cfg) {
        $address = isset($cfg['address']) && is_string($cfg['address']) ? trim($cfg['address']) : '';
        $phone = isset($cfg['phone']) && is_string($cfg['phone']) ? trim($cfg['phone']) : '';
        if ($address === '') $address = self::store_address();
        if ($address === '' && $phone === '') return '';
        $tr = self::turkish();
        $html = '<div class="kaf-contact">';
        if ($address !== '') $html .= '<p>' . ($tr ? 'Adres: ' : 'Address: ') . esc_html($address) . '</p>';
        if ($phone !== '') {
            $tel = preg_replace('/[^0-9+]/', '', $phone);
            $html .= '<p>' . ($tr ? 'Telefon: ' : 'Phone: ') . '<a href="tel:' . esc_attr($tel) . '">' . esc_html($phone) . '</a></p>';
        }
        return $html . '</div>';
    }

    public static function social_profiles() {
        $urls = array();
        $yoast = get_option('wpseo_social', array());
        if (is_array($yoast)) {
            if (!empty($yoast['facebook_site'])) $urls[] = $yoast['facebook_site'];
            if (!empty($yoast['twitter_site'])) $urls[] = 'https://x.com/' . ltrim($yoast['twitter_site'], '@');
            if (!empty($yoast['other_social_urls']) && is_array($yoast['other_social_urls'])) $urls = array_merge($urls, $yoast['other_social_urls']);
        }
        $rm = get_option('rank-math-options-titles', array());
        if (is_array($rm)) {
            if (!empty($rm['social_url_facebook'])) $urls[] = $rm['social_url_facebook'];
            if (!empty($rm['social_additional_profiles'])) $urls = array_merge($urls, preg_split('/\s+/', (string) $rm['social_additional_profiles']));
        }
        $out = array();
        foreach ($urls as $u) {
            $u = esc_url_raw(trim((string) $u));
            $host = strtolower((string) wp_parse_url($u, PHP_URL_HOST));
            if ($host === '' || isset($out[$u])) continue;
            $out[$u] = ucfirst(preg_replace('/^(www\.|m\.)/', '', explode('.', preg_replace('/^(www\.|m\.)/', '', $host))[0]));
        }
        return $out;
    }

    public static function social_block() {
        $profiles = self::social_profiles();
        if (empty($profiles)) return '';
        $links = array();
        foreach ($profiles as $url => $label) {
            $links[] = '<a href="' . esc_url($url) . '" rel="me noopener" target="_blank">' . esc_html($label) . '</a>';
        }
        return '<p class="kaf-social">' . implode(' · ', $links) . '</p>';
    }

    public static function trust_lines() {
        if (!class_exists('WooCommerce') || !function_exists('WC')) return array();
        $tr = self::turkish();
        $lines = array();
        if (is_ssl()) $lines[] = $tr ? 'SSL ile korunan bağlantı' : 'Protected by SSL';
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways() : array();
        $names = array();
        foreach ((array) $gateways as $id => $gw) {
            if (in_array($id, array('bacs', 'cheque', 'cod'), true)) continue;
            $title = is_object($gw) && method_exists($gw, 'get_title') ? wp_strip_all_tags($gw->get_title()) : '';
            if ($title !== '') $names[] = $title;
        }
        if (is_ssl() && !empty($names)) $lines[] = ($tr ? 'Güvenli ödeme: ' : 'Secure payment: ') . implode(', ', array_slice($names, 0, 3));
        $free = self::free_shipping_min();
        if ($free !== null) {
            $lines[] = $free > 0
                ? ($tr ? wp_strip_all_tags(wc_price($free)) . ' üzeri ücretsiz kargo' : 'Free shipping over ' . wp_strip_all_tags(wc_price($free)))
                : ($tr ? 'Ücretsiz kargo' : 'Free shipping');
        }
        $refund = (int) get_option('woocommerce_refund_returns_page_id', 0);
        if ($refund > 0 && get_post_status($refund) === 'publish') {
            $lines[] = '<a href="' . esc_url(get_permalink($refund)) . '">' . ($tr ? 'İade ve geri ödeme koşulları' : 'Refund and returns policy') . '</a>';
        }
        return $lines;
    }

    private static function free_shipping_min() {
        if (!class_exists('WC_Shipping_Zones')) return null;
        $min = null;
        $zones = WC_Shipping_Zones::get_zones();
        $zones[] = array('shipping_methods' => (new WC_Shipping_Zone(0))->get_shipping_methods(true));
        foreach ($zones as $zone) {
            foreach ((array) ($zone['shipping_methods'] ?? array()) as $method) {
                if (!is_object($method) || $method->id !== 'free_shipping' || $method->enabled !== 'yes') continue;
                $requires = (string) $method->get_option('requires', '');
                if ($requires !== '' && $requires !== 'min_amount') continue;
                $amount = $requires === 'min_amount' ? (float) $method->get_option('min_amount', 0) : 0.0;
                if ($min === null || $amount < $min) $min = $amount;
            }
        }
        return $min;
    }

    public static function trust_block() {
        $lines = self::trust_lines();
        if (count($lines) < 2) return '';
        return '<p class="kaf-trust">' . implode(' · ', array_map(function ($l) { return strpos($l, '<a ') === 0 ? $l : esc_html($l); }, $lines)) . '</p>';
    }

    public static function term_proof($term_id, $taxonomy) {
        if (!class_exists('WooCommerce') || get_option('woocommerce_enable_reviews', 'yes') !== 'yes') return '';
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT SUM(c.meta_value) AS reviews, SUM(c.meta_value * r.meta_value) AS weighted
             FROM {$wpdb->term_relationships} tr
             JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s AND tt.term_id = %d
             JOIN {$wpdb->posts} p ON p.ID = tr.object_id AND p.post_status = 'publish' AND p.post_type = 'product'
             JOIN {$wpdb->postmeta} c ON c.post_id = p.ID AND c.meta_key = '_wc_review_count'
             JOIN {$wpdb->postmeta} r ON r.post_id = p.ID AND r.meta_key = '_wc_average_rating'",
            $taxonomy, (int) $term_id
        ));
        $count = $row ? (int) $row->reviews : 0;
        if ($count < 1) return '';
        $avg = number_format_i18n(((float) $row->weighted) / $count, 1);
        $tr = self::turkish();
        return '<p class="kaf-proof">' . esc_html($tr
            ? sprintf('%s yıldız ortalama · %d müşteri yorumu', $avg, $count)
            : sprintf('%s stars average · %d customer reviews', $avg, $count)) . '</p>';
    }

    public static function drop_empty_headings($content) {
        if (!is_string($content) || stripos($content, '<h') === false) return $content;
        $out = preg_replace('#<h([1-6])\b[^>]*>(?:\s|&nbsp;|&\#160;|<br\s*/?>)*</h\1>#i', '', $content);
        return $out === null ? $content : $out;
    }
}
