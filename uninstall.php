<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$kaf_dir = plugin_dir_path(__FILE__);
require_once $kaf_dir . 'includes/content.php';
require_once $kaf_dir . 'includes/seo_repair_apply.php';
require_once $kaf_dir . 'includes/uninstall_choice.php';

KAF_Uninstall_Choice::run_uninstall();
