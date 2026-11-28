<?php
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
 * VideoTrack (mod_videotrack)
 *
 * @package     mod_videotrack
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Sanitizes a hex accent color string (#RRGGBB, RRGGBB, #RGB or RGB).
 *
 * @param string|null $color Raw color string.
 * @return string Normalized hex color with leading # or empty string.
 */
function videotrack_sanitize_accentcolor(?string $color): string {
    $color = trim((string)$color);
    if ($color === '') {
        return '';
    }
    if ($color[0] !== '#') {
        $color = '#' . $color;
    }
    if (preg_match('/^#([A-Fa-f0-9]{6}|[A-Fa-f0-9]{3})$/', $color)) {
        return strtolower($color);
    }
    return '';
}

/**
 * Returns a strict 7-character lowercase #rrggbb hex string suitable for HTML5 <input type="color">.
 *
 * Expands 3-digit shorthand (#rgb to #rrggbb) and falls back to #0ea5e9 when empty or invalid.
 *
 * @param string|null $color Raw color string.
 * @return string Valid 7-character lowercase #rrggbb hex color.
 */
function videotrack_normalize_colorpicker_hex(?string $color): string {
    $sanitized = videotrack_sanitize_accentcolor($color);
    if ($sanitized === '') {
        return '#0ea5e9';
    }
    if (strlen($sanitized) === 4) {
        return '#' . $sanitized[1] . $sanitized[1] . $sanitized[2] . $sanitized[2] . $sanitized[3] . $sanitized[3];
    }
    return $sanitized;
}

/**
 * Ensures the 'accentcolor' and 'displaymode' columns exist in {videotrack} even if site upgrade has not been run yet.
 *
 * @return void
 */
function videotrack_ensure_schema_columns(): void {
    global $DB;
    try {
        $columns = $DB->get_columns('videotrack', true);
        $dbman = $DB->get_manager();
        $table = new xmldb_table('videotrack');
        $changed = false;

        if (!isset($columns['accentcolor'])) {
            $field = new xmldb_field('accentcolor', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'focusmode');
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
                $changed = true;
            }
        }

        if (!isset($columns['displaymode'])) {
            $field2 = new xmldb_field('displaymode', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0', 'accentcolor');
            if (!$dbman->field_exists($table, $field2)) {
                $dbman->add_field($table, $field2);
                $changed = true;
            }
        }

        if ($changed) {
            $DB->get_columns('videotrack', false);
        }
    } catch (Throwable $e) {
        // Ignore if DB user cannot alter schema on the fly.
        unset($e);
    }
}

/**
 * Synchronizes course_modules.showdescription when displaymode changes so format_tiles and standard formats stay in sync.
 *
 * @param int $cmid Course module ID.
 * @param int $displaymode Display mode (0, 1 or 2).
 * @return void
 */
function videotrack_sync_cm_showdescription(int $cmid, int $displaymode): void {
    global $DB;
    if ($cmid > 0 && $displaymode > 0) {
        try {
            $DB->set_field('course_modules', 'showdescription', 1, ['id' => $cmid]);
        } catch (Throwable $e) {
            // Ignore if DB write is not permitted in current context.
            unset($e);
        }
    }
}

/**
 * Resolves thumbnail/preview media info for a videotrack instance to display inside popup cards.
 *
 * @param stdClass $vt Videotrack DB record.
 * @param int $cmid Course module ID.
 * @return array Array with keys 'thumbtype' ('image', 'video', or 'none') and 'thumburl'.
 */
function videotrack_resolve_subtile_thumb(stdClass $vt, int $cmid): array {
    $url = trim((string)($vt->videourl ?? ''));

    // 1. Check if an uploaded video file exists in Moodle file storage.
    try {
        $context = context_module::instance($cmid);
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'mod_videotrack', 'video', 0, 'id DESC', false);
        if (!empty($files)) {
            $file = reset($files);
            $fileurl = moodle_url::make_pluginfile_url(
                $file->get_contextid(),
                $file->get_component(),
                $file->get_filearea(),
                $file->get_itemid(),
                $file->get_filepath(),
                $file->get_filename()
            )->out(false);
            return [
                'thumbtype' => 'video',
                'thumburl' => $fileurl,
            ];
        }
    } catch (Throwable $e) {
        // Fallback to URL inspection.
        unset($e);
    }

    if ($url === '') {
        return ['thumbtype' => 'none', 'thumburl' => ''];
    }

    // 2. YouTube / YouTube Shorts URL.
    $ytid = videotrack_extract_youtube_id($url);
    if ($ytid !== '') {
        return [
            'thumbtype' => 'image',
            'thumburl' => 'https://i.ytimg.com/vi/' . $ytid . '/hqdefault.jpg',
        ];
    }

    // 3. Google Drive URL.
    if (videotrack_is_gdrive_url($url)) {
        $fileid = '';
        if (preg_match('#/file/d/([a-zA-Z0-9_-]+)#', $url, $m)) {
            $fileid = $m[1];
        } else if (preg_match('#[?&]id=([a-zA-Z0-9_-]+)#', $url, $m)) {
            $fileid = $m[1];
        }
        if ($fileid !== '') {
            return [
                'thumbtype' => 'image',
                'thumburl' => 'https://drive.google.com/thumbnail?id=' . $fileid . '&sz=w640',
            ];
        }
    }

    // 4. Direct MP4 / WebM URL (including extracted HeyGen links).
    if (preg_match('/[.](mp4|webm|ogg|mov)($|[?])/i', $url)) {
        return [
            'thumbtype' => 'video',
            'thumburl' => $url,
        ];
    }

    return ['thumbtype' => 'none', 'thumburl' => ''];
}

/**
 * Injects the course-level JS helper for Popup Modal, PostMessage Iframe Resizing, and format_tiles sub-tile support.
 *
 * @param int $courseid The course ID.
 * @return void
 */
