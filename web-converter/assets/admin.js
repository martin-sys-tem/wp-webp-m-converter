jQuery(document).ready(function($) {
    let allMedia = [];
    let priorityMedia = [];
    let currentIndex = 0;
    let priorityMode = false;
    let priorityProcessed = false;
    let isPaused = false;
    let isCancelled = false;
    let isAutoPaused = false;
    let activeRequests = 0;
    let maxParallel = 10;
    let videoLimit = 1;
    let activeVideos = 0;
    let currentBatchSize = 5;
    let pageSize = 100;
    let currentOffset = 0;
    let totalMediaCount = 0;
    let cpuMonitorUrl = '/zzz.php'; // Pfad zum CPU Monitor Script
    let cpuCheckInterval = null;
    let stats = {
        converted: 0,
        skipped: 0,
        errors: 0,
        totalSaved: 0,
        imageConverted: 0,
        videoConverted: 0,
        totalImages: 0,
        totalVideos: 0
    };
    let startTime;
    let processTimes = [];
    let elapsedInterval;

    // Initialize
    checkSystemStatus();

    function checkSystemStatus() {
        $.ajax({
            url: umc_ajax.url,
            type: 'POST',
            data: {
                action: 'umc_get_system_status',
                nonce: umc_ajax.nonce
            },
            success: function(response) {
                if (response.success) {
                    displaySystemStatus(response.data);
                    loadMedia();
                } else {
                    $('#umc-system-status').html('<p class="error">Failed to check system status</p>');
                    $('#umc-loading').hide();
                    $('#umc-main').show();
                }
            },
            error: function() {
                $('#umc-system-status').html('<p class="error">System check failed</p>');
                $('#umc-loading').hide();
                $('#umc-main').show();
            }
        });
    }

    function displaySystemStatus(status) {
        let html = '';

        if (status.imagick && status.webp_support) {
            html += '<p class="success">✅ ImageMagick: Installed with WebP support</p>';
        } else if (status.imagick) {
            html += '<p class="error">❌ ImageMagick: Installed but no WebP support</p>';
        } else {
            html += '<p class="error">❌ ImageMagick: Not installed</p>';
        }

        if (status.ffmpeg) {
            html += '<p class="success">✅ FFmpeg: Installed (video conversion ready)</p>';
        } else {
            html += '<p class="warning">⚠️ FFmpeg: Not found (video conversion disabled)</p>';
        }

        const memoryMB = Math.round(status.memory_limit / 1024 / 1024);
        html += `<p>📊 Memory Limit: ${memoryMB} MB</p>`;
        html += `<p>⏱️ Max Execution Time: ${status.max_execution_time} seconds</p>`;

        $('#umc-system-status').html(html);

        if (!status.imagick || !status.webp_support) {
            $('#umc-start').prop('disabled', true).text('System Requirements Not Met');
        }
    }

    function loadMedia(offset = 0, priority = false) {
        if (offset === 0 && !priority) {
            $('#umc-media-stats').html('<p>Scanning media library...</p>');
        }

        $.ajax({
            url: umc_ajax.url,
            type: 'POST',
            data: {
                action: 'umc_get_all_media',
                nonce: umc_ajax.nonce,
                offset: offset,
                limit: pageSize,
                priority_large: priority
            },
            success: function(response) {
                if (response.success) {
                    if (priority) {
                        priorityMedia = response.data.media;
                        if (priorityMedia.length > 0) {
                            logMessage(`Found ${priorityMedia.length} large files (>2MB) to prioritize`, 'info');
                        }
                    } else {
                        allMedia = allMedia.concat(response.data.media);
                        totalMediaCount = response.data.total;

                        if (offset === 0) {
                            stats.totalImages = 0;
                            stats.totalVideos = 0;
                        }

                        stats.totalImages += response.data.stats.images;
                        stats.totalVideos += response.data.stats.videos;
                    }

                    displayMediaStats();

                    if ((priority && priorityMedia.length > 0) || (!priority && allMedia.length > 0)) {
                        $('#umc-start').prop('disabled', false);
                    } else if (!priority) {
                        $('#umc-start').prop('disabled', true).text('No Media to Convert');
                    }
                } else {
                    $('#umc-media-stats').html('<p class="error">Failed to load media</p>');
                }

                $('#umc-loading').hide();
                $('#umc-main').show();
            },
            error: function() {
                $('#umc-media-stats').html('<p class="error">Failed to scan media library</p>');
                $('#umc-loading').hide();
                $('#umc-main').show();
            }
        });
    }

    function displayMediaStats() {
        let html = '<h3>Media Library Analysis</h3>';
        html += `<p><strong>Total convertible media:</strong> ${totalMediaCount}</p>`;
        html += `<p><strong>Currently loaded:</strong> ${allMedia.length} of ${totalMediaCount}</p>`;

        if (priorityMedia.length > 0) {
            html += `<p><strong>🔥 Priority files (>2MB):</strong> ${priorityMedia.length} JPG/PNG files</p>`;
        }

        if (stats.totalImages > 0) {
            html += `<p>📷 Images (GIF/JPG/PNG): ${stats.totalImages}</p>`;
        }

        if (stats.totalVideos > 0) {
            html += `<p>🎬 Videos (MP4): ${stats.totalVideos}</p>`;
        }

        if (totalMediaCount > 0) {
            const estimatedSize = allMedia.reduce((sum, m) => sum + (m.size || 0), 0);
            const prioritySize = priorityMedia.reduce((sum, m) => sum + (m.size || 0), 0);
            const totalSize = estimatedSize + prioritySize;
            const totalSizeMB = Math.round(totalSize / 1024 / 1024);
            html += `<p>💾 Loaded media size: ${totalSizeMB} MB</p>`;
        }

        if (allMedia.length < totalMediaCount) {
            html += `<p class="description">⚡ Files are loaded in batches of ${pageSize} for faster startup. More will load automatically during conversion.</p>`;
        }

        $('#umc-media-stats').html(html);
    }

    $('#umc-start').on('click', function() {
        priorityMode = $('#umc-priority-large').is(':checked');

        let confirmMsg = `Start conversion of ${totalMediaCount} media files?`;
        if (priorityMode && priorityMedia.length > 0) {
            confirmMsg += `\n\n🔥 ${priorityMedia.length} large files (>2MB) will be converted first!`;
        }
        confirmMsg += `\n\nFiles will be loaded and converted in batches of ${pageSize}.`;
        confirmMsg += `\n\n⚠️ Auto-Pause: Conversion will pause at >80% CPU and resume at <50% CPU.`;

        if (!confirm(confirmMsg)) return;

        currentBatchSize = parseInt($('#umc-batch-size').val()) || 5;
        maxParallel = parseInt($('#umc-parallel').val()) || 10;
        videoLimit = parseInt($('#umc-video-limit').val()) || 1;

        // Load priority files if enabled
        if (priorityMode) {
            loadMedia(0, true);
        }

        $('#umc-settings').hide();
        $('#umc-progress').show();

        // Initialize progress
        $('#umc-total').text(totalMediaCount + (priorityMode ? priorityMedia.length : 0));
        $('#umc-image-count').text(`0 / ${stats.totalImages}`);
        $('#umc-video-count').text(`0 / ${stats.totalVideos}`);

        startTime = Date.now();
        startElapsedTimer();
        startCpuMonitoring();

        // Start processing
        for (let i = 0; i < maxParallel; i++) {
            processQueue();
        }
    });

    $('#umc-pause').on('click', function() {
        if (isPaused) {
            isPaused = false;
            isAutoPaused = false;
            $(this).text('Pause');
            logMessage('Processing resumed manually', 'info');

            for (let i = activeRequests; i < maxParallel; i++) {
                processQueue();
            }
        } else {
            isPaused = true;
            $(this).text('Resume');
            logMessage('Pausing manually - active requests will complete', 'warning');
        }
    });

    $('#umc-cancel').on('click', function() {
        if (!confirm('Cancel conversion? Progress will be saved.')) return;

        isCancelled = true;
        isPaused = false;
        isAutoPaused = false;
        $(this).prop('disabled', true);
        stopCpuMonitoring();
        logMessage('Cancelling - waiting for active requests', 'warning');
    });

    $('#umc-clear-log').on('click', function() {
        $('#umc-log-content').empty();
    });

    // CPU Monitoring
    function startCpuMonitoring() {
        logMessage('🖥️ CPU monitoring started (auto-pause at >80%, resume at <50%)', 'info');

        cpuCheckInterval = setInterval(function() {
            checkCpuLoad();
        }, 3000); // Check every 15 seconds

        // Initial check
        checkCpuLoad();
    }

    function stopCpuMonitoring() {
        if (cpuCheckInterval) {
            clearInterval(cpuCheckInterval);
            cpuCheckInterval = null;
            logMessage('🖥️ CPU monitoring stopped', 'info');
        }
    }

    function checkCpuLoad() {
        $.ajax({
            url: cpuMonitorUrl + '?ajax=1',
            type: 'GET',
            dataType: 'json',
            timeout: 5000,
            success: function(data) {
                if (data && data.cpu && typeof data.cpu.percent !== 'undefined') {
                    const cpuPercent = parseFloat(data.cpu.percent);
                    handleCpuLoad(cpuPercent);
                }
            },
            error: function() {
                // Silently fail - don't spam logs with CPU check errors
            }
        });
    }

    function handleCpuLoad(cpuPercent) {
        // CPU > 80%: Auto-Pause
        if (cpuPercent > 80 && !isPaused && !isCancelled) {
            isPaused = true;
            isAutoPaused = true;
            $('#umc-pause').text('Resume (Auto-Paused)');
            logMessage(`⚠️ AUTO-PAUSE: CPU at ${cpuPercent}% (>80%) - Waiting for CPU to drop below 50%...`, 'warning');
        }

        // CPU < 50%: Auto-Resume
        else if (cpuPercent < 50 && isPaused && isAutoPaused && !isCancelled) {
            isPaused = false;
            isAutoPaused = false;
            $('#umc-pause').text('Pause');
            logMessage(`✅ AUTO-RESUME: CPU at ${cpuPercent}% (<50%) - Continuing conversion...`, 'success');

            // Restart processing
            for (let i = activeRequests; i < maxParallel; i++) {
                processQueue();
            }
        }

        // Log CPU status periodically when auto-paused
        else if (isPaused && isAutoPaused && cpuPercent >= 50) {
            // Only log every 4th check (every minute) to avoid spam
            if (Math.random() < 0.25) {
                logMessage(`⏸️ Waiting: CPU at ${cpuPercent}% (need <50% to resume)`, 'info');
            }
        }
    }

    function processQueue() {
        if (isPaused || isCancelled || activeRequests >= maxParallel) {
            return;
        }

        // Priority mode: Process priority files first
        if (priorityMode && !priorityProcessed && priorityMedia.length > 0) {
            if (currentIndex >= priorityMedia.length) {
                priorityProcessed = true;
                currentIndex = 0;
                logMessage(`✅ All ${priorityMedia.length} priority files processed! Continuing with regular files...`, 'success');
                processQueue();
                return;
            }

            const batch = [];
            for (let i = 0; i < currentBatchSize && currentIndex < priorityMedia.length; i++) {
                batch.push(priorityMedia[currentIndex].id);
                currentIndex++;
            }

            if (batch.length > 0) {
                processBatch(batch);
            }
            return;
        }

        // Regular processing
        if (currentIndex >= allMedia.length && allMedia.length < totalMediaCount) {
            loadMoreMedia();
            return;
        }

        if (currentIndex >= allMedia.length) {
            if (activeRequests === 0) {
                finishConversion();
            }
            return;
        }

        // Build batch
        const batch = [];
        let hasVideo = false;

        for (let i = 0; i < currentBatchSize && currentIndex < allMedia.length; i++) {
            const media = allMedia[currentIndex];

            if (media.type === 'video') {
                if (activeVideos >= videoLimit) {
                    continue;
                }
                hasVideo = true;
                activeVideos++;
            }

            batch.push(media.id);
            currentIndex++;

            if (hasVideo) break;
        }

        if (batch.length === 0) {
            setTimeout(() => processQueue(), 1000);
            return;
        }

        processBatch(batch, hasVideo);
    }

    function processBatch(batch, hasVideo = false) {
        activeRequests++;
        const batchStartTime = Date.now();

        $.ajax({
            url: umc_ajax.url,
            type: 'POST',
            timeout: hasVideo ? 3600000 : 900000,
            data: {
                action: 'umc_convert_batch',
                nonce: umc_ajax.nonce,
                ids: batch
            },
            success: function(response) {
                activeRequests--;

                if (hasVideo) {
                    activeVideos--;
                }

                const batchTime = Date.now() - batchStartTime;
                processTimes.push(batchTime / batch.length);

                if (response.success) {
                    response.data.results.forEach(function(result) {
                        processResult(result);
                    });

                    updateProgress();

                    if (!hasVideo) {
                        adjustBatchSize();
                    }

                    if (!isCancelled) {
                        processQueue();
                    }
                } else {
                    batch.forEach(function(id) {
                        stats.errors++;
                    });
                    $('#umc-errors').text(stats.errors);
                    logMessage('Batch error: ' + response.data, 'error');

                    if (!isCancelled) {
                        processQueue();
                    }
                }
            },
            error: function(xhr, status) {
                activeRequests--;

                if (hasVideo) {
                    activeVideos--;
                }

                batch.forEach(function(id) {
                    stats.errors++;
                });
                $('#umc-errors').text(stats.errors);
                logMessage(`Network error: ${status}`, 'error');

                if (!isCancelled) {
                    processQueue();
                }
            }
        });

        if (activeRequests < maxParallel && !isPaused && !isCancelled) {
            setTimeout(() => processQueue(), 100);
        }
    }

    function loadMoreMedia() {
        if (allMedia.length >= totalMediaCount) {
            return;
        }

        currentOffset = allMedia.length;

        logMessage(`Loading next ${pageSize} files...`, 'info');

        $.ajax({
            url: umc_ajax.url,
            type: 'POST',
            data: {
                action: 'umc_get_all_media',
                nonce: umc_ajax.nonce,
                offset: currentOffset,
                limit: pageSize,
                priority_large: false
            },
            success: function(response) {
                if (response.success && response.data.media.length > 0) {
                    allMedia = allMedia.concat(response.data.media);
                    logMessage(`Loaded ${response.data.media.length} more files (${allMedia.length}/${totalMediaCount} total)`, 'success');

                    for (let i = activeRequests; i < maxParallel; i++) {
                        processQueue();
                    }
                } else {
                    logMessage('No more files to load', 'warning');
                }
            },
            error: function() {
                logMessage('Failed to load more files', 'error');
                setTimeout(() => processQueue(), 2000);
            }
        });
    }

    function processResult(result) {
        if (result.status === 'success') {
            stats.converted++;
            $('#umc-converted').text(stats.converted);

            if (result.original_size && result.converted_size) {
                const saved = result.original_size - result.converted_size;
                stats.totalSaved += saved;
                const savedMB = (stats.totalSaved / 1024 / 1024).toFixed(2);
                $('#umc-savings').text(savedMB + ' MB');
            }

            if (result.format && result.format.includes('→ WebM')) {
                stats.videoConverted++;
                updateTypeProgress('video');
                logMessage(`✅ Video #${result.id}: ${result.format} - Saved ${result.savings}% (CRF: ${result.crf})`, 'success');
            } else {
                stats.imageConverted++;
                updateTypeProgress('image');
                const sizeInfo = result.original_size ? ` (${Math.round(result.original_size / 1024 / 1024)}MB)` : '';
                logMessage(`✅ Image #${result.id}: ${result.format}${sizeInfo} - Saved ${result.savings}%`, 'success');
            }

        } else if (result.status === 'skipped') {
            stats.skipped++;
            $('#umc-skipped').text(stats.skipped);

            if (stats.skipped <= 20) {
                logMessage(`⭕ Skipped #${result.id}: ${result.message}`, 'info');
            }

        } else {
            stats.errors++;
            $('#umc-errors').text(stats.errors);
            logMessage(`❌ Error #${result.id}: ${result.message}`, 'error');
        }
    }

    function updateProgress() {
        const processed = stats.converted + stats.skipped + stats.errors;
        const total = totalMediaCount + (priorityMode ? priorityMedia.length : 0);
        const percentage = Math.round((processed / total) * 100);

        $('#umc-current').text(processed);
        $('#umc-progress-bar').css('width', percentage + '%');
        $('#umc-progress-bar .progress-text').text(percentage + '%');

        const elapsed = (Date.now() - startTime) / 1000;
        if (elapsed > 0) {
            const speed = (processed / elapsed).toFixed(2);
            $('#umc-speed').text(speed);
        }
    }

    function updateTypeProgress(type) {
        if (type === 'image') {
            $('#umc-image-count').text(`${stats.imageConverted} / ${stats.totalImages}`);
            const percentage = Math.round((stats.imageConverted / stats.totalImages) * 100);
            $('#umc-image-progress').css('width', percentage + '%');
        } else {
            $('#umc-video-count').text(`${stats.videoConverted} / ${stats.totalVideos}`);
            const percentage = Math.round((stats.videoConverted / stats.totalVideos) * 100);
            $('#umc-video-progress').css('width', percentage + '%');
        }
    }

    function adjustBatchSize() {
        if (processTimes.length < 3) return;

        const recent = processTimes.slice(-3);
        const avgTime = recent.reduce((a, b) => a + b, 0) / recent.length;

        if (avgTime < 2000 && currentBatchSize < 10) {
            currentBatchSize++;
            $('#umc-current-batch').text(currentBatchSize);
        } else if (avgTime > 5000 && currentBatchSize > 1) {
            currentBatchSize--;
            $('#umc-current-batch').text(currentBatchSize);
        }
    }

    function startElapsedTimer() {
        elapsedInterval = setInterval(function() {
            const elapsed = Math.floor((Date.now() - startTime) / 1000);
            const minutes = Math.floor(elapsed / 60);
            const seconds = elapsed % 60;
            $('#umc-elapsed').text(
                (minutes < 10 ? '0' : '') + minutes + ':' +
                (seconds < 10 ? '0' : '') + seconds
            );
        }, 1000);
    }

    function finishConversion() {
        clearInterval(elapsedInterval);
        stopCpuMonitoring();

        const elapsed = ((Date.now() - startTime) / 1000).toFixed(1);
        const total = stats.converted + stats.skipped + stats.errors;

        logMessage('═══════════════════════════════════', 'info');
        logMessage('Conversion Complete!', 'success');
        logMessage(`Total: ${total} | ✅ ${stats.converted} | ⭕ ${stats.skipped} | ❌ ${stats.errors}`, 'info');
        logMessage(`Saved: ${(stats.totalSaved / 1024 / 1024).toFixed(2)} MB`, 'success');
        logMessage(`Time: ${elapsed} seconds`, 'info');

        $('#umc-pause, #umc-cancel').prop('disabled', true);
        $('#umc-export').show();
    }

    $('#umc-export').on('click', function() {
        window.location.href = umc_ajax.url + '?action=umc_export_log&nonce=' + umc_ajax.nonce;
    });

    function logMessage(message, type = 'info') {
        const time = new Date().toLocaleTimeString();
        const className = 'log-' + type;

        $('#umc-log-content').prepend(
            `<div class="${className}">
                <span class="log-time">[${time}]</span> ${message}
            </div>`
        );

        if ($('#umc-log-content > div').length > 200) {
            $('#umc-log-content > div:last-child').remove();
        }
    }
});
