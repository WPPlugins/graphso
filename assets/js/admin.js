/**
 * Graphso Admin Scripts
 */
(function($) {
  'use strict';

  $(document).ready(function() {
    function showAdminNotice(message, isError) {
      if (window.wp && window.wp.data && window.wp.data.dispatch && window.wp.data.dispatch('core/notices')) {
        if (isError) {
          window.wp.data.dispatch('core/notices').createErrorNotice(message, { isDismissible: true });
        } else {
          window.wp.data.dispatch('core/notices').createSuccessNotice(message, { isDismissible: true });
        }
        return;
      }
      var $notice = $('<div class="notice notice-' + (isError ? 'error' : 'success') + ' is-dismissible" style="margin: 15px 0;"><p>' + $('<div>').text(message).html() + '</p></div>');
      var $anchor = $('.graphso-settings-wrap, .graphso-dashboard-wrap, #graphso_meta_box, .wrap').first();
      if ($anchor.length) {
        $anchor.before($notice);
        $('html, body').animate({ scrollTop: Math.max(0, $notice.offset().top - 50) }, 200);
        setTimeout(function() {
          $notice.fadeOut(400, function() { $(this).remove(); });
        }, 6000);
      }
    }

    // Dynamic connection mode toggle (Recommended: WordPress AI Client vs Alternative: Direct API).
    function getActiveConnectionMode() {
      var $checked = $('input[name="graphso_settings[ai_connection_mode]"]:checked');
      return $checked.length ? $checked.val() : 'direct';
    }

    // Dynamic provider row toggle in settings (API key, Model selector, and Advanced OpenRouter slug).
    function updateProviderRows() {
      var mode = getActiveConnectionMode();
      var provider = $('#graphso_ai_provider').val();
      var isDirect = mode === 'direct';

      $('#graphso_panel_wp_ai_client').toggle(!isDirect);
      $('#graphso_panel_direct_api').toggle(isDirect);

      $('.graphso-conn-mode-card').removeClass('is-selected');
      $('input[name="graphso_settings[ai_connection_mode]"]:checked').closest('.graphso-conn-mode-card').addClass('is-selected');

      $('#row_gemini_key, #graphso_gemini_model_wrap').toggle(isDirect && provider === 'gemini');
      $('#row_openrouter_key, #graphso_openrouter_model_wrap, #graphso_advanced_openrouter_model_row').toggle(isDirect && provider === 'openrouter');
      $('#row_openai_key, #graphso_openai_model_wrap').toggle(isDirect && provider === 'openai');
    }

    $('input[name="graphso_settings[ai_connection_mode]"]').on('change', updateProviderRows);
    $('#graphso_ai_provider').on('change', updateProviderRows);
    $(document).on('click', '.graphso-switch-to-direct', function(e) {
      e.preventDefault();
      $('#graphso_mode_direct').prop('checked', true).trigger('change');
      var activeProv = $('#graphso_ai_provider').val() || 'gemini';
      var $keyField = $('#graphso_' + activeProv + '_key_input');
      if ($keyField.length) {
        $keyField.focus();
      }
    });
    updateProviderRows();

    // Guide user directly to the active provider API key input when Direct API mode is selected and unconfigured.
    if ($('#graphso_ai_provider').length && getActiveConnectionMode() === 'direct' && (window.location.hash === '#graphso_ai_connect_section' || (typeof graphsoAdmin !== 'undefined' && graphsoAdmin.isAiConnected === false))) {
      var activeProv = $('#graphso_ai_provider').val() || 'gemini';
      var $activeKeyInput = $('#graphso_' + activeProv + '_key_input');
      if ($activeKeyInput.length && !$activeKeyInput.val()) {
        $activeKeyInput.addClass('graphso-key-highlight');
        if (window.location.hash === '#graphso_ai_connect_section') {
          $activeKeyInput.focus();
        }
      }
    }

    // OpenRouter Model selector sync (opens Advanced Settings if Custom is chosen)
    $('#graphso_openrouter_model_select').on('change', function() {
      var val = $(this).val();
      if (val === 'custom') {
        $('#graphso_ai_advanced_section').prop('open', true);
        $('#graphso_custom_model_wrapper').slideDown(200);
        setTimeout(function() {
          $('#graphso_openrouter_model_input').focus();
        }, 220);
      } else {
        $('#graphso_openrouter_model_input').val(val);
      }
    });

    // Test & Activate WordPress Core AI Client Connection Button
    $('.graphso-btn-test-wp-ai').on('click', function(e) {
      e.preventDefault();
      var $btn = $(this);
      var feedbackWrap = $('#graphso_test_feedback_wp_ai_client');
      var origHtml = $btn.html();

      $btn.prop('disabled', true).html('<span class="dashicons dashicons-update spin"></span> ' + (graphsoAdmin.i18n && graphsoAdmin.i18n.testingConn || 'Testing connection...'));
      feedbackWrap.html('');

      $.ajax({
        url: graphsoAdmin.ajaxUrl,
        type: 'POST',
        dataType: 'json',
        data: {
          action: 'graphso_test_ai_connection',
          nonce: graphsoAdmin.nonce,
          provider: 'wp_ai_client'
        },
        success: function(res) {
          $btn.prop('disabled', false).html(origHtml);
          if (res.success) {
            if (typeof graphsoAdmin !== 'undefined') {
              graphsoAdmin.isAiConnected = true;
              graphsoAdmin.connectionMode = 'wp_ai_client';
            }
            $('#graphso_ai_setup_guide').slideUp(200);
            feedbackWrap.html('<span class="graphso-notice-success">✔ ' + $('<div>').text(res.data.message).html() + '</span>');
            $('.graphso-status-pill')
              .removeClass('is-disconnected')
              .addClass('is-connected')
              .find('.graphso-status-label')
              .text(res.data.statusPill || ('Connected to ' + res.data.provider));
          } else {
            if (typeof graphsoAdmin !== 'undefined') {
              graphsoAdmin.isAiConnected = false;
            }
            var errMsg = (res.data && res.data.message) ? res.data.message : (graphsoAdmin.i18n && graphsoAdmin.i18n.connectionError || 'Connection error.');
            feedbackWrap.html('<span class="graphso-notice-error">✖ ' + $('<div>').text(errMsg).html() + '</span>');
            $('.graphso-status-pill')
              .removeClass('is-connected')
              .addClass('is-disconnected')
              .find('.graphso-status-label')
              .text(graphsoAdmin.i18n && graphsoAdmin.i18n.disconnected || 'Disconnected');
          }
        },
        error: function() {
          $btn.prop('disabled', false).html(origHtml);
          feedbackWrap.html('<span class="graphso-notice-error">✖ ' + (graphsoAdmin.i18n && graphsoAdmin.i18n.serverError || 'Server error while sending request.') + '</span>');
        }
      });
    });

    // Test & Validate Direct API Connection Button
    $('.graphso-btn-test-key').on('click', function(e) {
      e.preventDefault();
      var $btn = $(this);
      var provider = $btn.data('provider');
      var keyInput = $('#graphso_' + provider + '_key_input');
      var apiKey = keyInput.val();
      var model = '';
      if (provider === 'openrouter') {
        model = $('#graphso_openrouter_model_input').val() || '';
      } else if (provider === 'gemini') {
        model = $('#graphso_gemini_model_select').val() || '';
      } else if (provider === 'openai') {
        model = $('#graphso_openai_model_select').val() || '';
      }
      var feedbackWrap = $('#graphso_test_feedback_' + provider);

      if (!apiKey) {
        feedbackWrap.html('<span class="graphso-notice-error">' + (graphsoAdmin.i18n && graphsoAdmin.i18n.enterKey || 'Please enter an API key first.') + '</span>');
        keyInput.focus();
        return;
      }

      var origHtml = $btn.html();
      $btn.prop('disabled', true).html('<span class="dashicons dashicons-update spin"></span> ' + (graphsoAdmin.i18n && graphsoAdmin.i18n.testingConn || 'Testing connection...'));
      feedbackWrap.html('');

      $.ajax({
        url: graphsoAdmin.ajaxUrl,
        type: 'POST',
        dataType: 'json',
        data: {
          action: 'graphso_test_ai_connection',
          nonce: graphsoAdmin.nonce,
          provider: provider,
          api_key: apiKey,
          model: model
        },
        success: function(res) {
          $btn.prop('disabled', false).html(origHtml);
          if (res.success) {
            if (typeof graphsoAdmin !== 'undefined') {
              graphsoAdmin.isAiConnected = true;
              graphsoAdmin.connectionMode = 'direct';
            }
            keyInput.removeClass('graphso-key-highlight');
            $('#graphso_ai_setup_guide').slideUp(200);
            feedbackWrap.html('<span class="graphso-notice-success">✔ ' + $('<div>').text(res.data.message).html() + '</span>');
            // Update live status pill to connected
            $('.graphso-status-pill')
              .removeClass('is-disconnected')
              .addClass('is-connected')
              .find('.graphso-status-label')
              .text(res.data.statusPill || ('Connected to ' + res.data.provider));
          } else {
            if (typeof graphsoAdmin !== 'undefined') {
              graphsoAdmin.isAiConnected = false;
            }
            var errMsg = (res.data && res.data.message) ? res.data.message : (graphsoAdmin.i18n && graphsoAdmin.i18n.connectionError || 'Connection error.');
            feedbackWrap.html('<span class="graphso-notice-error">✖ ' + $('<div>').text(errMsg).html() + '</span>');
            $('.graphso-status-pill')
              .removeClass('is-connected')
              .addClass('is-disconnected')
              .find('.graphso-status-label')
              .text(graphsoAdmin.i18n && graphsoAdmin.i18n.disconnected || 'Disconnected');
          }
        },
        error: function() {
          $btn.prop('disabled', false).html(origHtml);
          feedbackWrap.html('<span class="graphso-notice-error">✖ ' + (graphsoAdmin.i18n && graphsoAdmin.i18n.serverError || 'Server error while sending request.') + '</span>');
        }
      });
    });

    // In-editor: Generate Card with AI button (launchpad and re-generate) with strict Generation Lock
    var isEditorGenerating = false;
    var inFlightQuickGenPosts = {};

    function ensureAiConnectedOrRedirect() {
      if (typeof graphsoAdmin !== 'undefined' && graphsoAdmin.isAiConnected === false) {
        if (graphsoAdmin.canManageOptions && graphsoAdmin.aiSettingsUrl) {
          window.location.href = graphsoAdmin.aiSettingsUrl;
        } else {
          showAdminNotice((graphsoAdmin.i18n && graphsoAdmin.i18n.aiKeyMissingAdmin) || 'AI API key is not configured yet.', true);
        }
        return false;
      }
      return true;
    }

    function executeGenerateCard($btn, $spinner) {
      if (!ensureAiConnectedOrRedirect()) {
        return;
      }
      if (isEditorGenerating || $btn.prop('disabled')) {
        return;
      }
      var postId = $btn.data('post-id');
      var template = $('input[name="graphso_template"]:checked').val() || 'editorial';

      // Retrieve post title, content, and live featured image if unsaved in Gutenberg
      var title = '';
      var content = '';
      var featuredImageUrl = '';

      if (typeof wp !== 'undefined' && wp.data && wp.data.select('core/editor')) {
        var editor = wp.data.select('core/editor');
        title = editor.getEditedPostAttribute('title') || '';
        content = editor.getEditedPostContent() || '';
        var featuredMediaId = editor.getEditedPostAttribute('featured_media');
        if (featuredMediaId && wp.data.select('core')) {
          var mediaObj = wp.data.select('core').getMedia(featuredMediaId);
          if (mediaObj && mediaObj.source_url) {
            featuredImageUrl = mediaObj.source_url;
          }
        }
      } else {
        title = $('#title').val() || '';
        content = (typeof tinyMCE !== 'undefined' && tinyMCE.get('content')) ? tinyMCE.get('content').getContent() : ($('#content').val() || '');
        var $thumbImg = $('#postimagediv img');
        if ($thumbImg.length && $thumbImg.attr('src')) {
          featuredImageUrl = $thumbImg.attr('src');
        }
      }

      isEditorGenerating = true;
      var origBtnHtml = $btn.html();
      $('#graphso_btn_generate_ai, #graphso_btn_regenerate_ai').prop('disabled', true);
      $btn.html('<span class="dashicons dashicons-update spin"></span> ' + (graphsoAdmin.i18n && graphsoAdmin.i18n.generating || 'Generating Card...'));
      $spinner.addClass('is-active');

      $.ajax({
        url: graphsoAdmin.ajaxUrl,
        type: 'POST',
        dataType: 'json',
        data: {
          action: 'graphso_generate_card',
          nonce: graphsoAdmin.nonce,
          post_id: postId,
          title: title,
          content: content,
          featured_image_url: featuredImageUrl,
          template: template
        },
        success: function(res) {
          isEditorGenerating = false;
          $('#graphso_btn_generate_ai, #graphso_btn_regenerate_ai').prop('disabled', false);
          $btn.html(origBtnHtml);
          $spinner.removeClass('is-active');

          if (res.success && res.data) {
            var data = res.data.card_data;
            $('#graphso_fld_headline').val(data.headline || '');
            
            var summaryVal = data.summary || (data.bullets && data.bullets.length ? data.bullets.join("\n") : '');
            $('#graphso_fld_summary').val(summaryVal);

            if (res.data.preview_html) {
              $('#graphso_preview_box').html(res.data.preview_html);
            }

            $('input[name="graphso_enable_card"]').prop('checked', true);
            $('#graphso_frontend_status_badge')
              .css({ background: '#dcfce7', color: '#166534' })
              .text(graphsoAdmin.i18n && graphsoAdmin.i18n.activeOnFrontend || '✔ Live below post');

            // Hide launchpad and reveal editor panel smoothly
            $('#graphso_launchpad').slideUp(250);
            $('#graphso_editor_panel').slideDown(300);
          } else {
            showAdminNotice(res.data && res.data.message ? res.data.message : graphsoAdmin.i18n.generateFailed, true);
          }
        },
        error: function() {
          isEditorGenerating = false;
          $('#graphso_btn_generate_ai, #graphso_btn_regenerate_ai').prop('disabled', false);
          $btn.html(origBtnHtml);
          $spinner.removeClass('is-active');
          showAdminNotice(graphsoAdmin.i18n.generateFailed, true);
        }
      });
    }

    $('#graphso_btn_generate_ai').on('click', function(e) {
      e.preventDefault();
      executeGenerateCard($(this), $('#graphso_ai_spinner'));
    });

    $('#graphso_btn_regenerate_ai').on('click', function(e) {
      e.preventDefault();
      executeGenerateCard($(this), $('#graphso_ai_spinner_panel'));
    });

    // Settings page: template and size card active state
    $('.graphso-template-item input[type="radio"]').on('change', function() {
      $('.graphso-template-item').removeClass('is-selected');
      $(this).closest('.graphso-template-item').addClass('is-selected');
    });

    // Real-time text sync from inputs to live card preview + debounced auto-save
    var saveTimer = null;
    function syncMetaToServer() {
      var $toggle = $('#graphso_enable_card_toggle');
      var postId = $toggle.data('post-id');
      if (!postId) return;
      var isEnabled = $toggle.is(':checked') ? '1' : '0';

      $.post(graphsoAdmin.ajaxUrl, {
        action: 'graphso_toggle_frontend_card',
        nonce: graphsoAdmin.nonce,
        post_id: postId,
        enabled: isEnabled,
        headline: $('#graphso_fld_headline').val() || '',
        summary: $('#graphso_fld_summary').val() || ''
      });
    }

    $('#graphso_enable_card_toggle').on('change', function() {
      var isChecked = $(this).is(':checked');
      var $badge = $('#graphso_frontend_status_badge');
      if (isChecked) {
        $badge.css({ background: '#dcfce7', color: '#166534' }).text(graphsoAdmin.i18n && graphsoAdmin.i18n.activeOnFrontend || '✔ Live below post');
      } else {
        $badge.css({ background: '#f1f5f9', color: '#64748b' }).text(graphsoAdmin.i18n && graphsoAdmin.i18n.disabled || 'Disabled');
      }
      syncMetaToServer();
    });

    $('#graphso_fld_headline').on('input', function() {
      var text = $(this).val();
      $('#graphso_preview_box .graphso-headline').text(text);
      clearTimeout(saveTimer);
      saveTimer = setTimeout(syncMetaToServer, 600);
    });

    $('#graphso_fld_summary').on('input', function() {
      var text = $(this).val();
      $('#graphso_preview_box .graphso-summary-text').text(text);
      clearTimeout(saveTimer);
      saveTimer = setTimeout(syncMetaToServer, 600);
    });

    // =========================================================================
    // DASHBOARD HANDLERS (Toggle Visibility, Quick Edit Modal, Delete, 1-Click Generate)
    // =========================================================================

    function updateDashboardCounters() {
      var totalCards = $('.graphso-dash-card-item').length;
      var activeCards = $('.graphso-dash-toggle-frontend:checked').length;
      var suggestedCards = $('.graphso-suggest-item').length;

      $('#graphso_stat_total').text(totalCards);
      $('#graphso_stat_active').text(activeCards);
      $('#graphso_stat_suggestions').text(suggestedCards);
    }

    // 1. Toggle Front-End Display directly from Dashboard card
    $(document).on('change', '.graphso-dash-toggle-frontend', function() {
      var $chk = $(this);
      var postId = $chk.data('post-id');
      var isEnabled = $chk.is(':checked') ? '1' : '0';
      var $card = $('#graphso_dash_card_' + postId);
      var $pill = $card.find('.graphso-dash-status-pill');

      $card.attr('data-enabled', isEnabled);
      if (isEnabled === '1') {
        $pill.removeClass('is-hidden').addClass('is-live').text(graphsoAdmin.i18n && graphsoAdmin.i18n.liveOnSite || '✔ Live on Site');
      } else {
        $pill.removeClass('is-live').addClass('is-hidden').text(graphsoAdmin.i18n && graphsoAdmin.i18n.hidden || 'Hidden');
      }
      updateDashboardCounters();

      $.post(graphsoAdmin.ajaxUrl, {
        action: 'graphso_toggle_frontend_card',
        nonce: graphsoAdmin.nonce,
        post_id: postId,
        enabled: isEnabled
      });
    });

    // 2. Open Quick Preview & Edit Modal in Dashboard
    $(document).on('click', '.graphso-btn-dash-preview', function(e) {
      e.preventDefault();
      var $card = $(this).closest('.graphso-dash-card-item');
      var postId = $card.data('post-id');
      var headline = $card.attr('data-headline') || '';
      var summary = $card.attr('data-summary') || '';
      var template = $card.attr('data-template') || 'editorial';
      var enabled = $card.attr('data-enabled') === '1';
      var permalink = $card.attr('data-permalink') || '#';
      var renderedHtml = $card.find('.graphso-dash-rendered-template').html() || '';

      $('#graphso_modal_post_id').val(postId);
      $('#graphso_modal_headline').val(headline);
      $('#graphso_modal_summary').val(summary);
      if ($('#graphso_modal_template').length) {
        $('#graphso_modal_template').val(template);
      }
      $('#graphso_modal_enabled').prop('checked', enabled);
      $('#graphso_modal_view_post').attr('href', permalink);
      $('#graphso_modal_preview_area').html(renderedHtml);

      $('#graphso_dash_modal').fadeIn(180);
    });

    // Live sync inside Dashboard Modal
    $('#graphso_modal_headline').on('input', function() {
      $('#graphso_modal_preview_area .graphso-headline').text($(this).val());
    });

    $('#graphso_modal_summary').on('input', function() {
      $('#graphso_modal_preview_area .graphso-summary-text').text($(this).val());
    });

    $('#graphso_modal_template').on('change', function() {
      var newTpl = $(this).val();
      var $cardEl = $('#graphso_modal_preview_area .graphso-card-render');
      if ($cardEl.length && newTpl) {
        $cardEl.removeClass('tpl-editorial tpl-clean_minimal').addClass('tpl-' + newTpl);
      }
    });

    // Close Modal
    $('#graphso_modal_close_btn, .graphso-dash-modal-backdrop').on('click', function() {
      $('#graphso_dash_modal').fadeOut(150);
    });
    // Save Modal Changes
    $('#graphso_modal_save_btn').on('click', function(e) {
      e.preventDefault();
      var $btn = $(this);
      var postId = $('#graphso_modal_post_id').val();
      var headline = $('#graphso_modal_headline').val() || '';
      var summary = $('#graphso_modal_summary').val() || '';
      var template = $('#graphso_modal_template').length ? $('#graphso_modal_template').val() : '';
      var enabled = $('#graphso_modal_enabled').is(':checked') ? '1' : '0';

      var origText = $btn.html();
      $btn.prop('disabled', true).text(graphsoAdmin.i18n && graphsoAdmin.i18n.saving || 'Saving...');

      $.post(graphsoAdmin.ajaxUrl, {
        action: 'graphso_toggle_frontend_card',
        nonce: graphsoAdmin.nonce,
        post_id: postId,
        enabled: enabled,
        headline: headline,
        summary: summary,
        template: template
      }, function(res) {
        $btn.prop('disabled', false).html(origText);
        if (res && res.success) {
          var $card = $('#graphso_dash_card_' + postId);
          if (res.data && res.data.card_html && $card.length) {
            $card.replaceWith(res.data.card_html);
          } else {
            $card.attr('data-headline', headline);
            $card.attr('data-summary', summary);
            $card.attr('data-template', template);
            $card.attr('data-enabled', enabled);
            $card.find('.graphso-dash-toggle-frontend').prop('checked', enabled === '1');
            $card.find('.graphso-dash-rendered-template').html($('#graphso_modal_preview_area').html());
            $card.find('.graphso-dash-scaled-card-wrap').html($('#graphso_modal_preview_area').html());

            var $pill = $card.find('.graphso-dash-status-pill');
            if (enabled === '1') {
              $pill.removeClass('is-hidden').addClass('is-live').text(graphsoAdmin.i18n && graphsoAdmin.i18n.liveOnSite || '✔ Live on Site');
            } else {
              $pill.removeClass('is-live').addClass('is-hidden').text(graphsoAdmin.i18n && graphsoAdmin.i18n.hidden || 'Hidden');
            }
          }
          updateDashboardCounters();
          $('#graphso_dash_modal').fadeOut(150);
        }
      });
    });
    // Card Inline & Modal: Regenerate Card with AI
    function executeDashboardRegenerate(postId, $btn, isInsideModal) {
      if (!ensureAiConnectedOrRedirect()) {
        return;
      }
      if (!postId || inFlightQuickGenPosts[postId] || ($btn && $btn.prop('disabled'))) {
        return;
      }
      inFlightQuickGenPosts[postId] = true;
      var origHtml = $btn ? $btn.html() : '';
      if ($btn) {
        $btn.prop('disabled', true).html('<span class="dashicons dashicons-update spin"></span> ' + (graphsoAdmin.i18n && graphsoAdmin.i18n.regenerating || 'Regenerating...'));
      }

      $.post(graphsoAdmin.ajaxUrl, {
        action: 'graphso_dashboard_regenerate',
        nonce: graphsoAdmin.nonce,
        post_id: postId
      }, function(res) {
        delete inFlightQuickGenPosts[postId];
        if ($btn) {
          $btn.prop('disabled', false).html(origHtml);
        }
        if (res && res.success && res.data) {
          var $card = $('#graphso_dash_card_' + postId);
          if (res.data.card_html && $card.length) {
            $card.replaceWith(res.data.card_html);
          }
          if (isInsideModal && res.data.card_data) {
            $('#graphso_modal_headline').val(res.data.card_data.headline || '');
            $('#graphso_modal_summary').val(res.data.card_data.summary || '');
            var newRendered = $('#graphso_dash_card_' + postId).find('.graphso-dash-rendered-template').html() || '';
            $('#graphso_modal_preview_area').html(newRendered);
          }
          updateDashboardCounters();
        } else {
          showAdminNotice(res && res.data && res.data.message ? res.data.message : graphsoAdmin.i18n.generateFailed, true);
        }
      }).fail(function() {
        delete inFlightQuickGenPosts[postId];
        if ($btn) {
          $btn.prop('disabled', false).html(origHtml);
        }
        showAdminNotice(graphsoAdmin.i18n.generateFailed, true);
      });
    }

    $(document).on('click', '.graphso-btn-dash-regenerate', function(e) {
      e.preventDefault();
      var postId = $(this).data('post-id');
      executeDashboardRegenerate(postId, $(this), false);
    });

    $('#graphso_modal_regen_btn').on('click', function(e) {
      e.preventDefault();
      var postId = $('#graphso_modal_post_id').val();
      executeDashboardRegenerate(postId, $(this), true);
    });

    // 3. Delete Card from Dashboard
    $(document).on('click', '.graphso-btn-dash-delete', function(e) {
      e.preventDefault();
      var postId = $(this).data('post-id');
      var confirmMsg = graphsoAdmin.isRtl
        ? (graphsoAdmin.i18n && graphsoAdmin.i18n.confirmDelete || 'Are you sure you want to delete this card? (The article will not be deleted)')
        : 'Delete this summary card? (The post itself will not be deleted)';
      if (!window.confirm(confirmMsg)) {
        return;
      }

      var $card = $('#graphso_dash_card_' + postId);
      $card.css('opacity', '0.5');

      $.post(graphsoAdmin.ajaxUrl, {
        action: 'graphso_dashboard_delete_card',
        nonce: graphsoAdmin.nonce,
        post_id: postId
      }, function(res) {
        if (res && res.success) {
          $card.slideUp(200, function() {
            $(this).remove();
            updateDashboardCounters();
          });
        } else {
          $card.css('opacity', '1');
        }
      });
    });

    // 4. 1-Click Quick Generate Card from Smart Suggestions (with per-post Generation Lock)
    $(document).on('click', '.graphso-btn-quick-gen', function(e) {
      e.preventDefault();
      if (!ensureAiConnectedOrRedirect()) {
        return;
      }
      var $btn = $(this);
      var postId = $btn.data('post-id');
      if (!postId || inFlightQuickGenPosts[postId] || $btn.prop('disabled')) {
        return;
      }
      inFlightQuickGenPosts[postId] = true;
      var $row = $('#graphso_suggest_row_' + postId);
      var origHtml = $btn.html();

      $btn.prop('disabled', true).html('<span class="dashicons dashicons-update spin"></span> ' + (graphsoAdmin.i18n && graphsoAdmin.i18n.generating || 'Generating...'));

      $.post(graphsoAdmin.ajaxUrl, {
        action: 'graphso_dashboard_quick_generate',
        nonce: graphsoAdmin.nonce,
        post_id: postId
      }, function(res) {
        delete inFlightQuickGenPosts[postId];
        if (res && res.success && res.data && res.data.card_html) {
          $('#graphso_empty_cards_state').remove();
          $('#graphso_dashboard_cards_list').prepend(res.data.card_html);
          $row.slideUp(250, function() {
            $(this).remove();
            updateDashboardCounters();
          });
        } else {
          $btn.prop('disabled', false).html(origHtml);
          showAdminNotice(res && res.data && res.data.message ? res.data.message : graphsoAdmin.i18n.generateFailed, true);
        }
      }).fail(function() {
        delete inFlightQuickGenPosts[postId];
        $btn.prop('disabled', false).html(origHtml);
        showAdminNotice(graphsoAdmin.i18n.generateFailed, true);
      });
    });
  });
})(jQuery);