function videotrack_inject_course_js(int $courseid): void {
    global $DB, $PAGE, $USER;

    static $injected = false;
    if ($injected || !isset($PAGE) || $courseid <= 0) {
        return;
    }

    try {
        $records = $DB->get_records('videotrack', ['course' => $courseid]);
        if (empty($records)) {
            return;
        }

        $modinfo = get_fast_modinfo($courseid);
        $cms = $modinfo->get_instances_of('videotrack');
        if (empty($cms)) {
            return;
        }

        $items = [];
        $preloadrules = [];

        // Critical inline styles for the unified popup thumbnail card (bypasses any stale browser CSS cache).
        $preloadrules[] = '.vt-popup-tile-card{width:260px!important;max-width:100%!important;margin:6px 0 10px 0!important;' .
            'padding:0!important;background:#ffffff!important;border:1px solid #e2e8f0!important;border-radius:14px!important;' .
            'overflow:hidden!important;cursor:pointer!important;box-shadow:0 4px 14px rgba(15,23,42,0.08)!important;' .
            'transition:transform 0.2s ease,box-shadow 0.2s ease!important;display:block!important;}' .
            '.vt-popup-tile-card:hover{transform:translateY(-2px)!important;' .
            'box-shadow:0 10px 20px -4px rgba(15,23,42,0.14)!important;}' .
            '.vt-popup-tile-thumb{position:relative!important;width:100%!important;height:134px!important;margin:0!important;' .
            'padding:0!important;overflow:hidden!important;background:linear-gradient(135deg,#0f172a 0%,#1e2eb 100%)!important;' .
            'border-radius:0!important;}' .
            '.vt-popup-tile-thumb .vt-subtile-thumb-media{width:100%!important;height:100%!important;' .
            'object-fit:cover!important;display:block!important;margin:0!important;padding:0!important;border:0!important;}' .
            '.vt-popup-tile-card:hover .vt-subtile-thumb-media{transform:scale(1.05)!important;}' .
            '.vt-popup-tile-card:hover .vt-subtile-play-badge{background:var(--vt-accent,#0ea5e9)!important;' .
            'border-color:#ffffff!important;transform:scale(1.12)!important;}' .
            '.vt-popup-tile-footer{padding:10px 14px 10px 14px!important;background:#ffffff!important;' .
            'border-top:1px solid #f1f5f9!important;box-sizing:border-box!important;}';

        foreach ($cms as $instanceid => $cminfo) {
            if (!$cminfo->uservisible || !isset($records[$instanceid])) {
                continue;
            }
            $vt = $records[$instanceid];
            $mode = isset($vt->displaymode) ? (int)$vt->displaymode : 0;
            $rawaccent = videotrack_sanitize_accentcolor($vt->accentcolor ?? '');
            $accent = ($rawaccent !== '') ? $rawaccent : '#0ea5e9';
            $prog = $DB->get_record('videotrack_progress', ['videotrackid' => $vt->id, 'userid' => $USER->id]);
            $pct = $prog ? (int)$prog->highestpercent : 0;
            $lastsec = ($prog && !empty($prog->highesttime) && (float)$prog->highesttime > 1.5)
                ? round((float)$prog->highesttime, 1)
                : 2.5;
            $cid = (int)$cminfo->id;

            $thumbinfo = ($mode === 1) ? videotrack_resolve_subtile_thumb($vt, $cid) : ['thumbtype' => 'none', 'thumburl' => ''];

            $items[$cid] = [
                'cmid' => $cid,
                'mode' => $mode,
                'name' => format_string($vt->name),
                'accent' => $accent,
                'pct' => $pct,
                'thumbsec' => $lastsec,
                'thumbtype' => $thumbinfo['thumbtype'],
                'thumburl' => $thumbinfo['thumburl'],
                'watchlabel' => get_string('watchvideo', 'mod_videotrack'),
                'progresslabel' => get_string('progresstitle', 'mod_videotrack'),
                'viewurl' => (new moodle_url('/mod/videotrack/view.php', ['id' => $cid]))->out(false),
                'popupurl' => (new moodle_url('/mod/videotrack/view.php', ['id' => $cid, 'inpopup' => 1]))->out(false),
                'embedurl' => (new moodle_url('/mod/videotrack/view.php', ['id' => $cid, 'embed' => 1]))->out(false),
            ];

            if ($mode === 1 || $mode === 2) {
                $preloadrules[] = 'body:not(.editing) #module-' . $cid . ':not(.subtile) .activityiconcontainer,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .activity-icon,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .activity-name-area,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .activityname,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .activity-instance' .
                    '{display:none!important;}' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .activity-altcontent,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .description,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .activity-description,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .course-description-item,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .description-inner,' .
                    'body:not(.editing) #module-' . $cid . ':not(.subtile) .contentwithoutlink' .
                    '{background:transparent!important;background-color:transparent!important;' .
                    'border:0!important;border-radius:0!important;box-shadow:none!important;' .
                    'padding:0!important;margin:0!important;}';
            }
        }

        if (empty($items)) {
            return;
        }

        $injected = true;
        $PAGE->requires->css(new moodle_url('/mod/videotrack/styles.css'));

        $jsonflags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $json = json_encode($items, $jsonflags);
        $preloadcss = json_encode(implode('', $preloadrules), $jsonflags);

        $js = '(function(){' .
            'window.vtCourseItems=' . $json . ';' .
            'var preCss=' . $preloadcss . ';' .
            'if(preCss&&!document.getElementById("vt-inline-clean-style")){' .
            'var stEl=document.createElement("style");' .
            'stEl.id="vt-inline-clean-style";' .
            'stEl.textContent=preCss;' .
            'document.head.appendChild(stEl);' .
            '}' .
            'window.addEventListener("message",function(e){' .
            'if(e.origin!==window.location.origin)return;' .
            'if(e.data&&e.data.type==="vt-resize"){' .
            'var cid=parseInt(e.data.cmid,10);' .
            'var h=Number(e.data.height);' .
            'var f=cid>0?document.getElementById("vt-inline-iframe-"+cid):null;' .
            'if(f&&e.source===f.contentWindow&&isFinite(h)&&h>200){' .
            'f.style.height=Math.min(2500,Math.ceil(h))+"px";' .
            '}' .
            '}' .
            '},false);' .
            'window.videotrackClosePopup=function(){' .
            'var modals=document.querySelectorAll(".vt-course-modal-backdrop");' .
            'for(var i=0;i<modals.length;i++){' .
            'var m=modals[i];' .
            'if(m.style.display!=="none"){' .
            'var ifr=m.querySelector("iframe");' .
            'if(ifr){' .
            'try{' .
            'if(ifr.contentWindow&&typeof ifr.contentWindow.videotrackFlushProgress==="function"){' .
            'ifr.contentWindow.videotrackFlushProgress();' .
            '}' .
            'var doc=ifr.contentWindow?ifr.contentWindow.document:null;' .
            'var pctEl=doc?doc.getElementById("vt-progress-text"):null;' .
            'var cmid=m.id?parseInt(m.id.replace("vt-popup-modal-",""),10):0;' .
            'if(pctEl&&cmid&&window.vtCourseItems&&window.vtCourseItems[cmid]){' .
            'var newPct=parseInt(pctEl.textContent,10);' .
            'if(!isNaN(newPct)){' .
            'window.vtCourseItems[cmid].pct=newPct;' .
            'var li=document.getElementById("module-"+cmid);' .
            'if(li){' .
            'var st=li.querySelector(".vt-subtile-progress-meta strong, .vt-course-card-progress-top strong");' .
            'if(st)st.textContent=newPct+"%";' .
            'var fl=li.querySelector(".vt-subtile-progress-fill, .vt-course-card-bar > div");' .
            'if(fl)fl.style.width=newPct+"%";' .
            '}' .
            '}' .
            '}' .
            '}catch(err){}' .
            '(function(targetIfr){setTimeout(function(){targetIfr.src="about:blank";},120);})(ifr);' .
            '}' .
            'm.style.display="none";' .
            '}' .
            '}' .
            'document.body.style.overflow="";' .
            '};' .
            'window.videotrackOpenPopup=function(cmid,url,title){' .
            'var cfg=window.vtCourseItems&&window.vtCourseItems[cmid]?window.vtCourseItems[cmid]:null;' .
            'var finalUrl=cfg?cfg.popupurl:url;' .
            'var finalTitle=cfg?cfg.name:(title||"");' .
            'var m=document.getElementById("vt-popup-modal-"+cmid);' .
            'if(!m){' .
            'm=document.createElement("div");' .
            'm.id="vt-popup-modal-"+cmid;' .
            'm.className="vt-course-modal-backdrop";' .
            'm.style.display="none";' .
            'var dlg=document.createElement("div");' .
            'dlg.className="vt-course-modal-dialog";' .
            'var hdr=document.createElement("div");' .
            'hdr.className="vt-course-modal-header";' .
            'var ttl=document.createElement("span");' .
            'ttl.className="vt-course-modal-title";' .
            'var cls=document.createElement("button");' .
            'cls.type="button";' .
            'cls.className="vt-course-modal-close";' .
            'cls.innerHTML="&times;";' .
            'hdr.appendChild(ttl);' .
            'hdr.appendChild(cls);' .
            'var bdy=document.createElement("div");' .
            'bdy.className="vt-course-modal-body";' .
            'var ifr=document.createElement("iframe");' .
            'ifr.id="vt-popup-iframe-"+cmid;' .
            'ifr.src="about:blank";' .
            'ifr.setAttribute("allowfullscreen","true");' .
            'ifr.setAttribute("allow","autoplay; fullscreen");' .
            'bdy.appendChild(ifr);' .
            'dlg.appendChild(hdr);' .
            'dlg.appendChild(bdy);' .
            'm.appendChild(dlg);' .
            'document.body.appendChild(m);' .
            '}else if(m.parentNode!==document.body){' .
            'document.body.appendChild(m);' .
            '}' .
            'var t=m.querySelector(".vt-course-modal-title");' .
            'if(t)t.textContent=finalTitle;' .
            'var f=m.querySelector("iframe")||document.getElementById("vt-popup-iframe-"+cmid);' .
            'if(f)f.src=finalUrl;' .
            'm.style.display="flex";' .
            'document.body.style.overflow="hidden";' .
            'return false;' .
            '};' .
            'var findModuleLi=function(cmid){' .
            'var el=document.getElementById("module-"+cmid);' .
            'if(el)return el;' .
            'var list=document.querySelectorAll("li.activity.videotrack");' .
            'for(var i=0;i<list.length;i++){' .
            'if(list[i].dataset&&String(list[i].dataset.cmid)===String(cmid))return list[i];' .
            '}' .
            'return null;' .
            '};' .
            'var upgradeTilesSubtiles=function(){' .
            'if(!window.vtCourseItems)return;' .
            'var isEditing=document.body.classList.contains("editing");' .
            'Object.keys(window.vtCourseItems).forEach(function(cmid){' .
            'var cfg=window.vtCourseItems[cmid];' .
            'var li=findModuleLi(cmid);' .
            'if(!li)return;' .
            'if(!li.classList.contains("subtile")&&!li.classList.contains("vt-tiles-fullwidth-row")){' .
            'if(cfg.mode===2){' .
            'li.classList.remove("vt-mode-card-popup");' .
            'if(!li.classList.contains("vt-mode-inline-embed"))li.classList.add("vt-mode-inline-embed");' .
            '}else if(cfg.mode===1){' .
            'li.classList.remove("vt-mode-inline-embed");' .
            'if(!li.classList.contains("vt-mode-card-popup"))li.classList.add("vt-mode-card-popup");' .
            '}else{' .
            'li.classList.remove("vt-mode-inline-embed","vt-mode-card-popup");' .
            '}' .
            'return;' .
            '}' .
            'if(cfg.mode===0){' .
            'li.classList.remove("vt-enhanced-subtile","vt-mode-card-popup","vt-mode-inline-embed");' .
            'delete li.dataset.vtUpgraded;' .
            'var oldTw=li.querySelector(".vt-subtile-thumb-wrap");' .
            'if(oldTw)oldTw.remove();' .
            'var oldBw=li.querySelector(".vt-subtile-progress-wrap");' .
            'if(oldBw)oldBw.remove();' .
            'var oldCard=li.querySelector(".vt-popup-tile-card, .vt-course-card, .vt-course-inline-embed");' .
            'if(oldCard)oldCard.remove();' .
            'var lnks=li.querySelectorAll("a[onclick]");' .
            'for(var k=0;k<lnks.length;k++){' .
            'if((lnks[k].getAttribute("onclick")||"").indexOf("videotrackOpenPopup")!==-1){' .
            'lnks[k].removeAttribute("onclick");' .
            '}' .
            '}' .
            'return;' .
            '}' .
            'if(isEditing||li.dataset.vtUpgraded==="1")return;' .
            'if(cfg.mode===2){' .
            'li.dataset.vtUpgraded="1";' .
            'li.classList.remove("subtile");' .
            'li.classList.add("vt-tiles-fullwidth-row");' .
            'if(li.parentNode){li.parentNode.appendChild(li);}' .
            'var wrap=document.createElement("div");' .
            'wrap.className="vt-course-inline-embed";' .
            'var ifr=document.createElement("iframe");' .
            'ifr.id="vt-inline-iframe-"+cmid;' .
            'ifr.src=cfg.embedurl;' .
            'ifr.className="vt-course-inline-iframe";' .
            'ifr.setAttribute("allowfullscreen","true");' .
            'ifr.setAttribute("allow","autoplay; fullscreen");' .
            'ifr.setAttribute("scrolling","no");' .
            'wrap.appendChild(ifr);' .
            'li.innerHTML="";' .
            'li.appendChild(wrap);' .
            '}else if(cfg.mode===1){' .
            'li.dataset.vtUpgraded="1";' .
            'li.classList.add("vt-enhanced-subtile");' .
            'li.style.setProperty("--vt-accent",cfg.accent);' .
            'var tSec=cfg.thumbsec||2.5;' .
            'var tw=document.createElement("div");' .
            'tw.className="vt-subtile-thumb-wrap";' .
            'if(cfg.thumbtype==="image"&&cfg.thumburl){' .
            'var img=document.createElement("img");' .
            'img.className="vt-subtile-thumb-media";' .
            'img.src=cfg.thumburl;' .
            'img.alt=cfg.name;' .
            'img.loading="lazy";' .
            'img.onerror=function(){this.style.display="none";tw.classList.add("vt-subtile-thumb-fallback");};' .
            'tw.appendChild(img);' .
            '}else if(cfg.thumbtype==="video"&&cfg.thumburl){' .
            'var vid=document.createElement("video");' .
            'vid.className="vt-subtile-thumb-media";' .
            'vid.src=cfg.thumburl.indexOf("#")===-1?(cfg.thumburl+"#t="+tSec):cfg.thumburl;' .
            'vid.muted=true;' .
            'vid.playsInline=true;' .
            'vid.preload="metadata";' .
            'vid.setAttribute("muted","");' .
            'vid.setAttribute("playsinline","");' .
            'vid.addEventListener("loadeddata",function(){try{if(this.currentTime<0.2)this.currentTime=tSec;}catch(e){}});' .
            'tw.appendChild(vid);' .
            '}else{' .
            'tw.classList.add("vt-subtile-thumb-fallback");' .
            '}' .
            'var ov=document.createElement("div");' .
            'ov.className="vt-subtile-thumb-overlay";' .
            'var pb=document.createElement("span");' .
            'pb.className="vt-subtile-play-badge";' .
            'var pbi=document.createElement("i");' .
            'pbi.className="fa fa-play";' .
            'pb.appendChild(pbi);' .
            'ov.appendChild(pb);' .
            'tw.appendChild(ov);' .
            'li.appendChild(tw);' .
            'var bar=document.createElement("div");' .
            'bar.className="vt-subtile-progress-wrap";' .
            'var meta=document.createElement("div");' .
            'meta.className="vt-subtile-progress-meta";' .
            'var sp=document.createElement("span");' .
            'sp.className="vt-subtile-video-title";' .
            'sp.textContent=cfg.name;' .
            'sp.title=cfg.name;' .
            'var st=document.createElement("strong");' .
            'st.textContent=cfg.pct+"%";' .
            'meta.appendChild(sp);' .
            'meta.appendChild(st);' .
            'var tr=document.createElement("div");' .
            'tr.className="vt-subtile-progress-track";' .
            'var fl=document.createElement("div");' .
            'fl.className="vt-subtile-progress-fill";' .
            'fl.style.width=cfg.pct+"%";' .
            'tr.appendChild(fl);' .
            'bar.appendChild(meta);' .
            'bar.appendChild(tr);' .
            'li.appendChild(bar);' .
            '}' .
            '});' .
            '};' .
            'document.addEventListener("click",function(ev){' .
            'if(ev.target.closest(".vt-course-modal-close")||ev.target.classList.contains("vt-course-modal-backdrop")){' .
            'ev.preventDefault();' .
            'ev.stopPropagation();' .
            'window.videotrackClosePopup();' .
            'return;' .
            '}' .
            'if(!window.vtCourseItems||document.body.classList.contains("editing"))return;' .
            'var li=ev.target.closest("li.activity.videotrack");' .
            'if(!li)return;' .
            'if(ev.target.closest(".activity-actions, .editing, .dropdown, ' .
            '.cm-edit-action, .completioncheckbox, [data-action]"))return;' .
            'var cmid=0;' .
            'if(li.id&&li.id.indexOf("module-")===0){cmid=parseInt(li.id.replace("module-",""),10);}' .
            'if(!cmid&&li.dataset&&li.dataset.cmid){cmid=parseInt(li.dataset.cmid,10);}' .
            'if(!cmid||!window.vtCourseItems[cmid])return;' .
            'var itemCfg=window.vtCourseItems[cmid];' .
            'if(itemCfg.mode===1){' .
            'ev.preventDefault();' .
            'ev.stopPropagation();' .
            'if(ev.stopImmediatePropagation)ev.stopImmediatePropagation();' .
            'window.videotrackOpenPopup(cmid);' .
            '}else if(itemCfg.mode===0&&li.classList.contains("subtile")){' .
            'ev.preventDefault();' .
            'ev.stopPropagation();' .
            'if(ev.stopImmediatePropagation)ev.stopImmediatePropagation();' .
            'window.location.href=itemCfg.viewurl;' .
            '}' .
            '},true);' .
            'document.addEventListener("keydown",function(ev){' .
            'if(ev.key==="Escape"||ev.keyCode===27){window.videotrackClosePopup();}' .
            '});' .
            'upgradeTilesSubtiles();' .
            'setInterval(upgradeTilesSubtiles,400);' .
            '})();';

        $PAGE->requires->js_init_code($js);
    } catch (Throwable $e) {
        // Ignore if course context is not ready.
        unset($e);
    }
}

