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
 * Course-page AMD helper for VideoTrack popup cards, inline embeds, and format_tiles subtiles.
 *
 * @module     mod_videotrack/course
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['core/str'], function(str) {
    var initialized = false;
    var isUpgrading = false;
    var rafScheduled = false;
    var closeLabelText = '';

    /**
     * Finds the course activity list item for a given course module ID.
     *
     * @param {Number|String} cmid Course module ID.
     * @return {HTMLElement|null} Activity element or null.
     */
    var findModuleLi = function(cmid) {
        var el = document.getElementById('module-' + cmid);
        if (el) {
            return el;
        }
        var list = document.querySelectorAll('li.activity.videotrack');
        for (var i = 0; i < list.length; i++) {
            if (list[i].dataset && String(list[i].dataset.cmid) === String(cmid)) {
                return list[i];
            }
        }
        return null;
    };

    /**
     * Updates the displayed percentage on a course card or format_tiles subtile.
     *
     * @param {Number} cmid Course module ID.
     * @param {Number} newPct Clamped percentage (0..100).
     */
    var updateCardProgressUI = function(cmid, newPct) {
        if (!cmid || isNaN(newPct)) {
            return;
        }
        var clamped = Math.min(100, Math.max(0, Math.floor(newPct)));
        if (window.vtCourseItems && window.vtCourseItems[cmid]) {
            window.vtCourseItems[cmid].pct = clamped;
        }
        var li = findModuleLi(cmid);
        if (li) {
            var st = li.querySelector('.vt-subtile-progress-meta strong, .vt-course-card-progress-top strong');
            if (st) {
                st.textContent = clamped + '%';
            }
            var fl = li.querySelector('.vt-subtile-progress-fill, .vt-course-card-bar > div');
            if (fl) {
                fl.style.width = clamped + '%';
            }
        }
    };

    /**
     * Appends thumbnail media (image, video, or fallback gradient) and play badge overlay to a container.
     *
     * @param {HTMLElement} container Thumbnail wrapper element.
     * @param {Object} cfg Item configuration.
     */
    var appendThumbPreview = function(container, cfg) {
        var tSec = cfg.thumbsec || 2.5;
        if (cfg.thumbtype === 'image' && cfg.thumburl) {
            var img = document.createElement('img');
            img.className = 'vt-subtile-thumb-media';
            img.src = cfg.thumburl;
            img.alt = cfg.name;
            img.loading = 'lazy';
            img.dataset.fb = 'vt-subtile-thumb-fallback';
            container.appendChild(img);
        } else if (cfg.thumbtype === 'video' && cfg.thumburl) {
            var vid = document.createElement('video');
            vid.className = 'vt-subtile-thumb-media';
            vid.src = cfg.thumburl.indexOf('#') === -1 ? (cfg.thumburl + '#t=' + tSec) : cfg.thumburl;
            vid.muted = true;
            vid.playsInline = true;
            vid.preload = 'metadata';
            vid.dataset.thumbsec = String(tSec);
            vid.setAttribute('muted', '');
            vid.setAttribute('playsinline', '');
            container.appendChild(vid);
        } else {
            container.classList.add('vt-subtile-thumb-fallback');
        }
        var ov = document.createElement('div');
        ov.className = 'vt-subtile-thumb-overlay';
        var pb = document.createElement('span');
        pb.className = 'vt-subtile-play-badge';
        var pbi = document.createElement('i');
        pbi.className = 'fa fa-play';
        pbi.setAttribute('aria-hidden', 'true');
        pb.appendChild(pbi);
        ov.appendChild(pb);
        container.appendChild(ov);
    };

    /**
     * Injects card or inline embed markup when a course format omits cm content while showdescription is off.
     *
     * @param {HTMLElement} li Activity list item.
     * @param {Object} cfg Item configuration.
     * @param {Boolean} isEditing Whether course editing mode is active.
     */
    var ensureStandardFallbackContent = function(li, cfg, isEditing) {
        if (cfg.mode === 0) {
            var stale = li.querySelector('.vt-js-fallback-content');
            if (stale) {
                stale.remove();
            }
            return;
        }
        if (isEditing) {
            return;
        }
        var host = li.querySelector('.activity-grid, .activity-item, .mod-indent-outer') || li;
        if (cfg.mode === 1 && !li.querySelector('.vt-course-card')) {
            var wrap = document.createElement('div');
            wrap.className = 'description vt-js-fallback-content';
            var card = document.createElement('div');
            card.className = 'vt-popup-tile-card vt-course-card';
            card.style.setProperty('--vt-accent', cfg.accent);
            card.dataset.cmid = String(cfg.cmid);
            card.dataset.modal = 'vt-popup-modal-' + cfg.cmid;
            card.dataset.iframe = 'vt-popup-iframe-' + cfg.cmid;
            card.dataset.src = cfg.popupurl;
            card.dataset.title = cfg.name;

            var thumb = document.createElement('div');
            thumb.className = 'vt-popup-tile-thumb vt-course-card-thumb';
            appendThumbPreview(thumb, cfg);

            var footer = document.createElement('div');
            footer.className = 'vt-popup-tile-footer vt-course-card-footer';
            var top = document.createElement('div');
            top.className = 'vt-course-card-progress-top';
            var ttl = document.createElement('span');
            ttl.className = 'vt-course-card-video-title';
            ttl.title = cfg.name;
            ttl.textContent = cfg.name;
            var pctEl = document.createElement('strong');
            pctEl.textContent = cfg.pct + '%';
            top.appendChild(ttl);
            top.appendChild(pctEl);

            var bar = document.createElement('div');
            bar.className = 'vt-course-card-bar';
            var fill = document.createElement('div');
            fill.style.width = cfg.pct + '%';
            fill.style.background = cfg.accent;
            bar.appendChild(fill);

            footer.appendChild(top);
            footer.appendChild(bar);
            card.appendChild(thumb);
            card.appendChild(footer);
            wrap.appendChild(card);
            host.appendChild(wrap);
        } else if (cfg.mode === 2 && !li.querySelector('.vt-course-inline-embed')) {
            var embedWrap = document.createElement('div');
            embedWrap.className = 'description vt-js-fallback-content';
            var embedBox = document.createElement('div');
            embedBox.className = 'vt-course-inline-embed';
            var ifr = document.createElement('iframe');
            ifr.id = 'vt-inline-iframe-' + cfg.cmid;
            ifr.src = cfg.embedurl;
            ifr.className = 'vt-course-inline-iframe';
            ifr.dataset.card = '.videotrack-card';
            ifr.dataset.unit = 'px';
            ifr.setAttribute('allowfullscreen', 'true');
            ifr.setAttribute('allow', 'autoplay; fullscreen');
            ifr.setAttribute('scrolling', 'no');
            embedBox.appendChild(ifr);
            embedWrap.appendChild(embedBox);
            host.appendChild(embedWrap);
        }
    };

    /**
     * Synchronizes display-mode CSS classes on standard (non-subtile) course activities.
     *
     * @param {HTMLElement} li Activity list item.
     * @param {Number} mode Display mode (0, 1, or 2).
     */
    var syncStandardActivityClasses = function(li, mode) {
        if (mode === 2) {
            li.classList.remove('vt-mode-card-popup');
            li.classList.add('vt-mode-inline-embed');
        } else if (mode === 1) {
            li.classList.remove('vt-mode-inline-embed');
            li.classList.add('vt-mode-card-popup');
        } else {
            li.classList.remove('vt-mode-inline-embed', 'vt-mode-card-popup');
        }
    };

    /**
     * Resets any previously enhanced format_tiles subtile when mode is switched back to 0.
     *
     * @param {HTMLElement} li Activity list item.
     */
    var resetStandardSubtile = function(li) {
        li.classList.remove('vt-enhanced-subtile', 'vt-mode-card-popup', 'vt-mode-inline-embed');
        delete li.dataset.vtUpgraded;
        var selectors = ['.vt-subtile-thumb-wrap', '.vt-subtile-progress-wrap',
            '.vt-popup-tile-card, .vt-course-card, .vt-course-inline-embed'];
        for (var s = 0; s < selectors.length; s++) {
            var oldEl = li.querySelector(selectors[s]);
            if (oldEl) {
                oldEl.remove();
            }
        }
        var lnks = li.querySelectorAll('a[onclick]');
        for (var k = 0; k < lnks.length; k++) {
            if ((lnks[k].getAttribute('onclick') || '').indexOf('videotrackOpenPopup') !== -1) {
                lnks[k].removeAttribute('onclick');
            }
        }
    };

    /**
     * Builds and appends the thumbnail and progress card inside a format_tiles subtile (mode 1).
     *
     * @param {HTMLElement} li Activity list item.
     * @param {Object} cfg Item configuration.
     */
    var renderPopupSubtile = function(li, cfg) {
        li.dataset.vtUpgraded = '1';
        li.classList.add('vt-enhanced-subtile');
        li.style.setProperty('--vt-accent', cfg.accent);
        var tw = document.createElement('div');
        tw.className = 'vt-subtile-thumb-wrap';
        appendThumbPreview(tw, cfg);
        li.appendChild(tw);

        var bar = document.createElement('div');
        bar.className = 'vt-subtile-progress-wrap';
        var meta = document.createElement('div');
        meta.className = 'vt-subtile-progress-meta';
        var sp = document.createElement('span');
        sp.className = 'vt-subtile-video-title';
        sp.textContent = cfg.name;
        sp.title = cfg.name;
        var st = document.createElement('strong');
        st.textContent = cfg.pct + '%';
        meta.appendChild(sp);
        meta.appendChild(st);
        var tr = document.createElement('div');
        tr.className = 'vt-subtile-progress-track';
        var fl = document.createElement('div');
        fl.className = 'vt-subtile-progress-fill';
        fl.style.width = cfg.pct + '%';
        tr.appendChild(fl);
        bar.appendChild(meta);
        bar.appendChild(tr);
        li.appendChild(bar);
    };

    /**
     * Upgrades format_tiles subtiles and synchronizes display-mode classes on course activities.
     */
    var upgradeTilesSubtiles = function() {
        if (!window.vtCourseItems || !document.body) {
            return;
        }
        var isEditing = document.body.classList.contains('editing');
        Object.keys(window.vtCourseItems).forEach(function(cmid) {
            var cfg = window.vtCourseItems[cmid];
            var li = findModuleLi(cmid);
            if (!li) {
                return;
            }
            if (!li.classList.contains('subtile') && !li.classList.contains('vt-tiles-fullwidth-row')) {
                syncStandardActivityClasses(li, cfg.mode);
                ensureStandardFallbackContent(li, cfg, isEditing);
                return;
            }
            if (cfg.mode === 0) {
                resetStandardSubtile(li);
                return;
            }
            if (isEditing || li.dataset.vtUpgraded === '1') {
                return;
            }
            if (cfg.mode === 2) {
                li.dataset.vtUpgraded = '1';
                li.classList.remove('subtile');
                li.classList.add('vt-tiles-fullwidth-row');
                if (li.parentNode) {
                    li.parentNode.appendChild(li);
                }
                var wrap = document.createElement('div');
                wrap.className = 'vt-course-inline-embed';
                var ifr = document.createElement('iframe');
                ifr.id = 'vt-inline-iframe-' + cmid;
                ifr.src = cfg.embedurl;
                ifr.className = 'vt-course-inline-iframe';
                ifr.setAttribute('allowfullscreen', 'true');
                ifr.setAttribute('allow', 'autoplay; fullscreen');
                ifr.setAttribute('scrolling', 'no');
                wrap.appendChild(ifr);
                li.innerHTML = '';
                li.appendChild(wrap);
            } else if (cfg.mode === 1) {
                renderPopupSubtile(li, cfg);
            }
        });
    };

    /**
     * Schedules a single debounced upgrade pass on the next animation frame.
     */
    var scheduleUpgrade = function() {
        if (isUpgrading || rafScheduled) {
            return;
        }
        rafScheduled = true;
        window.requestAnimationFrame(function() {
            rafScheduled = false;
            isUpgrading = true;
            try {
                upgradeTilesSubtiles();
            } finally {
                isUpgrading = false;
            }
        });
    };

    /**
     * Binds course-level event listeners and MutationObserver once per page load.
     */
    var setupOnce = function() {
        if (initialized) {
            return;
        }
        initialized = true;

        str.get_string('close', 'mod_videotrack').done(function(s) {
            closeLabelText = s;
        }).fail(function() {
            closeLabelText = '';
        });

        /**
         * Flushes progress from an open popup modal iframe and resets its source once saved.
         *
         * @param {HTMLElement} modal Backdrop element.
         */
        var closeSingleModal = function(modal) {
            var closeToken = String((parseInt(modal.dataset.vtCloseToken, 10) || 0) + 1);
            modal.dataset.vtCloseToken = closeToken;
            modal.style.display = 'none';

            var ifr = modal.querySelector('iframe');
            if (!ifr) {
                return;
            }

            var cmid = modal.id ? parseInt(modal.id.replace('vt-popup-modal-', ''), 10) : 0;
            var unloaded = false;
            var finalizeUnload = function() {
                if (unloaded) {
                    return;
                }
                unloaded = true;
                if (modal.dataset.vtCloseToken !== closeToken || modal.style.display !== 'none') {
                    return;
                }
                try {
                    if (cmid && ifr.contentWindow && typeof ifr.contentWindow.videotrackLastSavedPercent === 'number') {
                        updateCardProgressUI(cmid, ifr.contentWindow.videotrackLastSavedPercent);
                    }
                } catch (err) {
                    // Ignore cross-origin frame access errors.
                }
                ifr.src = 'about:blank';
            };

            try {
                if (ifr.contentWindow && typeof ifr.contentWindow.videotrackFlushProgress === 'function') {
                    var flushPromise = ifr.contentWindow.videotrackFlushProgress(true);
                    if (flushPromise && typeof flushPromise.always === 'function') {
                        flushPromise.always(finalizeUnload);
                        setTimeout(finalizeUnload, 2200);
                        return;
                    }
                }
            } catch (err) {
                // Ignore cross-origin frame access errors.
            }

            setTimeout(finalizeUnload, 250);
        };

        window.videotrackClosePopup = function() {
            var modals = document.querySelectorAll('.vt-course-modal-backdrop');
            for (var i = 0; i < modals.length; i++) {
                if (modals[i].style.display !== 'none') {
                    closeSingleModal(modals[i]);
                }
            }
            if (document.body) {
                document.body.style.overflow = '';
            }
        };

        window.videotrackOpenPopup = function(cmid, url, title) {
            var idNum = parseInt(cmid, 10) || 0;
            var cfg = (window.vtCourseItems && window.vtCourseItems[idNum]) ? window.vtCourseItems[idNum] : null;
            var finalUrl = cfg ? cfg.popupurl : url;
            var finalTitle = cfg ? cfg.name : (title || '');
            var m = document.getElementById('vt-popup-modal-' + idNum);
            if (!m) {
                m = document.createElement('div');
                m.id = 'vt-popup-modal-' + idNum;
                m.className = 'vt-course-modal-backdrop';
                m.style.display = 'none';
                var dlg = document.createElement('div');
                dlg.className = 'vt-course-modal-dialog';
                var hdr = document.createElement('div');
                hdr.className = 'vt-course-modal-header';
                var ttl = document.createElement('span');
                ttl.className = 'vt-course-modal-title';
                var cls = document.createElement('button');
                cls.type = 'button';
                cls.className = 'vt-course-modal-close';
                if (closeLabelText) {
                    cls.setAttribute('aria-label', closeLabelText);
                }
                cls.innerHTML = '&times;';
                hdr.appendChild(ttl);
                hdr.appendChild(cls);
                var bdy = document.createElement('div');
                bdy.className = 'vt-course-modal-body';
                var ifr = document.createElement('iframe');
                ifr.id = 'vt-popup-iframe-' + idNum;
                ifr.src = 'about:blank';
                ifr.setAttribute('allowfullscreen', 'true');
                ifr.setAttribute('allow', 'autoplay; fullscreen');
                bdy.appendChild(ifr);
                dlg.appendChild(hdr);
                dlg.appendChild(bdy);
                m.appendChild(dlg);
                document.body.appendChild(m);
            } else if (m.parentNode !== document.body) {
                document.body.appendChild(m);
            }
            var t = m.querySelector('.vt-course-modal-title');
            if (t) {
                t.textContent = finalTitle;
            }
            var f = m.querySelector('iframe') || document.getElementById('vt-popup-iframe-' + idNum);
            m.dataset.vtCloseToken = String((parseInt(m.dataset.vtCloseToken, 10) || 0) + 1);
            if (f) {
                f.src = finalUrl;
            }
            m.style.display = 'flex';
            document.body.style.overflow = 'hidden';
            return false;
        };

        window.addEventListener('message', function(e) {
            if (e.origin !== window.location.origin || !e.data) {
                return;
            }
            if (e.data.type === 'vt-resize') {
                var cid = parseInt(e.data.cmid, 10);
                var h = Number(e.data.height);
                if (cid > 0 && isFinite(h) && h > 200) {
                    var inl = document.getElementById('vt-inline-iframe-' + cid);
                    var pop = document.getElementById('vt-popup-iframe-' + cid);
                    var targetFrame = null;
                    if (inl && e.source === inl.contentWindow) {
                        targetFrame = inl;
                    } else if (pop && e.source === pop.contentWindow) {
                        targetFrame = pop;
                    }
                    if (targetFrame) {
                        targetFrame.style.height = Math.min(2500, Math.ceil(h)) + 'px';
                    }
                }
            } else if (e.data.type === 'vt-progress') {
                updateCardProgressUI(parseInt(e.data.cmid, 10), Number(e.data.percent));
            } else if (e.data.type === 'vt-close-popup') {
                window.videotrackClosePopup();
            }
        }, false);

        // Delegated media fallback and preview seek handlers (replaces inline onerror/onloadeddata/onload).
        document.addEventListener('error', function(ev) {
            var target = ev.target;
            if (target && target.tagName === 'IMG' && target.classList.contains('vt-subtile-thumb-media')) {
                target.hidden = true;
                if (target.parentNode && target.parentNode.classList) {
                    target.parentNode.classList.add(target.dataset.fb || 'vt-subtile-thumb-fallback');
                }
            }
        }, true);

        document.addEventListener('loadeddata', function(ev) {
            var target = ev.target;
            if (target && target.tagName === 'VIDEO' && target.classList.contains('vt-subtile-thumb-media')) {
                var sec = Number(target.dataset.thumbsec) || 2.5;
                try {
                    if (target.currentTime < 0.2) {
                        target.currentTime = sec;
                    }
                } catch (e) {
                    // Ignore media seek errors on unloaded streams.
                }
            }
        }, true);

        document.addEventListener('load', function(ev) {
            var target = ev.target;
            if (target && target.tagName === 'IFRAME' && target.classList.contains('vt-course-inline-iframe')) {
                try {
                    var d = target.contentWindow ? target.contentWindow.document : null;
                    if (!d) {
                        return;
                    }
                    var sel = target.dataset.card || '.videotrack-card';
                    var c = d.querySelector(sel);
                    var r = c ? c.getBoundingClientRect() : null;
                    var h = r ? Math.ceil(r.bottom) + 20 : Math.max(d.body.scrollHeight, d.documentElement.scrollHeight);
                    if (h > 250) {
                        target.style.height = h + (target.dataset.unit || 'px');
                    }
                } catch (e) {
                    // Ignore cross-origin frame access errors.
                }
            }
        }, true);

        /**
         * Stops propagation and default navigation on an intercepted click event.
         *
         * @param {Event} ev DOM click event.
         */
        var consumeClickEvent = function(ev) {
            ev.preventDefault();
            ev.stopPropagation();
            if (ev.stopImmediatePropagation) {
                ev.stopImmediatePropagation();
            }
        };

        /**
         * Extracts the numeric cmid from a course activity list item.
         *
         * @param {HTMLElement} li Activity list item.
         * @return {Number} Course module ID or 0.
         */
        var extractLiCmid = function(li) {
            if (li.id && li.id.indexOf('module-') === 0) {
                return parseInt(li.id.replace('module-', ''), 10) || 0;
            }
            if (li.dataset && li.dataset.cmid) {
                return parseInt(li.dataset.cmid, 10) || 0;
            }
            return 0;
        };

        document.addEventListener('click', function(ev) {
            if (!ev.target || typeof ev.target.closest !== 'function') {
                return;
            }
            if (ev.target.closest('.vt-course-modal-close') || ev.target.classList.contains('vt-course-modal-backdrop')) {
                consumeClickEvent(ev);
                window.videotrackClosePopup();
                return;
            }
            if (document.body && document.body.classList.contains('editing')) {
                return;
            }
            var card = ev.target.closest('.vt-popup-tile-card[data-cmid]');
            if (card) {
                consumeClickEvent(ev);
                window.videotrackOpenPopup(card.dataset.cmid, card.dataset.src, card.dataset.title);
                return;
            }
            var ignoreSelector = '.activity-actions, .editing, .dropdown, .cm-edit-action, .completioncheckbox, [data-action]';
            var li = window.vtCourseItems ? ev.target.closest('li.activity.videotrack') : null;
            if (!li || ev.target.closest(ignoreSelector)) {
                return;
            }
            var cmid = extractLiCmid(li);
            var itemCfg = cmid ? window.vtCourseItems[cmid] : null;
            if (!itemCfg) {
                return;
            }
            if (itemCfg.mode === 1) {
                consumeClickEvent(ev);
                window.videotrackOpenPopup(cmid);
            } else if (itemCfg.mode === 0 && li.classList.contains('subtile')) {
                consumeClickEvent(ev);
                window.location.href = itemCfg.viewurl;
            }
        }, true);

        document.addEventListener('keydown', function(ev) {
            if (ev.key === 'Escape' || ev.keyCode === 27) {
                window.videotrackClosePopup();
            }
        });

        // Handle any thumbnail images that already failed before the error listener was attached.
        var existingImgs = document.querySelectorAll('img.vt-subtile-thumb-media');
        for (var j = 0; j < existingImgs.length; j++) {
            var im = existingImgs[j];
            if (im.complete && im.naturalWidth === 0) {
                im.hidden = true;
                if (im.parentNode && im.parentNode.classList) {
                    im.parentNode.classList.add(im.dataset.fb || 'vt-subtile-thumb-fallback');
                }
            }
        }

        // Observe course DOM mutations (e.g. format_tiles AJAX section expansion) without polling.
        if (window.MutationObserver && document.body) {
            var region = document.getElementById('page') || document.body;
            var observer = new MutationObserver(function() {
                scheduleUpgrade();
            });
            observer.observe(region, {childList: true, subtree: true});
            if (region !== document.body) {
                observer.observe(document.body, {attributes: true, attributeFilter: ['class']});
            }
        }
    };

    return {
        /**
         * Registers a batch of VideoTrack course items and initializes course-page handlers.
         *
         * @param {String} viewBaseUrl Base URL to /mod/videotrack/view.php.
         * @param {Array} batch Compact item tuples [cmid, mode, name, accent, pct, thumbsec, thumbtype, thumburl].
         */
        init: function(viewBaseUrl, batch) {
            window.vtCourseItems = window.vtCourseItems || {};
            var sep = viewBaseUrl.indexOf('?') === -1 ? '?' : '&';

            if (Array.isArray(batch)) {
                for (var i = 0; i < batch.length; i++) {
                    var row = batch[i];
                    if (!Array.isArray(row) || row.length < 8) {
                        continue;
                    }
                    var cid = parseInt(row[0], 10);
                    if (!cid) {
                        continue;
                    }
                    window.vtCourseItems[cid] = {
                        cmid: cid,
                        mode: parseInt(row[1], 10) || 0,
                        name: String(row[2] || ''),
                        accent: String(row[3] || '#0ea5e9'),
                        pct: parseInt(row[4], 10) || 0,
                        thumbsec: Number(row[5]) || 2.5,
                        thumbtype: String(row[6] || 'none'),
                        thumburl: String(row[7] || ''),
                        viewurl: viewBaseUrl + sep + 'id=' + cid,
                        popupurl: viewBaseUrl + sep + 'id=' + cid + '&inpopup=1',
                        embedurl: viewBaseUrl + sep + 'id=' + cid + '&embed=1'
                    };
                }
            }

            setupOnce();
            upgradeTilesSubtiles();
        }
    };
});
