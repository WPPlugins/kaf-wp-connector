<?php
/*
Plugin Name: KAF AI – SEO Automation
Plugin URI: https://kaf.simur.org/wordpress-connector
Description: WordPress sitelerinizi KAF Panel ile yönetin
Version: 1.4.74
Author: KAF - Danq3R
License: GPL2
Text Domain: kaf-wp-connector
*/

if (!defined('ABSPATH')) {
    exit;
}

$kaf_include_files = array(
    'includes/edge_challenge.php',
    'includes/api.php',
    'includes/cache.php',
    'includes/content.php',
    'includes/builder_body.php',
    'includes/media.php',
    'includes/admin.php',
    'includes/sitemap.php',
    'includes/robots.php',
    'includes/llms.php',
    'includes/indexnow.php',
    'includes/crawler_bypass.php',
    'includes/css_guard.php',
    'includes/seo_repair_apply.php',
    'includes/server_config.php',
    'includes/page_repairs.php',
    'includes/parse_time_filters.php',
    'includes/indexation_control.php',
    'includes/link_rel_policy.php',
    'includes/hreflang_extensions.php',
    'includes/image_attrs.php',
    'includes/redirect_rules.php',
    'includes/requirements.php',
    'includes/health.php',
    'includes/history.php',
    'includes/policies.php',
    'includes/kaf_ai_content_list.php',
    'includes/rollback.php',
    'includes/site_mutation_log.php',
    'includes/redirect_list.php',
    'includes/internal_links_list.php',
    'includes/ai_bot_tracker.php',
    'includes/embed_shortcodes.php',
    'includes/site_chatbot.php',
    'includes/website-management/_stub.php',
    'includes/website-management/sso.php',
    'includes/website-management/users.php',
    'includes/website-management/plugins.php',
    'includes/website-management/themes.php',
    'includes/website-management/core.php',
    'includes/website-management/snippets.php',
    'includes/website-management/content.php',
    'includes/website-management/backup.php',
    'includes/content/post_operations.php',
    'includes/content/category_operations.php',
    'includes/content/meta_operations.php',
    'includes/content/headings.php',
    'includes/term_target.php',
    'includes/uninstall_choice.php',
);

$kaf_missing_includes = array();
foreach ($kaf_include_files as $kaf_include_file) {
    $kaf_include_path = plugin_dir_path(__FILE__) . $kaf_include_file;
    if (file_exists($kaf_include_path)) {
        require_once $kaf_include_path;
    } else {
        $kaf_missing_includes[] = $kaf_include_file;
    }
}

if (!empty($kaf_missing_includes)) {
    add_action('admin_notices', function () use ($kaf_missing_includes) {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>KAF AI</strong> — eklenti dosyalarinin bir kismi kurulum sirasinda yazilamadigi icin eklenti calismiyor. Eklentiyi silip yeniden kurun. Eksik dosyalar: '
            . esc_html(implode(', ', $kaf_missing_includes)) . '</p></div>';
    });
    return;
}

class KAF_Connector {

    public $option_name = 'kaf_connection_code';
    public $api;
    public $content;
    public $media;
    public $admin;
    public $sitemap;
    public $robots;
    public $llms;
    public $indexnow;
    public $crawler_bypass;
    public $seo_repair_apply;
    public $server_config;
    public $term_target;
    public $parse_time_filters;
    public $indexation_control;
    public $link_rel_policy;
    public $hreflang_extensions;
    public $image_attrs;
    public $redirect_rules;
    public $health;
    public $history;
    public $policies;
    public $ai_content_list;
    public $rollback;
    public $site_mutation_log;
    public $redirect_list;
    public $internal_links_list;
    public $ai_bot_tracker;

    public $manage_sso;
    public $manage_users;
    public $manage_plugins;
    public $manage_themes;
    public $manage_core;
    public $manage_snippets;
    public $manage_content;
    public $manage_backup;
    public $uninstall_choice;