/**
 * Hook called by Moodle on every course page load (including format_tiles) to extend course navigation.
 *
 * @param navigation_node $navigation The navigation node.
 * @param stdClass $course The course object.
 * @param context $context The course context.
 * @return void
 */
function videotrack_extend_navigation_course($navigation, $course, $context) {
    if (!empty($course->id)) {
        videotrack_inject_course_js((int)$course->id);
    }
}

/**
 * Sanitizes an external video URL, allowing only valid HTTP/HTTPS URLs without embedded credentials.
 *
 * @param string|null $url Raw URL string.
 * @return string Cleaned URL or empty string if invalid.
 */
function videotrack_sanitize_video_url(?string $url): string {
    $url = trim((string)$url);
    if ($url === '') {
        return '';
    }
    $cleaned = clean_param($url, PARAM_URL);
    if ($cleaned === '') {
        return '';
    }
    $parts = parse_url($cleaned);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !empty($parts['user'])) {
        return '';
    }
    if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
        return '';
    }
    return $cleaned;
}

/**
 * Extracts a validated 11-character YouTube video ID only when the URL host is an official YouTube domain.
 *
 * @param string $url The video URL to inspect.
 * @return string Validated 11-character YouTube ID, or empty string if not a valid YouTube URL.
 */
function videotrack_extract_youtube_id(string $url): string {
    $parts = parse_url(trim($url));
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !empty($parts['user'])) {
        return '';
    }
    if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
        return '';
    }

    $host = strtolower($parts['host']);
    $ythosts = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'youtube-nocookie.com',
        'www.youtube-nocookie.com',
    ];
    $shortlinkhosts = ['youtu.be', 'www.youtu.be'];

    if (!in_array($host, $ythosts, true) && !in_array($host, $shortlinkhosts, true)) {
        return '';
    }

    $path = $parts['path'] ?? '';
    $query = $parts['query'] ?? '';
    $ytid = '';

    if ($query !== '' && in_array($host, $ythosts, true)) {
        parse_str($query, $params);
        if (isset($params['v']) && is_string($params['v'])) {
            $ytid = $params['v'];
        }
    }

    if ($ytid === '' && $path !== '' && in_array($host, $ythosts, true)) {
        $pathparts = explode('/', trim($path, '/'));
        foreach ($pathparts as $index => $part) {
            if (in_array(strtolower($part), ['shorts', 'embed', 'v', 'live'], true)) {
                if (isset($pathparts[$index + 1])) {
                    $ytid = $pathparts[$index + 1];
                    break;
                }
            }
        }
    }

    if ($ytid === '' && $path !== '' && in_array($host, $shortlinkhosts, true)) {
        $segments = explode('/', trim($path, '/'));
        $ytid = $segments[0] ?? '';
    }

    if (preg_match('/^[A-Za-z0-9_-]{11}$/', $ytid)) {
        return $ytid;
    }

    return '';
}

