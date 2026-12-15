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
 * Loads all videotrack_progress rows for a user in a course in a single query, cached per request.
 *
 * @param int $courseid Course ID.
 * @param int $userid User ID.
 * @return array Progress records keyed by videotrack instance ID.
 */
function videotrack_get_course_progress_map(int $courseid, int $userid): array {
    global $DB;
    static $cache = [];

    if ($courseid <= 0 || $userid <= 0) {
        return [];
    }

    $cachekey = $courseid . ':' . $userid;
    if (array_key_exists($cachekey, $cache)) {
        return $cache[$cachekey];
    }

    $sql = "SELECT vp.videotrackid, vp.highestpercent, vp.highesttime, vp.iscompleted
              FROM {videotrack_progress} vp
              JOIN {videotrack} v ON v.id = vp.videotrackid
             WHERE v.course = :courseid AND vp.userid = :userid";
    $cache[$cachekey] = $DB->get_records_sql($sql, [
        'courseid' => $courseid,
        'userid' => $userid,
    ]);

    return $cache[$cachekey];
}

/**
 * Resolves cached customdata for a course module, falling back to DB only if cache predates an upgrade.
 *
 * @param cm_info $cm Course module info.
 * @return array Normalized card metadata array.
 */
function videotrack_resolve_cm_card_metadata(cm_info $cm): array {
    global $DB;

    $custom = is_array($cm->customdata) ? $cm->customdata : [];
    $mode = isset($custom['displaymode']) ? (int)$custom['displaymode'] : 0;

    if (isset($custom['accentcolor']) && isset($custom['thumbtype']) && isset($custom['thumburl'])) {
        $rawaccent = videotrack_sanitize_accentcolor((string)$custom['accentcolor']);
        return [
            'mode' => $mode,
            'accent' => ($rawaccent !== '') ? $rawaccent : '#0ea5e9',
            'thumbtype' => (string)$custom['thumbtype'],
            'thumburl' => (string)$custom['thumburl'],
        ];
    }

    $vt = $DB->get_record('videotrack', ['id' => $cm->instance]);
    if (!$vt) {
        return [
            'mode' => $mode,
            'accent' => '#0ea5e9',
            'thumbtype' => 'none',
            'thumburl' => '',
        ];
    }

    $mode = isset($vt->displaymode) ? (int)$vt->displaymode : $mode;
    $rawaccent = videotrack_sanitize_accentcolor($vt->accentcolor ?? '');
    $thumbinfo = ($mode === 1)
        ? videotrack_resolve_subtile_thumb($vt, (int)$cm->id)
        : ['thumbtype' => 'none', 'thumburl' => ''];

    return [
        'mode' => $mode,
        'accent' => ($rawaccent !== '') ? $rawaccent : '#0ea5e9',
        'thumbtype' => $thumbinfo['thumbtype'],
        'thumburl' => $thumbinfo['thumburl'],
    ];
}

/**
 * Initializes the course-level AMD helper (mod_videotrack/course) for Popup Modal, Inline Embed, and format_tiles.
 *
 * @param int $courseid The course ID.
 * @return void
 */
