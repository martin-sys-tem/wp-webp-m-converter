<?php
if (!defined('ABSPATH')) exit;

class UMC_Media_Library_Integration {

    public function __construct() {
        add_filter('attachment_fields_to_edit', [$this, 'add_conversion_field'], 10, 2);
        add_filter('attachment_fields_to_save', [$this, 'save_conversion_field'], 10, 2);
        add_action('wp_ajax_umc_convert_single_media', [$this, 'ajax_convert_single_media']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_media_scripts']);
        add_action('add_meta_boxes_attachment', [$this, 'add_attachment_meta_box']);
        add_filter('manage_media_columns', [$this, 'add_media_column']);
        add_action('manage_media_custom_column', [$this, 'display_media_column'], 10, 2);
    }

    public function enqueue_media_scripts($hook) {
        if ($hook === 'upload.php' || $hook === 'post.php') {
            wp_enqueue_script(
                'umc-media-library',
                UMC_PLUGIN_URL . 'assets/media-library.js',
                ['jquery'],
                UMC_VERSION,
                true
            );

            wp_localize_script('umc-media-library', 'umc_media_ajax', [
                'url' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('umc_batch_convert'),
                'converting_text' => __('Converting...', 'universal-media-converter'),
                'convert_text' => __('Convert to WebP/WebM', 'universal-media-converter'),
                'reconvert_text' => __('Reconvert', 'universal-media-converter'),
                'success_text' => __('Converted successfully!', 'universal-media-converter'),
                'error_text' => __('Conversion failed', 'universal-media-converter')
            ]);

            wp_enqueue_style(
                'umc-media-library',
                UMC_PLUGIN_URL . 'assets/media-library.css',
                [],
                UMC_VERSION
            );
        }
    }

    public function add_media_column($columns) {
        $columns['umc_conversion'] = __('UMC Status', 'universal-media-converter');
        return $columns;
    }

    public function display_media_column($column_name, $attachment_id) {
        if ($column_name === 'umc_conversion') {
            $mime_type = get_post_mime_type($attachment_id);

            // Only show for supported formats
            if (!in_array($mime_type, ['image/gif', 'image/jpeg', 'image/png', 'video/mp4'])) {
                echo '<span class="umc-not-supported">Not supported</span>';
                return;
            }

            $status = $this->get_conversion_status($attachment_id);
            $this->render_conversion_button($attachment_id, $status, $mime_type, 'list');
        }
    }

    public function add_conversion_field($form_fields, $post) {
        $mime_type = $post->post_mime_type;

        // Only show for supported formats
        if (!in_array($mime_type, ['image/gif', 'image/jpeg', 'image/png', 'video/mp4'])) {
            return $form_fields;
        }

        $status = $this->get_conversion_status($post->ID);

        $html = '<div class="umc-conversion-field">';
        $html .= $this->get_conversion_status_html($post->ID, $status, $mime_type);
        $html .= '</div>';

        $form_fields['umc_conversion'] = [
            'label' => __('UMC Conversion', 'universal-media-converter'),
            'input' => 'html',
            'html' => $html,
            'show_in_edit' => true
        ];

        return $form_fields;
    }

    public function save_conversion_field($post, $attachment) {
        // This function is required by WordPress but we handle saving via AJAX
        return $post;
    }

    public function add_attachment_meta_box() {
        add_meta_box(
            'umc-conversion-meta',
            __('Universal Media Converter', 'universal-media-converter'),
            [$this, 'render_attachment_meta_box'],
            'attachment',
            'side',
            'default'
        );
    }

    public function render_attachment_meta_box($post) {
        $mime_type = $post->post_mime_type;

        if (!in_array($mime_type, ['image/gif', 'image/jpeg', 'image/png', 'video/mp4'])) {
            echo '<p>' . __('This file format is not supported for conversion.', 'universal-media-converter') . '</p>';
            return;
        }

        $status = $this->get_conversion_status($post->ID);
        echo '<div class="umc-attachment-meta">';
        echo $this->get_conversion_status_html($post->ID, $status, $mime_type);
        echo '</div>';
    }

    private function get_conversion_status($attachment_id) {
        global $wpdb;

        $log_entry = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}umc_conversion_log WHERE attachment_id = %d ORDER BY converted_at DESC LIMIT 1",
            $attachment_id
        ));

        if (!$log_entry) {
            return ['status' => 'pending', 'data' => null];
        }

        // Check if converted files still exist
        $files_exist = $this->check_converted_files_exist($attachment_id, $log_entry);

        return [
            'status' => $log_entry->conversion_status,
            'data' => $log_entry,
            'files_exist' => $files_exist
        ];
    }

    private function check_converted_files_exist($attachment_id, $log_entry) {
        if ($log_entry->conversion_status !== 'success') {
            return false;
        }

        $original_file = get_attached_file($attachment_id);
        if (!$original_file || !file_exists($original_file)) {
            return false;
        }

        $converted_file = $log_entry->converted_file;

        if (!$converted_file || !file_exists($converted_file)) {
            return false;
        }

        // Check if thumbnails exist for images
        if (strpos($log_entry->original_format, 'image') !== false) {
            $pathinfo = pathinfo($converted_file);
            $dir = $pathinfo['dirname'];
            $base = str_replace('-' . $log_entry->original_format . '.webp', '', $pathinfo['basename']);

            $expected_thumbs = [
                $dir . '/' . $base . '-1800x*-' . $log_entry->original_format . '.webp',
                $dir . '/' . $base . '-900x*-' . $log_entry->original_format . '.webp',
                $dir . '/' . $base . '-600x*-' . $log_entry->original_format . '.webp',
            ];

            foreach ($expected_thumbs as $pattern) {
                $files = glob($pattern);
                if (!$files) {
                    return 'partial'; // Some files missing
                }
            }
        }

        return true;
    }

    private function get_conversion_status_html($attachment_id, $status, $mime_type) {
        $html = '<div class="umc-status-container" data-attachment-id="' . $attachment_id . '">';

        // Status display
        $html .= '<div class="umc-status-display">';

        switch ($status['status']) {
            case 'success':
                $data = $status['data'];
                $savings = 0;
                if ($data->original_size && $data->converted_size) {
                    $savings = round((1 - $data->converted_size / $data->original_size) * 100, 2);
                }

                $files_status = $status['files_exist'];
                if ($files_status === true) {
                    $html .= '<span class="umc-status-success">✅ Converted</span>';
                    $html .= '<div class="umc-status-details">';
                    $html .= '<p><strong>Format:</strong> ' . strtoupper($data->original_format) . ' → ' . strtoupper($data->converted_format) . '</p>';
                    $html .= '<p><strong>Savings:</strong> ' . $savings . '%</p>';
                    $html .= '<p><strong>Size:</strong> ' . $this->format_bytes($data->original_size) . ' → ' . $this->format_bytes($data->converted_size) . '</p>';
                    $html .= '<p><strong>Date:</strong> ' . date('Y-m-d H:i', strtotime($data->converted_at)) . '</p>';
                    $html .= '</div>';
                } else {
                    $html .= '<span class="umc-status-warning">⚠️ Files Missing</span>';
                    $html .= '<p class="umc-error-text">Converted files not found on disk</p>';
                }
                break;

            case 'error':
                $html .= '<span class="umc-status-error">❌ Error</span>';
                if ($status['data'] && $status['data']->error_message) {
                    $html .= '<p class="umc-error-text">' . esc_html($status['data']->error_message) . '</p>';
                }
                break;

            case 'skipped':
                $html .= '<span class="umc-status-skipped">⏭️ Skipped</span>';
                if ($status['data'] && $status['data']->error_message) {
                    $html .= '<p class="umc-skip-reason">' . esc_html($status['data']->error_message) . '</p>';
                }
                break;

            default:
                $html .= '<span class="umc-status-pending">⏳ Not converted</span>';
                $original_file = get_attached_file($attachment_id);
                if ($original_file && file_exists($original_file)) {
                    $size = filesize($original_file);
                    $html .= '<p><strong>Original size:</strong> ' . $this->format_bytes($size) . '</p>';
                }
        }

        $html .= '</div>';

        // Action button
        $html .= '<div class="umc-action-container">';
        $html .= $this->render_conversion_button($attachment_id, $status, $mime_type, 'detail');
        $html .= '</div>';

        $html .= '</div>';

        return $html;
    }

    private function render_conversion_button($attachment_id, $status, $mime_type, $context = 'detail') {
        $target_format = ($mime_type === 'video/mp4') ? 'WebM' : 'WebP';

        $button_class = 'button umc-convert-btn';
        $button_text = __('Convert to ' . $target_format, 'universal-media-converter');
        $button_id = 'umc-convert-' . $attachment_id;

        if ($status['status'] === 'success') {
            if ($status['files_exist'] === true) {
                $button_text = __('Reconvert', 'universal-media-converter');
                $button_class .= ' button-secondary';
            } else {
                $button_text = __('Convert (Files Missing)', 'universal-media-converter');
                $button_class .= ' button-primary';
            }
        } elseif ($status['status'] === 'error') {
            $button_text = __('Retry Conversion', 'universal-media-converter');
            $button_class .= ' button-primary';
        } else {
            $button_class .= ' button-primary';
        }

        if ($context === 'list') {
            $button_class .= ' umc-convert-small';
        }

        $html = '<button type="button" ';
        $html .= 'id="' . $button_id . '" ';
        $html .= 'class="' . $button_class . '" ';
        $html .= 'data-attachment-id="' . $attachment_id . '" ';
        $html .= 'data-mime-type="' . $mime_type . '" ';
        $html .= 'data-status="' . $status['status'] . '">';
        $html .= $button_text;
        $html .= '</button>';

        return $html;
    }

    public function ajax_convert_single_media() {
        check_ajax_referer('umc_batch_convert', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $attachment_id = isset($_POST['attachment_id']) ? intval($_POST['attachment_id']) : 0;
        $force = isset($_POST['force']) ? $_POST['force'] === 'true' : false;

        if (!$attachment_id) {
            wp_send_json_error('Invalid attachment ID');
        }

        // Check if attachment exists
        if (!get_post($attachment_id)) {
            wp_send_json_error('Attachment not found');
        }

        $mime_type = get_post_mime_type($attachment_id);

        // Validate mime type
        if (!in_array($mime_type, ['image/gif', 'image/jpeg', 'image/png', 'video/mp4'])) {
            wp_send_json_error('Unsupported file format');
        }

        // If forcing reconversion or files missing, clear existing log
        if ($force) {
            global $wpdb;
            $wpdb->delete(
                $wpdb->prefix . 'umc_conversion_log',
                ['attachment_id' => $attachment_id]
            );

            // Delete existing converted files
            $this->delete_converted_files($attachment_id);
        }

        try {
            // Set appropriate limits
            if (strpos($mime_type, 'video/') === 0) {
                @set_time_limit(3600); // 1 hour for videos
                @ini_set('memory_limit', '4096M');
            } else {
                @set_time_limit(900); // 15 minutes for images
                @ini_set('memory_limit', '2048M');
            }

            // Use the batch processor
            $processor = new UMC_Batch_Processor();

            // Acquire lock
            if (!$this->acquire_lock($attachment_id, 60)) {
                wp_send_json_error('File is currently being processed');
            }

            try {
                // Convert the media
                if (strpos($mime_type, 'image/') === 0) {
                    $result = $processor->convert_image($attachment_id, $mime_type);
                } else {
                    $result = $processor->convert_video($attachment_id);
                }

                // Log the result
                $this->log_conversion_result($attachment_id, $result);

                wp_send_json_success([
                    'result' => $result,
                    'status_html' => $this->get_conversion_status_html(
                        $attachment_id,
                        $this->get_conversion_status($attachment_id),
                        $mime_type
                    )
                ]);

            } finally {
                $this->release_lock($attachment_id);
            }

        } catch (Exception $e) {
            wp_send_json_error('Conversion failed: ' . $e->getMessage());
        }
    }

    private function delete_converted_files($attachment_id) {
        $file = get_attached_file($attachment_id);
        if (!$file || !file_exists($file)) {
            return;
        }

        $pathinfo = pathinfo($file);
        $dir = $pathinfo['dirname'];
        $filename = $pathinfo['filename'];
        $ext = strtolower($pathinfo['extension']);

        // Delete main converted file
        if ($ext === 'mp4') {
            $converted_file = $dir . '/' . $filename . '-mp4.webm';
        } else {
            $converted_file = $dir . '/' . $filename . '-' . $ext . '.webp';
        }

        if (file_exists($converted_file)) {
            @unlink($converted_file);
        }

        // Delete thumbnails
        $patterns = [
            $dir . '/' . $filename . '-*-' . $ext . '.webp',
            $dir . '/' . $filename . '-*x*-' . $ext . '.webp',
        ];

        foreach ($patterns as $pattern) {
            $files = glob($pattern);
            if ($files !== false) {
                foreach ($files as $thumb_file) {
                    @unlink($thumb_file);
                }
            }
        }
    }

    private function log_conversion_result($attachment_id, $result) {
        global $wpdb;

        $file = get_attached_file($attachment_id);
        $mime_type = get_post_mime_type($attachment_id);

        $original_format = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $converted_format = ($mime_type === 'video/mp4') ? 'webm' : 'webp';
        $converted_file = $result['converted_file'] ?? '';

        $wpdb->insert(
            $wpdb->prefix . 'umc_conversion_log',
            [
                'attachment_id' => $attachment_id,
                'original_file' => $file ?: '',
                'converted_file' => $converted_file,
                'original_format' => $original_format,
                'converted_format' => $converted_format,
                'original_size' => $result['original_size'] ?? 0,
                'converted_size' => $result['converted_size'] ?? 0,
                'conversion_status' => $result['status'],
                'error_message' => ($result['status'] === 'error') ? $result['message'] : null,
                'processing_time' => $result['processing_time'] ?? 0,
                'thumbnails_data' => json_encode(wp_get_attachment_metadata($attachment_id)['sizes'] ?? []),
                'database_changes' => ($result['status'] === 'success') ? json_encode([
                    'old_url' => wp_get_attachment_url($attachment_id),
                    'mime_type_changed' => true
                ]) : null,
                'converted_at' => current_time('mysql')
            ]
        );
    }

    private function acquire_lock($attachment_id, $timeout = 60) {
        $lock_key = 'umc_lock_' . $attachment_id;
        if (get_transient($lock_key) === false) {
            set_transient($lock_key, time(), $timeout);
            return true;
        }
        return false;
    }

    private function release_lock($attachment_id) {
        $lock_key = 'umc_lock_' . $attachment_id;
        delete_transient($lock_key);
    }

    private function format_bytes($bytes, $precision = 2) {
        $units = array('B', 'KB', 'MB', 'GB');

        for ($i = 0; $bytes > 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, $precision) . ' ' . $units[$i];
    }
}