/**
 * Checks whether a URL belongs strictly to an allowed HTTPS HeyGen host.
 *
 * @param string $url The URL to validate.
 * @return bool True if the URL uses HTTPS and its host is on the allowlist.
 */
function videotrack_is_allowed_heygen_url(string $url): bool {
    $parts = parse_url(trim($url));
    if (!is_array($parts)) {
        return false;
    }

    $allowed = ['app.heygen.com'];
    return !empty($parts['scheme'])
        && strtolower($parts['scheme']) === 'https'
        && empty($parts['user'])
        && (empty($parts['port']) || (int)$parts['port'] === 443)
        && !empty($parts['host'])
        && in_array(strtolower($parts['host']), $allowed, true);
}

/**
 * Checks whether a URL belongs strictly to an HTTPS Google Drive host.
 *
 * @param string $url The URL to validate.
 * @return bool True if the URL uses HTTPS and its host is exactly drive.google.com.
 */
function videotrack_is_gdrive_url(string $url): bool {
    $parts = parse_url(trim($url));
    if (!is_array($parts)) {
        return false;
    }

    return !empty($parts['scheme'])
        && strtolower($parts['scheme']) === 'https'
        && empty($parts['user'])
        && (empty($parts['port']) || (int)$parts['port'] === 443)
        && !empty($parts['host'])
        && strtolower($parts['host']) === 'drive.google.com';
}

