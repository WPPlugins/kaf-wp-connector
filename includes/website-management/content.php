<?php
/**
 * KAF WP Connector — Website Management: Uzaktan İçerik Yönetimi
 * Roadmap: MD-Files/kaf-wp-connector-v2.md §5
 *
 * Post/page list + status update + bulk delete.
 * WP Core API: WP_Query, wp_update_post, wp_delete_post, wp_trash_post.
 *
 * Not: Bu sınıf KAF v1 content publish (KAF_Content) ile farklı — burası MAINTENANCE
 * (mevcut içeriği yönet); orada SEO Repair publish akışı (yeni içerik oluştur).
 */

if (!defined('ABSPATH')) {
    exit;
}

class KAF_Manage_Content {
    private $main;

    /** Tek istekte max post sayısı (RAM koruma). */
    const MAX_PER_PAGE = 100;
    /** Bulk delete tek seferde max ID sayısı. */
    const MAX_BULK_DELETE = 100;

    public function __construct($main) {
        $this->main = $main;
    }

    /** ── Endpoints ─────────────────────────────────────────────────── */

    public function list_posts(WP_REST_Request $request) {
        $page    = max(1, intval($request->get_param('page') ?: 1));
        $perPage = min(self::MAX_PER_PAGE, max(10, intval($request->get_param('per_page') ?: 20)));
        $status  = $request->get_param('status'); // 'publish' | 'draft' | 'trash' | 'pending' | 'any'
        $type    = $request->get_param('type') ?: 'post'; // post | page | any | custom slug
        $search  = trim((string)($request->get_param('search') ?: ''));
        $author  = intval($request->get_param('author') ?: 0);
        $category = intval($request->get_param('category_id') ?: 0);

        $allowed_statuses = array('any', 'publish', 'draft', 'pending', 'private', 'trash', 'future');
        if (!$status || !in_array($status, $allowed_statuses, true)) $status = 'any';

        $query_args = array(
            'post_type'      => $type === 'any' ? 'any' : sanitize_text_field($type),
            'post_status'    => $status,
            'posts_per_page' => $perPage,
            'paged'          => $page,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => false,
            'fields'         => 'all',
        );
        if ($search !== '') $query_args['s'] = $search;
        if ($author > 0)    $query_args['author'] = $author;
        if ($category > 0)  $query_args['cat'] = $category;

        $q = new WP_Query($query_args);
        $items = array();
        foreach ($q->posts as $p) {
            $items[] = $this->post_to_array($p);
        }

        // Status counts (tüm tip için tek sorgu)
        $count_args = array('post_type' => $type === 'any' ? 'any' : sanitize_text_field($type));
        $counts = (array) wp_count_posts($count_args['post_type'] === 'any' ? 'post' : $count_args['post_type']);

        return new WP_REST_Response(array(
            'posts' => $items,
            'pagination' => array(
                'page' => $page,
                'per_page' => $perPage,
                'total' => intval($q->found_posts),
                'total_pages' => intval($q->max_num_pages),
            ),
            'status_counts' => array(
                'publish' => intval($counts['publish'] ?? 0),
                'draft' => intval($counts['draft'] ?? 0),
                'pending' => intval($counts['pending'] ?? 0),
                'private' => intval($counts['private'] ?? 0),
                'future' => intval($counts['future'] ?? 0),
                'trash' => intval($counts['trash'] ?? 0),
            ),
            'filters' => array(
                'type' => $type,
                'status' => $status,
                'search' => $search,
                'author' => $author,
            )
        ), 200);
    }

    public function update_post_status(WP_REST_Request $request) {
        $id = intval($request['id']);
        $post = get_post($id);
        if (!$post) return new WP_REST_Response(array('error' => 'post_not_found'), 404);

        $body = $request->get_json_params() ?: $request->get_params();
        $new_status = sanitize_text_field($body['status'] ?? '');
        $allowed = array('publish', 'draft', 'pending', 'private', 'trash');
        if (!in_array($new_status, $allowed, true)) {
            return new WP_REST_Response(array('error' => 'invalid_status', 'allowed' => $allowed), 400);
        }

        // 'trash' özel — WP'nin trash flow'unu kullanmak gerekir (post_status='trash' direkt set ETMEK
        // _wp_trash_meta_status / _trash_meta_time backup'larını oluşturmaz → restore broken olur).
        if ($new_status === 'trash') {
            $res = wp_trash_post($id);
            if (!$res) return new WP_REST_Response(array('error' => 'trash_failed'), 500);
            return new WP_REST_Response(array(
                'post_id' => $id,
                'status' => 'trash',
                'note' => 'wp_trash_post — restore destekli'
            ), 200);
        }

        // Trash'tan publish/draft'a geri alıyorsak untrash yap
        if ($post->post_status === 'trash') {
            wp_untrash_post($id);
            // wp_untrash_post post_status'u yedeklenen durum'a (genelde 'draft') alır;
            // sonra istenen status'a güncelle (idempotent).
        }

        $res = wp_update_post(array(
            'ID' => $id,
            'post_status' => $new_status,
        ), true);
        if (is_wp_error($res)) {
            return new WP_REST_Response(array('error' => 'update_failed', 'detail' => $res->get_error_message()), 500);
        }
        $post = get_post($id);
        return new WP_REST_Response(array(
            'post_id' => $id,
            'status' => $post->post_status,
            'modified' => $post->post_modified
        ), 200);
    }

    public function bulk_delete_posts(WP_REST_Request $request) {
        $body = $request->get_json_params() ?: $request->get_params();
        $ids   = $body['ids'] ?? array();
        $force = !empty($body['force']); // true → permanent, false → trash
        if (!is_array($ids) || empty($ids)) {
            return new WP_REST_Response(array('error' => 'ids_required'), 400);
        }
        if (count($ids) > self::MAX_BULK_DELETE) {
            return new WP_REST_Response(array(
                'error' => 'too_many_ids',
                'max' => self::MAX_BULK_DELETE,
                'received' => count($ids)
            ), 400);
        }

        $deleted = array();
        $skipped = array();
        foreach ($ids as $raw_id) {
            $id = intval($raw_id);
            if ($id <= 0) { $skipped[] = $raw_id; continue; }
            $post = get_post($id);
            if (!$post) { $skipped[] = $id; continue; }

            $res = wp_delete_post($id, $force);
            if ($res === false || $res === null) { $skipped[] = $id; continue; }
            $deleted[] = $id;
        }

        return new WP_REST_Response(array(
            'deleted_count' => count($deleted),
            'deleted_ids' => $deleted,
            'skipped' => $skipped,
            'mode' => $force ? 'permanent' : 'trash'
        ), 200);
    }

    /** ── Internal ─────────────────────────────────────────────────── */

    private function post_to_array($p) {
        $author = $p->post_author ? get_userdata((int) $p->post_author) : null;
        return array(
            'id' => intval($p->ID),
            'title' => $p->post_title,
            'slug' => $p->post_name,
            'type' => $p->post_type,
            'status' => $p->post_status,
            'date' => $p->post_date,
            'modified' => $p->post_modified,
            'permalink' => get_permalink($p),
            'edit_url' => get_edit_post_link($p->ID, 'raw'),
            'excerpt' => has_excerpt($p) ? get_the_excerpt($p) : wp_trim_words((string)$p->post_content, 30, '…'),
            'author' => $author ? array(
                'id' => (int) $author->ID,
                'login' => $author->user_login,
                'display_name' => $author->display_name,
            ) : null,
            'comment_count' => intval($p->comment_count),
            'word_count' => str_word_count(wp_strip_all_tags((string)$p->post_content)),
        );
    }
}