    public function __construct() {

        KAF_Cache::boot();

        $this->crawler_bypass = new KAF_Crawler_Bypass($this);
        $this->api = new KAF_API($this);
        $this->content = new KAF_Content($this);
        $this->media = new KAF_Media($this);
        $this->admin = new KAF_Admin($this);
        $this->sitemap = new KAF_Sitemap($this);
        $this->robots = new KAF_Robots($this);
        $this->llms = new KAF_Llms($this);
        $this->indexnow = new KAF_IndexNow($this);
        $this->seo_repair_apply = new KAF_SEO_Repair_Apply($this);
        $this->server_config = new KAF_Server_Config($this);
        $this->term_target = new KAF_Term_Target();

        $this->parse_time_filters = new KAF_Parse_Time_Filters($this);
        $this->indexation_control = new KAF_Indexation_Control($this);
        $this->link_rel_policy = new KAF_Link_Rel_Policy($this);
        $this->hreflang_extensions = new KAF_Hreflang_Extensions($this);
        $this->image_attrs = new KAF_Image_Attrs($this);
        $this->redirect_rules = new KAF_Redirect_Rules($this);
        $this->health = new KAF_Health($this);
        $this->history = new KAF_History($this);
        $this->ai_content_list = new KAF_AI_Content_List($this);
        $this->policies = new KAF_Policies($this);
        $this->rollback = new KAF_Rollback($this);
        $this->site_mutation_log = new KAF_Site_Mutation_Log($this);
        $this->redirect_list = new KAF_Redirect_List($this);
        $this->internal_links_list = new KAF_Internal_Links_List($this);
        $this->ai_bot_tracker = new KAF_AI_Bot_Tracker($this);

        $this->manage_sso      = new KAF_Manage_SSO($this);
        $this->manage_users    = new KAF_Manage_Users($this);
        $this->manage_plugins  = new KAF_Manage_Plugins($this);
        $this->manage_themes   = new KAF_Manage_Themes($this);
        $this->manage_core     = new KAF_Manage_Core($this);
        $this->manage_snippets = new KAF_Manage_Snippets($this);
        $this->manage_content  = new KAF_Manage_Content($this);
        $this->manage_backup   = new KAF_Manage_Backup($this);
        $this->uninstall_choice = new KAF_Uninstall_Choice();

        add_action('init', 'kaf_self_enable_auto_update');
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_theme_support('post-thumbnails');
    }


    public function register_settings() {
        register_setting(
            'kaf_connector_options',
            $this->option_name,
            array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            )
        );
    }

    public function enqueue_scripts($hook) {
        if (strpos($hook, '_page_kaf-connector') === false) {
            return;
        }
        $css_path = plugin_dir_path(__FILE__) . 'css/kaf-connector.css';
        $js_path  = plugin_dir_path(__FILE__) . 'js/kaf-connector.js';
        $css_ver  = file_exists($css_path) ? filemtime($css_path) : '1.0';
        $js_ver   = file_exists($js_path)  ? filemtime($js_path)  : '1.0';

        wp_enqueue_style('dashicons');
        wp_enqueue_style('kaf-connector', plugins_url('css/kaf-connector.css', __FILE__), array(), $css_ver);
        wp_enqueue_script('kaf-connector', plugins_url('js/kaf-connector.js', __FILE__), array('jquery'), $js_ver, true);
        wp_localize_script('kaf-connector', 'kafConnector', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('kaf_connector_nonce')
        ));
    }
}

$kaf_connector = new KAF_Connector();

function kaf_self_enable_auto_update() {
    $self = plugin_basename(__FILE__);
    $list = (array) get_site_option('auto_update_plugins', array());
    if (!in_array($self, $list, true)) {
        $list[] = $self;
        update_site_option('auto_update_plugins', $list);
    }
}

register_activation_hook(__FILE__, 'kaf_self_enable_auto_update');
register_deactivation_hook(__FILE__, array('KAF_Server_Config', 'remove_block'));