/**
 * Initializes or refreshes a user's progress baseline on activity view and updates Moodle view completion.
 *
 * Never fabricates 100% progress or marks an activity with a positive targetpercent complete on page load.
 *
 * @param stdClass $videotrack The videotrack activity record.
 * @param stdClass $course The course record.
 * @param stdClass|cm_info $cm The course module object.
 * @param int $userid The viewing user ID.
 * @param bool $isgdrive Whether the resolved video URL is a strict HTTPS Google Drive host.
 * @param int|null $now Optional timestamp override for testing.
 * @return stdClass|null The user's videotrack_progress record, or null when no tracked baseline applies.
 */
function videotrack_handle_view_progress(
    stdClass $videotrack,
    stdClass $course,
    $cm,
    int $userid,
    bool $isgdrive,
    ?int $now = null
): ?stdClass {
    global $CFG, $DB;

    $now = $now ?? time();
    $manualtime = (int)($videotrack->manualtime ?? 0);
    $ismanualtrack = !empty($videotrack->isgdrive) && $manualtime > 0;
    $istracked = (!$isgdrive || $ismanualtrack);

    $progress = $DB->get_record('videotrack_progress', [
        'videotrackid' => $videotrack->id,
        'userid' => $userid,
    ]);

    if ($istracked) {
        if (!$progress) {
            $progress = new stdClass();
            $progress->videotrackid = $videotrack->id;
            $progress->userid = $userid;
            $progress->highestpercent = 0;
            $progress->highesttime = 0;
            $progress->iscompleted = 0;
            $progress->timecreated = $now;
            $progress->timemodified = $now;
            $progress->id = $DB->insert_record('videotrack_progress', $progress);
        } else if (
            (int)$progress->highestpercent === 0
            && (int)($progress->highesttime ?? 0) === 0
            && empty($progress->iscompleted)
        ) {
            // Refresh start timestamps for untouched baselines so stale 0% rows cannot be pre-aged.
            $progress->timecreated = $now;
            $progress->timemodified = $now;
            $DB->update_record('videotrack_progress', $progress);
        }
    }

    $isfree = ((int)$videotrack->targetpercent <= 0);
    $iscompleted = $progress ? !empty($progress->iscompleted) : false;

    require_once($CFG->libdir . '/completionlib.php');
    $completion = new completion_info($course);
    if ($completion->is_enabled($cm)) {
        $completion->set_module_viewed($cm);
        if ($iscompleted || $isfree) {
            $completion->update_state($cm, COMPLETION_COMPLETE, $userid);
        }
    }

    return $progress ?: null;
}

/**
 * Tries to extract a direct, public mp4 link from a HeyGen URL.
 *
 * @param string $url The original URL
 * @param curl|null $curlclient Optional curl instance (for unit testing/mocking)
 * @return string The mp4 URL if found, otherwise the original URL.
 */
function videotrack_extract_heygen_url($url, ?curl $curlclient = null) {
    if (!is_string($url) || !videotrack_is_allowed_heygen_url($url)) {
        return $url;
    }

    global $CFG;
    require_once($CFG->libdir . '/filelib.php');

    $curl = $curlclient ?? new curl();
    $curl->setopt([
        'CURLOPT_USERAGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 ' .
            '(KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36',
        'CURLOPT_TIMEOUT' => 10,
        'CURLOPT_FOLLOWLOCATION' => false,
        'CURLOPT_MAXREDIRS' => 0,
    ]);
    $content = $curl->get($url);

    if (is_string($content) && preg_match_all('#https://resource2[.]heygen[.]ai[^"<>]+?[.]mp4#i', $content, $matches)) {
        if (!empty($matches[0])) {
            $extracted = $matches[0][0];
            $unicodeamp = chr(92) . 'u0026';
            $extracted = str_replace($unicodeamp, '&', $extracted);
            return $extracted;
        }
    }

    return $url;
}

/**
 * Processes the video URL to extract direct links for supported platforms.
 *
 * @param string $url The original URL
 * @return string The processed URL
 */
function videotrack_process_video_url($url) {
    $url = videotrack_sanitize_video_url((string)$url);
    if ($url === '') {
        return '';
    }
    $url = videotrack_extract_heygen_url($url);

    if (videotrack_is_gdrive_url($url)) {
        $fileid = '';
        if (preg_match('#/file/d/([a-zA-Z0-9_-]+)#', $url, $matches)) {
            $fileid = $matches[1];
        } else if (preg_match('#[?&]id=([a-zA-Z0-9_-]+)#', $url, $matches)) {
            $fileid = $matches[1];
        }

        if (!empty($fileid)) {
            $url = 'https://drive.google.com/file/d/' . $fileid . '/preview';
        }
    }

    return $url;
}

/**
 * Add a new instance of the videotrack activity.
 *
 * @param stdClass $videotrack The activity instance object.
 * @param mod_videotrack_mod_form|null $mform The form.
 * @return int The ID of the new instance.
 */
function videotrack_add_instance($videotrack, $mform = null) {
    global $DB;
    videotrack_ensure_schema_columns();

    $videotrack->timecreated = time();
    $videotrack->timemodified = $videotrack->timecreated;
    $videotrack->isgdrive = !empty($videotrack->isgdrive) ? 1 : 0;
    $videotrack->focusmode = !empty($videotrack->focusmode) ? 1 : 0;
    $videotrack->accentcolor = videotrack_sanitize_accentcolor($videotrack->accentcolor ?? '');
    $videotrack->displaymode = isset($videotrack->displaymode) ? (int)$videotrack->displaymode : 0;
    $videotrack->targetpercent = isset($videotrack->targetpercent) ? (int)$videotrack->targetpercent : 0;

    if (!empty($videotrack->videourl)) {
        $videotrack->videourl = videotrack_process_video_url($videotrack->videourl);
    }

    if (isset($videotrack->manualtime_h) || isset($videotrack->manualtime_m) || isset($videotrack->manualtime_s)) {
        $h = (int)($videotrack->manualtime_h ?? 0);
        $m = (int)($videotrack->manualtime_m ?? 0);
        $s = (int)($videotrack->manualtime_s ?? 0);
        $videotrack->manualtime = ($h * 3600) + ($m * 60) + $s;
    }

    $id = $DB->insert_record('videotrack', $videotrack);

    if (!empty($videotrack->coursemodule) && $videotrack->displaymode > 0) {
        videotrack_sync_cm_showdescription((int)$videotrack->coursemodule, (int)$videotrack->displaymode);
    }

    $context = context_module::instance($videotrack->coursemodule);

    if (isset($videotrack->video)) {
        file_save_draft_area_files(
            $videotrack->video,
            $context->id,
            'mod_videotrack',
            'video',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );
    }

    if (isset($videotrack->captions)) {
        file_save_draft_area_files(
            $videotrack->captions,
            $context->id,
            'mod_videotrack',
            'captions',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );
    }

    if (isset($videotrack->transcription)) {
        file_save_draft_area_files(
            $videotrack->transcription,
            $context->id,
            'mod_videotrack',
            'transcription',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );
    }

    if (!empty($videotrack->course)) {
        rebuild_course_cache($videotrack->course, true);
    }

    return $id;
}