function videotrack_inject_course_js(int $courseid): void {
    global $PAGE, $USER;

    static $injected = [];
    if (!empty($injected[$courseid]) || !isset($PAGE) || $courseid <= 0) {
        return;
    }

    try {
        $modinfo = get_fast_modinfo($courseid);
        $cms = $modinfo->get_instances_of('videotrack');
        if (empty($cms)) {
            return;
        }

        $progressmap = videotrack_get_course_progress_map($courseid, (int)($USER->id ?? 0));
        $compactitems = [];

        foreach ($cms as $instanceid => $cminfo) {
            if (!$cminfo->uservisible) {
                continue;
            }
            $meta = videotrack_resolve_cm_card_metadata($cminfo);
            $prog = $progressmap[$instanceid] ?? null;
            $pct = $prog ? (int)$prog->highestpercent : 0;
            $lastsec = ($prog && !empty($prog->highesttime) && (float)$prog->highesttime > 1.5)
                ? round((float)$prog->highesttime, 1)
                : 2.5;
            $title = core_text::substr($cminfo->get_formatted_name(), 0, 120);

            $compactitems[] = [
                (int)$cminfo->id,
                (int)$meta['mode'],
                $title,
                $meta['accent'],
                $pct,
                $lastsec,
                $meta['thumbtype'],
                $meta['thumburl'],
            ];
        }

        if (empty($compactitems)) {
            return;
        }

        $injected[$courseid] = true;
        $viewbaseurl = (new moodle_url('/mod/videotrack/view.php'))->out(false);

        // Dispatch in small batches so js_call_amd arguments always remain well below Moodle's 1 KB limit.
        $batch = [];
        foreach ($compactitems as $entry) {
            $candidate = array_merge($batch, [$entry]);
            if (!empty($batch) && strlen((string)json_encode([$viewbaseurl, $candidate])) > 900) {
                $PAGE->requires->js_call_amd('mod_videotrack/course', 'init', [$viewbaseurl, $batch]);
                $batch = [$entry];
            } else {
                $batch = $candidate;
            }
        }
        if (!empty($batch)) {
            $PAGE->requires->js_call_amd('mod_videotrack/course', 'init', [$viewbaseurl, $batch]);
        }
    } catch (Throwable $e) {
        // Ignore if course context is not ready.
        unset($e);
    }
}

/**
 * Hook called by Moodle when building course navigation; initializes course AMD only on course/section view pages.
 *
 * @param navigation_node $navigation The navigation node.
 * @param stdClass $course The course object.
 * @param context $context The course context.
 * @return void
 */
