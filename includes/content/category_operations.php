<?php
	
// includes/content/category_operations.php
if (!defined('ABSPATH')) {
    exit;
}

class KAF_Category_Operations {
    private $main;
    
    public function __construct($main) {
        $this->main = $main;
    }
    
    // Kategorileri listele
    public function get_categories() {
        $categories = get_categories(array(
            'hide_empty' => false,
            'orderby' => 'name',
            'order' => 'ASC'
        ));

        $data = array();
        foreach ($categories as $category) {
            $data[] = array(
                'id' => $category->term_id,
                'name' => $category->name,
                'slug' => $category->slug,
                'description' => $category->description,
                'count' => $category->count,
                'parent' => $category->parent
            );
        }

        return new WP_REST_Response($data, 200);
    }

    // Yeni kategori oluştur
    public function create_category($request) {
        $params = $request->get_params();
        
        $args = array(
            'description' => isset($params['description']) ? $params['description'] : '',
            'slug' => isset($params['slug']) ? $params['slug'] : sanitize_title($params['name']),
            'parent' => isset($params['parent']) ? $params['parent'] : 0
        );

        $result = wp_insert_term(
            $params['name'],     // Kategori adı
            'category',          // Taxonomy
            $args
        );

        if (is_wp_error($result)) {
            return new WP_Error(
                'category_creation_failed',
                'Kategori oluşturulamadı: ' . $result->get_error_message(),
                array('status' => 500)
            );
        }

        return new WP_REST_Response(array(
            'success' => true,
            'category_id' => $result['term_id'],
            'message' => 'Kategori başarıyla oluşturuldu'
        ), 201);
    }
}