/**
 * Update an existing instance of the videotrack activity.
 *
 * @param stdClass $videotrack The activity instance object.
 * @param mod_videotrack_mod_form|null $mform The form.
 * @return bool True on success.
 */
function videotrack_update_instance($videotrack, $mform = null) {
    global $DB;
    videotrack_ensure_schema_columns();

    $videotrack->timemodified = time();
    $videotrack->id = $videotrack->instance;
    $videotrack->isgdrive = !empty($videotrack->isgdrive) ? 1 : 0;
    $videotrack->focusmode = !empty($videotrack->focusmode) ? 1 : 0;
    $videotrack->accentcolor = videotrack_sanitize_accentcolor($videotrack->accentcolor ?? '');
    $videotrack->displaymode = isset($videotrack->displaymode) ? (int)$videotrack->displaymode : 0;
    if (isset($videotrack->targetpercent)) {
        $videotrack->targetpercent = (int)$videotrack->targetpercent;
    }

    if (!empty($videotrack->videourl)) {
        $videotrack->videourl = videotrack_process_video_url($videotrack->videourl);
    }

    if (isset($videotrack->manualtime_h) || isset($videotrack->manualtime_m) || isset($videotrack->manualtime_s)) {
        $h = (int)($videotrack->manualtime_h ?? 0);
        $m = (int)($videotrack->manualtime_m ?? 0);
        $s = (int)($videotrack->manualtime_s ?? 0);
        $videotrack->manualtime = ($h * 3600) + ($m * 60) + $s;
    }

    $DB->update_record('videotrack', $videotrack);

    if (!empty($videotrack->coursemodule) && $videotrack->displaymode > 0) {
        videotrack_sync_cm_showdescription((int)$videotrack->coursemodule, (int)$videotrack->displaymode);
    }

    $context = context_module::instance($videotrack->coursemodule);

    if (isset($videotrack->video)) {
        file_save_draft_area_files(
            $videotrack->video,
            $context->id,
            'mod_videotrack',
            'video',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );
    }

    if (isset($videotrack->captions)) {
        file_save_draft_area_files(
            $videotrack->captions,
            $context->id,
            'mod_videotrack',
            'captions',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );
    }

    if (isset($videotrack->transcription)) {
        file_save_draft_area_files(
            $videotrack->transcription,
            $context->id,
            'mod_videotrack',
            'transcription',
            0,
            ['subdirs' => 0, 'maxfiles' => 1]
        );
    }

    if (!empty($videotrack->course)) {
        rebuild_course_cache($videotrack->course, true);
    }

    return true;
}

/**
 * Delete an instance of the videotrack activity.
 *
 * @param int $id The ID of the instance.
 * @return bool True on success.
 */
function videotrack_delete_instance($id) {
    global $DB;
    if (!$videotrack = $DB->get_record('videotrack', ['id' => $id])) {
        return true;
    }

    $DB->delete_records('videotrack_progress', ['videotrackid' => $videotrack->id]);
    $DB->delete_records('videotrack_reactions', ['videotrackid' => $videotrack->id]);

    $cm = get_coursemodule_from_instance('videotrack', $id);
    if ($cm) {
        $context = context_module::instance($cm->id);
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'mod_videotrack', 'video');
        $fs->delete_area_files($context->id, 'mod_videotrack', 'captions');
        $fs->delete_area_files($context->id, 'mod_videotrack', 'transcription');
    }

    $DB->delete_records('videotrack', ['id' => $videotrack->id]);
    return true;
}

/**
 * Converts SubRip (.srt) subtitle content into WebVTT (.vtt) format on the fly.
 *
 * @param string $srtcontent Raw SRT file content.
 * @return string Valid WebVTT content.
 */
function videotrack_convert_srt_to_vtt(string $srtcontent): string {
    $bom = chr(0xEF) . chr(0xBB) . chr(0xBF);
    if (strpos($srtcontent, $bom) === 0) {
        $srtcontent = substr($srtcontent, 3);
    }
    $cr = chr(13);
    $lf = chr(10);
    $srtcontent = str_replace([$cr . $lf, $cr], $lf, $srtcontent);
    $vttbody = preg_replace(
        '/([0-9]{2}:[0-9]{2}:[0-9]{2}),([0-9]{3})[ ]*-->[ ]*([0-9]{2}:[0-9]{2}:[0-9]{2}),([0-9]{3})/',
        '$1.$2 --> $3.$4',
        $srtcontent
    );
    return 'WEBVTT' . $lf . $lf . ltrim($vttbody);
}

/**
 * Normalizes plain-text transcription content from an uploaded .txt file into clean UTF-8 text.
 *
 * Caps input at 512 KB, strips UTF-8/UTF-16 BOMs, converts UTF-16 or Windows-1252 text to UTF-8,
 * removes NUL bytes, and normalizes line endings.
 *
 * @param string $rawcontent Raw file content.
 * @return string Clean UTF-8 plain-text transcription, or empty string if blank.
 */