function videotrack_extend_navigation_course($navigation, $course, $context) {
    global $PAGE;

    if (empty($course->id) || !isset($PAGE)) {
        return;
    }

    $pagetype = (string)($PAGE->pagetype ?? '');
    if (strpos($pagetype, 'course-view-') === 0 || strpos($pagetype, 'section-view-') === 0) {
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

    $videotrackid = (int)$videotrack->id;
    $progress = \mod_videotrack\local\progress_lock::read($videotrackid, $userid);

    if ($istracked) {
        if (!$progress) {
            // Create the first row under the learner's lock, which a save of another tab may hold.
            $lock = \mod_videotrack\local\progress_lock::acquire(
                $videotrackid,
                $userid,
                \mod_videotrack\local\progress_lock::VIEW_TIMEOUT
            );
            if ($lock) {
                try {
                    $progress = \mod_videotrack\local\progress_lock::read($videotrackid, $userid);
                    if (!$progress) {
                        $progress = new stdClass();
                        $progress->videotrackid = $videotrackid;
                        $progress->userid = $userid;
                        $progress->highestpercent = 0;
                        $progress->highesttime = 0;
                        $progress->iscompleted = 0;
                        $progress->timecreated = $now;
                        $progress->timemodified = $now;
                        $progress->id = $DB->insert_record('videotrack_progress', $progress);
                    }
                } finally {
                    $lock->release();
                }
            }
        } else if (
            (int)$progress->highestpercent === 0
            && (int)($progress->highesttime ?? 0) === 0
            && empty($progress->iscompleted)
        ) {
            // Refresh start timestamps for untouched baselines so stale 0% rows cannot be pre-aged.
            // The condition is repeated in the statement: a save of another tab may have stored
            // progress since the read, and that row is no longer untouched.
            $DB->execute(
                'UPDATE {videotrack_progress}
                    SET timecreated = :timecreated, timemodified = :timemodified
                  WHERE id = :id AND highestpercent = 0 AND highesttime = 0 AND iscompleted = 0',
                ['timecreated' => $now, 'timemodified' => $now, 'id' => $progress->id]
            );
            $progress = \mod_videotrack\local\progress_lock::read($videotrackid, $userid);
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
        'CURLOPT_SSL_VERIFYPEER' => true,
        'CURLOPT_SSL_VERIFYHOST' => 2,
        'CURLOPT_TIMEOUT' => 10,
        'CURLOPT_FOLLOWLOCATION' => false,
        'CURLOPT_MAXREDIRS' => 0,
    ]);
    $content = $curl->get($url);

    if (
        is_string($content)
        && preg_match_all('#https://resource2[.]heygen[.]ai/[^"\'<>\s]+?[.]mp4(?:[?][^"\'<>\s]*)?#i', $content, $matches)
    ) {
        foreach ($matches[0] as $candidate) {
            $decoded = str_replace('\u0026', '&', $candidate);
            $sanitized = videotrack_sanitize_video_url($decoded);
            if ($sanitized === '') {
                continue;
            }
            $parts = parse_url($sanitized);
            if (
                is_array($parts)
                && strtolower($parts['scheme'] ?? '') === 'https'
                && strtolower($parts['host'] ?? '') === 'resource2.heygen.ai'
                && empty($parts['user'])
                && (empty($parts['port']) || (int)$parts['port'] === 443)
            ) {
                return $sanitized;
            }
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

    if (trim((string)($videotrack->videourl ?? '')) === '' && empty($videotrack->isgdrive)) {
        $detected = videotrack_detect_local_video_duration($context->id);
        if ($detected > 0 && (int)($videotrack->manualtime ?? 0) !== $detected) {
            $videotrack->manualtime = $detected;
            $DB->set_field('videotrack', 'manualtime', $detected, ['id' => $id]);
        }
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

    if (trim((string)($videotrack->videourl ?? '')) === '' && empty($videotrack->isgdrive)) {
        $detected = videotrack_detect_local_video_duration($context->id);
        if ($detected > 0 && (int)($videotrack->manualtime ?? 0) !== $detected) {
            $videotrack->manualtime = $detected;
            $DB->set_field('videotrack', 'manualtime', $detected, ['id' => $videotrack->id]);
        }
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
        $vttname = pathinfo($filename, PATHINFO_FILENAME) . '.vtt';
        send_file($vttcontent, $vttname, null, 0, true, false, 'text/vtt; charset=utf-8');
        return true;
    }

    send_stored_file($file, null, 0, $forcedownload, $options);
}

/**
 * Indicates API features that the videotrack supports.
 *
 * @param string $feature The feature to check.
 * @return mixed True if supported, null if unknown.
 */
function videotrack_supports($feature) {
    switch ($feature) {
        case FEATURE_GROUPS:
            return true;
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
 * Returns active enrolled users visible in the progress report, enforcing separate-groups mode.
 *
 * @param context_module $context Module context.
 * @param stdClass|cm_info $cm Course module object.
 * @param array $allprogress Progress records indexed by userid.
 * @param int|null $groupoverride Optional explicit group ID override (null resolves via groups_get_activity_group).
 * @return array Filtered user records.
 */
function videotrack_get_report_users(
    context_module $context,
    $cm,
    array $allprogress,
    ?int $groupoverride = null
): array {
    $groupmode = groups_get_activity_groupmode($cm);
    $currentgroup = ($groupoverride !== null) ? $groupoverride : (int)groups_get_activity_group($cm, true);

    if (
        $groupmode == SEPARATEGROUPS
        && empty($currentgroup)
        && !has_capability('moodle/site:accessallgroups', $context)
    ) {
        return [];
    }

    $userfields = 'u.id, u.picture, u.firstname, u.lastname, u.firstnamephonetic, ' .
        'u.lastnamephonetic, u.middlename, u.alternatename, u.imagealt, u.email';
    if (class_exists(\core_user\fields::class)) {
        $userfields = \core_user\fields::for_userpic()
            ->including('firstname', 'lastname')
            ->get_sql('u', false, '', '', false)
            ->selects;
    }

    $users = get_enrolled_users(
        $context,
        'mod/videotrack:view',
        (int)$currentgroup,
        $userfields,
        null,
        0,
        0,
        true
    );

    if (empty($users)) {
        return [];
    }

    $staffmanage = get_users_by_capability($context, 'moodle/course:manageactivities', 'u.id');
    $staffreport = get_users_by_capability($context, 'mod/videotrack:viewreport', 'u.id');

    foreach ($users as $key => $user) {
        if (isset($staffmanage[$user->id]) || isset($staffreport[$user->id])) {
            $hasactiveprogress = isset($allprogress[$user->id]) && (int)$allprogress[$user->id]->highestpercent > 0;
            if (!$hasactiveprogress) {
                unset($users[$key]);
            }
        }
    }

    return $users;
}

/**
 * Reads the duration in whole seconds from a locally uploaded video file (ISO BMFF MP4/MOV/M4V or WebM/MKV).
 *
 * @param int $contextid Module context ID.
 * @return int Detected duration in seconds (> 0), or 0 if unavailable.
 */
function videotrack_detect_local_video_duration(int $contextid): int {
    return videotrack_detect_area_video_duration($contextid, 'mod_videotrack', 'video', 0);
}

/**
 * Reads the duration in whole seconds from the first readable video file in a Moodle file area.
 *
 * @param int $contextid Context ID owning the file area.
 * @param string $component Component name (e.g. mod_videotrack or user).
 * @param string $filearea File area name (e.g. video or draft).
 * @param int $itemid Item ID within the file area.
 * @return int Detected duration in seconds (> 0), or 0 if unavailable.
 */
function videotrack_detect_area_video_duration(
    int $contextid,
    string $component = 'mod_videotrack',
    string $filearea = 'video',
    int $itemid = 0
): int {
    $fs = get_file_storage();
    $files = $fs->get_area_files($contextid, $component, $filearea, $itemid, 'sortorder', false);
    if (empty($files)) {
        return 0;
    }

    foreach ($files as $file) {
        if ($file->is_directory()) {
            continue;
        }
        $filesize = (int)$file->get_filesize();
        if ($filesize < 24) {
            continue;
        }
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) {
            continue;
        }
        try {
            $duration = videotrack_parse_mp4_duration_from_stream($handle, $filesize);
            if ($duration <= 0) {
                $duration = videotrack_parse_ebml_duration_from_stream($handle, $filesize);
            }
            if ($duration > 0) {
                return $duration;
            }
        } finally {
            fclose($handle);
        }
    }

    return 0;
}

/**
 * Parses the moov/mvhd duration from a seekable ISO BMFF (MP4/M4V/MOV) file stream.
 *
 * @param resource $handle Open binary stream handle.
 * @param int $filesize Total stream length in bytes.
 * @return int Duration in whole seconds, or 0 if not found.
 */
function videotrack_parse_mp4_duration_from_stream($handle, int $filesize): int {
    $offset = 0;
    $maxboxes = 64;

    for ($i = 0; $i < $maxboxes && ($offset + 8) <= $filesize; $i++) {
        if (fseek($handle, $offset) !== 0) {
            return 0;
        }
        $header = fread($handle, 8);
        if ($header === false || strlen($header) < 8) {
            return 0;
        }
        $unpacked = unpack('Nsize/a4type', $header);
        $boxsize = (int)$unpacked['size'];
        $boxtype = $unpacked['type'];
        $headersize = 8;

        if ($boxsize === 1) {
            $ext = fread($handle, 8);
            if ($ext === false || strlen($ext) < 8) {
                return 0;
            }
            $boxsize = (int)unpack('Jsize', $ext)['size'];
            $headersize = 16;
        } else if ($boxsize === 0) {
            $boxsize = $filesize - $offset;
        }

        if ($boxsize < $headersize || ($offset + $boxsize) > $filesize) {
            return 0;
        }

        if ($boxtype === 'moov') {
            $moovend = $offset + $boxsize;
            $childoffset = $offset + $headersize;
            for ($j = 0; $j < $maxboxes && ($childoffset + 8) <= $moovend; $j++) {
                if (fseek($handle, $childoffset) !== 0) {
                    return 0;
                }
                $cheader = fread($handle, 8);
                if ($cheader === false || strlen($cheader) < 8) {
                    return 0;
                }
                $cunpacked = unpack('Nsize/a4type', $cheader);
                $csize = (int)$cunpacked['size'];
                $ctype = $cunpacked['type'];
                $cheadersize = 8;

                if ($csize === 1) {
                    $cext = fread($handle, 8);
                    if ($cext === false || strlen($cext) < 8) {
                        return 0;
                    }
                    $csize = (int)unpack('Jsize', $cext)['size'];
                    $cheadersize = 16;
                } else if ($csize === 0) {
                    $csize = $moovend - $childoffset;
                }

                if ($csize < $cheadersize || ($childoffset + $csize) > $moovend) {
                    return 0;
                }

                if ($ctype === 'mvhd') {
                    $payloadlen = min(32, $csize - $cheadersize);
                    if ($payloadlen < 20) {
                        return 0;
                    }
                    $payload = fread($handle, $payloadlen);
                    if ($payload === false || strlen($payload) < 20) {
                        return 0;
                    }
                    $version = ord($payload[0]);
                    if ($version === 0) {
                        $fields = unpack('Ntimescale/Nduration', substr($payload, 12, 8));
                    } else if ($version === 1 && strlen($payload) >= 32) {
                        $fields = unpack('Ntimescale/Jduration', substr($payload, 20, 12));
                    } else {
                        return 0;
                    }
                    $timescale = (int)$fields['timescale'];
                    $rawduration = (int)$fields['duration'];
                    if ($timescale > 0 && $rawduration > 0) {
                        return max(1, (int)round($rawduration / $timescale));
                    }
                    return 0;
                }

                $childoffset += $csize;
            }
            return 0;
        }

        $offset += $boxsize;
    }

    return 0;
}

/**
 * Parses the Segment/Info duration from a seekable EBML (WebM/Matroska) video stream.
 *
 * @param resource $handle Open binary stream handle.
 * @param int $filesize Total stream length in bytes.
 * @return int Duration in whole seconds, or 0 if not found.
 */
function videotrack_parse_ebml_duration_from_stream($handle, int $filesize): int {
    if ($filesize < 24 || fseek($handle, 0) !== 0) {
        return 0;
    }
    $readlen = min($filesize, 262144);
    $data = fread($handle, $readlen);
    if ($data === false || strlen($data) < 24) {
        return 0;
    }

    $limit = strlen($data);
    $pos = 0;

    // 1. Verify EBML header element (0x1A45DFA3) and skip its payload.
    $ebmlid = videotrack_read_ebml_id($data, $pos, $limit);
    $ebmlsize = videotrack_read_ebml_size($data, $pos, $limit);
    if ($ebmlid !== 0x1A45DFA3 || $ebmlsize === null || $ebmlsize < 0 || ($pos + $ebmlsize) > $limit) {
        return 0;
    }
    $pos += $ebmlsize;

    // 2. Locate Segment element (0x18538067).
    $segid = videotrack_read_ebml_id($data, $pos, $limit);
    $segsize = videotrack_read_ebml_size($data, $pos, $limit);
    if ($segid !== 0x18538067 || $segsize === null) {
        return 0;
    }
    $segend = ($segsize < 0) ? $limit : min($limit, $pos + $segsize);

    // 3. Scan Segment children up to Info (0x1549A966), stopping early on Cluster (0x1F43B675).
    $maxelements = 64;
    for ($i = 0; $i < $maxelements && $pos < $segend; $i++) {
        $elid = videotrack_read_ebml_id($data, $pos, $segend);
        $elsize = videotrack_read_ebml_size($data, $pos, $segend);
        if ($elid === null || $elsize === null || $elsize < 0 || $elid === 0x1F43B675) {
            return 0;
        }
        if ($elid === 0x1549A966) {
            $infoend = min($segend, $pos + $elsize);
            $timestampscale = 1000000;
            $rawduration = 0.0;

            for ($j = 0; $j < $maxelements && $pos < $infoend; $j++) {
                $cid = videotrack_read_ebml_id($data, $pos, $infoend);
                $csize = videotrack_read_ebml_size($data, $pos, $infoend);
                if ($cid === null || $csize === null || $csize < 0 || ($pos + $csize) > $infoend) {
                    break;
                }
                if ($cid === 0x2AD7B1 && $csize >= 1 && $csize <= 8) {
                    $scale = 0;
                    for ($k = 0; $k < $csize; $k++) {
                        $scale = ($scale << 8) | ord($data[$pos + $k]);
                    }
                    if ($scale > 0) {
                        $timestampscale = $scale;
                    }
                } else if ($cid === 0x4489 && $csize === 4) {
                    $rawduration = (float)unpack('Gval', substr($data, $pos, 4))['val'];
                } else if ($cid === 0x4489 && $csize === 8) {
                    $rawduration = (float)unpack('Eval', substr($data, $pos, 8))['val'];
                }
                $pos += $csize;
            }

            if (is_finite($rawduration) && $rawduration > 0.0 && $timestampscale > 0) {
                $seconds = ($rawduration * $timestampscale) / 1000000000.0;
                return ($seconds > 0.0) ? max(1, (int)round($seconds)) : 0;
            }
            return 0;
        }
        if (($pos + $elsize) > $segend) {
            return 0;
        }
        $pos += $elsize;
    }

    return 0;
}

/**
 * Reads a 1-to-4 byte EBML Element ID from a binary buffer, preserving the VINT marker bit.
 *
 * @param string $data Binary buffer.
 * @param int $pos Current byte offset (advanced on success).
 * @param int $limit Upper bound offset in $data.
 * @return int|null Element ID or null if truncated/invalid.
 */
function videotrack_read_ebml_id(string $data, int &$pos, int $limit): ?int {
    if ($pos >= $limit) {
        return null;
    }
    $first = ord($data[$pos]);
    if ($first >= 0x80) {
        $len = 1;
    } else if ($first >= 0x40) {
        $len = 2;
    } else if ($first >= 0x20) {
        $len = 3;
    } else if ($first >= 0x10) {
        $len = 4;
    } else {
        return null;
    }
    if (($pos + $len) > $limit) {
        return null;
    }
    $id = 0;
    for ($i = 0; $i < $len; $i++) {
        $id = ($id << 8) | ord($data[$pos + $i]);
    }
    $pos += $len;
    return $id;
}

/**
 * Reads a 1-to-8 byte EBML VINT data size from a binary buffer (-1 if unknown/streaming size).
 *
 * @param string $data Binary buffer.
 * @param int $pos Current byte offset (advanced on success).
 * @param int $limit Upper bound offset in $data.
 * @return int|null Non-negative byte length, -1 for unknown size, or null if truncated/invalid.
 */
function videotrack_read_ebml_size(string $data, int &$pos, int $limit): ?int {
    if ($pos >= $limit) {
        return null;
    }
    $first = ord($data[$pos]);
    if ($first === 0) {
        return null;
    }
    $len = 1;
    $mask = 0x80;
    while ($mask > 0 && ($first & $mask) === 0) {
        $len++;
        $mask >>= 1;
    }
    if ($mask === 0 || ($pos + $len) > $limit) {
        return null;
    }
    $val = $first & ($mask - 1);
    $allones = ($val === ($mask - 1));
    for ($i = 1; $i < $len; $i++) {
        $byte = ord($data[$pos + $i]);
        if ($byte !== 0xFF) {
            $allones = false;
        }
        $val = ($val << 8) | $byte;
    }
    $pos += $len;
    return $allones ? -1 : $val;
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

    $result = new cached_cm_info();
    $result->name = $videotrack->name;

    if ($coursemodule->showdescription && trim((string)$videotrack->intro) !== '') {
        $result->content = format_module_intro('videotrack', $videotrack, $coursemodule->id, false);
    }

    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC && (int)$videotrack->targetpercent > 0) {
        $result->customdata['customcompletionrules']['targetpercent'] = (int)$videotrack->targetpercent;
    }

    $rawaccent = videotrack_sanitize_accentcolor($videotrack->accentcolor ?? '');
    $accent = ($rawaccent !== '') ? $rawaccent : '#0ea5e9';
    $thumbinfo = ($displaymode === 1)
        ? videotrack_resolve_subtile_thumb($videotrack, (int)$coursemodule->id)
        : ['thumbtype' => 'none', 'thumburl' => ''];

    $result->customdata['displaymode'] = $displaymode;
    $result->customdata['accentcolor'] = $accent;
    $result->customdata['thumbtype'] = $thumbinfo['thumbtype'];
    $result->customdata['thumburl'] = $thumbinfo['thumburl'];

    if ($displaymode === 1) {
        $popupurl = (new moodle_url('/mod/videotrack/view.php', ['id' => $coursemodule->id, 'inpopup' => 1]))->out(false);
        $result->onclick = s(
            'if(window.videotrackOpenPopup){return window.videotrackOpenPopup(' .
            (int)$coursemodule->id . ',' . json_encode($popupurl) . ',this.textContent||"");}'
        );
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
            s(
                'if(window.videotrackOpenPopup){return window.videotrackOpenPopup(' .
                (int)$cm->id . ',' . json_encode($popupurl) . ',this.textContent||"");}'
            )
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
    global $USER;

    if (!$cm->uservisible) {
        return;
    }

    $meta = videotrack_resolve_cm_card_metadata($cm);
    $displaymode = (int)$meta['mode'];
    if ($displaymode === 0) {
        return;
    }

    videotrack_inject_course_js((int)$cm->course);

    $accent = $meta['accent'];
    $existingcontent = (string)$cm->content;
    $introhtml = ($cm->showdescription && strpos($existingcontent, 'vt-course-') === false)
        ? $existingcontent
        : '';

    if ($displaymode === 1) {
        // Mode 1: Thumbnail Card that opens the player in a modal popup.
        $progressmap = videotrack_get_course_progress_map((int)$cm->course, (int)($USER->id ?? 0));
        $progress = $progressmap[$cm->instance] ?? null;
        $pct = $progress ? (int)$progress->highestpercent : 0;
        $thumbsec = ($progress && !empty($progress->highesttime) && (float)$progress->highesttime > 1.5)
            ? round((float)$progress->highesttime, 1)
            : 2.5;
        $popupurl = (new moodle_url('/mod/videotrack/view.php', ['id' => $cm->id, 'inpopup' => 1]))->out(false);
        $modalid = 'vt-popup-modal-' . (int)$cm->id;
        $iframeid = 'vt-popup-iframe-' . (int)$cm->id;
        $cleanname = $cm->get_formatted_name();
        $safetitleattr = s($cleanname);
        $thumbtype = $meta['thumbtype'];
        $thumburl = $meta['thumburl'];
        $closelabel = s(get_string('close', 'mod_videotrack'));

        $thumbmediahtml = '';
        $thumbfallbackclass = '';
        if ($thumbtype === 'image' && $thumburl !== '') {
            $thumbmediahtml = '<img class="vt-subtile-thumb-media" src="' . s($thumburl) . '" ' .
                'alt="' . $safetitleattr . '" loading="lazy" data-fb="vt-subtile-thumb-fallback">';
        } else if ($thumbtype === 'video' && $thumburl !== '') {
            $videosrc = (strpos($thumburl, '#') === false) ? ($thumburl . '#t=' . $thumbsec) : $thumburl;
            $thumbmediahtml = '<video class="vt-subtile-thumb-media" src="' . s($videosrc) . '" ' .
                'muted playsinline preload="metadata" data-thumbsec="' . $thumbsec . '"></video>';
        } else {
            $thumbfallbackclass = ' vt-subtile-thumb-fallback';
        }

        $html = $introhtml;
        $html .= '<div class="vt-popup-tile-card vt-course-card" style="--vt-accent: ' . s($accent) . ';" ' .
            'data-cmid="' . (int)$cm->id . '" data-modal="' . s($modalid) . '" data-iframe="' . s($iframeid) . '" ' .
            'data-src="' . s($popupurl) . '" data-title="' . $safetitleattr . '">';
        $html .= '  <div class="vt-popup-tile-thumb vt-course-card-thumb' . $thumbfallbackclass . '">';
        $html .= $thumbmediahtml;
        $html .= '    <div class="vt-subtile-thumb-overlay">';
        $html .= '      <span class="vt-subtile-play-badge"><i class="fa fa-play" aria-hidden="true"></i></span>';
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
        $html .= '<div id="' . $modalid . '" class="vt-course-modal-backdrop" style="display:none;">';
        $html .= '  <div class="vt-course-modal-dialog">';
        $html .= '    <div class="vt-course-modal-header">';
        $html .= '      <span class="vt-course-modal-title">' . $cleanname . '</span>';
        $html .= '      <button type="button" class="vt-course-modal-close" aria-label="' . $closelabel . '">&times;</button>';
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
