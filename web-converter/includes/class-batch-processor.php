<?php
if (!defined('ABSPATH')) exit;

class UMC_Batch_Processor {

    private $ffmpeg_path = '/usr/bin/ffmpeg';
    private $ffprobe_path = '/usr/bin/ffprobe';

    // Define the sizes we want to keep
    private $allowed_sizes = ['large', 'medium', 'thumbnail'];

    public function __construct() {
        add_action('wp_ajax_umc_get_all_media', [$this, 'ajax_get_all_media']);
        add_action('wp_ajax_umc_convert_batch', [$this, 'ajax_convert_batch']);
        add_action('wp_ajax_umc_get_system_status', [$this, 'ajax_get_system_status']);
    }

    public function ajax_get_system_status() {
        check_ajax_referer('umc_batch_convert', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $status = [
            'imagick' => extension_loaded('imagick'),
            'webp_support' => false,
            'ffmpeg' => false,
            'memory_limit' => $this->get_memory_limit(),
            'max_execution_time' => ini_get('max_execution_time')
        ];

        // Check ImageMagick WebP support
        if ($status['imagick']) {
            $formats = Imagick::queryFormats();
            $status['webp_support'] = in_array('WEBP', $formats);
        }

        // Check FFmpeg
        $status['ffmpeg'] = $this->check_ffmpeg();

        wp_send_json_success($status);
    }

public function ajax_get_all_media() {
    check_ajax_referer('umc_batch_convert', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized');
    }

    $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0;
    $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 100;
    $priority_large = isset($_POST['priority_large']) && $_POST['priority_large'] === 'true';

    global $wpdb;

    if ($priority_large) {
        // Lade nur große JPG/PNG Dateien (>2MB)
        $media = $wpdb->get_results(
            "SELECT p.ID, p.post_mime_type, p.guid
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->prefix}umc_conversion_log cl ON p.ID = cl.attachment_id
             INNER JOIN {$wpdb->posts} parent ON p.post_parent = parent.ID
             WHERE p.post_type = 'attachment'
             AND p.post_mime_type IN ('image/jpeg', 'image/png')
             AND cl.attachment_id IS NULL
             AND p.post_parent != 0
             AND parent.post_status = 'publish'
             ORDER BY p.ID DESC"
        );

        // Filtere nach Dateigröße >2MB
        $large_media = [];
        foreach ($media as $item) {
            $file = get_attached_file($item->ID);
            if ($file && file_exists($file)) {
                $size = filesize($file);
                if ($size > 2097152) { // 2MB in bytes
                    if (!$this->is_locked($item->ID)) {
                        $large_media[] = [
                            'id' => $item->ID,
                            'type' => $this->get_media_type($item->post_mime_type),
                            'mime' => $item->post_mime_type,
                            'size' => $size,
                            'url' => wp_get_attachment_url($item->ID)
                        ];
                    }
                }
            }
        }

        wp_send_json_success([
            'media' => $large_media,
            'total' => count($large_media),
            'loaded' => count($large_media),
            'offset' => 0,
            'has_more' => false,
            'stats' => [
                'images' => count($large_media),
                'videos' => 0
            ]
        ]);
        return;
    }

    // Normale Query für reguläre Dateien
    $total_count = $wpdb->get_var(
        "SELECT COUNT(DISTINCT p.ID)
         FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->prefix}umc_conversion_log cl ON p.ID = cl.attachment_id
         INNER JOIN {$wpdb->posts} parent ON p.post_parent = parent.ID
         WHERE p.post_type = 'attachment'
         AND p.post_mime_type IN ('image/gif', 'image/jpeg', 'image/png', 'video/mp4')
         AND cl.attachment_id IS NULL
         AND p.post_parent != 0
         AND parent.post_status = 'publish'"
    );