function videotrack_prepare_transcription_text(string $rawcontent): string {
    if ($rawcontent === '') {
        return '';
    }

    // Cap raw input to 512 KB to avoid excessive memory usage on oversized uploads.
    if (strlen($rawcontent) > 524288) {
        $rawcontent = substr($rawcontent, 0, 524288);
    }

    $utf8bom = chr(0xEF) . chr(0xBB) . chr(0xBF);
    $utf16bebom = chr(0xFE) . chr(0xFF);
    $utf16lebom = chr(0xFF) . chr(0xFE);

    if (strpos($rawcontent, $utf8bom) === 0) {
        $rawcontent = substr($rawcontent, 3);
    } else if (strpos($rawcontent, $utf16bebom) === 0) {
        $rawcontent = substr($rawcontent, 2);
        if (class_exists('core_text')) {
            $rawcontent = core_text::convert($rawcontent, 'utf-16be', 'utf-8');
        } else if (function_exists('iconv')) {
            $converted = iconv('UTF-16BE', 'UTF-8//IGNORE', $rawcontent);
            if ($converted !== false) {
                $rawcontent = $converted;
            }
        }
    } else if (strpos($rawcontent, $utf16lebom) === 0) {
        $rawcontent = substr($rawcontent, 2);
        if (class_exists('core_text')) {
            $rawcontent = core_text::convert($rawcontent, 'utf-16le', 'utf-8');
        } else if (function_exists('iconv')) {
            $converted = iconv('UTF-16LE', 'UTF-8//IGNORE', $rawcontent);
            if ($converted !== false) {
                $rawcontent = $converted;
            }
        }
    }

    if (preg_match('//u', $rawcontent) !== 1) {
        if (class_exists('core_text')) {
            $rawcontent = core_text::convert($rawcontent, 'windows-1252', 'utf-8');
        } else if (function_exists('iconv')) {
            $converted = iconv('WINDOWS-1252', 'UTF-8//IGNORE', $rawcontent);
            if ($converted !== false) {
                $rawcontent = $converted;
            }
        }
    }

    $rawcontent = str_replace(chr(0), '', $rawcontent);
    $cr = chr(13);
    $lf = chr(10);
    $rawcontent = str_replace([$cr . $lf, $cr], $lf, $rawcontent);
    $rawcontent = (string)preg_replace('/\n{3,}/', $lf . $lf, $rawcontent);

    return trim($rawcontent);
}

/**
 * Serves the files from the videotrack file areas.
 *
 * @param stdClass $course The course object.
 * @param stdClass $cm The course module object.
 * @param context $context The context.
 * @param string $filearea The file area.
 * @param array $args The arguments.
 * @param bool $forcedownload Whether to force download.
 * @param array $options Options.
 * @return bool False if file not found, otherwise does not return.
 */
function mod_videotrack_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel != CONTEXT_MODULE) {
        return false;
    }
    try {
        require_login($course, true, $cm, false, true);
    } catch (require_login_exception $e) {
        unset($e);
        return false;
    }
    if (!has_capability('mod/videotrack:view', $context)) {
        return false;
    }
    if (!in_array($filearea, ['video', 'captions', 'transcription'], true)) {
        return false;
    }

    $itemid = (int)array_shift($args);

    if (empty($args)) {
        return false;
    }

    $filename = array_pop($args);
    $filepath = empty($args) ? '/' : '/' . implode('/', $args) . '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'mod_videotrack', $filearea, $itemid, $filepath, $filename);

    if (!$file || $file->is_directory()) {
        return false;
    }

    if ($filearea === 'captions' && strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'srt') {
        $vttcontent = videotrack_convert_srt_to_vtt($file->get_content());
        send_file($vttcontent, pathinfo($filename, PATHINFO_FILENAME) . '.vtt', 0, 0, true, false, 'text/vtt; charset=utf-8');
        return true;
    }

    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * Indicates API features that the videotrack supports.
 *
 * @param string $feature The feature to check.
 * @return mixed True if supported, null if unknown.
 */
function videotrack_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_SHOW_DESCRIPTION:
            return true;
        case FEATURE_COMPLETION_TRACKS_VIEWS:
            return true;
        case FEATURE_COMPLETION_HAS_RULES:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return false;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_CONTENT;
        default:
            return null;
    }
}

/**
 * Callback used by Moodle course cache (modinfo) to populate custom completion rules and display mode.
 *
 * @param stdClass $coursemodule The coursemodule object.
 * @return cached_cm_info|false
 */
function videotrack_get_coursemodule_info($coursemodule) {
    global $DB;

    $dbparams = ['id' => $coursemodule->instance];
    if (!$videotrack = $DB->get_record('videotrack', $dbparams)) {
        return false;
    }

    $displaymode = isset($videotrack->displaymode) ? (int)$videotrack->displaymode : 0;

    if ($displaymode > 0 && empty($coursemodule->showdescription)) {
        videotrack_sync_cm_showdescription((int)$coursemodule->id, $displaymode);
        $coursemodule->showdescription = 1;
    }

    $result = new cached_cm_info();
    $result->name = $videotrack->name;

    if ($coursemodule->showdescription && trim((string)$videotrack->intro) !== '') {
        $result->content = format_module_intro('videotrack', $videotrack, $coursemodule->id, false);
    }

    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC && (int)$videotrack->targetpercent > 0) {
        $result->customdata['customcompletionrules']['targetpercent'] = (int)$videotrack->targetpercent;
    }

    $result->customdata['displaymode'] = $displaymode;

    if ($displaymode === 1) {
        $popupurl = (new moodle_url('/mod/videotrack/view.php', ['id' => $coursemodule->id, 'inpopup' => 1]))->out(false);
        $result->onclick = 'if(window.videotrackOpenPopup){return window.videotrackOpenPopup(' .
            (int)$coursemodule->id . ',"' . s($popupurl) . '",this.textContent||"");}';
    }

    return $result;
}

/**
 * Alias for videotrack_get_coursemodule_info.
 *
 * @param stdClass $coursemodule The coursemodule object.
 * @return cached_cm_info|false
 */
function mod_videotrack_get_coursemodule_info($coursemodule) {
    return videotrack_get_coursemodule_info($coursemodule);
}

/**
 * Dynamic course module info callback (Moodle allows $cm->set_on_click and set_extra_classes here).
 *
 * @param cm_info $cm Course module info object.
 * @return void
 */
function videotrack_cm_info_dynamic(cm_info $cm) {
    $customdata = $cm->customdata;
    $displaymode = (is_array($customdata) && isset($customdata['displaymode'])) ? (int)$customdata['displaymode'] : 0;
    if ($displaymode === 1) {
        $cm->set_extra_classes('vt-mode-card-popup');
        $popupurl = (new moodle_url('/mod/videotrack/view.php', ['id' => $cm->id, 'inpopup' => 1]))->out(false);
        $cm->set_on_click(
            'if(window.videotrackOpenPopup){return window.videotrackOpenPopup(' .
            (int)$cm->id . ',"' . s($popupurl) . '",this.textContent||"");}'
        );
    } else if ($displaymode === 2) {
        $cm->set_extra_classes('vt-mode-inline-embed');
    }
}

/**
 * Renders the custom course page view when displaymode is 1 (Card + Popup) or 2 (Embedded player on course page).
 * Only calls $cm->set_content() as required by Moodle's cm_info API.
 *
 * @param cm_info $cm Course module info object.
 * @return void
 */
