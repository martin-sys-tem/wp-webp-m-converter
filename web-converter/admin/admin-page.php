<?php
if (!defined('ABSPATH')) exit;

function umc_admin_page() {
    ?>
    <div class="wrap umc-admin-wrap">
        <h1>Universal Media Converter
            <span class="version">Version <?php echo UMC_VERSION; ?></span>
        </h1>

        <div id="umc-loading" class="umc-loading">
            <p>Checking system status...</p>
        </div>

        <div id="umc-main" style="display:none;">
            <div class="umc-status-box" id="umc-status-box">
                <h2>System Status</h2>
                <div id="umc-system-status"></div>
            </div>

            <div class="umc-settings" id="umc-settings">
                <h2>Conversion Settings</h2>

                <div class="umc-format-info">
                    <h3>Image Formats</h3>
                    <ul>
                        <li><strong>GIF → WebP:</strong> Animated support, 95% quality, max 1800px width</li>
                        <li><strong>JPG → WebP:</strong> 95% quality, max 1800px width</li>
                        <li><strong>PNG → WebP:</strong> Near-lossless with transparency preservation</li>
                    </ul>

                    <h3>Video Format</h3>
                    <ul>
                        <li><strong>MP4 → WebM:</strong> VP9 + Opus, two-pass encoding</li>
                        <li><strong>CRF by resolution:</strong> 480p: 30, 720p: 26, 1080p: 22, 4K+: 18</li>
                        <li><strong>Max width:</strong> 1920px (scales proportionally)</li>
                    </ul>

                    <h3>Important</h3>
                    <ul>
                        <li><strong>Only converts attachments from published posts</strong></li>
                    </ul>
                </div>

                <div class="umc-batch-config">
                    <label>
                        <strong>Initial Batch Size:</strong>
                        <input type="number" id="umc-batch-size" value="5" min="1" max="20">
                        <span class="description">Images per request (auto-adjusts based on performance)</span>
                    </label>

                    <label>
                        <strong>Parallel Requests:</strong>
                        <input type="number" id="umc-parallel" value="10" min="1" max="50">
                        <span class="description">Simultaneous processing threads</span>
                    </label>

                    <label>
                        <strong>Video Processing:</strong>
                        <input type="number" id="umc-video-limit" value="1" min="1" max="3">
                        <span class="description">Max simultaneous video conversions</span>
                    </label>

                    <label class="umc-priority-label">
                        <input type="checkbox" id="umc-priority-large" checked>
                        <strong>Prioritize Large Files</strong>
                        <span class="description">Convert JPG/PNG files larger than 2MB first (highest compression potential)</span>
                    </label>
                </div>

                <div class="umc-media-stats" id="umc-media-stats">
                    <h3>Media Library Analysis</h3>
                    <p>Scanning for convertible media...</p>
                </div>

                <button type="button" id="umc-start" class="button button-primary button-hero" disabled>
                    Start Batch Conversion
                </button>
            </div>

            <div class="umc-progress" id="umc-progress" style="display:none;">
                <h2>Conversion Progress</h2>

                <div class="umc-stats">
                    <div class="stat-box">
                        <span class="stat-label">Progress</span>
                        <span class="stat-value"><span id="umc-current">0</span> / <span id="umc-total">0</span></span>
                    </div>
                    <div class="stat-box">
                        <span class="stat-label">Speed</span>
                        <span class="stat-value"><span id="umc-speed">0</span> items/sec</span>
                    </div>
                    <div class="stat-box">
                        <span class="stat-label">Batch Size</span>
                        <span class="stat-value"><span id="umc-current-batch">5</span></span>
                    </div>
                    <div class="stat-box">
                        <span class="stat-label">Time Elapsed</span>
                        <span class="stat-value"><span id="umc-elapsed">00:00</span></span>
                    </div>
                </div>

                <div class="progress-bar-wrapper">
                    <div id="umc-progress-bar" class="progress-bar">
                        <span class="progress-text">0%</span>
                    </div>
                </div>

                <div class="umc-type-progress">
                    <div class="type-progress">
                        <span class="type-label">Images:</span>
                        <div class="type-bar-wrapper">
                            <div id="umc-image-progress" class="type-bar"></div>
                        </div>
                        <span class="type-count" id="umc-image-count">0 / 0</span>
                    </div>
                    <div class="type-progress">
                        <span class="type-label">Videos:</span>
                        <div class="type-bar-wrapper">
                            <div id="umc-video-progress" class="type-bar"></div>
                        </div>
                        <span class="type-count" id="umc-video-count">0 / 0</span>
                    </div>
                </div>

                <div class="umc-counters">
                    <div class="counter success">
                        <span class="counter-icon">✅</span>
                        <span class="counter-label">Converted</span>
                        <span class="counter-value" id="umc-converted">0</span>
                    </div>
                    <div class="counter skipped">
                        <span class="counter-icon">⭕</span>
                        <span class="counter-label">Skipped</span>
                        <span class="counter-value" id="umc-skipped">0</span>
                    </div>
                    <div class="counter error">
                        <span class="counter-icon">❌</span>
                        <span class="counter-label">Errors</span>
                        <span class="counter-value" id="umc-errors">0</span>
                    </div>
                    <div class="counter savings">
                        <span class="counter-icon">💾</span>
                        <span class="counter-label">Saved</span>
                        <span class="counter-value" id="umc-savings">0 MB</span>
                    </div>
                </div>

                <div class="umc-controls">
                    <button type="button" id="umc-pause" class="button">Pause</button>
                    <button type="button" id="umc-cancel" class="button">Cancel</button>
                    <button type="button" id="umc-export" class="button" style="display:none;">Export Log</button>
                </div>

                <div class="umc-log" id="umc-log">
                    <h3>Conversion Log
                        <button type="button" id="umc-clear-log" class="button button-small">Clear</button>
                    </h3>
                    <div id="umc-log-content"></div>
                </div>
            </div>
        </div>
    </div>
    <?php
}
