jQuery(document).ready(function($) {

    // Handle single conversion button clicks
    $(document).on('click', '.umc-convert-btn', function(e) {
        e.preventDefault();

        const $button = $(this);
        const attachmentId = $button.data('attachment-id');
        const currentStatus = $button.data('status');
        const force = (currentStatus === 'success');

        // Disable button and show loading
        $button.prop('disabled', true);
        const originalText = $button.text();
        $button.text(umc_media_ajax.converting_text);
        $button.addClass('umc-converting');

        // Find status container
        const $container = $button.closest('.umc-status-container, .umc-conversion-field, .umc-attachment-meta');

        // Add progress indicator if not exists
        if ($container.find('.umc-progress-indicator').length === 0) {
            $container.append('<div class="umc-progress-indicator"><span class="umc-spinner"></span><span class="umc-progress-text">Converting...</span></div>');
        }

        const $progress = $container.find('.umc-progress-indicator');
        $progress.show();

        // Make AJAX request
        $.ajax({
            url: umc_media_ajax.url,
            type: 'POST',
            timeout: 900000, // 15 minutes
            data: {
                action: 'umc_convert_single_media',
                nonce: umc_media_ajax.nonce,
                attachment_id: attachmentId,
                force: force
            },
            success: function(response) {
                if (response.success) {
                    const result = response.data.result;

                    // Update button based on result
                    if (result.status === 'success') {
                        $button.text(umc_media_ajax.reconvert_text);
                        $button.removeClass('button-primary').addClass('button-secondary');
                        $button.data('status', 'success');
                        $progress.find('.umc-progress-text').text(umc_media_ajax.success_text);
                        $progress.removeClass('umc-error').addClass('umc-success');

                        // Update status display if available
                        if (response.data.status_html) {
                            $container.html(response.data.status_html);
                        }

                        // Show success message
                        showNotice('success', `Converted successfully! Saved ${result.savings}%`);

                    } else if (result.status === 'skipped') {
                        $button.text(originalText);
                        $button.data('status', 'skipped');
                        $progress.find('.umc-progress-text').text('Skipped: ' + result.message);
                        $progress.removeClass('umc-success').addClass('umc-warning');

                        showNotice('warning', 'Conversion skipped: ' + result.message);

                    } else {
                        $button.text(originalText);
                        $button.data('status', 'error');
                        $progress.find('.umc-progress-text').text(umc_media_ajax.error_text);
                        $progress.removeClass('umc-success').addClass('umc-error');

                        showNotice('error', 'Conversion failed: ' + result.message);
                    }

                    // Hide progress after delay
                    setTimeout(function() {
                        $progress.fadeOut();
                    }, 3000);

                } else {
                    $button.text(originalText);
                    $progress.find('.umc-progress-text').text(umc_media_ajax.error_text);
                    $progress.removeClass('umc-success').addClass('umc-error');

                    showNotice('error', 'Conversion failed: ' + response.data);

                    setTimeout(function() {
                        $progress.fadeOut();
                    }, 3000);
                }
            },
            error: function(xhr, status, error) {
                $button.text(originalText);
                $progress.find('.umc-progress-text').text(umc_media_ajax.error_text);
                $progress.removeClass('umc-success').addClass('umc-error');

                let errorMsg = 'Network error';
                if (status === 'timeout') {
                    errorMsg = 'Conversion timeout - file may be too large';
                }

                showNotice('error', errorMsg);

                setTimeout(function() {
                    $progress.fadeOut();
                }, 3000);
            },
            complete: function() {
                $button.prop('disabled', false);
                $button.removeClass('umc-converting');
            }
        });
    });

    // Show WordPress-style admin notice
    function showNotice(type, message) {
        const noticeClass = type === 'success' ? 'notice-success' :
                          type === 'warning' ? 'notice-warning' :
                          'notice-error';

        const $notice = $('<div class="notice ' + noticeClass + ' is-dismissible umc-notice"><p>' + message + '</p></div>');

        // Add to top of page
        if ($('.wrap > h1').length) {
            $('.wrap > h1').after($notice);
        } else {
            $('.wrap').prepend($notice);
        }

        // Make dismissible
        $notice.on('click', '.notice-dismiss', function() {
            $notice.fadeOut(function() {
                $(this).remove();
            });
        });

        // Auto-remove after 5 seconds
        setTimeout(function() {
            $notice.fadeOut(function() {
                $(this).remove();
            });
        }, 5000);
    }

    // Add Grid View support (for attachment modal)
    if (typeof wp !== 'undefined' && wp.media) {
        wp.media.view.Attachment.Details.TwoColumn = wp.media.view.Attachment.Details.TwoColumn.extend({
            render: function() {
                // Call original render
                wp.media.View.prototype.render.apply(this, arguments);

                // Add conversion button if UMC field exists
                const $umcField = this.$el.find('.umc-conversion-field');
                if ($umcField.length) {
                    // Field is already rendered by PHP
                }

                return this;
            }
        });
    }
});