function videotrack_cm_info_view(cm_info $cm) {
    global $DB, $USER;

    if (!$cm->uservisible) {
        return;
    }

    $videotrack = $DB->get_record('videotrack', ['id' => $cm->instance]);
    if (!$videotrack) {
        return;
    }

    videotrack_inject_course_js((int)$cm->course);

    $displaymode = isset($videotrack->displaymode) ? (int)$videotrack->displaymode : 0;
    if ($displaymode === 0) {
        return;
    }

    $rawaccent = videotrack_sanitize_accentcolor($videotrack->accentcolor ?? '');
    $accent = ($rawaccent !== '') ? $rawaccent : '#0ea5e9';
    $introhtml = ($cm->showdescription && trim((string)$videotrack->intro) !== '')
        ? format_module_intro('videotrack', $videotrack, $cm->id, false)
        : '';

    if ($displaymode === 1) {
        // Mode 1: Exact format_tiles style Thumbnail Card that opens the player in a modal popup.
        $progress = $DB->get_record('videotrack_progress', ['videotrackid' => $videotrack->id, 'userid' => $USER->id]);
        $pct = $progress ? (int)$progress->highestpercent : 0;
        $thumbsec = ($progress && !empty($progress->highesttime) && (float)$progress->highesttime > 1.5)
            ? round((float)$progress->highesttime, 1)
            : 2.5;
        $popupurl = (new moodle_url('/mod/videotrack/view.php', ['id' => $cm->id, 'inpopup' => 1]))->out(false);
        $modalid = 'vt-popup-modal-' . (int)$cm->id;
        $iframeid = 'vt-popup-iframe-' . (int)$cm->id;
        $cleanname = format_string($videotrack->name);
        $safetitleattr = s($cleanname);
        $thumbinfo = videotrack_resolve_subtile_thumb($videotrack, (int)$cm->id);
        $thumbtype = $thumbinfo['thumbtype'];
        $thumburl = $thumbinfo['thumburl'];

        $thumbmediahtml = '';
        $thumbfallbackclass = '';
        if ($thumbtype === 'image' && $thumburl !== '') {
            $thumbmediahtml = '<img class="vt-subtile-thumb-media" src="' . s($thumburl) . '" ' .
                'alt="' . $safetitleattr . '" loading="lazy" data-fb="vt-subtile-thumb-fallback" ' .
                'onerror="this.hidden=true;this.parentNode.classList.add(this.dataset.fb);">';
        } else if ($thumbtype === 'video' && $thumburl !== '') {
            $videosrc = (strpos($thumburl, '#') === false) ? ($thumburl . '#t=' . $thumbsec) : $thumburl;
            $thumbmediahtml = '<video class="vt-subtile-thumb-media" src="' . s($videosrc) . '" ' .
                'muted playsinline preload="metadata" ' .
                'onloadeddata="try{if(this.currentTime<0.2)this.currentTime=' . $thumbsec . ';}catch(e){}"></video>';
        } else {
            $thumbfallbackclass = ' vt-subtile-thumb-fallback';
        }

        $html = $introhtml;
        $html .= '<div class="vt-popup-tile-card vt-course-card" style="--vt-accent: ' . s($accent) . ';" ' .
            'data-cmid="' . (int)$cm->id . '" data-modal="' . s($modalid) . '" data-iframe="' . s($iframeid) . '" ' .
            'data-src="' . s($popupurl) . '" data-title="' . $safetitleattr . '" ' .
            'onclick="if(window.videotrackOpenPopup){' .
            'return window.videotrackOpenPopup(this.dataset.cmid,this.dataset.src,this.dataset.title);}' .
            'return false;">';
        $html .= '  <div class="vt-popup-tile-thumb vt-course-card-thumb' . $thumbfallbackclass . '">';
        $html .= $thumbmediahtml;
        $html .= '    <div class="vt-subtile-thumb-overlay">';
        $html .= '      <span class="vt-subtile-play-badge"><i class="fa fa-play"></i></span>';
        $html .= '    </div>';
        $html .= '  </div>';
        $html .= '  <div class="vt-popup-tile-footer vt-course-card-footer">';
        $html .= '    <div class="vt-course-card-progress-top">';
        $html .= '      <span class="vt-course-card-video-title" title="' . $safetitleattr . '">' . $cleanname . '</span>';
        $html .= '      <strong>' . $pct . '%</strong>';
        $html .= '    </div>';
        $html .= '    <div class="vt-course-card-bar"><div style="width:' . $pct . '%;background:' . s($accent) . ';"></div></div>';
        $html .= '  </div>';
        $html .= '</div>';

        // Lightweight Modal Overlay for Popup Player.
        $html .= '<div id="' . $modalid . '" class="vt-course-modal-backdrop" style="display:none;" ' .
            'onclick="if(event.target===this&&window.videotrackClosePopup){window.videotrackClosePopup();}">';
        $html .= '  <div class="vt-course-modal-dialog">';
        $html .= '    <div class="vt-course-modal-header">';
        $html .= '      <span class="vt-course-modal-title">' . $cleanname . '</span>';
        $html .= '      <button type="button" class="vt-course-modal-close" ' .
            'onclick="if(window.videotrackClosePopup){window.videotrackClosePopup();}">&times;</button>';
        $html .= '    </div>';
        $html .= '    <div class="vt-course-modal-body">';
        $html .= '      <iframe id="' . $iframeid . '" src="about:blank" ' .
            'allowfullscreen="true" allow="autoplay; fullscreen"></iframe>';
        $html .= '    </div>';
        $html .= '  </div>';
        $html .= '</div>';

        $cm->set_content($html, true);
    } else if ($displaymode === 2) {
        // Mode 2: Player embedded directly on the course page via isolated responsive iframe.
        $embedurl = (new moodle_url('/mod/videotrack/view.php', ['id' => $cm->id, 'embed' => 1]))->out(false);
        $iframeid = 'vt-inline-iframe-' . (int)$cm->id;

        $html = $introhtml;
        $html .= '<div class="vt-course-inline-embed">';
        $html .= '  <iframe id="' . $iframeid . '" src="' . s($embedurl) . '" class="vt-course-inline-iframe" ' .
            'data-card=".videotrack-card" data-unit="px" ' .
            'onload="try{var d=this.contentWindow.document;var c=d.querySelector(this.dataset.card);' .
            'var r=c?c.getBoundingClientRect():null;' .
            'var h=r?Math.ceil(r.bottom)+20:Math.max(d.body.scrollHeight,d.documentElement.scrollHeight);' .
            'if(h>250)this.style.height=h+this.dataset.unit;}catch(e){}" ' .
            'allowfullscreen="true" allow="autoplay; fullscreen" scrolling="no"></iframe>';
        $html .= '</div>';

        $cm->set_content($html, true);
    }
}

/**
 * Extends settings secondary course/activity navigation (tabs) with report.php for teachers.
 *
 * @param settings_navigation $settingsnav The settings navigation object.
 * @param navigation_node|null $node The navigation node.
 */
function videotrack_extend_settings_navigation(settings_navigation $settingsnav, ?navigation_node $node = null) {
    global $PAGE;
    $cm = $PAGE->cm;

    if (!$cm || !$node) {
        return;
    }

    $context = context_module::instance($cm->id);
    if (has_capability('mod/videotrack:viewreport', $context)) {
        $url = new moodle_url('/mod/videotrack/report.php', ['id' => $cm->id]);

        $reportnode = $node->add(
            get_string('report', 'mod_videotrack'),
            $url,
            navigation_node::TYPE_SETTING,
            null,
            'videotrackreport',
            new pix_icon('i/report', '')
        );

        $reportnode->showinflatnavigation = true;
    }
}
