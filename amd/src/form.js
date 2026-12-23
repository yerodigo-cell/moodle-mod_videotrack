// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Activity settings form helper for accent colour sync and automatic video duration detection.
 *
 * @module     mod_videotrack/form
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/str', 'core/ajax', 'core/config'], function(str, ajax, cfg) {
    var ytQueue = [];
    var ytLoading = false;

    /**
     * Formats a positive duration in seconds as HH:MM:SS.
     *
     * @param {Number} totalSeconds Duration in whole seconds.
     * @return {String} Formatted HH:MM:SS string.
     */
    var formatDurationHms = function(totalSeconds) {
        var sec = Math.max(0, Math.floor(Number(totalSeconds) || 0));
        var h = Math.floor(sec / 3600);
        var m = Math.floor((sec % 3600) / 60);
        var s = sec % 60;
        var pad = function(n) {
            return n < 10 ? '0' + String(n) : String(n);
        };
        return pad(h) + ':' + pad(m) + ':' + pad(s);
    };

    /**
     * Extracts a valid 11-character YouTube video ID from a URL, or empty string if not YouTube.
     *
     * @param {String} rawUrl Candidate URL.
     * @return {String} 11-character YouTube video ID or empty string.
     */
    var extractYouTubeId = function(rawUrl) {
        var candidate = String(rawUrl || '').trim();
        if (candidate === '') {
            return '';
        }
        if (!/^[a-zA-Z][a-zA-Z0-9+.-]*:/.test(candidate)) {
            candidate = 'https://' + candidate;
        }
        var parsed;
        try {
            parsed = new URL(candidate);
        } catch (e) {
            return '';
        }
        if (['http:', 'https:'].indexOf(parsed.protocol.toLowerCase()) === -1) {
            return '';
        }
        var host = parsed.hostname.toLowerCase();
        var idPattern = /^[A-Za-z0-9_-]{11}$/;
        if (['youtu.be', 'www.youtu.be'].indexOf(host) !== -1) {
            var shortSeg = parsed.pathname.replace(/^\/+/, '').split('/')[0] || '';
            return idPattern.test(shortSeg) ? shortSeg : '';
        }
        var ytHosts = [
            'youtube.com',
            'www.youtube.com',
            'm.youtube.com',
            'youtube-nocookie.com',
            'www.youtube-nocookie.com'
        ];
        if (ytHosts.indexOf(host) === -1) {
            return '';
        }
        var vParam = parsed.searchParams.get('v') || '';
        if (idPattern.test(vParam)) {
            return vParam;
        }
        var pathPrefixes = ['embed', 'shorts', 'v', 'live'];
        var segments = parsed.pathname.replace(/^\/+|\/+$/g, '').split('/');
        for (var i = 0; i < segments.length - 1; i++) {
            if (pathPrefixes.indexOf(segments[i].toLowerCase()) !== -1) {
                var nextSeg = segments[i + 1] || '';
                return idPattern.test(nextSeg) ? nextSeg : '';
            }
        }
        return '';
    };

    /**
     * Checks whether a URL points to a Google Drive wrapper page whose media duration cannot be probed automatically.
     *
     * @param {String} rawUrl Candidate URL.
     * @return {Boolean} True if Google Drive share/preview page.
     */
    var isManualOnlyWrapperUrl = function(rawUrl) {
        try {
            var host = (new URL(rawUrl)).hostname.toLowerCase();
            return host === 'drive.google.com';
        } catch (e) {
            return false;
        }
    };

    /**
     * Checks whether a URL points strictly to an HTTPS HeyGen video/share/embed page.
     *
     * @param {String} rawUrl Candidate URL.
     * @return {Boolean} True if https://app.heygen.com URL.
     */
    var isHeyGenShareUrl = function(rawUrl) {
        try {
            var parsed = new URL(rawUrl);
            return parsed.protocol.toLowerCase() === 'https:' && parsed.hostname.toLowerCase() === 'app.heygen.com';
        } catch (e) {
            return false;
        }
    };

    /**
     * Lazily loads the YouTube IFrame API only when a YouTube URL is entered.
     *
     * @param {Function} callback Invoked with true when YT.Player is ready, or false on timeout/error.
     */
    var ensureYouTubeApi = function(callback) {
        if (window.YT && typeof window.YT.Player === 'function') {
            callback(true);
            return;
        }
        ytQueue.push(callback);
        if (ytLoading) {
            return;
        }
        ytLoading = true;

        var flushQueue = function(ok) {
            var pending = ytQueue.slice();
            ytQueue = [];
            ytLoading = false;
            for (var i = 0; i < pending.length; i++) {
                pending[i](ok);
            }
        };

        var timeoutId = setTimeout(function() {
            flushQueue(Boolean(window.YT && typeof window.YT.Player === 'function'));
        }, 6000);

        var prevReady = window.onYouTubeIframeAPIReady;
        window.onYouTubeIframeAPIReady = function() {
            clearTimeout(timeoutId);
            if (typeof prevReady === 'function') {
                prevReady();
            }
            flushQueue(true);
        };

        var script = document.createElement('script');
        script.src = 'https://www.youtube.com/iframe_api';
        script.onerror = function() {
            clearTimeout(timeoutId);
            flushQueue(false);
        };
        document.head.appendChild(script);
    };

    /**
     * Probes the duration of a YouTube video ID via an offscreen YT.Player instance.
     *
     * @param {String} ytId 11-character YouTube video ID.
     * @param {Function} done Invoked with detected integer seconds (> 0) or 0 on failure.
     */
    var probeYouTubeDuration = function(ytId, done) {
        ensureYouTubeApi(function(ready) {
            if (!ready || !window.YT || typeof window.YT.Player !== 'function') {
                done(0);
                return;
            }
            var finished = false;
            var holder = document.createElement('div');
            holder.className = 'vt-duration-probe-holder';
            var target = document.createElement('div');
            holder.appendChild(target);
            document.body.appendChild(holder);

            var player = null;
            var pollTimer = null;
            var finish = function(sec) {
                if (finished) {
                    return;
                }
                finished = true;
                if (pollTimer) {
                    clearInterval(pollTimer);
                }
                try {
                    if (player && typeof player.pauseVideo === 'function') {
                        player.pauseVideo();
                    }
                    if (player && typeof player.destroy === 'function') {
                        player.destroy();
                    }
                } catch (e) {
                    // Ignore player teardown errors.
                }
                if (holder.parentNode) {
                    holder.parentNode.removeChild(holder);
                }
                done(sec);
            };

            var timeoutId = setTimeout(function() {
                finish(0);
            }, 4500);

            var checks = 0;
            var checkDur = function(targetPlayer) {
                var activePlayer = targetPlayer || player;
                var raw = (activePlayer && typeof activePlayer.getDuration === 'function')
                    ? Number(activePlayer.getDuration())
                    : 0;
                if (isFinite(raw) && raw > 0) {
                    clearTimeout(timeoutId);
                    finish(Math.max(1, Math.floor(raw)));
                    return true;
                }
                return false;
            };

            try {
                player = new window.YT.Player(target, {
                    width: '200',
                    height: '200',
                    videoId: ytId,
                    playerVars: {
                        autoplay: 0,
                        controls: 0,
                        mute: 1,
                        playsinline: 1,
                        rel: 0
                    },
                    events: {
                        onReady: function(ev) {
                            var readyPlayer = (ev && ev.target) ? ev.target : player;
                            if (checkDur(readyPlayer)) {
                                return;
                            }
                            // YouTube Shorts omit videoDurationSeconds from embedPreview until muted playback starts.
                            try {
                                if (readyPlayer && typeof readyPlayer.mute === 'function') {
                                    readyPlayer.mute();
                                }
                                if (readyPlayer && typeof readyPlayer.playVideo === 'function') {
                                    readyPlayer.playVideo();
                                }
                            } catch (e) {
                                // Fall through to polling / server metadata fallback.
                            }
                            pollTimer = setInterval(function() {
                                checks++;
                                if (checkDur(readyPlayer)) {
                                    return;
                                }
                                if (checks >= 28) {
                                    clearTimeout(timeoutId);
                                    finish(0);
                                }
                            }, 120);
                        },
                        onStateChange: function(ev) {
                            checkDur(ev && ev.target);
                        },
                        onError: function() {
                            clearTimeout(timeoutId);
                            finish(0);
                        }
                    }
                });
            } catch (e) {
                clearTimeout(timeoutId);
                finish(0);
            }
        });
    };

    /**
     * Probes the duration of a direct HTML5 video URL or Moodle draft file URL.
     *
     * @param {String} mediaUrl Direct video URL.
     * @param {Function} done Invoked with detected integer seconds (> 0) or 0 on failure.
     */
    var probeHtml5Duration = function(mediaUrl, done) {
        var finished = false;
        var vid = document.createElement('video');
        vid.preload = 'metadata';
        vid.muted = true;
        vid.playsInline = true;

        var finish = function(sec) {
            if (finished) {
                return;
            }
            finished = true;
            try {
                vid.removeAttribute('src');
                vid.load();
            } catch (e) {
                // Ignore media cleanup errors.
            }
            done(sec);
        };

        var timeoutId = setTimeout(function() {
            finish(0);
        }, 6500);

        vid.addEventListener('loadedmetadata', function() {
            clearTimeout(timeoutId);
            var raw = Number(vid.duration);
            if (isFinite(raw) && raw > 0) {
                finish(Math.max(1, Math.floor(raw)));
            } else {
                finish(0);
            }
        });

        vid.addEventListener('error', function() {
            clearTimeout(timeoutId);
            finish(0);
        });

        vid.src = mediaUrl;
    };

    /**
     * Resolves HeyGen video duration via Moodle's authenticated metadata service, falling back to HTML5 MP4 probing
     * when the HeyGen page omits structured duration metadata.
     *
     * @param {String} heygenUrl Allowlisted https://app.heygen.com URL.
     * @param {Number} contextId Course or module context ID.
     * @param {Function} done Invoked with detected integer seconds (> 0) or 0 on failure.
     */
    var probeHeyGenDuration = function(heygenUrl, contextId, done) {
        var ctxId = Number(contextId) || 0;
        if (ctxId <= 0 || !ajax || typeof ajax.call !== 'function') {
            done(0);
            return;
        }

        var finished = false;
        var finish = function(sec) {
            if (finished) {
                return;
            }
            finished = true;
            done(sec);
        };

        var timeoutId = setTimeout(function() {
            finish(0);
        }, 8000);

        try {
            var requests = ajax.call([{
                methodname: 'mod_videotrack_resolve_heygen_metadata',
                args: {
                    contextid: ctxId,
                    url: heygenUrl
                }
            }]);
            requests[0].done(function(res) {
                clearTimeout(timeoutId);
                var dur = res && isFinite(Number(res.duration)) ? Math.floor(Number(res.duration)) : 0;
                if (dur > 0) {
                    finish(dur);
                    return;
                }
                var mp4Url = res && typeof res.mp4url === 'string' ? res.mp4url.trim() : '';
                if (mp4Url !== '' && /^https:\/\//i.test(mp4Url)) {
                    probeHtml5Duration(mp4Url, finish);
                    return;
                }
                finish(0);
            }).fail(function() {
                clearTimeout(timeoutId);
                finish(0);
            });
        } catch (e) {
            clearTimeout(timeoutId);
            finish(0);
        }
    };

    /**
     * Synchronizes the native HTML5 colour input with the hidden accentcolor form field.
     */
    var initColorPicker = function() {
        var picker = document.getElementById('id_accentcolor_picker');
        if (!picker) {
            return;
        }
        var sync = function() {
            picker.title = picker.value;
            var scope = picker.form || document;
            var hidden = scope.querySelector('input[name="accentcolor"]');
            if (hidden) {
                hidden.value = picker.value;
            }
        };
        picker.addEventListener('input', sync);
        picker.addEventListener('change', sync);
    };

    /**
     * Binds automatic video duration detection to the URL field and local video filemanager.
     *
     * @param {Number} [contextId] Course or module context ID for server-assisted HeyGen metadata resolution.
     */
    var initDurationDetector = function(contextId) {
        var resolvedContextId = Number(contextId) || Number(cfg && cfg.contextid) || 0;
        var urlInput = document.getElementById('id_videourl');
        var hInput = document.getElementById('id_manualtime_h');
        var mInput = document.getElementById('id_manualtime_m');
        var sInput = document.getElementById('id_manualtime_s');
        var gdriveCheck = document.getElementById('id_isgdrive');
        var statusEl = document.getElementById('vt-duration-status');
        var fileItem = document.getElementById('fitem_id_video');

        if (!hInput || !mInput || !sInput) {
            return;
        }

        var strings = {
            detecting: '',
            detectedTpl: '',
            manualHint: ''
        };
        str.get_strings([
            {key: 'duration_detecting', component: 'mod_videotrack'},
            {key: 'duration_detected', component: 'mod_videotrack', param: '{TIME}'},
            {key: 'duration_manual_hint', component: 'mod_videotrack'}
        ]).done(function(res) {
            strings.detecting = res[0] || '';
            strings.detectedTpl = res[1] || '';
            strings.manualHint = res[2] || '';
        }).fail(function() {
            // Keep empty fallback strings if language AJAX fails.
        });

        var probeToken = 0;
        var probeInFlight = false;
        var probeWaiters = [];
        var userEditedCurrentSource = false;
        var lastDraftHref = '';
        var debounceTimer = null;

        var getCurrentSeconds = function() {
            var h = Math.max(0, parseInt(hInput.value, 10) || 0);
            var m = Math.max(0, parseInt(mInput.value, 10) || 0);
            var s = Math.max(0, parseInt(sInput.value, 10) || 0);
            return (h * 3600) + (m * 60) + s;
        };

        var applyDetectedSeconds = function(totalSec) {
            var sec = Math.max(1, Math.floor(totalSec));
            hInput.value = String(Math.floor(sec / 3600));
            mInput.value = String(Math.floor((sec % 3600) / 60));
            sInput.value = String(sec % 60);
        };

        var setStatus = function(state, message) {
            if (!statusEl) {
                return;
            }
            statusEl.dataset.state = state || '';
            statusEl.textContent = message || '';
        };

        var notifyWaiters = function() {
            probeInFlight = false;
            var list = probeWaiters.slice();
            probeWaiters = [];
            for (var i = 0; i < list.length; i++) {
                list[i]();
            }
        };

        var findDraftVideoHref = function() {
            if (!fileItem) {
                return '';
            }
            var links = fileItem.querySelectorAll('a[href*="draftfile.php"]');
            for (var i = 0; i < links.length; i++) {
                var href = links[i].href || '';
                if (href && href.indexOf('#') !== 0) {
                    return href;
                }
            }
            return '';
        };

        var runProbeForCurrentSource = function(allowOverwrite) {
            var rawUrl = urlInput ? urlInput.value.trim() : '';
            var draftHref = rawUrl === '' ? findDraftVideoHref() : '';
            var token = ++probeToken;

            if (!allowOverwrite && getCurrentSeconds() > 0) {
                notifyWaiters();
                return;
            }

            if (rawUrl === '' && draftHref === '') {
                setStatus('', '');
                notifyWaiters();
                return;
            }

            if ((gdriveCheck && gdriveCheck.checked) || (rawUrl !== '' && isManualOnlyWrapperUrl(rawUrl))) {
                if (getCurrentSeconds() === 0) {
                    setStatus('manual', strings.manualHint);
                } else {
                    setStatus('', '');
                }
                notifyWaiters();
                return;
            }

            probeInFlight = true;
            setStatus('detecting', strings.detecting);

            var handleResult = function(detectedSec) {
                if (token !== probeToken) {
                    return;
                }
                if (detectedSec > 0 && !userEditedCurrentSource) {
                    applyDetectedSeconds(detectedSec);
                    var formatted = formatDurationHms(detectedSec);
                    var msg = strings.detectedTpl
                        ? strings.detectedTpl.replace('{TIME}', formatted)
                        : formatted;
                    setStatus('detected', msg);
                } else if (getCurrentSeconds() === 0) {
                    setStatus('manual', strings.manualHint);
                } else {
                    setStatus('', '');
                }
                notifyWaiters();
            };

            if (rawUrl !== '') {
                var ytId = extractYouTubeId(rawUrl);
                if (ytId !== '') {
                    probeYouTubeDuration(ytId, function(ytSec) {
                        if (ytSec > 0 || token !== probeToken) {
                            handleResult(ytSec);
                            return;
                        }
                        var normalizedYtUrl = /^https?:\/\//i.test(rawUrl) ? rawUrl : ('https://' + rawUrl);
                        probeHeyGenDuration(normalizedYtUrl, resolvedContextId, handleResult);
                    });
                } else if (isHeyGenShareUrl(rawUrl)) {
                    probeHeyGenDuration(rawUrl, resolvedContextId, handleResult);
                } else if (/^https?:\/\//i.test(rawUrl)) {
                    probeHtml5Duration(rawUrl, handleResult);
                } else {
                    handleResult(0);
                }
            } else {
                probeHtml5Duration(draftHref, handleResult);
            }
        };

        var onManualFieldInput = function() {
            userEditedCurrentSource = true;
            if (getCurrentSeconds() > 0) {
                setStatus('', '');
            }
        };
        hInput.addEventListener('input', onManualFieldInput);
        mInput.addEventListener('input', onManualFieldInput);
        sInput.addEventListener('input', onManualFieldInput);

        if (urlInput) {
            var scheduleUrlProbe = function() {
                userEditedCurrentSource = false;
                if (debounceTimer) {
                    clearTimeout(debounceTimer);
                }
                debounceTimer = setTimeout(function() {
                    runProbeForCurrentSource(true);
                }, 350);
            };
            urlInput.addEventListener('input', scheduleUrlProbe);
            urlInput.addEventListener('change', scheduleUrlProbe);
        }

        if (gdriveCheck) {
            gdriveCheck.addEventListener('change', function() {
                if (gdriveCheck.checked && getCurrentSeconds() === 0) {
                    setStatus('manual', strings.manualHint);
                } else if (!gdriveCheck.checked && getCurrentSeconds() === 0) {
                    userEditedCurrentSource = false;
                    runProbeForCurrentSource(true);
                }
            });
        }

        if (fileItem && window.MutationObserver) {
            lastDraftHref = findDraftVideoHref();
            var observer = new MutationObserver(function() {
                var nextHref = findDraftVideoHref();
                if (nextHref !== lastDraftHref) {
                    lastDraftHref = nextHref;
                    if (!urlInput || urlInput.value.trim() === '') {
                        userEditedCurrentSource = false;
                        runProbeForCurrentSource(true);
                    }
                }
            });
            observer.observe(fileItem, {childList: true, subtree: true});
        }

        // Hold form submission briefly (up to 2.5s) if a duration probe is still running while duration is 0.
        var formEl = hInput.form;
        if (formEl) {
            formEl.addEventListener('click', function(ev) {
                var btn = ev.target && typeof ev.target.closest === 'function'
                    ? ev.target.closest('#id_submitbutton, #id_submitbutton2')
                    : null;
                if (!btn || btn.dataset.vtBypassWait === '1' || !probeInFlight || getCurrentSeconds() > 0) {
                    return;
                }
                ev.preventDefault();
                var resumed = false;
                var resumeSubmit = function() {
                    if (resumed) {
                        return;
                    }
                    resumed = true;
                    btn.dataset.vtBypassWait = '1';
                    btn.click();
                };
                probeWaiters.push(resumeSubmit);
                setTimeout(resumeSubmit, 2500);
            });
        }

        // On initial form load, auto-detect only when no duration is stored yet.
        if (getCurrentSeconds() === 0) {
            runProbeForCurrentSource(false);
        }
    };

    return {
        /**
         * Initializes VideoTrack activity form enhancements.
         *
         * @param {Number} [contextId] Course or module context ID.
         */
        init: function(contextId) {
            initColorPicker();
            initDurationDetector(contextId);
        }
    };
});
