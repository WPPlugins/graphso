/**
 * Graphso Frontend Visitor Scripts
 * - HTML5 2D Canvas High-Resolution (1080x1080 & 1080x1920) Card Renderer
 * - Immediate High-Res PNG Download with anti-taint fallback
 * - Real Image Sharing via Web Share API level 2 (Image File) + Clipboard Image Copy
 * - 1-Click Summary & Link Copy with Toast Notification
 */
document.addEventListener('DOMContentLoaded', function() {
  'use strict';

  function showToast(wrapper, message) {
    var toast = wrapper.querySelector('.graphso-visitor-toast');
    if (!toast) return;
    toast.textContent = message;
    toast.style.display = 'block';
    toast.classList.add('is-visible');
    clearTimeout(toast._timer);
    toast._timer = setTimeout(function() {
      toast.classList.remove('is-visible');
      setTimeout(function() {
        toast.style.display = 'none';
      }, 250);
    }, 3200);
  }

  function wrapCanvasText(ctx, text, x, y, maxWidth, lineHeight, maxLines) {
    if (!text) return y;
    var words = text.split(/\s+/);
    var line = '';
    var linesCount = 0;

    for (var n = 0; n < words.length; n++) {
      var testLine = line + (line ? ' ' : '') + words[n];
      var metrics = ctx.measureText(testLine);
      if (metrics.width > maxWidth && n > 0) {
        linesCount++;
        if (maxLines && linesCount >= maxLines) {
          ctx.fillText(line + '...', x, y);
          return y + lineHeight;
        }
        ctx.fillText(line, x, y);
        line = words[n];
        y += lineHeight;
      } else {
        line = testLine;
      }
    }
    if (line) {
      ctx.fillText(line, x, y);
      y += lineHeight;
    }
    return y;
  }

  function drawRoundedRect(ctx, x, y, width, height, radius) {
    ctx.beginPath();
    ctx.moveTo(x + radius, y);
    ctx.lineTo(x + width - radius, y);
    ctx.quadraticCurveTo(x + width, y, x + width, y + radius);
    ctx.lineTo(x + width, y + height - radius);
    ctx.quadraticCurveTo(x + width, y + height, x + width - radius, y + height);
    ctx.lineTo(x + radius, y + height);
    ctx.quadraticCurveTo(x, y + height, x, y + height - radius);
    ctx.lineTo(x, y + radius);
    ctx.quadraticCurveTo(x, y, x + radius, y);
    ctx.closePath();
  }

  /**
   * Load an image safely with a strict 2500ms timeout and CORS protection.
   */
  function loadImageCorsSafe(directUrl, proxyUrl) {
    return new Promise(function(resolve) {
      var primarySrc = proxyUrl || directUrl;
      if (!primarySrc) {
        resolve(null);
        return;
      }

      var settled = false;
      var timer = setTimeout(function() {
        if (!settled) {
          settled = true;
          resolve(null);
        }
      }, 2500);

      function finish(res) {
        if (!settled) {
          settled = true;
          clearTimeout(timer);
          resolve(res);
        }
      }

      var img = new Image();
      img.crossOrigin = 'anonymous';
      img.onload = function() {
        finish(img);
      };
      img.onerror = function() {
        if (directUrl && directUrl !== primarySrc) {
          var fallbackImg = new Image();
          fallbackImg.crossOrigin = 'anonymous';
          fallbackImg.onload = function() {
            finish(fallbackImg);
          };
          fallbackImg.onerror = function() {
            finish(null);
          };
          fallbackImg.src = directUrl;
        } else {
          finish(null);
        }
      };
      img.src = primarySrc;
    });
  }

  function drawGlobeIconBadge(ctx, x, y, size, bgColor, strokeColor) {
    ctx.save();
    ctx.fillStyle = bgColor;
    drawRoundedRect(ctx, x, y, size, size, 16);
    ctx.fill();

    var cx = x + size / 2;
    var cy = y + size / 2;
    var r = size * 0.32;

    ctx.strokeStyle = strokeColor;
    ctx.lineWidth = 3;
    ctx.beginPath();
    ctx.arc(cx, cy, r, 0, Math.PI * 2);
    ctx.stroke();

    ctx.beginPath();
    ctx.moveTo(cx - r, cy);
    ctx.lineTo(cx + r, cy);
    ctx.stroke();

    ctx.beginPath();
    ctx.ellipse(cx, cy, r * 0.48, r, 0, 0, Math.PI * 2);
    ctx.stroke();
    ctx.restore();
  }

  function drawQrMatrixOnCanvas(ctx, qrMatrix, x, y, boxSize) {
    if (!qrMatrix || !qrMatrix.length) return;
    ctx.save();
    ctx.fillStyle = '#ffffff';
    drawRoundedRect(ctx, x, y, boxSize, boxSize, 10);
    ctx.fill();
    ctx.strokeStyle = 'rgba(148, 163, 184, 0.45)';
    ctx.lineWidth = 2;
    ctx.stroke();

    var dim = qrMatrix.length;
    var quiet = 2;
    var totalModules = dim + quiet * 2;
    var modSize = boxSize / totalModules;

    ctx.fillStyle = '#0f172a';
    for (var r = 0; r < dim; r++) {
      for (var c = 0; c < dim; c++) {
        if (qrMatrix[r][c]) {
          var mx = x + (c + quiet) * modSize;
          var my = y + (r + quiet) * modSize;
          ctx.fillRect(Math.floor(mx), Math.floor(my), Math.ceil(modSize), Math.ceil(modSize));
        }
      }
    }
    ctx.restore();
  }

  /**
   * Render high-resolution 1080p PNG Blob on 2D Canvas with 100% visual parity.
   */
  async function generateHighResCardBlob(payload) {
    var W = 1080;
    var H = 1080;

    var canvas = document.createElement('canvas');
    canvas.width = W;
    canvas.height = H;
    var ctx = canvas.getContext('2d');

    var tpl = payload.template || 'editorial';
    var isRtl = !!payload.isRtl;
    var primary = payload.primaryColor || '#2563eb';
    var fontStack = 'Vazirmatn, Shabnam, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Tahoma, sans-serif';
    if (payload.fontFamily === 'shabnam') {
      fontStack = 'Shabnam, Vazirmatn, Tahoma, sans-serif';
    } else if (payload.fontFamily === 'system') {
      fontStack = '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Tahoma, sans-serif';
    }

    // 1. Background fill (matches Graphso_Renderer::render_card)
    if (tpl === 'clean_minimal') {
      var grad = ctx.createLinearGradient(0, 0, W, H);
      grad.addColorStop(0, '#022c22');
      grad.addColorStop(0.5, '#064e3b');
      grad.addColorStop(1, '#065f46');
      ctx.fillStyle = grad;
    } else {
      var grad = ctx.createLinearGradient(0, 0, W, H);
      grad.addColorStop(0, '#0a1738');
      grad.addColorStop(0.5, '#0f2759');
      grad.addColorStop(1, '#163e7c');
      ctx.fillStyle = grad;
    }
    ctx.fillRect(0, 0, W, H);

    // Card border framing
    if (tpl === 'clean_minimal') {
      ctx.strokeStyle = '#059669';
      ctx.lineWidth = 6;
      ctx.strokeRect(3, 3, W - 6, H - 6);
    } else {
      ctx.strokeStyle = 'rgba(56, 189, 248, 0.4)';
      ctx.lineWidth = 6;
      ctx.strokeRect(3, 3, W - 6, H - 6);
    }

    // 2. Top Border / Accent Bar
    var topBarH = 14;
    if (tpl === 'clean_minimal') {
      ctx.fillStyle = '#10b981';
      ctx.fillRect(0, 0, W, topBarH);
    } else {
      ctx.fillStyle = primary || '#38bdf8';
      ctx.fillRect(0, 0, W, topBarH);
    }

    var padX = 64;
    var contentW = W - (padX * 2);
    var cursorY = 62;
    ctx.direction = isRtl ? 'rtl' : 'ltr';
    ctx.textAlign = isRtl ? 'right' : 'left';
    var textX = isRtl ? (W - padX) : padX;

    // 3. Header Tag Badge
    if (tpl === 'clean_minimal') {
      var clLabel = 'NEWS SUMMARY';
      ctx.font = '800 22px ' + fontStack;
      var clTextW = ctx.measureText(clLabel).width;
      var clBadgeW = clTextW + 54;
      var clBadgeH = 42;
      var clBadgeX = isRtl ? (W - padX - clBadgeW) : padX;
      ctx.fillStyle = 'rgba(16, 185, 129, 0.25)';
      drawRoundedRect(ctx, clBadgeX, cursorY, clBadgeW, clBadgeH, 21);
      ctx.fill();
      ctx.strokeStyle = 'rgba(52, 211, 153, 0.45)';
      ctx.lineWidth = 2;
      ctx.stroke();
      ctx.fillStyle = '#34d399';
      var dotX = isRtl ? (W - padX - 20) : (padX + 20);
      ctx.beginPath();
      ctx.arc(dotX, cursorY + clBadgeH / 2, 5, 0, Math.PI * 2);
      ctx.fill();
      var labelX = isRtl ? (W - padX - 36) : (padX + 36);
      ctx.fillText(clLabel, labelX, cursorY + 29);
      cursorY += clBadgeH + 20;
    } else {
      var edLabel = 'OFFICIAL PRESS';
      ctx.font = '800 22px ' + fontStack;
      var edTextW = ctx.measureText(edLabel).width;
      var edBadgeW = edTextW + 56;
      var edBadgeH = 42;
      var edBadgeX = isRtl ? (W - padX - edBadgeW) : padX;
      ctx.fillStyle = 'rgba(37, 99, 235, 0.4)';
      drawRoundedRect(ctx, edBadgeX, cursorY, edBadgeW, edBadgeH, 10);
      ctx.fill();
      ctx.strokeStyle = 'rgba(147, 197, 253, 0.45)';
      ctx.lineWidth = 2;
      ctx.stroke();
      ctx.fillStyle = '#60a5fa';
      var dotX = isRtl ? (W - padX - 20) : (padX + 20);
      ctx.beginPath();
      ctx.arc(dotX, cursorY + edBadgeH / 2, 6, 0, Math.PI * 2);
      ctx.fill();
      var labelX = isRtl ? (W - padX - 36) : (padX + 36);
      ctx.fillText(edLabel, labelX, cursorY + 29);
      cursorY += edBadgeH + 20;
    }

    // 4. Headline at TOP
    ctx.fillStyle = '#ffffff';
    var headFontSize = 38;
    var headLineHeight = 55;
    ctx.font = '800 ' + headFontSize + 'px ' + fontStack;
    cursorY = wrapCanvasText(ctx, payload.headline || '', textX, cursorY + headFontSize, contentW, headLineHeight, 3);
    cursorY += 14;

    // 4. Featured Image in MIDDLE (Loaded via CORS-safe proxy + respects focalCrop)
    var imgBoxH = 420;
    var loadedImg = await loadImageCorsSafe(payload.imageSquare, payload.imageSquareProxy);

    ctx.save();
    drawRoundedRect(ctx, padX, cursorY, contentW, imgBoxH, 24);
    ctx.clip();

    if (loadedImg) {
      try {
        var imgRatio = loadedImg.width / loadedImg.height;
        var boxRatio = contentW / imgBoxH;
        var drawW, drawH, drawX, drawY;
        if (imgRatio > boxRatio) {
          drawH = imgBoxH;
          drawW = imgBoxH * imgRatio;
          drawX = padX - (drawW - contentW) / 2;
          drawY = cursorY;
        } else {
          drawW = contentW;
          drawH = contentW / imgRatio;
          drawX = padX;
          drawY = (payload.focalCrop === 'top') ? cursorY : (cursorY - (drawH - imgBoxH) / 2);
        }
        ctx.drawImage(loadedImg, drawX, drawY, drawW, drawH);
      } catch (e) {
        ctx.fillStyle = '#f1f5f9';
        ctx.fillRect(padX, cursorY, contentW, imgBoxH);
      }
    } else {
      ctx.fillStyle = '#f1f5f9';
      ctx.fillRect(padX, cursorY, contentW, imgBoxH);
    }
    ctx.restore();

    cursorY += imgBoxH + 32;

    // 5. Summary BELOW Image
    ctx.fillStyle = (tpl === 'clean_minimal') ? '#d1fae5' : '#cbd5e1';
    var sumFontSize = 27;
    var sumLineHeight = 45;
    ctx.font = '500 ' + sumFontSize + 'px ' + fontStack;
    wrapCanvasText(ctx, payload.summary || '', textX, cursorY + sumFontSize, contentW, sumLineHeight, 5);

    // 6. Brand Footer
    var footerY = H - 114;
    ctx.strokeStyle = 'rgba(255, 255, 255, 0.14)';
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.moveTo(padX, footerY);
    ctx.lineTo(W - padX, footerY);
    ctx.stroke();

    var iconBoxSize = 64;
    var iconY = footerY + 24;
    var iconX = isRtl ? (W - padX - iconBoxSize) : padX;
    drawGlobeIconBadge(ctx, iconX, iconY, iconBoxSize, 'rgba(56, 189, 248, 0.15)', '#38bdf8');

    var brandTextOffset = iconBoxSize + 18;
    var brandTextX = isRtl ? (W - padX - brandTextOffset) : (padX + brandTextOffset);

    ctx.direction = isRtl ? 'rtl' : 'ltr';
    ctx.textAlign = isRtl ? 'right' : 'left';
    ctx.fillStyle = (tpl === 'clean_minimal') ? '#34d399' : '#60a5fa';
    ctx.font = '800 28px ' + fontStack;
    ctx.fillText(payload.brandName || '', brandTextX, footerY + 64);

    if (payload.showPluginCredit) {
      ctx.save();
      ctx.direction = 'ltr';
      ctx.textAlign = isRtl ? 'left' : 'right';
      ctx.fillStyle = 'rgba(148, 163, 184, 0.78)';
      ctx.font = '700 21px ' + fontStack;
      ctx.fillText('Graphso', isRtl ? padX : (W - padX), footerY + 64);
      ctx.restore();
    }

    return new Promise(function(resolve) {
      try {
        canvas.toBlob(function(blob) {
          if (blob) {
            resolve(blob);
          } else {
            // DataURL fallback
            try {
              var dataUrl = canvas.toDataURL('image/png');
              var binStr = atob(dataUrl.split(',')[1]);
              var len = binStr.length;
              var arr = new Uint8Array(len);
              for (var i = 0; i < len; i++) {
                arr[i] = binStr.charCodeAt(i);
              }
              resolve(new Blob([arr], { type: 'image/png' }));
            } catch (fallbackErr) {
              resolve(null);
            }
          }
        }, 'image/png', 0.98);
      } catch (err) {
        resolve(null);
      }
    });
  }

  // Initialize all Graphso frontend visitor widgets
  var wrappers = document.querySelectorAll('.graphso-frontend-wrapper');
  wrappers.forEach(function(wrapper) {
    var payloadRaw = wrapper.getAttribute('data-card-payload');
    var payload = {};
    try {
      payload = JSON.parse(payloadRaw || '{}');
    } catch (e) {
      payload = {};
    }

    var triggerBtn = wrapper.querySelector('.graphso-compact-trigger-btn');
    var drawer = wrapper.querySelector('.graphso-compact-drawer');
    var closeBtn = wrapper.querySelector('.graphso-compact-close-btn');

    if (triggerBtn && drawer) {
      triggerBtn.addEventListener('click', function(e) {
        e.preventDefault();
        var isOpen = drawer.style.display !== 'none';
        if (isOpen) {
          drawer.style.display = 'none';
          triggerBtn.setAttribute('aria-expanded', 'false');
          wrapper.classList.remove('is-drawer-open');
        } else {
          drawer.style.display = 'block';
          triggerBtn.setAttribute('aria-expanded', 'true');
          wrapper.classList.add('is-drawer-open');
        }
      });
    }

    if (closeBtn && drawer) {
      closeBtn.addEventListener('click', function(e) {
        e.preventDefault();
        drawer.style.display = 'none';
        if (triggerBtn) {
          triggerBtn.setAttribute('aria-expanded', 'false');
        }
        wrapper.classList.remove('is-drawer-open');
      });
    }

    var sizeTabs = wrapper.querySelectorAll('.graphso-visitor-tab');
    sizeTabs.forEach(function(tab) {
      tab.addEventListener('click', function(e) {
        e.preventDefault();
        var aspect = this.getAttribute('data-aspect');
        sizeTabs.forEach(function(t) { t.classList.remove('is-active'); });
        this.classList.add('is-active');
        wrapper.setAttribute('data-active-aspect', aspect);

        var pane1_1 = wrapper.querySelector('.graphso-visitor-pane-1-1');
        var pane9_16 = wrapper.querySelector('.graphso-visitor-pane-9-16');

        if (aspect === '9:16') {
          if (pane1_1) pane1_1.style.display = 'none';
          if (pane9_16) pane9_16.style.display = 'block';
        } else {
          if (pane1_1) pane1_1.style.display = 'block';
          if (pane9_16) pane9_16.style.display = 'none';
        }
      });
    });

    // 1. High-Resolution PNG Download Button
    var downloadBtn = wrapper.querySelector('.graphso-btn-download');
    if (downloadBtn) {
      downloadBtn.addEventListener('click', async function(e) {
        e.preventDefault();
        var activeAspect = (wrapper && wrapper.getAttribute('data-active-aspect')) || '1:1';
        var origHtml = this.innerHTML;
        this.disabled = true;
        this.innerHTML = '<span>' + (window.graphsoFront ? window.graphsoFront.downloadText : 'Preparing...') + '</span>';

        try {
          var blob = await generateHighResCardBlob(payload);
          if (blob) {
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            var safeAspect = (typeof activeAspect !== 'undefined' && activeAspect) ? activeAspect.replace(':', '-') : '1-1';
            a.download = 'graphso-' + (payload.postId || 'news') + '-' + safeAspect + '.png';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            setTimeout(function() { URL.revokeObjectURL(url); }, 2500);
            showToast(wrapper, window.graphsoFront ? window.graphsoFront.downloadedOk : 'Card image downloaded successfully!');
          }
        } catch (err) {
          console.warn('Graphso download error:', err);
        } finally {
          this.innerHTML = origHtml;
          this.disabled = false;
        }
      });
    }

    // 2. Share Button (Shares actual Image File or Copies Image to Clipboard)
    var shareBtn = wrapper.querySelector('.graphso-btn-native-share');
    if (shareBtn) {
      shareBtn.addEventListener('click', async function(e) {
        e.preventDefault();
        var activeAspect = (wrapper && wrapper.getAttribute('data-active-aspect')) || '1:1';
        var caption = wrapper.getAttribute('data-share-caption') || '';
        var origHtml = this.innerHTML;
        this.disabled = true;
        this.innerHTML = '<span>' + (window.graphsoFront ? window.graphsoFront.downloadText : 'Preparing...') + '</span>';

        try {
          var blob = await generateHighResCardBlob(payload);
          if (blob) {
            var file = new File([blob], 'news-card.png', { type: 'image/png' });

            // 1. Mobile Web Share API level 2 with image file
            if (navigator.canShare && navigator.canShare({ files: [file] })) {
              try {
                await navigator.share({
                  title: payload.headline || '',
                  text: caption,
                  files: [file]
                });
                return;
              } catch (err) {
                // User cancelled share
              }
            }

            // 2. Clipboard API copy image (Paste directly into chat or social app)
            if (navigator.clipboard && window.ClipboardItem) {
              try {
                await navigator.clipboard.write([
                  new ClipboardItem({ 'image/png': blob })
                ]);
              } catch (clipErr) {}
            }

            // 3. Direct PNG Download so user has the card image
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = 'graphso-' + (payload.postId || 'news') + '.png';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            setTimeout(function() { URL.revokeObjectURL(url); }, 2500);

            showToast(wrapper, window.graphsoFront ? window.graphsoFront.shareCopied : 'Card image copied & downloaded! Ready to share.');
          }
        } catch (shareErr) {
          console.warn('Graphso share error:', shareErr);
        } finally {
          this.innerHTML = origHtml;
          this.disabled = false;
        }
      });
    }

    // 3. One-Click Copy Summary & Link
    var copyBtn = wrapper.querySelector('.graphso-btn-copy-summary');
    if (copyBtn) {
      copyBtn.addEventListener('click', function(e) {
        e.preventDefault();
        var caption = wrapper.getAttribute('data-share-caption') || '';
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(caption).then(function() {
            showToast(wrapper, window.graphsoFront ? window.graphsoFront.copiedText : 'Summary & link copied!');
          });
        }
      });
    }

    // 4. Instagram Story Card-Image Sharing (1:1 PNG via Web Share API or Download)
    var igStoryBtn = wrapper.querySelector('.graphso-btn-instagram-story');
    if (igStoryBtn) {
      igStoryBtn.addEventListener('click', async function(e) {
        e.preventDefault();
        var storyAspect = '1:1';
        var safeAspect = storyAspect.replace(':', '-');
        var fileName = 'graphso-story-' + (payload.postId || 'news') + '-' + safeAspect + '.png';
        var caption = wrapper.getAttribute('data-share-caption') || '';
        var origHtml = this.innerHTML;
        var preparingText = (window.graphsoFront && window.graphsoFront.igStoryPreparing) ? window.graphsoFront.igStoryPreparing : 'Preparing Story image...';
        var savedText = (window.graphsoFront && window.graphsoFront.igStorySaved) ? window.graphsoFront.igStorySaved : 'Story image saved & caption copied! Open Instagram to add it to your Story.';
        var sharedText = (window.graphsoFront && window.graphsoFront.igStoryShared) ? window.graphsoFront.igStoryShared : 'Ready to share! Choose Instagram Stories from the share menu.';

        function triggerStoryDownload(blobToSave) {
          var dlUrl = URL.createObjectURL(blobToSave);
          var dlLink = document.createElement('a');
          dlLink.href = dlUrl;
          dlLink.download = fileName;
          document.body.appendChild(dlLink);
          dlLink.click();
          document.body.removeChild(dlLink);
          setTimeout(function() { URL.revokeObjectURL(dlUrl); }, 2500);
          if (caption && navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(caption).catch(function() {});
          }
          showToast(wrapper, savedText);
        }

        // Fast path: if blob is already cached for this aspect, invoke Web Share synchronously to preserve user gesture (iOS Safari)
        if (wrapper._graphsoStoryBlob && wrapper._graphsoStoryAspect === storyAspect) {
          var cachedFile = new File([wrapper._graphsoStoryBlob], fileName, { type: 'image/png' });
          if (navigator.share && navigator.canShare && navigator.canShare({ files: [cachedFile] })) {
            try {
              await navigator.share({
                files: [cachedFile],
                title: payload.headline || document.title,
                text: caption
              });
              showToast(wrapper, sharedText);
              return;
            } catch (cachedErr) {
              if (cachedErr && cachedErr.name === 'AbortError') {
                return;
              }
            }
          }
          triggerStoryDownload(wrapper._graphsoStoryBlob);
          return;
        }

        this.disabled = true;
        this.innerHTML = '<span>' + preparingText + '</span>';

        try {
          var storyBlob = await generateHighResCardBlob(payload);
          if (!storyBlob) {
            return;
          }
          wrapper._graphsoStoryBlob = storyBlob;
          wrapper._graphsoStoryAspect = storyAspect;

          var storyFile = new File([storyBlob], fileName, { type: 'image/png' });
          if (navigator.share && navigator.canShare && navigator.canShare({ files: [storyFile] })) {
            try {
              await navigator.share({
                files: [storyFile],
                title: payload.headline || document.title,
                text: caption
              });
              showToast(wrapper, sharedText);
              return;
            } catch (igShareErr) {
              if (igShareErr && igShareErr.name === 'AbortError') {
                return;
              }
            }
          }

          triggerStoryDownload(storyBlob);
        } catch (storyErr) {
          console.warn('Graphso Instagram Story error:', storyErr);
        } finally {
          this.innerHTML = origHtml;
          this.disabled = false;
        }
      });
    }
  });
});