    $media = $wpdb->get_results($wpdb->prepare(
        "SELECT p.ID, p.post_mime_type, p.guid
         FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->prefix}umc_conversion_log cl ON p.ID = cl.attachment_id
         INNER JOIN {$wpdb->posts} parent ON p.post_parent = parent.ID
         WHERE p.post_type = 'attachment'
         AND p.post_mime_type IN ('image/gif', 'image/jpeg', 'image/png', 'video/mp4')
         AND cl.attachment_id IS NULL
         AND p.post_parent != 0
         AND parent.post_status = 'publish'
         ORDER BY p.ID DESC
         LIMIT %d OFFSET %d",
        $limit,
        $offset
    ));

    $media_data = [];

    foreach ($media as $item) {
        $file = get_attached_file($item->ID);

        if (!$file || !file_exists($file)) continue;

        // Check if locked
        if ($this->is_locked($item->ID)) continue;

        $media_data[] = [
            'id' => $item->ID,
            'type' => $this->get_media_type($item->post_mime_type),
            'mime' => $item->post_mime_type,
            'size' => filesize($file),
            'url' => wp_get_attachment_url($item->ID)
        ];
    }

    wp_send_json_success([
        'media' => $media_data,
        'total' => intval($total_count),
        'loaded' => count($media_data),
        'offset' => $offset,
        'has_more' => ($offset + count($media_data)) < $total_count,
        'stats' => [
            'images' => count(array_filter($media_data, fn($m) => $m['type'] === 'image')),
            'videos' => count(array_filter($media_data, fn($m) => $m['type'] === 'video'))
        ]
    ]);
}

    public function ajax_convert_batch() {
        check_ajax_referer('umc_batch_convert', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $ids = isset($_POST['ids']) ? array_map('intval', $_POST['ids']) : [];

        if (empty($ids)) {
            wp_send_json_error('No IDs provided');
        }

        $results = [];

        foreach ($ids as $attachment_id) {
            $mime_type = get_post_mime_type($attachment_id);

            // Set appropriate limits based on media type
            if (strpos($mime_type, 'video/') === 0) {
                @set_time_limit(3600); // 1 hour for videos
                @ini_set('memory_limit', '4096M');
            } else {
                @set_time_limit(900); // 15 min for images
                @ini_set('memory_limit', '2048M');
            }

            // Try to acquire lock
            if (!$this->acquire_lock($attachment_id, strpos($mime_type, 'video/') === 0 ? 3600 : 60)) {
                $results[] = [
                    'id' => $attachment_id,
                    'status' => 'skipped',
                    'message' => 'Currently being processed'
                ];
                continue;
            }

            try {
                $start_time = microtime(true);

                // Route to appropriate converter
                if (strpos($mime_type, 'image/') === 0) {
                    $result = $this->convert_image($attachment_id, $mime_type);
                } elseif ($mime_type === 'video/mp4') {
                    $result = $this->convert_video($attachment_id);
                } else {
                    $result = [
                        'id' => $attachment_id,
                        'status' => 'skipped',
                        'message' => 'Unsupported format'
                    ];
                }

                $result['processing_time'] = round(microtime(true) - $start_time, 2);
                $results[] = $result;

                $this->log_attempt($attachment_id, $result);

            } finally {
                $this->release_lock($attachment_id);
            }

            // Clean memory
            if (function_exists('gc_collect_cycles')) {
                gc_collect_cycles();
            }
        }

        wp_send_json_success(['results' => $results]);
    }

    public function convert_image($attachment_id, $mime_type) {
        $file = get_attached_file($attachment_id);

        if (!$file || !file_exists($file)) {
            return [
                'id' => $attachment_id,
                'status' => 'error',
                'message' => 'File not found'
            ];
        }

        // Memory pre-check
        $file_size = filesize($file);
        $estimated_memory = $file_size * 15;
        $available_memory = $this->get_memory_limit() - memory_get_usage(true);

        if ($estimated_memory > $available_memory) {
            return [
                'id' => $attachment_id,
                'status' => 'error',
                'message' => 'Insufficient memory'
            ];
        }

        $pathinfo = pathinfo($file);
        $dir = $pathinfo['dirname'];
        $filename = $pathinfo['filename'];
        $ext = strtolower($pathinfo['extension']);

        // Determine output file
        $webp_file = $dir . '/' . $filename . '-' . $ext . '.webp';
        $temp_webp_file = $dir . '/' . $filename . '-' . $ext . '-temp-' . uniqid() . '.webp';

        try {
            if (!extension_loaded('imagick')) {
                throw new Exception('ImageMagick not available');
            }

            $imagick = new Imagick();

            // Read image
            try {
                $imagick->readImage($file);
            } catch (ImagickException $e) {
                throw new Exception('Cannot read image: ' . $e->getMessage());
            }

            // Get dimensions
            $original_width = $imagick->getImageWidth();
            $original_height = $imagick->getImageHeight();

            // Check if animated (for GIFs)
            $is_animated = false;
            if ($mime_type === 'image/gif') {
                $is_animated = $imagick->getNumberImages() > 1;
            }

            // Resize if needed (max 1800px width)
            $resized = false;
            if ($original_width > 1800) {
                $new_height = round(1800 * $original_height / $original_width);

                if ($is_animated) {
                    $imagick = $imagick->coalesceImages();
                    foreach ($imagick as $frame) {
                        $frame->scaleImage(1800, 0);
                    }
                    $imagick = $imagick->deconstructImages();
                } else {
                    $imagick->scaleImage(1800, 0);
                }

                $resized = true;
                $original_width = 1800;
                $original_height = $new_height;
            }

            // Set quality based on format
            $quality = 95; // Default for GIF and JPG

            if ($mime_type === 'image/jpeg') {
                $quality = 95; // JPG quality
            } elseif ($mime_type === 'image/gif') {
                $quality = 95; // GIF quality
            } elseif ($mime_type === 'image/png') {
                // Check for alpha channel
                $has_alpha = $imagick->getImageAlphaChannel();

                if ($has_alpha) {
                    // Near-lossless with transparency
                    $imagick->setOption('webp:lossless', 'false');
                    $imagick->setOption('webp:near-lossless', '60');
                    $imagick->setOption('webp:alpha-quality', '100');
                    $quality = 100; // Keep alpha quality high
                } else {
                    // Near-lossless without transparency
                    $imagick->setOption('webp:near-lossless', '60');
                    $quality = 100;
                }
            }

            // Convert to WebP
            if ($is_animated) {
                foreach ($imagick as $frame) {
                    $frame->setImageFormat('webp');
                    $frame->setImageCompressionQuality($quality);

                    // Clear frame metadata periodically
                    if ($imagick->getIteratorIndex() % 10 == 0) {
                        $frame->stripImage();
                    }
                }

                $imagick->writeImages($temp_webp_file, true);
            } else {
                $imagick->setImageFormat('webp');
                $imagick->setImageCompressionQuality($quality);

                // Preserve EXIF for JPEGs if requested
                if ($mime_type !== 'image/jpeg') {
                    $imagick->stripImage();
                }

                $imagick->writeImage($temp_webp_file);
            }

            $imagick->clear();
            $imagick->destroy();

            // Verify temp file
            if (!file_exists($temp_webp_file) || filesize($temp_webp_file) == 0) {
                throw new Exception('WebP creation failed');
            }

            // Size comparison
            $original_size = filesize($file);
            $webp_size = filesize($temp_webp_file);

            if ($webp_size >= $original_size) {
                @unlink($temp_webp_file);
                return [
                    'id' => $attachment_id,
                    'status' => 'skipped',
                    'message' => 'WebP larger than original',
                    'original_size' => $original_size,
                    'webp_size' => $webp_size,
                    'format' => $ext,
                    'savings' => 0
                ];
            }

            // Move to final location
            if (!@rename($temp_webp_file, $webp_file)) {
                throw new Exception('Cannot move WebP to final location');
            }

            // Generate only the required thumbnails
            $thumbnail_quality = 95; // Same quality for all thumbnails
            $thumbnail_results = $this->generate_webp_thumbnails($attachment_id, $webp_file, $is_animated, $thumbnail_quality);

            // Delete ALL old thumbnails (keep only original)
            $deleted_count = $this->delete_all_old_thumbnails($attachment_id, $ext);

            // Update database
            $this->update_database_references($attachment_id, $file, $webp_file);

            // Update attachment metadata
            $this->update_attachment_metadata($attachment_id, $webp_file, 'image/webp');

            return [
                'id' => $attachment_id,
                'status' => 'success',
                'message' => 'Converted successfully',
                'format' => strtoupper($ext) . ' → WebP',
                'original_size' => $original_size,
                'converted_size' => $webp_size,
                'savings' => round((1 - $webp_size / $original_size) * 100, 2),
                'thumbnails' => $thumbnail_results['count'],
                'deleted' => $deleted_count,
                'resized' => $resized,
                'animated' => $is_animated,
                'original_file' => $file,
                'converted_file' => $webp_file
            ];

        } catch (Exception $e) {
            // Cleanup
            if (isset($imagick)) {
                try {
                    $imagick->clear();
                    $imagick->destroy();
                } catch (Exception $e2) {}
            }

            if (file_exists($temp_webp_file)) {
                @unlink($temp_webp_file);
            }

            if (file_exists($webp_file)) {
                @unlink($webp_file);
            }

            return [
                'id' => $attachment_id,
                'status' => 'error',
                'message' => $e->getMessage(),
                'format' => strtoupper($ext),
                'original_size' => filesize($file),
                'converted_size' => 0,
                'savings' => 0
            ];
        }
    }

    public function convert_video($attachment_id) {
        $file = get_attached_file($attachment_id);

        if (!$file || !file_exists($file)) {
            return [
                'id' => $attachment_id,
                'status' => 'error',
                'message' => 'File not found'
            ];
        }

        // Check FFmpeg
        if (!$this->check_ffmpeg()) {
            return [
                'id' => $attachment_id,
                'status' => 'error',
                'message' => 'FFmpeg not available'
            ];
        }

        $pathinfo = pathinfo($file);
        $dir = $pathinfo['dirname'];
        $filename = $pathinfo['filename'];

        $webm_file = $dir . '/' . $filename . '-mp4.webm';
        $temp_webm_file = $dir . '/' . $filename . '-mp4-temp-' . uniqid() . '.webm';
        $pass_log = $dir . '/ffmpeg2pass-' . $attachment_id . '-' . uniqid();

        try {
            // Get video info
            $video_info = $this->get_video_info($file);

            if (!$video_info) {
                throw new Exception('Cannot read video information');
            }

            // Determine CRF based on resolution
            $crf = $this->get_video_crf($video_info['height']);

            // Calculate target dimensions (max 1920 width)
            $target_width = $video_info['width'];
            $target_height = $video_info['height'];

            if ($target_width > 1920) {
                $target_height = round(1920 * $video_info['height'] / $video_info['width']);
                $target_width = 1920;
            }

            // Build FFmpeg command for two-pass encoding with explicit log file path
            $pass1_cmd = sprintf(
                'nice -n 10 %s -i %s -c:v libvpx-vp9 -b:v 0 -crf %d -vf scale=%d:%d -pass 1 -passlogfile %s -an -f null /dev/null 2>&1',
                escapeshellcmd($this->ffmpeg_path),
                escapeshellarg($file),
                $crf,
                $target_width,
                $target_height,
                escapeshellarg($pass_log)
            );

            $pass2_cmd = sprintf(
                'nice -n 10 %s -i %s -c:v libvpx-vp9 -b:v 0 -crf %d -vf scale=%d:%d -pass 2 -passlogfile %s -c:a libopus -b:a 128k -f webm %s 2>&1',
                escapeshellcmd($this->ffmpeg_path),
                escapeshellarg($file),
                $crf,
                $target_width,
                $target_height,
                escapeshellarg($pass_log),
                escapeshellarg($temp_webm_file)
            );

            // Execute first pass
            $output1 = [];
            $return1 = 0;
            exec($pass1_cmd, $output1, $return1);

            if ($return1 !== 0) {
                throw new Exception('FFmpeg pass 1 failed: ' . implode("\n", array_slice($output1, -10)));
            }

            // Execute second pass
            $output2 = [];
            $return2 = 0;
            exec($pass2_cmd, $output2, $return2);

            if ($return2 !== 0) {
                throw new Exception('FFmpeg pass 2 failed: ' . implode("\n", array_slice($output2, -10)));
            }

            // Clean up pass log files
            @unlink($pass_log . '-0.log');
            @unlink($pass_log . '-0.log.mbtree');

            // Verify output
            if (!file_exists($temp_webm_file) || filesize($temp_webm_file) == 0) {
                throw new Exception('WebM creation failed');
            }

            // Size comparison
            $original_size = filesize($file);
            $webm_size = filesize($temp_webm_file);

            if ($webm_size >= $original_size) {
                @unlink($temp_webm_file);
                return [
                    'id' => $attachment_id,
                    'status' => 'skipped',
                    'message' => 'WebM larger than MP4',
                    'original_size' => $original_size,
                    'webm_size' => $webm_size,
                    'savings' => 0
                ];
            }

            // Move to final location
            if (!@rename($temp_webm_file, $webm_file)) {
                throw new Exception('Cannot move WebM to final location');
            }

            // Update database
            $this->update_database_references($attachment_id, $file, $webm_file);

            // Update attachment metadata
            $this->update_video_metadata($attachment_id, $webm_file, $video_info);

            return [
                'id' => $attachment_id,
                'status' => 'success',
                'message' => 'Video converted successfully',
                'format' => 'MP4 → WebM',
                'original_size' => $original_size,
                'converted_size' => $webm_size,
                'savings' => round((1 - $webm_size / $original_size) * 100, 2),
                'resolution' => $target_width . 'x' . $target_height,
                'crf' => $crf,
                'duration' => $video_info['duration'],
                'original_file' => $file,
                'converted_file' => $webm_file
            ];

        } catch (Exception $e) {
            // Cleanup
            if (file_exists($temp_webm_file)) {
                @unlink($temp_webm_file);
            }

            if (file_exists($webm_file)) {
                @unlink($webm_file);
            }

            @unlink($pass_log . '-0.log');
            @unlink($pass_log . '-0.log.mbtree');

            return [
                'id' => $attachment_id,
                'status' => 'error',
                'message' => $e->getMessage(),
                'original_size' => filesize($file),
                'converted_size' => 0,
                'savings' => 0
            ];
        }
    }

    private function log_attempt($attachment_id, $result) {
        global $wpdb;

        $file = get_attached_file($attachment_id);
        $mime_type = get_post_mime_type($attachment_id);

        $original_format = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $converted_format = '';
        $converted_file = '';

        if ($result['status'] === 'success') {
            if (isset($result['converted_file'])) {
                $converted_file = $result['converted_file'];
                $converted_format = strtolower(pathinfo($converted_file, PATHINFO_EXTENSION));
            } else {
                if ($mime_type === 'video/mp4') {
                    $converted_format = 'webm';
                } else {
                    $converted_format = 'webp';
                }
            }
        } else {
            $converted_format = ($mime_type === 'video/mp4') ? 'webm' : 'webp';
        }

        $conversion_status = $result['status'];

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
                'conversion_status' => $conversion_status,
                'error_message' => ($result['status'] === 'error' || $result['status'] === 'skipped') ? $result['message'] : null,
                'processing_time' => $result['processing_time'] ?? 0,
                'thumbnails_data' => json_encode(wp_get_attachment_metadata($attachment_id)['sizes'] ?? []),
                'database_changes' => ($result['status'] === 'success') ? json_encode([
                    'old_url' => wp_get_attachment_url($attachment_id),
                    'mime_type_changed' => true
                ]) : null,
                'converted_at' => current_time('mysql')
            ]
        );

        $csv_file = UMC_PLUGIN_PATH . 'conversion-log-' . date('Y-m-d') . '.csv';

        $fp = fopen($csv_file, 'a');
        if ($fp && flock($fp, LOCK_EX)) {
            if (filesize($csv_file) == 0) {
                fputcsv($fp, ['ID', 'Original', 'Converted', 'Format', 'Status', 'Savings', 'Message', 'Time']);
            }

            fputcsv($fp, [
                $attachment_id,
                basename($file ?: ''),
                $converted_file ? basename($converted_file) : '',
                strtoupper($original_format) . '→' . strtoupper($converted_format),
                $conversion_status,
                ($result['savings'] ?? 0) . '%',
                $result['message'] ?? '',
                current_time('mysql')
            ]);

            flock($fp, LOCK_UN);
        }
        if ($fp) {
            fclose($fp);
        }
    }

    private function get_video_info($file) {
        $cmd = sprintf(
            '%s -v quiet -print_format json -show_format -show_streams %s',
            escapeshellcmd($this->ffprobe_path),
            escapeshellarg($file)
        );

        $output = shell_exec($cmd);

        if (!$output) {
            return false;
        }

        $data = json_decode($output, true);

        if (!$data || !isset($data['streams'])) {
            return false;
        }

        $video_stream = null;
        foreach ($data['streams'] as $stream) {
            if ($stream['codec_type'] === 'video') {
                $video_stream = $stream;
                break;
            }
        }

        if (!$video_stream) {
            return false;
        }

        return [
            'width' => $video_stream['width'] ?? 0,
            'height' => $video_stream['height'] ?? 0,
            'duration' => $data['format']['duration'] ?? 0,
            'bitrate' => $data['format']['bit_rate'] ?? 0,
            'codec' => $video_stream['codec_name'] ?? 'unknown'
        ];
    }

    private function get_video_crf($height) {
        if ($height <= 480) {
            return 30;
        } elseif ($height <= 720) {
            return 26;
        } elseif ($height <= 1080) {
            return 22;
        } else {
            return 18;
        }
    }

    private function check_ffmpeg() {
        if (!file_exists($this->ffmpeg_path)) {
            $locations = ['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg', '/opt/ffmpeg/ffmpeg'];
            foreach ($locations as $loc) {
                if (file_exists($loc)) {
                    $this->ffmpeg_path = $loc;
                    break;
                }
            }
        }

        if (!file_exists($this->ffprobe_path)) {
            $this->ffprobe_path = str_replace('ffmpeg', 'ffprobe', $this->ffmpeg_path);
        }

        return file_exists($this->ffmpeg_path) && is_executable($this->ffmpeg_path);
    }

    private function generate_webp_thumbnails($attachment_id, $webp_file, $is_animated, $quality = 95) {
        $metadata = wp_get_attachment_metadata($attachment_id);
        if (!$metadata) {
            return ['count' => 0, 'errors' => []];
        }

        $pathinfo = pathinfo($webp_file);
        $dir = $pathinfo['dirname'];

        $full_basename = $pathinfo['filename'];

        $format_suffix = '';
        $base_filename = $full_basename;

        if (preg_match('/^(.+)-(gif|jpg|jpeg|png)$/i', $full_basename, $matches)) {
            $base_filename = $matches[1];
            $format_suffix = strtolower($matches[2]);
        }

        $count = 0;
        $errors = [];

        $original_width = $metadata['width'] ?? 1;
        $original_height = $metadata['height'] ?? 1;

        $standard_sizes = [
            'large' => ['width' => 1800, 'height' => 9999],
            'medium' => ['width' => 900, 'height' => 9999],
            'thumbnail' => ['width' => 600, 'height' => 9999]
        ];

        foreach ($standard_sizes as $size_name => $size_config) {
            $target_width = $size_config['width'];

            if ($original_width <= $target_width) {
                continue;
            }

            $target_height = round($target_width * $original_height / $original_width);

            if ($format_suffix) {
                $thumb_name = $base_filename . '-' . $target_width . 'x' . $target_height . '-' . $format_suffix . '.webp';
            } else {
                $thumb_name = $base_filename . '-' . $target_width . 'x' . $target_height . '.webp';
            }

            $thumb_path = $dir . '/' . $thumb_name;
            $temp_thumb_path = $dir . '/' . $thumb_name . '-temp-' . uniqid() . '.webp';

            try {
                $imagick = new Imagick();

                if ($is_animated) {
                    try {
                        $imagick->readImage($webp_file);
                        $imagick = $imagick->coalesceImages();

                        foreach ($imagick as $frame) {
                            $frame->scaleImage($target_width, 0);
                            $frame->setImageFormat('webp');
                            $frame->setImageCompressionQuality($quality);
                        }

                        $imagick = $imagick->deconstructImages();
                        $imagick->writeImages($temp_thumb_path, true);

                    } catch (Exception $e) {
                        $imagick->clear();
                        $imagick->readImage($webp_file . '[0]');
                        $imagick->scaleImage($target_width, 0);
                        $imagick->setImageFormat('webp');
                        $imagick->setImageCompressionQuality($quality);
                        $imagick->writeImage($temp_thumb_path);
                    }
                } else {
                    $imagick->readImage($webp_file);
                    $imagick->scaleImage($target_width, 0);
                    $imagick->setImageFormat('webp');
                    $imagick->setImageCompressionQuality($quality);
                    $imagick->writeImage($temp_thumb_path);
                }

                $imagick->clear();
                $imagick->destroy();

                if (file_exists($temp_thumb_path) && @rename($temp_thumb_path, $thumb_path)) {
                    $count++;
                } else {
                    throw new Exception('Failed to create thumbnail');
                }

            } catch (Exception $e) {
                $errors[] = "Thumbnail $size_name: " . $e->getMessage();

                if (file_exists($temp_thumb_path)) {
                    @unlink($temp_thumb_path);
                }
            }
        }

        return ['count' => $count, 'errors' => $errors];
    }

    private function delete_all_old_thumbnails($attachment_id, $original_ext) {
        $base_dir = dirname(get_attached_file($attachment_id));
        $base_file = basename(get_attached_file($attachment_id));
        $base_name = pathinfo($base_file, PATHINFO_FILENAME);

        $deleted = 0;

        $patterns = [
            $base_dir . '/' . $base_name . '-*x*.' . $original_ext,
            $base_dir . '/' . $base_name . '-scaled.' . $original_ext,
            $base_dir . '/' . $base_name . '-rotated.' . $original_ext,
            $base_dir . '/' . $base_name . '-*.' . $original_ext,
        ];

        foreach ($patterns as $pattern) {
            $files = glob($pattern);
            if ($files !== false) {
                foreach ($files as $file) {
                    if ($file !== get_attached_file($attachment_id) &&
                        !preg_match('/-' . $original_ext . '\.webp$/i', basename($file))) {
                        if (@unlink($file)) {
                            $deleted++;
                        }
                    }
                }
            }
        }

        $webp_patterns = [
            $base_dir . '/' . $base_name . '-*x*.webp',
        ];

        $keep_patterns = [
            '/-1800x\d+-' . $original_ext . '\.webp$/i',
            '/-900x\d+-' . $original_ext . '\.webp$/i',
            '/-600x\d+-' . $original_ext . '\.webp$/i',
            '/-' . $original_ext . '\.webp$/i',
        ];

        foreach ($webp_patterns as $pattern) {
            $files = glob($pattern);
            if ($files !== false) {
                foreach ($files as $file) {
                    $should_keep = false;

                    foreach ($keep_patterns as $keep_pattern) {
                        if (preg_match($keep_pattern, basename($file))) {
                            $should_keep = true;
                            break;
                        }
                    }

                    if (!$should_keep) {
                        if (@unlink($file)) {
                            $deleted++;
                        }
                    }
                }
            }
        }

        return $deleted;
    }

    private function delete_old_thumbnails($attachment_id, $original_ext) {
        return $this->delete_all_old_thumbnails($attachment_id, $original_ext);
    }

    private function update_database_references($attachment_id, $old_file, $new_file) {
        global $wpdb;

        $old_url = wp_get_attachment_url($attachment_id);
        $old_basename = basename($old_file);
        $new_basename = basename($new_file);
        $new_url = str_replace($old_basename, $new_basename, $old_url);

        $format_suffix = '';
        if (preg_match('/-(gif|jpg|jpeg|png)\.webp$/i', $new_basename, $matches)) {
            $format_suffix = strtolower($matches[1]);
        }

        $wpdb->query('START TRANSACTION');

        try {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->posts}
                SET post_content = REPLACE(post_content, %s, %s)
                WHERE post_content LIKE %s",
                $old_url,
                $new_url,
                '%' . $wpdb->esc_like($old_url) . '%'
            ));

            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->posts}
                SET guid = %s
                WHERE ID = %d",
                $new_url,
                $attachment_id
            ));

            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta}
                SET meta_value = REPLACE(meta_value, %s, %s)
                WHERE meta_value LIKE %s",
                $old_url,
                $new_url,
                '%' . $wpdb->esc_like($old_url) . '%'
            ));

            $upload_dir = wp_upload_dir();
            $relative_old = str_replace($upload_dir['basedir'] . '/', '', $old_file);
            $relative_new = str_replace($upload_dir['basedir'] . '/', '', $new_file);

            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->postmeta}
                SET meta_value = %s
                WHERE post_id = %d AND meta_key = '_wp_attached_file'",
                $relative_new,
                $attachment_id
            ));

            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options}
                SET option_value = REPLACE(option_value, %s, %s)
                WHERE option_value LIKE %s",
                $old_url,
                $new_url,
                '%' . $wpdb->esc_like($old_url) . '%'
            ));

            $metadata = wp_get_attachment_metadata($attachment_id);
            if (!$metadata) {
                $metadata = ['width' => 1, 'height' => 1, 'sizes' => []];
            }

            $base = str_replace('-' . $format_suffix . '.webp', '', $new_basename);
            $base = str_replace('.webp', '', $base);

            $original_width = $metadata['width'] ?? 1;
            $original_height = $metadata['height'] ?? 1;

            $old_thumb_patterns = [
                $old_basename,
                str_replace('.' . pathinfo($old_basename, PATHINFO_EXTENSION), '-*x*.', $old_basename),
            ];

            $sizes_to_update = [
                ['width' => 1800, 'name' => 'large'],
                ['width' => 900, 'name' => 'medium'],
                ['width' => 600, 'name' => 'thumbnail']
            ];

            foreach ($sizes_to_update as $size) {
                if ($original_width > $size['width']) {
                    $target_width = $size['width'];
                    $target_height = round($target_width * $original_height / $original_width);

                    if ($format_suffix) {
                        $new_thumb_basename = $base . '-' . $target_width . 'x' . $target_height . '-' . $format_suffix . '.webp';
                    } else {
                        $new_thumb_basename = $base . '-' . $target_width . 'x' . $target_height . '.webp';
                    }

                    $new_thumb_url = str_replace($new_basename, $new_thumb_basename, $new_url);

                    $possible_old_patterns = [
                        str_replace('.' . pathinfo($old_basename, PATHINFO_EXTENSION),
                            '-' . $target_width . 'x*.' . pathinfo($old_basename, PATHINFO_EXTENSION),
                            $old_basename),
                        str_replace('.' . pathinfo($old_basename, PATHINFO_EXTENSION),
                            '-' . $target_width . 'x' . $target_height . '.' . pathinfo($old_basename, PATHINFO_EXTENSION),
                            $old_basename),
                    ];

                    foreach ($possible_old_patterns as $pattern) {
                        $pattern_url = str_replace($old_basename, $pattern, $old_url);
                        $pattern_url = str_replace('*', '%', $pattern_url);

                        $wpdb->query($wpdb->prepare(
                            "UPDATE {$wpdb->posts}
                            SET post_content = REPLACE(post_content, %s, %s)
                            WHERE post_content LIKE %s",
                            str_replace('%', $target_width . 'x' . $target_height, $pattern_url),
                            $new_thumb_url,
                            '%' . $wpdb->esc_like(str_replace('%', '', $pattern_url)) . '%'
                        ));
                    }
                }
            }

            $wpdb->query('COMMIT');

        } catch (Exception $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    private function update_attachment_metadata($attachment_id, $new_file, $mime_type) {
        $metadata = wp_get_attachment_metadata($attachment_id);

        update_attached_file($attachment_id, $new_file);

        wp_update_post([
            'ID' => $attachment_id,
            'post_mime_type' => $mime_type
        ]);

        if ($metadata) {
            $upload_dir = wp_upload_dir();
            $relative_path = str_replace($upload_dir['basedir'] . '/', '', $new_file);
            $metadata['file'] = $relative_path;

            $new_basename = basename($new_file);
            $format_suffix = '';
            if (preg_match('/-(gif|jpg|jpeg|png)\.webp$/i', $new_basename, $matches)) {
                $format_suffix = strtolower($matches[1]);
            }

            $new_sizes = [];
            $base_filename = str_replace('-' . $format_suffix . '.webp', '', $new_basename);

            $original_width = $metadata['width'] ?? 1;
            $original_height = $metadata['height'] ?? 1;

            $standard_sizes = [
                'large' => 1800,
                'medium' => 900,
                'thumbnail' => 600
            ];

            foreach ($standard_sizes as $size_name => $target_width) {
                if ($original_width > $target_width) {
                    $actual_height = round($target_width * $original_height / $original_width);

                    if ($format_suffix) {
                        $thumb_file = $base_filename . '-' . $target_width . 'x' . $actual_height . '-' . $format_suffix . '.webp';
                    } else {
                        $thumb_file = $base_filename . '-' . $target_width . 'x' . $actual_height . '.webp';
                    }

                    $new_sizes[$size_name] = [
                        'file' => $thumb_file,
                        'width' => $target_width,
                        'height' => $actual_height,
                        'mime-type' => 'image/webp'
                    ];
                }
            }

            $metadata['sizes'] = $new_sizes;

            wp_update_attachment_metadata($attachment_id, $metadata);
        }
    }

    private function update_video_metadata($attachment_id, $webm_file, $video_info) {
        update_attached_file($attachment_id, $webm_file);

        wp_update_post([
            'ID' => $attachment_id,
            'post_mime_type' => 'video/webm'
        ]);

        $upload_dir = wp_upload_dir();
        $relative_path = str_replace($upload_dir['basedir'] . '/', '', $webm_file);

        $metadata = [
            'file' => $relative_path,
            'width' => $video_info['width'],
            'height' => $video_info['height'],
            'fileformat' => 'webm',
            'mime_type' => 'video/webm',
            'length' => round($video_info['duration']),
            'length_formatted' => $this->format_duration($video_info['duration']),
            'dataformat' => 'webm',
            'encoder' => 'VP9',
            'audio_codec' => 'Opus'
        ];

        wp_update_attachment_metadata($attachment_id, $metadata);
    }

    private function format_duration($seconds) {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);
        $seconds = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%d:%02d:%02d', $hours, $minutes, $seconds);
        } else {
            return sprintf('%d:%02d', $minutes, $seconds);
        }
    }

    private function get_media_type($mime_type) {
        if (strpos($mime_type, 'image/') === 0) {
            return 'image';
        } elseif (strpos($mime_type, 'video/') === 0) {
            return 'video';
        }
        return 'unknown';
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

    private function is_locked($attachment_id) {
        $lock_key = 'umc_lock_' . $attachment_id;
        return get_transient($lock_key) !== false;
    }

    private function get_memory_limit() {
        $memory_limit = ini_get('memory_limit');

        if (preg_match('/^(\d+)(.)$/', $memory_limit, $matches)) {
            if ($matches[2] == 'M') {
                return $matches[1] * 1024 * 1024;
            } else if ($matches[2] == 'K') {
                return $matches[1] * 1024;
            } else if ($matches[2] == 'G') {
                return $matches[1] * 1024 * 1024 * 1024;
            }
        }

        return 134217728;
    }
}
