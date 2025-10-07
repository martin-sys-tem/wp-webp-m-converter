<?php
/**
 * Plugin Name: Universal Media Converter
 * Description: Batch convert images (GIF/JPG/PNG) to WebP and videos (MP4) to WebM
 * Version: 3.2.0
 * Author: Your Name
 */

if (!defined('ABSPATH')) exit;

define('UMC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('UMC_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('UMC_VERSION', '3.2.0');

// Include required files
require_once UMC_PLUGIN_PATH . 'includes/class-batch-processor.php';
require_once UMC_PLUGIN_PATH . 'includes/class-media-list.php';
require_once UMC_PLUGIN_PATH . 'admin/admin-page.php';

// Initialize plugin
add_action('init', function() {
    if (is_admin()) {
        new UMC_Batch_Processor();
        new UMC_Media_Library_Integration();
    }
});

// Add admin menu
add_action('admin_menu', function() {
    add_management_page(
        'Universal Media Converter',
        'Media Converter',
        'manage_options',
        'universal-media-converter',
        'umc_admin_page'
    );
});

// Enqueue admin scripts and styles
add_action('admin_enqueue_scripts', function($hook) {
    if ($hook !== 'tools_page_universal-media-converter') return;

    wp_enqueue_script('umc-admin', UMC_PLUGIN_URL . 'assets/admin.js', ['jquery'], UMC_VERSION, true);
    wp_enqueue_style('umc-admin', UMC_PLUGIN_URL . 'assets/admin.css', [], UMC_VERSION);

    wp_localize_script('umc-admin', 'umc_ajax', [
        'url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('umc_batch_convert')
    ]);
});

// Update database on activation
register_activation_hook(__FILE__, function() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'umc_conversion_log';

    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table_name (
        id bigint(20) NOT NULL AUTO_INCREMENT,
        attachment_id bigint(20) NOT NULL,
        original_file text NOT NULL,
        converted_file text NOT NULL,
        original_format varchar(10) NOT NULL,
        converted_format varchar(10) NOT NULL,
        original_size bigint(20) NOT NULL,
        converted_size bigint(20) NOT NULL,
        conversion_status varchar(20) DEFAULT 'success',
        error_message text,
        thumbnails_data longtext,
        database_changes longtext,
        processing_time float,
        converted_at datetime DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY attachment_id (attachment_id),
        KEY original_format (original_format),
        KEY conversion_status (conversion_status),
        KEY attachment_conversion (attachment_id, conversion_status)
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);

    // Check if we need to add the new columns to existing table
    $columns = $wpdb->get_results("SHOW COLUMNS FROM $table_name LIKE 'conversion_status'");
    if (empty($columns)) {
        $wpdb->query("ALTER TABLE $table_name ADD COLUMN conversion_status VARCHAR(20) DEFAULT 'success' AFTER converted_size");
        $wpdb->query("ALTER TABLE $table_name ADD COLUMN error_message TEXT AFTER conversion_status");
        $wpdb->query("UPDATE $table_name SET conversion_status = 'success' WHERE conversion_status IS NULL");
        $wpdb->query("CREATE INDEX idx_conversion_status ON $table_name(conversion_status)");
        $wpdb->query("CREATE INDEX idx_attachment_conversion ON $table_name(attachment_id, conversion_status)");
    }
});

// Add cron job for video processing
register_activation_hook(__FILE__, function() {
    if (!wp_next_scheduled('umc_process_video_queue')) {
        wp_schedule_event(time(), 'hourly', 'umc_process_video_queue');
    }
});

register_deactivation_hook(__FILE__, function() {
    wp_clear_scheduled_hook('umc_process_video_queue');
});
