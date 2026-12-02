<?php

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Headings_Operations {
    private static $instance = null;
    private $main;

    private function __construct($main) {
        $this->main = $main;
    }

    public static function get_instance($main) {
        if (self::$instance === null) {
            self::$instance = new self($main);
        }
        return self::$instance;
    }

    public function update_headings($request) {
        $params = $request->get_params();
        $url = isset($params['url']) ? esc_url_raw((string) $params['url']) : '';
        $headings = isset($params['headings']) ? $params['headings'] : array();

        if (empty($url) || empty($headings) || !is_array($headings)) {
            return new WP_Error('missing_params', 'URL ve H etiketleri gereklidir', array('status' => 400));
        }

        $url = trailingslashit($url);

        $post_id = KAF_Content::resolve_post_id_for_url($url);

        if (!$post_id && KAF_Meta_Operations::is_home_url($url)) {
            $post_id = KAF_Meta_Operations::front_page_id();
            if (!$post_id) {
                return new WP_Error('home_page_posts', 'En son yazılar anasayfası için H etiketleri güncellenemez', array('status' => 400));
            }
        }

        if (!$post_id) {
            $post_id = KAF_Meta_Operations::find_post_by_path($url);
        }

        if (!$post_id) {
            return new WP_Error('post_not_found', 'Bu URL ile eşleşen bir içerik bulunamadı', array('status' => 404));
        }

        $post = get_post($post_id);
        if (!$post) {
            return new WP_Error('post_not_found', 'İçerik bulunamadı', array('status' => 404));
        }

        $content = $post->post_content;
        $original_content = $content;

		$result = $this->update_heading_tags($content, $headings, $post_id);
		$updated_content = $result['content'];
		$changes_made = $result['changes_made'];
		$h1_updated = $result['h1_updated'];

		if (!$changes_made && !$h1_updated) {
		    return new WP_Error('no_changes', 'H etiketleri güncellenemedi veya değişiklik yapılmadı', array('status' => 400));
		}

		$post_data = array(
		    'ID' => $post_id,
		    'post_content' => KAF_SEO_Repair_Apply::kses_body($updated_content, $original_content)
		);

		if (isset($headings['HEADING001']) && !is_array($headings['HEADING001'])) {
		    $post_data['post_title'] = KAF_SEO_Repair_Apply::clean_text($headings['HEADING001']);
		}

		$result = KAF_Content::update_post($post_data);

        if (is_wp_error($result)) {
            return new WP_Error('update_failed', 'İçerik güncellenirken bir hata oluştu: ' . $result->get_error_message(), array('status' => 500));
        }

        return array(
            'success' => true,
            'message' => 'H etiketleri başarıyla güncellendi',
            'post_id' => $post_id,
            'updated_headings' => $headings
        );
    }

	private function update_heading_tags($content, $headings, $post_id) {
	    $updated_content = $content;
	    $changes_made = false;
	    $h1_updated = false;
	    $post_title_is_h1 = false;

	    $url = get_permalink($post_id);

	    $response = wp_remote_get($url);
	    if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
	        $html = wp_remote_retrieve_body($response);

	        if (function_exists('libxml_use_internal_errors') && class_exists('DOMDocument')) {

	            libxml_use_internal_errors(true);

	            $dom = new DOMDocument();
	            @$dom->loadHTML($html);
	            $xpath = new DOMXPath($dom);

	            $post_title = get_the_title($post_id);

	            $h1_elements = $xpath->query('//h1');

	            foreach ($h1_elements as $h1) {

	                if (trim($h1->textContent) === trim($post_title)) {
	                    $post_title_is_h1 = true;
	                    break;
	                }
	            }

	            libxml_clear_errors();
	        }
	    }

	    foreach ($headings as $level => $heading_texts) {
	        if (!is_array($heading_texts)) {
	            $heading_texts = array($heading_texts);
	        }

	        $h_level = substr($level, -1);
	        if (!in_array($h_level, array('1', '2', '3', '4', '5', '6'))) {
	            continue;
	        }

	        if ($h_level === '1') {

	            $pattern = "/<h1[^>]*>(.*?)<\/h1>/is";
	            preg_match_all($pattern, $updated_content, $matches, PREG_SET_ORDER);

	            if ($post_title_is_h1) {

	                if (count($matches) > 0) {
	                    foreach ($matches as $match) {
	                        $updated_content = str_replace($match[0], '', $updated_content);
	                        $changes_made = true;	                    }
	                }

	                $h1_updated = true;
	            } else {

	                if (count($matches) > 0) {

	                    $old_heading_tag = $matches[0][0];
	                    $old_heading_content = $matches[0][1];
	                    $new_heading_content = $heading_texts[0];

	                    if (trim($old_heading_content) !== trim($new_heading_content)) {

	                        if (preg_match("/<h1[^>]*>/i", $old_heading_tag, $opening_tag)) {
	                            $opening_tag = $opening_tag[0];

	                            $new_heading_tag = $opening_tag . $new_heading_content . "</h1>";

	                            $updated_content = str_replace($old_heading_tag, $new_heading_tag, $updated_content);
	                            $changes_made = true;
	                            $h1_updated = true;	                        }
	                    } else {	                        $h1_updated = true;
	                    }

	                    if (count($matches) > 1) {
	                        for ($i = 1; $i < count($matches); $i++) {
	                            $updated_content = str_replace($matches[$i][0], '', $updated_content);
	                            $changes_made = true;	                        }
	                    }
	                } else {

	                    $new_heading = "<h1>" . $heading_texts[0] . "</h1>";

	                    if (!empty(trim($updated_content))) {
	                        $updated_content = $new_heading . "\n\n" . $updated_content;
	                    } else {
	                        $updated_content = $new_heading;
	                    }

	                    $changes_made = true;
	                    $h1_updated = true;	                }
	            }

	            continue;
	        }

	        $pattern = "/<h{$h_level}[^>]*>(.*?)<\/h{$h_level}>/is";
	        preg_match_all($pattern, $updated_content, $matches, PREG_SET_ORDER);
	        for ($i = 0; $i < count($matches) && $i < count($heading_texts); $i++) {
	            $old_heading_tag = $matches[$i][0];
	            $old_heading_content = $matches[$i][1];
	            $new_heading_content = $heading_texts[$i];

	            if (trim($old_heading_content) === trim($new_heading_content)) {	                continue;
	            }

	            if (preg_match("/<h{$h_level}[^>]*>/i", $old_heading_tag, $opening_tag)) {
	                $opening_tag = $opening_tag[0];

	                $new_heading_tag = $opening_tag . $new_heading_content . "</h{$h_level}>";

	                $updated_content = str_replace($old_heading_tag, $new_heading_tag, $updated_content);
	                $changes_made = true;
	            }
	        }

	        if (count($matches) < count($heading_texts)) {
	            for ($i = count($matches); $i < count($heading_texts); $i++) {
	                $new_heading = "<h{$h_level}>" . $heading_texts[$i] . "</h{$h_level}>";

	                if (strpos($updated_content, '</p>') !== false) {

	                    $updated_content = preg_replace('/<\/p>(?!.*<\/p>)/s', "</p>\n\n" . $new_heading, $updated_content);
	                } else {

	                    $updated_content .= "\n\n" . $new_heading;
	                }

	                $changes_made = true;	            }
	        }
	    }

	    return array(
	        'content' => $updated_content,
	        'changes_made' => $changes_made,
	        'h1_updated' => $h1_updated
	    );
	}
}
