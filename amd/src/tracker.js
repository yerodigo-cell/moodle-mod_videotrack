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
 * AMD module to track video progress with short-lived chained segment tokens.
 *
 * @module     mod_videotrack/tracker
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
/* global YT */
define(['jquery', 'core/ajax', 'core/notification'], function($, ajax, notification) {
    /**
     * Converts a numeric input to a number, falling back when NaN or zero.
     *
     * @param {*} val Raw input value.
     * @param {Number} fallback Fallback numeric value.
     * @return {Number} Normalized numeric value.
     */
    var toNum = function(val, fallback) {
        return Number(val) || fallback;
    };

    return {
        init: function(
            cmid,
            targetPercent,
            isYouTube,
            videoId,
            currentPercent,
            highestTime,
            isManualTrack,
            manualTime,
            focusMode,
            sessionKey,
            segmentLength,
            isExternalMedia
        ) {
            targetPercent = toNum(targetPercent, 0);
            var highestPercent = toNum(currentPercent, 0);
            var lastSavedPercent = highestPercent;
            var lastSavedTime = toNum(highestTime, 0);
            window.videotrackLastSavedPercent = lastSavedPercent;
            window.videotrackHighestPercent = Math.floor(highestPercent);
            var completed = targetPercent > 0 && highestPercent >= targetPercent;
            var maxAllowedTime = lastSavedTime;
            var isForcing = false;
            var pendingResumePercent = highestPercent;
            var pendingResumeSeconds = lastSavedTime;
            var isWindowFocused = true;
            var isFreeNavigation = (targetPercent <= 0);
            var activeSessionKey = String(sessionKey || '');
            var activeSegmentLen = Math.max(2, toNum(segmentLength, 5));
            var externalMediaGated = !!isExternalMedia && !window.vtExternalMediaAccepted;
            var autoPlayYtOnReady = false;

            var syncDisplayedHighest = function(floorPct) {
                window.videotrackHighestPercent = floorPct;
                $('#vt-seek-slider').attr('data-highest-percent', floorPct);
                $('#vt-progress-bar').css('width', floorPct + '%');
                $('#vt-progress-text').text(floorPct + '%');
                if (typeof window.videotrackSyncProgressBar === 'function') {
                    window.videotrackSyncProgressBar();
                }
            };

            var markOverlayCompleted = function() {
                $('#vt-target-marker').fadeOut(250);
                var $overlay = $('#vt-progress-overlay');
                if (!$overlay.length || $overlay.hasClass('vt-is-completed')) {
                    return;
                }
                $overlay.addClass('vt-is-completed');
                var doneMsg = $overlay.attr('data-success-msg');
                if (doneMsg) {
                    $('#vt-progress-overlay-desc').text(doneMsg);
                }
            };

            if (completed && !isFreeNavigation) {
                markOverlayCompleted();
            }
            if (typeof window.videotrackSyncProgressBar === 'function') {
                window.videotrackSyncProgressBar();
            }

            // Ephemeral per-segment playback token state (GHSA-737q-wff7-99cp / VTRK-SEC-001).
            var activePlaybackToken = '';
            var currentGrantPosition = lastSavedTime;
            var tokenExpiresAtMs = 0;
            var nextTokenAfterMs = 0;
            var isRequestingToken = false;
            var pendingTokenPromise = null;

            window.videotrackAllowResumeTo = function(targetSeconds, fallbackPercent) {
                var sec = Number(targetSeconds) || 0;
                var pct = Number(fallbackPercent) || 0;
                if (sec > maxAllowedTime) {
                    maxAllowedTime = sec;
                }
                pendingResumeSeconds = sec;
                pendingResumePercent = pct;
            };

            window.videotrackGetMaxAllowedPercent = function(duration) {
                if (isFreeNavigation) {
                    return 100;
                }
                var dur = Number(duration) || 0;
                var byTime = (dur > 0) ? ((maxAllowedTime / dur) * 100) : 0;
                return Math.min(100, Math.max(0, highestPercent, byTime));
            };

            // Detect if current player contains a Google Drive preview iframe (active or deferred).
            var gdriveSelector = '.vt-player-wrapper iframe#vt-gdrive-iframe, ' +
                '.vt-player-wrapper iframe[src*="drive.google.com"], ' +
                '.vt-player-wrapper iframe[data-external-src*="drive.google.com"]';
            var gdriveIframe = document.querySelector(gdriveSelector);
            var isGDriveIframe = !!gdriveIframe;

            var hasValidToken = function() {
                return activePlaybackToken !== '' && Date.now() < (tokenExpiresAtMs - 2500);
            };

            var requestSegmentToken = function(currentSec) {
                var dfd = $.Deferred();
                if (isFreeNavigation || activeSessionKey === '') {
                    dfd.resolve(true);
                    return dfd.promise();
                }
                if (isRequestingToken && pendingTokenPromise) {
                    return pendingTokenPromise;
                }

                isRequestingToken = true;
                pendingTokenPromise = dfd.promise();
                var prevTok = hasValidToken() ? activePlaybackToken : '';

                ajax.call([{
                    methodname: 'mod_videotrack_issue_playback_token',
                    args: {
                        cmid: cmid,
                        sessionkey: activeSessionKey,
                        prevtoken: prevTok,
                        currenttime: Math.max(0, Math.floor(Number(currentSec) || 0))
                    }
                }])[0].done(function(res) {
                    isRequestingToken = false;
                    pendingTokenPromise = null;
                    if (res && res.success && res.playbacktoken) {
                        activePlaybackToken = String(res.playbacktoken);
                        currentGrantPosition = Math.max(currentGrantPosition, Number(res.grantposition) || 0);
                        if (res.segmentlength) {
                            activeSegmentLen = Math.max(2, Number(res.segmentlength) || activeSegmentLen);
                        }
                        var minWaitSec = Math.max(1, Number(res.nextafter) || 1);
                        tokenExpiresAtMs = Date.now() + 40000;
                        nextTokenAfterMs = Date.now() + (minWaitSec * 1000) + 250;
                        dfd.resolve(true);
                        return;
                    }
                    dfd.resolve(false);
                }).fail(function() {
                    isRequestingToken = false;
                    pendingTokenPromise = null;
                    dfd.resolve(false);
                });

                return pendingTokenPromise;
            };

            var tickPlaybackToken = function(currentSec, totalDur) {
                if (isFreeNavigation || activeSessionKey === '') {
                    return;
                }
                var pos = Math.max(0, Number(currentSec) || 0);
                var dur = Math.max(0, Number(totalDur) || 0);
                if (!hasValidToken()) {
                    requestSegmentToken(pos);
                    return;
                }
                if (dur > 0 && currentGrantPosition >= Math.floor(dur)) {
                    return;
                }
                var prefetchLead = Math.min(1.0, Math.max(0.5, activeSegmentLen * 0.12));
                if (pos >= (currentGrantPosition - prefetchLead) && Date.now() >= nextTokenAfterMs) {
                    requestSegmentToken(pos);
                }
            };

            var ensureTokenForSave = function(reqTime, allowShortWait) {
                var dfd = $.Deferred();
                if (isFreeNavigation || activeSessionKey === '') {
                    dfd.resolve(true);
                    return dfd.promise();
                }
                if (hasValidToken() && reqTime <= currentGrantPosition) {
                    dfd.resolve(true);
                    return dfd.promise();
                }

                var waitMs = hasValidToken() ? Math.max(0, nextTokenAfterMs - Date.now()) : 0;
                if (waitMs > 0 && (!allowShortWait || waitMs > 2400)) {
                    dfd.resolve(hasValidToken());
                    return dfd.promise();
                }

                var doFetch = function() {
                    requestSegmentToken(reqTime).always(function(ok) {
                        dfd.resolve(!!ok || hasValidToken());
                    });
                };

                if (waitMs > 0) {
                    setTimeout(doFetch, waitMs);
                } else {
                    doFetch();
                }

                return dfd.promise();
            };

            /**
             * Checks whether the browser is currently in or transitioning into/out of Fullscreen mode.
             *
             * @return {Boolean} True if fullscreen or within the transition grace window.
             */
            var isFullscreenOrTransitioning = function() {
                var now = Date.now();
                if (window.vtFullscreenTransitionUntil && now < window.vtFullscreenTransitionUntil) {
                    return true;
                }
                if (document.fullscreenElement || document.webkitFullscreenElement || document.msFullscreenElement) {
                    return true;
                }
                if (document.querySelector('.vt-player-wrapper.vt-is-fullscreen')) {
                    return true;
                }
                try {
                    if (window.parent && window.parent !== window) {
                        if (window.parent.vtFullscreenTransitionUntil && now < window.parent.vtFullscreenTransitionUntil) {
                            return true;
                        }
                        var pDoc = window.parent.document;
                        if (pDoc && (pDoc.fullscreenElement || pDoc.webkitFullscreenElement || pDoc.msFullscreenElement)) {
                            return true;
                        }
                    }
                } catch (e) {
                    // Ignore cross-origin frame access errors.
                }
                return false;
            };

            var markFsTransition = function() {
                window.vtFullscreenTransitionUntil = Date.now() + 1200;
                try {
                    if (window.parent && window.parent !== window) {
                        window.parent.vtFullscreenTransitionUntil = Date.now() + 1200;
                    }
                } catch (e) {
                    // Ignore cross-origin frame access errors.
                }
            };

            var bindFullscreenListeners = function() {
                document.addEventListener('fullscreenchange', markFsTransition);
                document.addEventListener('webkitfullscreenchange', markFsTransition);
                document.addEventListener('MSFullscreenChange', markFsTransition);
                try {
                    if (window.parent && window.parent !== window && window.parent.document) {
                        window.parent.document.addEventListener('fullscreenchange', markFsTransition);
                        window.parent.document.addEventListener('webkitfullscreenchange', markFsTransition);
                        window.parent.document.addEventListener('MSFullscreenChange', markFsTransition);
                    }
                } catch (e) {
                    // Ignore cross-origin frame access errors.
                }
            };

            bindFullscreenListeners();

            /**
             * Reclaims focus from cross-origin iframes (YouTube/Shorts) back to our window
             * so subsequent window.blur events always fire reliably every time the user switches windows.
             */
            var reclaimWindowFocus = function() {
                setTimeout(function() {
                    if (isFullscreenOrTransitioning()) {
                        return;
                    }
                    try {
                        if (document.activeElement && document.activeElement.tagName === 'IFRAME') {
                            document.activeElement.blur();
                        }
                        window.focus();
                    } catch (e) {
                        // Ignore cross-origin frame access errors.
                    }
                }, 150);
            };

            var setFocusBadgeState = function(isPausedByFocus) {
                var $badge = $('#vt-focus-badge');
                if (!$badge.length) {
                    return;
                }
                var $text = $('#vt-focus-text');
                if (isPausedByFocus) {
                    $badge.addClass('vt-focus-paused');
                    var pausedLabel = $badge.attr('data-paused-text');
                    if (pausedLabel) {
                        $text.text(pausedLabel);
                    }
                } else {
                    $badge.removeClass('vt-focus-paused');
                    var defaultLabel = $badge.attr('data-default-text');
                    if (defaultLabel) {
                        $text.text(defaultLabel);
                    }
                }
            };

            var triggerFocusPause = function() {
                if (!focusMode) {
                    return;
                }
                if (isGDriveIframe) {
                    setFocusBadgeState(true);
                    reclaimWindowFocus();
                    return;
                }
                if (!isYouTube && !isManualTrack) {
                    var v = document.getElementById('videotrack-player');
                    if (v && !v.paused && !v.ended) {
                        v.pause();
                        setFocusBadgeState(true);
                    }
                } else if (isYouTube && window.ytPlayer && typeof window.ytPlayer.getPlayerState === 'function') {
                    var st = window.ytPlayer.getPlayerState();
                    if (st === YT.PlayerState.PLAYING || st === YT.PlayerState.BUFFERING || st === 1 || st === 3) {
                        window.ytPlayer.pauseVideo();
                        setFocusBadgeState(true);
                        reclaimWindowFocus();
                    }
                } else if (isManualTrack) {
                    setFocusBadgeState(true);
                }
            };

            var initFocusListeners = function() {
                var handleVisibilityChange = function() {
                    var topHidden = false;
                    try {
                        if (window.top && window.top.document && window.top.document.hidden) {
                            topHidden = true;
                        }
                    } catch (e) {
                        // Ignore cross-origin frame access errors.
                    }

                    if (document.hidden || topHidden) {
                        isWindowFocused = false;
                        triggerFocusPause();
                    } else {
                        isWindowFocused = true;
                        if (isManualTrack || isGDriveIframe) {
                            setFocusBadgeState(false);
                        }
                    }
                };

                var handleWindowBlur = function() {
                    setTimeout(function() {
                        if (window.vtFullscreenTransitionUntil && Date.now() < window.vtFullscreenTransitionUntil) {
                            return;
                        }
                        if (isFullscreenOrTransitioning() && !document.hidden) {
                            return;
                        }
                        var activeEl = document.activeElement;
                        if (activeEl && activeEl.tagName === 'IFRAME' &&
                            $(activeEl).closest('.vt-player-wrapper').length > 0 &&
                            !document.hidden && document.hasFocus()) {
                            isWindowFocused = true;
                            setFocusBadgeState(false);
                            reclaimWindowFocus();
                            return;
                        }
                        if (!document.hasFocus()) {
                            isWindowFocused = false;
                            triggerFocusPause();
                        }
                    }, 180);
                };

                var handleWindowFocus = function() {
                    isWindowFocused = true;
                    if ((isManualTrack || isGDriveIframe) && !document.hidden) {
                        setFocusBadgeState(false);
                    }
                };

                document.addEventListener('visibilitychange', handleVisibilityChange);
                window.addEventListener('blur', handleWindowBlur);
                window.addEventListener('focus', handleWindowFocus);

                try {
                    if (window.parent && window.parent !== window) {
                        window.parent.addEventListener('blur', handleWindowBlur);
                        window.parent.addEventListener('focus', handleWindowFocus);
                        if (window.parent.document) {
                            window.parent.document.addEventListener('visibilitychange', handleVisibilityChange);
                        }
                    }
                } catch (e) {
                    // Ignore cross-origin frame access errors.
                }
            };

            if (focusMode) {
                initFocusListeners();
                if (isGDriveIframe || isManualTrack) {
                    setInterval(function() {
                        if (isFullscreenOrTransitioning() && !document.hidden) {
                            return;
                        }
                        var hasFocusNow = !document.hidden && document.hasFocus();
                        if (!hasFocusNow) {
                            try {
                                if (window.top && window.top !== window && window.top.document && window.top.document.hasFocus()) {
                                    hasFocusNow = true;
                                }
                            } catch (e) {
                                // Ignore cross-origin frame access errors.
                            }
                        }
                        if (!hasFocusNow && isWindowFocused) {
                            isWindowFocused = false;
                            triggerFocusPause();
                        } else if (hasFocusNow && !isWindowFocused) {
                            isWindowFocused = true;
                            setFocusBadgeState(false);
                        }
                    }, 400);
                }
            }

            var isSaving = false;
            var queuedSave = null;

            var notifyParentProgress = function(pct) {
                try {
                    if (window.parent && window.parent !== window) {
                        window.parent.postMessage({
                            type: 'vt-progress',
                            cmid: cmid,
                            percent: pct
                        }, window.location.origin);
                    }
                } catch (e) {
                    // Ignore cross-origin frame access errors.
                }
            };

            var getLatestPlaybackTime = function() {
                var currentTime = maxAllowedTime;
                if (isManualTrack) {
                    currentTime = maxAllowedTime;
                } else if (isYouTube && window.ytPlayer && typeof window.ytPlayer.getCurrentTime === 'function') {
                    var ytTime = window.ytPlayer.getCurrentTime();
                    if (isFreeNavigation || ytTime > maxAllowedTime) {
                        currentTime = ytTime;
                    }
                } else {
                    var video = document.getElementById('videotrack-player');
                    if (video) {
                        var htmlTime = video.currentTime;
                        if (isFreeNavigation || htmlTime > maxAllowedTime) {
                            currentTime = htmlTime;
                        }
                    }
                }
                return Math.max(0, Math.floor(currentTime));
            };

            var finishQueuedSaves = function(dfd) {
                if (queuedSave) {
                    var next = queuedSave;
                    queuedSave = null;
                    saveProgress(next.percent, next.force, false).always(function() {
                        next.dfd.resolve(lastSavedPercent);
                        dfd.resolve(lastSavedPercent);
                    });
                    return;
                }
                dfd.resolve(lastSavedPercent);
            };

            var dispatchSaveRequest = function(reqPercent, reqTime, forceSave, isRetry, dfd) {
                ajax.call([{
                    methodname: 'mod_videotrack_save_progress',
                    args: {
                        cmid: cmid,
                        percent: reqPercent,
                        currenttime: reqTime,
                        playbacktoken: activePlaybackToken
                    }
                }])[0].done(function(res) {
                    isSaving = false;
                    if (res && res.completed && !isFreeNavigation) {
                        completed = true;
                        $('#vt-success-msg.d-none').removeClass('d-none').hide().fadeIn('slow');
                        markOverlayCompleted();
                    }
                    if (res && res.success) {
                        var storedPct = (typeof res.percent === 'number') ? res.percent : reqPercent;
                        var storedSec = (typeof res.time === 'number') ? res.time : reqTime;
                        if (storedPct > lastSavedPercent) {
                            lastSavedPercent = storedPct;
                        }
                        if (storedPct > highestPercent) {
                            highestPercent = storedPct;
                            syncDisplayedHighest(Math.floor(highestPercent));
                        }
                        if (storedSec > lastSavedTime) {
                            lastSavedTime = storedSec;
                        }
                        window.videotrackLastSavedPercent = lastSavedPercent;
                        notifyParentProgress(storedPct);
                    } else {
                        if (res && typeof res.percent === 'number' && res.percent > lastSavedPercent) {
                            lastSavedPercent = res.percent;
                            if (res.percent > highestPercent) {
                                highestPercent = res.percent;
                                syncDisplayedHighest(Math.floor(highestPercent));
                            }
                            window.videotrackLastSavedPercent = lastSavedPercent;
                            notifyParentProgress(lastSavedPercent);
                        }
                        if (res && typeof res.time === 'number' && res.time > lastSavedTime) {
                            lastSavedTime = res.time;
                        }
                        if (forceSave && !isRetry && (reqPercent > lastSavedPercent || reqTime > lastSavedTime)) {
                            // Retry once after 1.05s if paused/flushed in the same Unix second as a prior auto-save.
                            setTimeout(function() {
                                saveProgress(reqPercent, true, true).always(function() {
                                    dfd.resolve(lastSavedPercent);
                                });
                            }, 1050);
                            return;
                        }
                    }
                    finishQueuedSaves(dfd);
                }).fail(function(ex) {
                    isSaving = false;
                    notification.exception(ex);
                    dfd.resolve(lastSavedPercent);
                });
            };

            var saveProgress = function(percent, forceSave, isRetry) {
                var dfd = $.Deferred();
                var floorPercent = Math.min(100, Math.max(0, Math.floor(percent)));
                var floorTime = getLatestPlaybackTime();

                var reqPercent = Math.max(floorPercent, Math.floor(highestPercent), lastSavedPercent);
                var reqTime = Math.max(floorTime, lastSavedTime);

                if (reqPercent <= lastSavedPercent && reqTime <= lastSavedTime) {
                    dfd.resolve(lastSavedPercent);
                    return dfd.promise();
                }

                if (isSaving) {
                    if (!queuedSave) {
                        queuedSave = {
                            percent: reqPercent,
                            force: !!forceSave,
                            dfd: dfd
                        };
                    } else {
                        queuedSave.percent = Math.max(queuedSave.percent, reqPercent);
                        queuedSave.force = queuedSave.force || !!forceSave;
                        queuedSave.dfd.always(function() {
                            dfd.resolve(lastSavedPercent);
                        });
                    }
                    return dfd.promise();
                }

                isSaving = true;
                ensureTokenForSave(reqTime, !!forceSave).always(function() {
                    var boundedTime = (!isFreeNavigation && currentGrantPosition > 0)
                        ? Math.min(reqTime, currentGrantPosition)
                        : reqTime;
                    var boundedPercent = (boundedTime < reqTime && manualTime > 0)
                        ? Math.min(reqPercent, Math.floor((boundedTime / manualTime) * 100))
                        : reqPercent;
                    if (
                        !isFreeNavigation &&
                        (!hasValidToken() || (boundedTime <= lastSavedTime && boundedPercent <= lastSavedPercent))
                    ) {
                        isSaving = false;
                        finishQueuedSaves(dfd);
                        return;
                    }
                    dispatchSaveRequest(boundedPercent, boundedTime, forceSave, isRetry, dfd);
                });

                return dfd.promise();
            };

            window.videotrackFlushProgress = function(pauseMedia) {
                if (pauseMedia) {
                    if (window.vtCheckTimer) {
                        clearInterval(window.vtCheckTimer);
                    }
                    if (!isYouTube && !isManualTrack) {
                        var vEl = document.getElementById('videotrack-player');
                        if (vEl && !vEl.paused) {
                            vEl.pause();
                        }
                    } else if (isYouTube && window.ytPlayer && typeof window.ytPlayer.pauseVideo === 'function') {
                        try {
                            window.ytPlayer.pauseVideo();
                        } catch (e) {
                            // Ignore YouTube player state errors.
                        }
                    }
                }
                return saveProgress(highestPercent, true, false);
            };

            window.addEventListener('pagehide', function() {
                saveProgress(highestPercent, true, false);
            });

            var updateUI = function(percent, durationSec, currentSec) {
                var clamped = Math.min(100, Math.max(0, percent));
                if (durationSec && durationSec > 2 && currentSec && (durationSec - currentSec <= 1.5)) {
                    clamped = 100;
                }
                if (clamped > highestPercent) {
                    highestPercent = clamped;
                    var floorPercent = Math.floor(highestPercent);
                    syncDisplayedHighest(floorPercent);

                    var justCompleted = false;
                    if (!isFreeNavigation && floorPercent >= targetPercent && !completed) {
                        completed = true;
                        justCompleted = true;
                    }

                    if (justCompleted || floorPercent >= 100 || (floorPercent - lastSavedPercent >= 5)) {
                        saveProgress(floorPercent, justCompleted || floorPercent >= 100, false);
                    }
                }
            };

            if (isManualTrack && manualTime > 0) {
                maxAllowedTime = lastSavedTime;
                var manualStarted = false;
                var startManualTracking = function() {
                    if (manualStarted) {
                        return;
                    }
                    manualStarted = true;
                    tickPlaybackToken(maxAllowedTime, manualTime);
                    setTimeout(function() {
                        var manualTimer = setInterval(function() {
                            if (document.hidden || (focusMode && !isWindowFocused)) {
                                return;
                            }

                            maxAllowedTime += 1;
                            tickPlaybackToken(maxAllowedTime, manualTime);
                            var currentP = (maxAllowedTime / manualTime) * 100;
                            updateUI(currentP, manualTime, maxAllowedTime);

                            if (currentP >= targetPercent || currentP >= 100 || completed) {
                                if (!completed) {
                                    updateUI(Math.max(currentP, targetPercent), manualTime, maxAllowedTime);
                                    saveProgress(Math.max(currentP, targetPercent), true);
                                }
                                if (currentP >= 100) {
                                    clearInterval(manualTimer);
                                }
                            }
                        }, 1000);
                    }, 1000);
                };

                if (externalMediaGated) {
                    document.addEventListener('vt:externalmedialoaded', function() {
                        externalMediaGated = false;
                        startManualTracking();
                    }, {once: true});
                } else {
                    startManualTracking();
                }

                return;
            }

            if (isGDriveIframe) {
                return;
            }

            if (!isYouTube) {
                var video = document.getElementById('videotrack-player');
                if (video) {
                    var clampHtml5PlaybackRate = function() {
                        if (!isFreeNavigation && video.playbackRate > 1) {
                            video.playbackRate = 1;
                        }
                    };

                    video.addEventListener('ratechange', clampHtml5PlaybackRate);

                    video.addEventListener('loadedmetadata', function() {
                        clampHtml5PlaybackRate();
                        if (video.duration > 0) {
                            var recordedMax = (highestPercent / 100) * video.duration;
                            if (recordedMax > maxAllowedTime) {
                                maxAllowedTime = recordedMax;
                            }
                        }
                    });

                    video.addEventListener('play', function() {
                        clampHtml5PlaybackRate();
                        if (focusMode) {
                            setFocusBadgeState(false);
                        }
                        tickPlaybackToken(video.currentTime || maxAllowedTime, video.duration || manualTime);
                    });

                    video.addEventListener('seeking', function() {
                        if (isFreeNavigation) {
                            return;
                        }
                        if (isForcing || video.duration <= 0) {
                            return;
                        }

                        var recordedMax = (highestPercent / 100) * video.duration;
                        if (recordedMax > maxAllowedTime) {
                            maxAllowedTime = recordedMax;
                        }

                        if (video.currentTime > maxAllowedTime + 1.5) {
                            isForcing = true;
                            video.currentTime = maxAllowedTime;
                            setTimeout(function() {
                                isForcing = false;
                            }, 50);
                        }
                    });

                    video.addEventListener('timeupdate', function() {
                        if (video.duration <= 0) {
                            return;
                        }

                        if (!video.paused && !video.ended) {
                            tickPlaybackToken(video.currentTime, video.duration);
                        }

                        if (isFreeNavigation) {
                            if (video.currentTime > maxAllowedTime) {
                                maxAllowedTime = video.currentTime;
                            }
                            updateUI((video.currentTime / video.duration) * 100, video.duration, video.currentTime);
                            return;
                        }

                        var recordedMax = (highestPercent / 100) * video.duration;
                        if (recordedMax > maxAllowedTime) {
                            maxAllowedTime = recordedMax;
                        }

                        if (video.currentTime > maxAllowedTime + 1.5) {
                            isForcing = true;
                            video.currentTime = maxAllowedTime;
                            setTimeout(function() {
                                isForcing = false;
                            }, 50);
                        } else if (video.currentTime > maxAllowedTime && !video.seeking) {
                            maxAllowedTime = video.currentTime;
                            updateUI((maxAllowedTime / video.duration) * 100, video.duration, maxAllowedTime);
                        }
                    });

                    // Save progress on pause.
                    video.addEventListener('pause', function() {
                        saveProgress(highestPercent, true);
                    });

                    // Ensure 100% and save when video ends.
                    video.addEventListener('ended', function() {
                        if (video.duration > 0 && video.duration > maxAllowedTime) {
                            maxAllowedTime = video.duration;
                        }
                        tickPlaybackToken(video.duration, video.duration);
                        updateUI(100, video.duration, video.duration);
                        saveProgress(100, true);
                    });
                }
            } else {
                var applyPendingYtResume = function(state, duration, currentTime) {
                    var isActiveState = (state == YT.PlayerState.PLAYING || state == YT.PlayerState.BUFFERING);
                    var hasPending = (pendingResumeSeconds > 0 || pendingResumePercent > 0);
                    if (!isActiveState || !hasPending || !(duration > 0)) {
                        return false;
                    }
                    var desiredSec = Math.max(pendingResumeSeconds, (pendingResumePercent / 100) * duration);
                    if (desiredSec > maxAllowedTime) {
                        maxAllowedTime = desiredSec;
                    }
                    if (state == YT.PlayerState.PLAYING && currentTime < desiredSec - 1.5) {
                        pendingResumeSeconds = 0;
                        pendingResumePercent = 0;
                        window.ytPlayer.seekTo(desiredSec, true);
                        return true;
                    }
                    if (currentTime >= desiredSec - 1.5) {
                        pendingResumeSeconds = 0;
                        pendingResumePercent = 0;
                    }
                    return false;
                };

                var enforceYtSeekLimit = function(state, duration, currentTime) {
                    if (isFreeNavigation || !(duration > 0)) {
                        return;
                    }
                    if (state == YT.PlayerState.BUFFERING ||
                        state == YT.PlayerState.PLAYING ||
                        state == YT.PlayerState.PAUSED) {
                        if (currentTime > maxAllowedTime + 1.5) {
                            window.ytPlayer.seekTo(maxAllowedTime, true);
                        }
                    }
                };

                var clampYtPlaybackRate = function() {
                    if (!isFreeNavigation && window.ytPlayer && typeof window.ytPlayer.getPlaybackRate === 'function') {
                        if (window.ytPlayer.getPlaybackRate() > 1 && typeof window.ytPlayer.setPlaybackRate === 'function') {
                            window.ytPlayer.setPlaybackRate(1);
                        }
                    }
                };

                var checkYtFocusDuringPlay = function() {
                    if (!focusMode || document.hasFocus()) {
                        return true;
                    }
                    if (isFullscreenOrTransitioning() && !document.hidden) {
                        return true;
                    }
                    var topHasFocus = false;
                    try {
                        topHasFocus = !!(window.top && window.top.document && window.top.document.hasFocus());
                    } catch (e) {
                        // Ignore cross-origin frame access errors.
                    }
                    if (!topHasFocus) {
                        isWindowFocused = false;
                        triggerFocusPause();
                        return false;
                    }
                    return true;
                };

                var handleYtTick = function() {
                    if (!checkYtFocusDuringPlay()) {
                        return;
                    }
                    clampYtPlaybackRate();
                    var eDuration = window.ytPlayer.getDuration();
                    var eCurrentTime = window.ytPlayer.getCurrentTime();
                    if (!eDuration || eDuration <= 0) {
                        return;
                    }
                    tickPlaybackToken(eCurrentTime, eDuration);
                    var recordedMaxTick = (highestPercent / 100) * eDuration;
                    if (recordedMaxTick > maxAllowedTime) {
                        maxAllowedTime = recordedMaxTick;
                    }
                    if (isFreeNavigation) {
                        if (eCurrentTime > maxAllowedTime) {
                            maxAllowedTime = eCurrentTime;
                        }
                        updateUI((eCurrentTime / eDuration) * 100, eDuration, eCurrentTime);
                        return;
                    }
                    if (eCurrentTime > maxAllowedTime + 1.5) {
                        window.ytPlayer.seekTo(maxAllowedTime, true);
                    } else if (eCurrentTime > maxAllowedTime) {
                        maxAllowedTime = eCurrentTime;
                        updateUI((maxAllowedTime / eDuration) * 100, eDuration, maxAllowedTime);
                    }
                };

                /**
                 * Callback for when player state changes.
                 *
                 * @param {Object} event YT event.
                 */
                var onPlayerStateChange = function(event) {
                    var duration = window.ytPlayer.getDuration();
                    var currentTime = window.ytPlayer.getCurrentTime();

                    if (duration > 0) {
                        var recordedMax = (highestPercent / 100) * duration;
                        if (recordedMax > maxAllowedTime) {
                            maxAllowedTime = recordedMax;
                        }
                    }

                    if (applyPendingYtResume(event.data, duration, currentTime)) {
                        return;
                    }

                    enforceYtSeekLimit(event.data, duration, currentTime);

                    if (event.data == YT.PlayerState.PLAYING) {
                        clampYtPlaybackRate();
                        tickPlaybackToken(currentTime, duration || manualTime);
                        if (focusMode) {
                            isWindowFocused = true;
                            setFocusBadgeState(false);
                            reclaimWindowFocus();
                        } else if (window.parent && window.parent !== window) {
                            reclaimWindowFocus();
                        }
                        if (window.vtCheckTimer) {
                            clearInterval(window.vtCheckTimer);
                        }
                        window.vtCheckTimer = setInterval(handleYtTick, 300);
                    } else {
                        if (window.vtCheckTimer) {
                            clearInterval(window.vtCheckTimer);
                        }
                        if (event.data == YT.PlayerState.PAUSED) {
                            saveProgress(highestPercent, true, false);
                            if (window.parent && window.parent !== window) {
                                reclaimWindowFocus();
                            }
                        }
                    }

                    // Ensure 100% and save when YouTube video ends.
                    if (event.data == YT.PlayerState.ENDED || event.data === 0) {
                        if (duration > 0 && duration > maxAllowedTime) {
                            maxAllowedTime = duration;
                        }
                        tickPlaybackToken(duration, duration);
                        updateUI(100, duration, duration);
                        saveProgress(100, true);
                    }
                };

                var initYTPlayer = function() {
                    window.ytPlayer = new YT.Player('youtube-player', {
                        videoId: videoId,
                        playerVars: {
                            'playsinline': 1,
                            'rel': 0,
                            'controls': 0,
                            'disablekb': 1
                        },
                        events: {
                            'onReady': function() {
                                clampYtPlaybackRate();
                                if (autoPlayYtOnReady && window.ytPlayer && typeof window.ytPlayer.playVideo === 'function') {
                                    autoPlayYtOnReady = false;
                                    window.ytPlayer.playVideo();
                                }
                            },
                            'onPlaybackRateChange': clampYtPlaybackRate,
                            'onStateChange': onPlayerStateChange
                        }
                    });
                };

                var bootYouTube = function() {
                    if (typeof window.YT === 'undefined' || typeof window.YT.Player === 'undefined') {
                        window.onYouTubeIframeAPIReady = function() {
                            initYTPlayer();
                        };
                        var tag = document.createElement('script');
                        tag.src = "https://www.youtube.com/iframe_api";
                        var firstScriptTag = document.getElementsByTagName('script')[0];
                        firstScriptTag.parentNode.insertBefore(tag, firstScriptTag);
                    } else {
                        initYTPlayer();
                    }
                };

                if (externalMediaGated) {
                    document.addEventListener('vt:externalmedialoaded', function() {
                        externalMediaGated = false;
                        autoPlayYtOnReady = !$('#vt-resume-overlay').is(':visible');
                        bootYouTube();
                    }, {once: true});
                } else {
                    bootYouTube();
                }
            }
        }
    };
});
