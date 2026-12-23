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
 * Resolves the allowlisted remote thumbnail URL for supported external providers (YouTube or Google Drive).
 *
 * Strictly constructs hardcoded HTTPS URLs from validated IDs so user input can never trigger SSRF.
 *
 * @param string $url Activity video URL.
 * @return string Hardcoded HTTPS thumbnail source URL, or empty string if unsupported.
 */
function videotrack_resolve_external_thumbnail_source(string $url): string {
    $url = trim($url);
    if ($url === '') {
        return '';
    }

    $ytid = videotrack_extract_youtube_id($url);
    if ($ytid !== '') {
        return 'https://i.ytimg.com/vi/' . $ytid . '/hqdefault.jpg';
    }

    if (videotrack_is_gdrive_url($url)) {
        $fileid = '';
        if (preg_match('#/file/d/([a-zA-Z0-9_-]+)#', $url, $m)) {
            $fileid = $m[1];
        } else if (preg_match('#[?&]id=([a-zA-Z0-9_-]+)#', $url, $m)) {
            $fileid = $m[1];
        }
        if ($fileid !== '' && preg_match('/^[a-zA-Z0-9_-]{6,128}$/', $fileid) === 1) {
            return 'https://drive.google.com/thumbnail?id=' . $fileid . '&sz=w640';
        }
    }

    return '';
}

/**
 * Validates whether a Google Drive thumbnail redirect points strictly to an HTTPS googleusercontent.com CDN host.
 *
 * @param string $redirecturl Candidate redirect Location URL.
 * @return bool True if allowed HTTPS Google CDN redirect target.
 */
function videotrack_is_allowed_gdrive_thumb_redirect(string $redirecturl): bool {
    $parts = parse_url(trim($redirecturl));
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return false;
    }
    if (strtolower($parts['scheme']) !== 'https' || !empty($parts['user'])) {
        return false;
    }
    if (!empty($parts['port']) && (int)$parts['port'] !== 443) {
        return false;
    }
    $host = strtolower($parts['host']);
    return ($host === 'googleusercontent.com' || preg_match('/^[a-z0-9.-]+\.googleusercontent\.com$/', $host) === 1);
}

/**
 * Downloads and caches a YouTube or Google Drive thumbnail into Moodle file storage (filearea 'thumbnail').
 *
 * Serves course-card thumbnails locally via pluginfile.php so student browsers never connect to external hosts
 * on the course page before accepting the external-media privacy notice (VTRK-PRIV-002 / Issue #12).
 *
 * @param string $videourl Configured video URL (empty when using a local uploaded video).
 * @param context_module $context Module context.
 * @param curl|null $curlclient Optional curl client override for unit testing.
 * @return stored_file|null Stored local thumbnail file, or null if unavailable.
 */
function videotrack_sync_cached_thumbnail(
    string $videourl,
    context_module $context,
    ?curl $curlclient = null
): ?stored_file {
    global $CFG;
    static $failedrequests = [];

    $fs = get_file_storage();
    $remotesource = videotrack_resolve_external_thumbnail_source($videourl);
    if ($remotesource === '') {
        $fs->delete_area_files($context->id, 'mod_videotrack', 'thumbnail');
        return null;
    }

    $hashprefix = 'thumb_' . substr(sha1($remotesource), 0, 16) . '.';
    $existing = $fs->get_area_files($context->id, 'mod_videotrack', 'thumbnail', 0, 'id DESC', false);
    foreach ($existing as $file) {
        if (!$file->is_directory() && strpos($file->get_filename(), $hashprefix) === 0) {
            return $file;
        }
    }

    // Clear stale thumbnails belonging to a previous URL on this activity.
    if (!empty($existing)) {
        $fs->delete_area_files($context->id, 'mod_videotrack', 'thumbnail');
    }

    // Avoid live outbound network calls during automated PHPUnit runs unless an explicit mock curl client is supplied.
    if ($curlclient === null && defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
        return null;
    }

    $failkey = $context->id . ':' . $remotesource;
    if (!empty($failedrequests[$failkey]) && $curlclient === null) {
        return null;
    }

    require_once($CFG->libdir . '/filelib.php');
    $curlopts = [
        'CURLOPT_USERAGENT' => 'MoodleVideoTrackThumbnailFetcher/1.0',
        'CURLOPT_SSL_VERIFYPEER' => true,
        'CURLOPT_SSL_VERIFYHOST' => 2,
        'CURLOPT_TIMEOUT' => 6,
        'CURLOPT_CONNECTTIMEOUT' => 4,
        'CURLOPT_FOLLOWLOCATION' => false,
        'CURLOPT_MAXREDIRS' => 0,
    ];

    $curl = $curlclient ?? new curl();
    $curl->setopt($curlopts);
    $body = $curl->get($remotesource);
    $info = is_array($curl->get_info()) ? $curl->get_info() : [];
    $httpcode = isset($info['http_code']) ? (int)$info['http_code'] : 200;

    // Handle at most one allowlisted HTTPS CDN redirect for Google Drive thumbnails.
    if (in_array($httpcode, [301, 302, 303, 307, 308], true) && strpos($remotesource, 'https://drive.google.com/') === 0) {
        $redirecturl = (string)($info['redirect_url'] ?? '');
        if ($redirecturl === '' && is_array($curl->getResponse())) {
            foreach ($curl->getResponse() as $hname => $hval) {
                if (strtolower((string)$hname) === 'location' && is_string($hval)) {
                    $redirecturl = trim($hval);
                    break;
                }
            }
        }
        if ($redirecturl !== '' && videotrack_is_allowed_gdrive_thumb_redirect($redirecturl)) {
            $curl->setopt($curlopts);
            $body = $curl->get($redirecturl);
            $info = is_array($curl->get_info()) ? $curl->get_info() : [];
            $httpcode = isset($info['http_code']) ? (int)$info['http_code'] : 200;
        }
    }

    // Enforce HTTP 200, 2 MB size ceiling, and strict raster image magic-byte verification (never SVG/HTML).
    if ($httpcode !== 200 || !is_string($body) || $body === '' || strlen($body) > 2097152) {
        $failedrequests[$failkey] = true;
        return null;
    }

    $imginfo = @getimagesizefromstring($body);
    if (
        !is_array($imginfo)
        || (int)$imginfo[0] < 16
        || (int)$imginfo[1] < 16
        || (int)$imginfo[0] > 4096
        || (int)$imginfo[1] > 4096
    ) {
        $failedrequests[$failkey] = true;
        return null;
    }

    $allowedtypes = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp',
    ];
    $imagetype = (int)$imginfo[2];
    if (!isset($allowedtypes[$imagetype])) {
        $failedrequests[$failkey] = true;
        return null;
    }

    $filerecord = [
        'contextid' => $context->id,
        'component' => 'mod_videotrack',
        'filearea' => 'thumbnail',
        'itemid' => 0,
        'filepath' => '/',
        'filename' => $hashprefix . $allowedtypes[$imagetype],
    ];

    try {
        return $fs->create_file_from_string($filerecord, $body);
    } catch (Throwable $e) {
        unset($e);
        $failedrequests[$failkey] = true;
        return null;
    }
}

/**
 * Checks whether an IPv4 or IPv6 literal is a globally routable public IP (rejecting private, loopback, link-local,
 * reserved, and IPv4-mapped private IPv6 addresses).
 *
 * @param string $ip Raw IP literal (without brackets).
 * @return bool True only for globally routable public IPv4/IPv6 addresses.
 */
function videotrack_is_public_ip_address(string $ip): bool {
    $ip = trim($ip, " \t\n\r\0\x0B[]");
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    // Unwrap IPv4-mapped IPv6 addresses (e.g. ::ffff:127.0.0.1 or ::ffff:7f00:1) before checking ranges.
    $packed = @inet_pton($ip);
    if (is_string($packed) && strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
        $mappedv4 = inet_ntop(substr($packed, 12, 4));
        if (!is_string($mappedv4)) {
            return false;
        }
        $ip = $mappedv4;
    }

    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/**
 * Resolves a URL's hostname to a verified globally routable public IP for CURLOPT_RESOLVE pinning in preview.php.
 *
 * Prevents SSRF against internal container names (e.g. db, redis), nip.io domains, cloud metadata IPs, non-standard
 * ports, and DNS-rebinding attacks even when Moodle's optional curlsecurityblockedhosts setting is unconfigured.
 *
 * @param string $url Validated HTTP/HTTPS URL.
 * @param array|null $mockrecords Optional DNS records override for unit testing.
 * @return array|null ['host' => string, 'port' => int, 'ip' => string] if all resolved IPs are public, else null.
 */
function videotrack_resolve_public_preview_endpoint(string $url, ?array $mockrecords = null): ?array {
    $parts = parse_url(trim($url));
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !empty($parts['user'])) {
        return null;
    }

    $scheme = strtolower($parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }

    $defaultport = ($scheme === 'https') ? 443 : 80;
    $port = isset($parts['port']) ? (int)$parts['port'] : $defaultport;
    if ($port !== $defaultport) {
        return null;
    }

    $host = strtolower(trim((string)$parts['host'], '[]'));
    if ($host === '' || $host === 'localhost' || substr($host, -10) === '.localhost' || substr($host, -6) === '.local') {
        return null;
    }

    $helper = class_exists(\core\files\curl_security_helper::class)
        ? new \core\files\curl_security_helper()
        : null;
    if ($helper !== null && $mockrecords === null && $helper->url_is_blocked($url)) {
        return null;
    }

    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        if (!videotrack_is_public_ip_address($host)) {
            return null;
        }
        $iphost = (strpos($host, ':') !== false) ? ('[' . $host . ']') : $host;
        if ($helper !== null && $helper->url_is_blocked($scheme . '://' . $iphost . ':' . $port . '/')) {
            return null;
        }
        return ['host' => $host, 'port' => $port, 'ip' => $host];
    }

    $ips = [];
    if ($mockrecords !== null) {
        $ips = $mockrecords;
    } else {
        $v4list = @gethostbynamel($host);
        if (is_array($v4list)) {
            foreach ($v4list as $v4) {
                $ips[] = $v4;
            }
        }
        if (function_exists('dns_get_record') && defined('DNS_AAAA')) {
            $aaaarecords = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaarecords)) {
                foreach ($aaaarecords as $rec) {
                    if (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
        }
    }

    $ips = array_values(array_unique(array_filter($ips, 'is_string')));
    if (empty($ips)) {
        return null;
    }

    foreach ($ips as $candidateip) {
        if (!videotrack_is_public_ip_address($candidateip)) {
            return null;
        }
        $iphost = (strpos($candidateip, ':') !== false) ? ('[' . $candidateip . ']') : $candidateip;
        if ($helper !== null && $helper->url_is_blocked($scheme . '://' . $iphost . ':' . $port . '/')) {
            return null;
        }
    }

    return [
        'host' => $host,
        'port' => $port,
        'ip' => $ips[0],
    ];
}

/**
 * Checks whether the initial bytes (starting at offset 0) match a supported video container signature
 * (ISO BMFF MP4/MOV, EBML WebM/Matroska, or Ogg).
 *
 * @param string $bytes Leading bytes of the media stream from byte offset 0.
 * @return bool True if recognized binary video container header.
 */
function videotrack_has_valid_video_container_header(string $bytes): bool {
    if (strlen($bytes) < 12) {
        return false;
    }
    // EBML header (WebM / Matroska): 0x1A 0x45 0xDF 0xA3.
    if (substr($bytes, 0, 4) === "\x1A\x45\xDF\xA3") {
        return true;
    }
    // Ogg container: "OggS".
    if (substr($bytes, 0, 4) === 'OggS') {
        return true;
    }
    // ISO Base Media File Format (MP4 / M4V / MOV): standard top-level atom at offset 4..8.
    $boxtype = substr($bytes, 4, 4);
    $allowedboxes = ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot', 'styp'];
    return in_array($boxtype, $allowedboxes, true);
}

/**
 * Validates whether an activity URL is a direct external video suitable for the bounded preview.php range proxy.
 *
 * Enforces HTTP/HTTPS on standard ports (80/443) without credentials, direct video extension (.mp4/.webm/.ogg/.mov),
 * non-YouTube/non-Drive host, and private/loopback host rejection.
 *
 * @param string $url Candidate external video URL.
 * @param bool $checknetwork True to also verify public DNS resolution and curl_security_helper.
 * @return string Sanitized URL if eligible and unblocked, or empty string otherwise.
 */
function videotrack_validate_preview_video_url(string $url, bool $checknetwork = false): string {
    $clean = videotrack_sanitize_video_url($url);
    if ($clean === '' || videotrack_is_gdrive_url($clean) || videotrack_extract_youtube_id($clean) !== '') {
        return '';
    }
    if (preg_match('/[.](mp4|webm|ogg|mov)($|[?])/i', $clean) !== 1) {
        return '';
    }
    $parts = parse_url($clean);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $defaultport = ($scheme === 'https') ? 443 : 80;
    if (!empty($parts['port']) && (int)$parts['port'] !== $defaultport) {
        return '';
    }
    $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
    if ($host === '' || $host === 'localhost' || substr($host, -10) === '.localhost' || substr($host, -6) === '.local') {
        return '';
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false && !videotrack_is_public_ip_address($host)) {
        return '';
    }
    if ($checknetwork && videotrack_resolve_public_preview_endpoint($clean) === null) {
        return '';
    }
    return $clean;
}

/**
 * Resolves thumbnail/preview media info for a videotrack instance to display inside popup cards.
 *
 * Serves either the locally uploaded video, a Moodle-cached YouTube/Drive thumbnail via pluginfile.php,
 * or a bounded Moodle byte-range preview proxy URL (preview.php) for direct external MP4/WebM/HeyGen videos
 * so course pages never initiate direct browser connections to third-party media servers (VTRK-PRIV-002).
 *
 * @param stdClass $vt Videotrack DB record.
 * @param int $cmid Course module ID.
 * @return array Array with keys 'thumbtype' ('image', 'video', or 'none') and 'thumburl'.
 */
function videotrack_resolve_subtile_thumb(stdClass $vt, int $cmid): array {
    $url = videotrack_ensure_fresh_heygen_url($vt);

    try {
        $context = context_module::instance($cmid);
        $fs = get_file_storage();

        // 1. Locally uploaded Moodle video file.
        if ($url === '') {
            $files = $fs->get_area_files($context->id, 'mod_videotrack', 'video', 0, 'id DESC', false);
            foreach ($files as $file) {
                if (!$file->is_directory() && strpos($file->get_mimetype(), 'video/') === 0) {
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
            }
            return ['thumbtype' => 'none', 'thumburl' => ''];
        }

        // 2. YouTube or Google Drive thumbnail cached locally on the Moodle server.
        if (videotrack_resolve_external_thumbnail_source($url) !== '') {
            $thumbfile = videotrack_sync_cached_thumbnail($url, $context);
            if ($thumbfile) {
                $thumburl = moodle_url::make_pluginfile_url(
                    $thumbfile->get_contextid(),
                    $thumbfile->get_component(),
                    $thumbfile->get_filearea(),
                    $thumbfile->get_itemid(),
                    $thumbfile->get_filepath(),
                    $thumbfile->get_filename()
                )->out(false);
                return [
                    'thumbtype' => 'image',
                    'thumburl' => $thumburl,
                ];
            }
        }

        // 3. Direct external MP4/WebM/HeyGen video served via Moodle's authenticated byte-range preview proxy.
        if (videotrack_validate_preview_video_url($url) !== '') {
            $previewurl = (new moodle_url('/mod/videotrack/preview.php', ['id' => $cmid]))->out(false);
            return [
                'thumbtype' => 'video',
                'thumburl' => $previewurl,
            ];
        }
    } catch (Throwable $e) {
        unset($e);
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
 * Parses the video duration in whole seconds from a YouTube watch or Shorts HTML payload.
 *
 * Prioritizes the exact videoDetails.lengthSeconds matching $ytid (so recommended Shorts in the feed are ignored),
 * falling back to streamingData.approxDurationMs, Schema.org VideoObject JSON-LD, or <meta itemprop="duration">.
 *
 * @param string $content Raw HTML payload from www.youtube.com.
 * @param string $ytid Validated 11-character YouTube video ID.
 * @return int Positive duration in whole seconds (1..86400), or 0 if unavailable or live stream.
 */
function videotrack_parse_youtube_duration_from_html(string $content, string $ytid = ''): int {
    if ($content === '') {
        return 0;
    }

    $normalized = str_replace(['\\"', '\\/'], ['"', '/'], $content);

    // 1. Exact videoDetails block matching the target 11-character YouTube video ID.
    if (
        $ytid !== ''
        && preg_match('/^[A-Za-z0-9_-]{11}$/', $ytid) === 1
        && preg_match_all('/"videoDetails"\s*:\s*\{/', $normalized, $vdmatches, PREG_OFFSET_CAPTURE)
    ) {
        $quotedid = preg_quote($ytid, '/');
        foreach ($vdmatches[0] as $vdmatch) {
            $start = (int)$vdmatch[1];
            $chunk = substr($normalized, $start, 2400);
            $nextvd = strpos($chunk, '"videoDetails"', 14);
            if ($nextvd !== false) {
                $chunk = substr($chunk, 0, $nextvd);
            }
            if (
                preg_match('/"videoId"\s*:\s*"' . $quotedid . '"/', $chunk) === 1
                && preg_match('/"lengthSeconds"\s*:\s*"([0-9]+)"/', $chunk, $lenmatch) === 1
            ) {
                $seconds = (int)$lenmatch[1];
                if ($seconds === 0) {
                    // Explicit 0 indicates an active/upcoming live stream with no fixed total duration.
                    return 0;
                }
                if ($seconds > 0 && $seconds <= 86400) {
                    return $seconds;
                }
            }
        }
    }

    // 2. Fallback: streamingData.approxDurationMs (milliseconds).
    if (preg_match('/"approxDurationMs"\s*:\s*"([0-9]+)"/', $normalized, $msmatch) === 1) {
        $ms = (float)$msmatch[1];
        if (is_finite($ms) && $ms >= 500.0 && $ms <= 86400000.0) {
            return max(1, (int)floor($ms / 1000.0));
        }
    }

    // 3. Fallback: <meta itemprop="duration" content="PT..."> or JSON-LD ISO-8601 duration.
    if (
        preg_match(
            '/<meta\b[^>]*\bitemprop=[\x22\x27]duration[\x22\x27][^>]*\bcontent=[\x22\x27](P(?:\d+D)?T[0-9HMS.]+)[\x22\x27]/i',
            $content,
            $metaiso
        ) === 1
        || preg_match(
            '/<meta\b[^>]*\bcontent=[\x22\x27](P(?:\d+D)?T[0-9HMS.]+)[\x22\x27][^>]*\bitemprop=[\x22\x27]duration[\x22\x27]/i',
            $content,
            $metaiso
        ) === 1
    ) {
        $parsed = videotrack_parse_iso8601_duration($metaiso[1]);
        if ($parsed > 0) {
            return $parsed;
        }
    }

    return videotrack_parse_heygen_duration_from_html($content);
}

/**
 * Fetches canonical YouTube watch/Shorts metadata for a validated 11-character YouTube ID and extracts its duration.
 *
 * Strictly requests hardcoded https://www.youtube.com/shorts/{id} and https://www.youtube.com/watch?v={id} endpoints
 * with CURLOPT_FOLLOWLOCATION disabled, TLS peer verification, public-IP DNS pinning, and EU consent cookies so
 * user input can never trigger SSRF or open redirects.
 *
 * @param string $url Candidate YouTube watch, Shorts, embed, or youtu.be URL.
 * @param curl|null $curlclient Optional curl client override for offline unit testing.
 * @return int Detected duration in whole seconds (> 0), or 0 if unavailable.
 */
function videotrack_extract_youtube_duration(string $url, ?curl $curlclient = null): int {
    global $CFG;
    static $requestcache = [];

    $ytid = videotrack_extract_youtube_id($url);
    if ($ytid === '') {
        return 0;
    }

    if ($curlclient === null && array_key_exists($ytid, $requestcache)) {
        return $requestcache[$ytid];
    }

    // Prevent live outbound network calls during automated PHPUnit runs unless a mock curl client is injected.
    if ($curlclient === null && defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
        return 0;
    }

    require_once($CFG->libdir . '/filelib.php');

    $path = strtolower((string)parse_url(trim($url), PHP_URL_PATH));
    $isshortspath = (strpos($path, '/shorts/') !== false);
    $shortsurl = 'https://www.youtube.com/shorts/' . $ytid;
    $watchurl = 'https://www.youtube.com/watch?v=' . $ytid;
    $candidates = $isshortspath ? [$shortsurl, $watchurl] : [$watchurl, $shortsurl];

    $pinnedresolve = null;
    if ($curlclient === null) {
        $endpoint = videotrack_resolve_public_preview_endpoint('https://www.youtube.com/');
        if ($endpoint === null) {
            $requestcache[$ytid] = 0;
            return 0;
        }
        if (empty($CFG->proxyhost) && filter_var($endpoint['host'], FILTER_VALIDATE_IP) === false) {
            $pinnedip = (strpos($endpoint['ip'], ':') !== false) ? ('[' . $endpoint['ip'] . ']') : $endpoint['ip'];
            $pinnedresolve = [$endpoint['host'] . ':' . $endpoint['port'] . ':' . $pinnedip];
        }
    }

    $maxbytes = 2621440;
    $duration = 0;

    foreach ($candidates as $targeturl) {
        $curl = $curlclient ?? new curl();
        $curl->resetHeader();
        $curl->setHeader([
            'Accept-Language: en-US,en;q=0.9',
            'Cookie: CONSENT=YES+cb; SOCS=CAI',
        ]);

        $curlopts = [
            'CURLOPT_USERAGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 ' .
                '(KHTML, like Gecko) Chrome/122.0.0.0 Safari/537.36',
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_TIMEOUT' => 7,
            'CURLOPT_CONNECTTIMEOUT' => 4,
            'CURLOPT_FOLLOWLOCATION' => false,
            'CURLOPT_MAXREDIRS' => 0,
            'CURLOPT_ENCODING' => '',
        ];
        if ($pinnedresolve !== null) {
            $curlopts['CURLOPT_RESOLVE'] = $pinnedresolve;
        }

        $curl->setopt($curlopts);
        $body = $curl->get($targeturl);
        $info = is_array($curl->get_info()) ? $curl->get_info() : [];
        $httpcode = isset($info['http_code']) ? (int)$info['http_code'] : 200;

        if ($httpcode === 200 && is_string($body) && $body !== '') {
            $snippet = (strlen($body) > $maxbytes) ? substr($body, 0, $maxbytes) : $body;
            $duration = videotrack_parse_youtube_duration_from_html($snippet, $ytid);
            if ($duration > 0) {
                break;
            }
        } else if (!in_array($httpcode, [301, 302, 303, 307, 308], true)) {
            break;
        }
    }

    if ($curlclient === null) {
        $requestcache[$ytid] = $duration;
    }

    return $duration;
}

/**
 * Checks whether a URL belongs strictly to an allowed HTTPS HeyGen share/page host.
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
        && empty($parts['pass'])
        && (empty($parts['port']) || (int)$parts['port'] === 443)
        && !empty($parts['host'])
        && in_array(strtolower($parts['host']), $allowed, true);
}

/**
 * Checks whether a URL points strictly to an allowlisted public HTTPS HeyGen CDN MP4 stream.
 *
 * Only resource2.heygen.ai / resource.heygen.ai serve directly playable public MP4 streams;
 * files2.heygen.ai embeds obfuscated CloudFront signatures in SSR HTML that fail with HTTP 403.
 *
 * @param string $url Candidate MP4 URL.
 * @return bool True if validated HTTPS HeyGen public CDN MP4 URL.
 */
function videotrack_is_heygen_cdn_url(string $url): bool {
    $sanitized = videotrack_sanitize_video_url($url);
    if ($sanitized === '') {
        return false;
    }
    $parts = parse_url($sanitized);
    if (!is_array($parts)) {
        return false;
    }

    $allowedhosts = [
        'resource2.heygen.ai',
        'resource.heygen.ai',
    ];
    $path = strtolower((string)($parts['path'] ?? ''));

    return !empty($parts['scheme'])
        && strtolower($parts['scheme']) === 'https'
        && empty($parts['user'])
        && empty($parts['pass'])
        && (empty($parts['port']) || (int)$parts['port'] === 443)
        && !empty($parts['host'])
        && in_array(strtolower($parts['host']), $allowedhosts, true)
        && substr($path, -4) === '.mp4';
}

/**
 * Checks whether a URL points to HeyGen's obfuscated files2.heygen.ai / files.heygen.ai bucket so saved rows can self-heal.
 *
 * @param string $url Candidate URL.
 * @return bool True if HTTPS files2.heygen.ai or files.heygen.ai MP4 URL.
 */
function videotrack_is_obfuscated_heygen_files_url(string $url): bool {
    $sanitized = videotrack_sanitize_video_url($url);
    if ($sanitized === '') {
        return false;
    }
    $parts = parse_url($sanitized);
    if (!is_array($parts)) {
        return false;
    }
    $path = strtolower((string)($parts['path'] ?? ''));

    return !empty($parts['scheme'])
        && strtolower($parts['scheme']) === 'https'
        && empty($parts['user'])
        && empty($parts['pass'])
        && (empty($parts['port']) || (int)$parts['port'] === 443)
        && !empty($parts['host'])
        && in_array(strtolower($parts['host']), ['files2.heygen.ai', 'files.heygen.ai'], true)
        && substr($path, -4) === '.mp4';
}

/**
 * Normalizes a validated HeyGen public CDN MP4 URL (resource2.heygen.ai / resource.heygen.ai) while preserving
 * CloudFront signature query parameters required by /video/transcode/ streams.
 *
 * @param string $url Validated HeyGen CDN MP4 URL.
 * @return string Canonical HTTPS MP4 URL with preserved query string, or empty string if invalid.
 */
function videotrack_canonicalize_heygen_cdn_mp4_url(string $url): string {
    $sanitized = videotrack_sanitize_video_url($url);
    if ($sanitized === '' || !videotrack_is_heygen_cdn_url($sanitized)) {
        return '';
    }

    $parts = parse_url($sanitized);
    if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
        return '';
    }

    $canonical = 'https://' . strtolower((string)$parts['host']) . $parts['path'];
    if (isset($parts['query']) && $parts['query'] !== '') {
        $canonical .= '?' . $parts['query'];
    }

    return $canonical;
}

/**
 * Extracts a 32-character hexadecimal HeyGen video ID from an allowlisted HeyGen page or CDN MP4 URL.
 *
 * @param string $url HeyGen share/video/embed page URL or HeyGen CDN MP4 URL.
 * @return string Lowercase 32-character hex video ID, or empty string if not present.
 */
function videotrack_extract_heygen_video_id(string $url): string {
    $trimmed = trim($url);
    if ($trimmed === '') {
        return '';
    }
    $path = trim((string)parse_url($trimmed, PHP_URL_PATH), '/');
    if ($path === '') {
        return '';
    }
    $segments = explode('/', $path);
    $lastsegment = (string)end($segments);

    if (videotrack_is_heygen_cdn_url($trimmed)) {
        if (preg_match('#(?:^|/)video/(?:transcode/)?([a-f0-9]{32})(?:/|$)#i', $path, $m) === 1) {
            return strtolower($m[1]);
        }
        if (preg_match('/(?:^|[-_])([a-f0-9]{32})\.mp4$/i', $lastsegment, $m) === 1) {
            return strtolower($m[1]);
        }
        return '';
    }

    if (videotrack_is_obfuscated_heygen_files_url($trimmed)) {
        if (preg_match('/(?:^|[-_])([a-f0-9]{32})\.mp4$/i', $lastsegment, $m) === 1) {
            return strtolower($m[1]);
        }
        return '';
    }

    if (videotrack_is_allowed_heygen_url($trimmed)) {
        if (preg_match('/(?:^|-)([a-f0-9]{32})$/i', $lastsegment, $m) === 1) {
            return strtolower($m[1]);
        }
    }

    return '';
}

/**
 * Parses an ISO-8601 duration string (e.g. PT1M16S or PT1H2M3.5S) into whole seconds.
 *
 * @param string $isoduration Raw ISO-8601 duration string.
 * @return int Positive duration in whole seconds, or 0 if invalid.
 */
function videotrack_parse_iso8601_duration(string $isoduration): int {
    $raw = trim($isoduration);
    if (
        $raw === ''
        || preg_match('/^P(?:(\d+)D)?T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?$/i', $raw, $m) !== 1
    ) {
        return 0;
    }
    $haspart = ($m[1] ?? '') !== '' || ($m[2] ?? '') !== '' || ($m[3] ?? '') !== '' || ($m[4] ?? '') !== '';
    if (!$haspart) {
        return 0;
    }
    $days = (int)($m[1] ?? 0);
    $hours = (int)($m[2] ?? 0);
    $minutes = (int)($m[3] ?? 0);
    $seconds = isset($m[4]) && $m[4] !== '' ? (float)$m[4] : 0.0;
    $total = ($days * 86400) + ($hours * 3600) + ($minutes * 60) + $seconds;
    if (!is_finite($total) || $total <= 0.0 || $total > 86400.0) {
        return 0;
    }
    return max(1, (int)floor($total));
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
 * Resolves a human-readable external provider label for the external-media privacy notice (VTRK-PRIV-002).
 *
 * @param string $videourl Sanitized external video URL.
 * @param bool $isyoutube Whether the URL resolves to YouTube.
 * @param bool $isgdrive Whether the URL resolves to Google Drive.
 * @return string Provider display name and host, or empty string if local.
 */
function videotrack_resolve_external_provider_label(string $videourl, bool $isyoutube, bool $isgdrive): string {
    if ($isyoutube) {
        return 'YouTube (youtube.com)';
    }
    if ($isgdrive) {
        return 'Google Drive (drive.google.com)';
    }
    $host = strtolower((string)parse_url($videourl, PHP_URL_HOST));
    return $host;
}

/**
 * Resolves the canonical lowercase host key used to store per-student external-media consent preferences.
 *
 * @param string $videourl Sanitized external video URL.
 * @param bool $isyoutube Whether the URL resolves to YouTube.
 * @param bool $isgdrive Whether the URL resolves to Google Drive.
 * @return string Validated host key (e.g. youtube.com), or empty string if local/invalid.
 */
function videotrack_resolve_external_provider_key(string $videourl, bool $isyoutube, bool $isgdrive): string {
    if ($isyoutube) {
        return 'youtube.com';
    }
    if ($isgdrive) {
        return 'drive.google.com';
    }
    $host = strtolower(trim((string)parse_url($videourl, PHP_URL_HOST), '[]'));
    if ($host !== '' && preg_match('/^[a-z0-9.:-]+$/', $host) === 1 && strlen($host) <= 128) {
        return $host;
    }
    return '';
}

/**
 * Checks whether a student has previously chosen "Don't show again" for a given external video provider host.
 *
 * @param int $userid User ID.
 * @param string $providerkey Canonical provider host key from videotrack_resolve_external_provider_key().
 * @return bool True if user saved consent for this provider.
 */
function videotrack_has_external_media_consent(int $userid, string $providerkey): bool {
    if ($userid <= 0 || $providerkey === '' || isguestuser($userid)) {
        return false;
    }
    $raw = (string)get_user_preferences('mod_videotrack_external_consent', '', $userid);
    if ($raw === '') {
        return false;
    }
    $items = array_filter(array_map('trim', explode(',', $raw)), 'strlen');
    return in_array($providerkey, $items, true);
}

/**
 * Records a student's "Don't show again" choice for an external video provider in Moodle user preferences.
 *
 * @param int $userid User ID.
 * @param string $providerkey Canonical provider host key.
 * @return bool True if saved.
 */
function videotrack_record_external_media_consent(int $userid, string $providerkey): bool {
    if ($userid <= 0 || $providerkey === '' || isguestuser($userid)) {
        return false;
    }
    if (preg_match('/^[a-z0-9.:-]+$/', $providerkey) !== 1 || strlen($providerkey) > 128) {
        return false;
    }

    $lock = \mod_videotrack\local\progress_lock::acquire_key(
        'consent_' . $userid,
        \mod_videotrack\local\progress_lock::VIEW_TIMEOUT
    );
    if (!$lock) {
        return false;
    }

    try {
        $raw = (string)get_user_preferences('mod_videotrack_external_consent', '', $userid);
        $items = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), 'strlen')));
        if (!in_array($providerkey, $items, true)) {
            $items[] = $providerkey;
        }
        // Cap list length so stored CSV always fits cleanly inside Moodle's user_preferences.value column.
        while (count($items) > 35 || strlen(implode(',', $items)) > 1000) {
            array_shift($items);
        }
        set_user_preference('mod_videotrack_external_consent', implode(',', $items), $userid);
    } finally {
        $lock->release();
    }
    return true;
}

/**
 * Declares user preferences owned by mod_videotrack.
 *
 * @return array User preference definitions.
 */
function mod_videotrack_user_preferences(): array {
    return [
        'mod_videotrack_external_consent' => [
            'type' => PARAM_TEXT,
            'null' => NULL_ALLOWED,
            'default' => '',
        ],
    ];
}

/**
 * Returns true when an activity serves a locally uploaded Moodle video file from the module file area.
 *
 * @param stdClass $videotrack Activity record.
 * @param int $contextid Module context ID.
 * @return bool True if backed by a stored local video file.
 */
function videotrack_uses_local_video_file(stdClass $videotrack, int $contextid): bool {
    if (trim((string)($videotrack->videourl ?? '')) !== '' || !empty($videotrack->isgdrive)) {
        return false;
    }
    $fs = get_file_storage();
    $files = $fs->get_area_files($contextid, 'mod_videotrack', 'video', 0, 'sortorder', false);
    foreach ($files as $file) {
        if (!$file->is_directory() && strpos($file->get_mimetype(), 'video/') === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Resolves the authoritative server-known video duration in seconds for an activity.
 *
 * @param stdClass $videotrack Activity record (including manualtime and videourl).
 * @param int $contextid Module context ID.
 * @return int Duration in whole seconds (> 0), or 0 if unknown.
 */
function videotrack_resolve_authoritative_duration(stdClass $videotrack, int $contextid): int {
    $duration = isset($videotrack->manualtime) ? (int)$videotrack->manualtime : 0;
    if ($duration <= 0 && trim((string)($videotrack->videourl ?? '')) === '') {
        $duration = videotrack_detect_local_video_duration($contextid);
    }
    return max(0, $duration);
}

/**
 * Mints a server-tracked playback session when the player view is initialized (GHSA-737q-wff7-99cp / VTRK-SEC-001).
 *
 * @param stdClass $videotrack Activity record.
 * @param context_module $context Module context.
 * @param int $userid Viewing user ID.
 * @param stdClass|null $progress Existing videotrack_progress record, if any.
 * @param int|null $now Optional timestamp override for testing.
 * @return string Cryptographic session key for mod_videotrack_issue_playback_token.
 */
function videotrack_create_playback_session(
    stdClass $videotrack,
    context_module $context,
    int $userid,
    ?stdClass $progress = null,
    ?int $now = null
): string {
    global $DB;

    $now = $now ?? time();
    $duration = videotrack_resolve_authoritative_duration($videotrack, $context->id);
    $prevpercent = $progress ? (int)$progress->highestpercent : 0;
    $anchor = ($progress && isset($progress->highesttime)) ? max(0, (int)$progress->highesttime) : 0;
    if ($anchor === 0 && $prevpercent > 0 && $duration > 0) {
        $anchor = (int)floor(($prevpercent / 100.0) * $duration);
    }

    $videotrackid = (int)$videotrack->id;
    $sessionkey = bin2hex(random_bytes(24));
    $lock = \mod_videotrack\local\progress_lock::acquire(
        $videotrackid,
        $userid,
        \mod_videotrack\local\progress_lock::VIEW_TIMEOUT
    );

    try {
        \mod_videotrack\local\progress_lock::mark_primary('videotrack_sessions');

        // Prune stale sessions older than 12 hours for this user/activity.
        $DB->delete_records_select(
            'videotrack_sessions',
            'videotrackid = :videotrackid AND userid = :userid AND timemodified < :cutoff',
            [
                'videotrackid' => $videotrackid,
                'userid' => $userid,
                'cutoff' => $now - 43200,
            ]
        );

        // Carry forward verified local stream proof within the current video version so browser HTTP cache reloads work seamlessly.
        $existing = array_values($DB->get_records(
            'videotrack_sessions',
            ['videotrackid' => $videotrackid, 'userid' => $userid],
            'id DESC'
        ));
        $streamedat = 0;
        $vttimemodified = isset($videotrack->timemodified) ? (int)$videotrack->timemodified : 0;
        foreach ($existing as $idx => $oldsession) {
            if ($streamedat === 0 && (int)$oldsession->streamedat >= max(1, $vttimemodified)) {
                $streamedat = (int)$oldsession->streamedat;
            }
            // Keep at most 4 prior recent sessions (such as open tabs) per user/activity.
            if ($idx >= 4) {
                $DB->delete_records('videotrack_sessions', ['id' => $oldsession->id]);
            }
        }

        $record = (object) [
            'videotrackid' => $videotrackid,
            'userid' => $userid,
            'sessionkey' => $sessionkey,
            'anchorposition' => $anchor,
            'verifiedposition' => $anchor,
            'clockanchorpos' => $anchor,
            'clockanchortime' => 0,
            'activegrant' => null,
            'grantposition' => $anchor,
            'prevgrant' => null,
            'prevgrantposition' => $anchor,
            'grantexpires' => 0,
            'lasttokenat' => 0,
            'lastgrantspan' => 0,
            'streamedat' => $streamedat,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $DB->insert_record('videotrack_sessions', $record);
    } finally {
        if ($lock) {
            $lock->release();
        }
    }

    return $sessionkey;
}

/**
 * Records server-side evidence that a user streamed the local video file via pluginfile.php.
 *
 * @param int $videotrackid Videotrack instance ID.
 * @param int $userid Authenticated user ID.
 * @param int|null $now Optional timestamp override for testing.
 * @return void
 */
function videotrack_record_local_video_stream(int $videotrackid, int $userid, ?int $now = null): void {
    global $DB;

    if ($videotrackid <= 0 || $userid <= 0) {
        return;
    }

    $now = $now ?? time();
    $DB->execute(
        'UPDATE {videotrack_sessions}
            SET streamedat = :streamedat,
                timemodified = CASE WHEN timemodified < :nowcmp THEN :nowval ELSE timemodified END
          WHERE videotrackid = :videotrackid AND userid = :userid',
        [
            'streamedat' => $now,
            'nowcmp' => $now,
            'nowval' => $now,
            'videotrackid' => $videotrackid,
            'userid' => $userid,
        ]
    );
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
            // Create the initial baseline row under the learner's lock so concurrent view and save never collide.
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
            // Refresh start timestamps for untouched baselines conditionally so concurrent progress is never overwritten.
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
 * Normalizes SSR HTML/JSON escaping in a HeyGen page response so embedded media URLs and fields parse reliably.
 *
 * @param string $content Raw HTML response body.
 * @return string Normalized content string.
 */
function videotrack_normalize_heygen_html_payload(string $content): string {
    $normalized = preg_replace('/\x5c+u0026/i', '&', $content);
    $normalized = preg_replace('/\x5c+u003d/i', '=', (string)$normalized);
    return str_replace(
        ['\\\\/', '\\/', '\\"', "\\'", '&amp;'],
        ['/', '/', '"', "'", '&'],
        (string)$normalized
    );
}

/**
 * Extracts the best matching public HeyGen CDN MP4 URL (resource2.heygen.ai) from a HeyGen HTML/SSR payload.
 *
 * Ignores obfuscated files2.heygen.ai SSR URLs (which fail with HTTP 403 outside HeyGen's JS runtime),
 * strips transient CloudFront download/signature query parameters to produce permanent clean MP4 URLs,
 * and prioritizes 1080p/caption streams matching the requested 32-hex HeyGen video ID.
 *
 * @param string $content Raw HTML payload from app.heygen.com.
 * @param string $sourceurl Original app.heygen.com URL.
 * @return string Validated clean HTTPS HeyGen CDN MP4 URL, or empty string if none found.
 */
function videotrack_parse_heygen_mp4_from_html(string $content, string $sourceurl = ''): string {
    if ($content === '') {
        return '';
    }

    $normalized = videotrack_normalize_heygen_html_payload($content);
    $rawcandidates = [];

    if (
        preg_match_all(
            '#\x22(https://(?:resource2|resource)[.]heygen[.]ai/[^\x22\x5c<>\s?]+?[.]mp4(?:[?][^\x22\x5c<>\s]*)?)\x22#i',
            $normalized,
            $quotedmatches
        )
    ) {
        foreach ($quotedmatches[1] as $item) {
            $rawcandidates[] = $item;
        }
    }

    if (
        preg_match_all(
            '#https://(?:resource2|resource)[.]heygen[.]ai/[^\x22\x27\x5c<>\s?]+?[.]mp4(?:[?][^\x22\x27\x5c<>\s]*)?#i',
            $normalized,
            $generalmatches
        )
    ) {
        foreach ($generalmatches[0] as $item) {
            $rawcandidates[] = $item;
        }
    }

    if (empty($rawcandidates)) {
        return '';
    }

    $valid = [];
    foreach ($rawcandidates as $candidate) {
        $trimmed = rtrim($candidate, '\\');
        $canonical = videotrack_canonicalize_heygen_cdn_mp4_url($trimmed);
        if ($canonical !== '' && !in_array($canonical, $valid, true)) {
            $valid[] = $canonical;
        }
    }

    if (empty($valid)) {
        return '';
    }

    $targetid = videotrack_extract_heygen_video_id($sourceurl);
    $pool = [];
    if ($targetid !== '') {
        foreach ($valid as $candidateurl) {
            $urlpath = strtolower((string)parse_url($candidateurl, PHP_URL_PATH));
            if (strpos($urlpath, $targetid) !== false) {
                $pool[] = $candidateurl;
            }
        }
    }
    if (empty($pool)) {
        $pool = $valid;
    }

    $besturl = $pool[0];
    $bestscore = -1;
    foreach ($pool as $idx => $candidateurl) {
        $lowerpath = strtolower((string)parse_url($candidateurl, PHP_URL_PATH));
        $query = (string)parse_url($candidateurl, PHP_URL_QUERY);
        $score = 100 - min(99, $idx);
        if (
            $query !== ''
            && (strpos($query, 'Signature=') !== false
                || strpos($query, 'Policy=') !== false
                || strpos($query, 'X-Amz-Signature=') !== false)
        ) {
            $score += 500;
        }
        if (strpos($lowerpath, '1920x1080') !== false || strpos($lowerpath, '1080x1920') !== false) {
            $score += 400;
        } else if (strpos($lowerpath, '1080') !== false) {
            $score += 300;
        } else if (strpos($lowerpath, '1280x720') !== false || strpos($lowerpath, '720x1280') !== false) {
            $score += 200;
        }
        if (strpos($lowerpath, '_caption.mp4') !== false) {
            $score += 150;
        }
        if ($score > $bestscore) {
            $bestscore = $score;
            $besturl = $candidateurl;
        }
    }

    return $besturl;
}

/**
 * Extracts the video duration in whole seconds from a HeyGen HTML/SSR payload (JSON-LD VideoObject or SSR JSON).
 *
 * @param string $content Raw HTML payload from app.heygen.com.
 * @return int Positive duration in whole seconds, or 0 if not present.
 */
function videotrack_parse_heygen_duration_from_html(string $content): int {
    if ($content === '') {
        return 0;
    }

    // 1. Structured Schema.org JSON-LD (<script type="application/ld+json"> VideoObject.duration).
    if (
        preg_match_all(
            '#<script\b[^>]*\btype=[\x22\x27]application/ld\+json[\x22\x27][^>]*>(.*?)</script>#is',
            $content,
            $ldmatches
        )
    ) {
        foreach ($ldmatches[1] as $rawjson) {
            $decoded = json_decode(trim($rawjson), true);
            if (!is_array($decoded)) {
                continue;
            }
            $nodes = isset($decoded[0]) ? $decoded : [$decoded];
            if (isset($decoded['@graph']) && is_array($decoded['@graph'])) {
                $nodes = array_merge($nodes, $decoded['@graph']);
            }
            foreach ($nodes as $node) {
                if (is_array($node) && !empty($node['duration']) && is_string($node['duration'])) {
                    $parsed = videotrack_parse_iso8601_duration($node['duration']);
                    if ($parsed > 0) {
                        return $parsed;
                    }
                }
            }
        }
    }

    $normalized = videotrack_normalize_heygen_html_payload($content);

    // 2. Fallback ISO-8601 duration attribute in SSR payload.
    if (preg_match('/\x22duration\x22\s*:\s*\x22(P(?:\d+D)?T[0-9HMS.]+)\x22/i', $normalized, $isomatch) === 1) {
        $parsed = videotrack_parse_iso8601_duration($isomatch[1]);
        if ($parsed > 0) {
            return $parsed;
        }
    }

    // 3. Fallback numeric duration (seconds) in SSR video metadata JSON.
    if (preg_match('/\x22(?:video_duration|duration)\x22\s*:\s*([0-9]+(?:\.[0-9]+)?)(?=[,\}\s])/', $normalized, $nummatch) === 1) {
        $val = (float)$nummatch[1];
        if (is_finite($val) && $val > 0.0 && $val <= 86400.0) {
            return max(1, (int)floor($val));
        }
    }

    return 0;
}

/**
 * Parses the moov/mvhd duration from an in-memory ISO BMFF (MP4/M4V/MOV) binary prefix buffer.
 *
 * @param string $buffer Leading binary bytes of an MP4 stream.
 * @return int Duration in whole seconds, or 0 if not present in the buffer.
 */
function videotrack_parse_mp4_duration_from_bytes(string $buffer): int {
    $length = strlen($buffer);
    $offset = 0;
    $maxboxes = 64;

    for ($i = 0; $i < $maxboxes && ($offset + 8) <= $length; $i++) {
        $unpacked = unpack('Nsize/a4type', substr($buffer, $offset, 8));
        $boxsize = (int)$unpacked['size'];
        $boxtype = $unpacked['type'];
        $headersize = 8;

        if ($boxsize === 1) {
            if (($offset + 16) > $length) {
                return 0;
            }
            $boxsize = (int)unpack('Jsize', substr($buffer, $offset + 8, 8))['size'];
            $headersize = 16;
        } else if ($boxsize === 0) {
            $boxsize = $length - $offset;
        }

        if ($boxsize < $headersize) {
            return 0;
        }

        if ($boxtype === 'moov') {
            $moovend = min($length, $offset + $boxsize);
            $childoffset = $offset + $headersize;
            for ($j = 0; $j < $maxboxes && ($childoffset + 8) <= $moovend; $j++) {
                $cunpacked = unpack('Nsize/a4type', substr($buffer, $childoffset, 8));
                $csize = (int)$cunpacked['size'];
                $ctype = $cunpacked['type'];
                $cheadersize = 8;

                if ($csize === 1) {
                    if (($childoffset + 16) > $moovend) {
                        return 0;
                    }
                    $csize = (int)unpack('Jsize', substr($buffer, $childoffset + 8, 8))['size'];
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
                    $payload = substr($buffer, $childoffset + $cheadersize, $payloadlen);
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

        if (($offset + $boxsize) > $length) {
            return 0;
        }
        $offset += $boxsize;
    }

    return 0;
}

/**
 * Probes the moov/mvhd duration from the leading 256 KB of a validated HeyGen CDN MP4 stream.
 *
 * Used only as a server-side fallback for legacy HeyGen pages that omit JSON-LD duration metadata.
 *
 * @param string $mp4url Validated HTTPS HeyGen CDN MP4 URL.
 * @return int Detected duration in whole seconds, or 0 if unavailable.
 */
function videotrack_probe_heygen_mp4_header_duration(string $mp4url): int {
    global $CFG;

    if (!videotrack_is_heygen_cdn_url($mp4url) || (defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
        return 0;
    }

    $endpoint = videotrack_resolve_public_preview_endpoint($mp4url);
    if ($endpoint === null) {
        return 0;
    }

    require_once($CFG->libdir . '/filelib.php');
    $maxbytes = 262144;
    $buffer = '';
    $curl = new curl();
    $curl->resetHeader();
    $curl->setHeader(['Range: bytes=0-' . ($maxbytes - 1)]);
    $curlopts = [
        'CURLOPT_USERAGENT' => 'MoodleVideoTrackDurationProbe/1.0',
        'CURLOPT_SSL_VERIFYPEER' => true,
        'CURLOPT_SSL_VERIFYHOST' => 2,
        'CURLOPT_TIMEOUT' => 5,
        'CURLOPT_CONNECTTIMEOUT' => 3,
        'CURLOPT_FOLLOWLOCATION' => false,
        'CURLOPT_MAXREDIRS' => 0,
        'CURLOPT_WRITEFUNCTION' => static function ($ch, string $chunk) use (&$buffer, $maxbytes): int {
            unset($ch);
            $remaining = $maxbytes - strlen($buffer);
            if ($remaining <= 0) {
                return 0;
            }
            if (strlen($chunk) > $remaining) {
                $buffer .= substr($chunk, 0, $remaining);
                return 0;
            }
            $buffer .= $chunk;
            return strlen($chunk);
        },
    ];
    if (empty($CFG->proxyhost) && filter_var($endpoint['host'], FILTER_VALIDATE_IP) === false) {
        $pinnedip = (strpos($endpoint['ip'], ':') !== false) ? ('[' . $endpoint['ip'] . ']') : $endpoint['ip'];
        $curlopts['CURLOPT_RESOLVE'] = [$endpoint['host'] . ':' . $endpoint['port'] . ':' . $pinnedip];
    }
    $curl->setopt($curlopts);
    $curl->get($mp4url);

    if (strlen($buffer) < 32 || !videotrack_has_valid_video_container_header($buffer)) {
        return 0;
    }

    return videotrack_parse_mp4_duration_from_bytes($buffer);
}

/**
 * Fetches an allowlisted HeyGen video/share page and extracts both its direct CDN MP4 URL and duration.
 *
 * Enforces strict HTTPS host validation (app.heygen.com), TLS peer verification, public-IP DNS pinning,
 * at most one same-host HTTPS redirect, and exact HeyGen CDN MP4 host validation.
 *
 * @param string $url Allowlisted HeyGen page URL.
 * @param curl|null $curlclient Optional curl client override for offline unit testing.
 * @return array ['mp4url' => string, 'duration' => int]
 */
function videotrack_extract_heygen_metadata(string $url, ?curl $curlclient = null): array {
    global $CFG;
    static $requestcache = [];

    if (!videotrack_is_allowed_heygen_url($url)) {
        return ['mp4url' => $url, 'duration' => 0];
    }

    if ($curlclient === null && isset($requestcache[$url])) {
        return $requestcache[$url];
    }

    // Prevent live outbound network calls during automated PHPUnit runs unless a mock curl client is injected.
    if ($curlclient === null && defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
        return ['mp4url' => $url, 'duration' => 0];
    }

    require_once($CFG->libdir . '/filelib.php');

    $currenturl = trim($url);
    $content = '';

    for ($hop = 0; $hop <= 1; $hop++) {
        $curlopts = [
            'CURLOPT_USERAGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 ' .
                '(KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_TIMEOUT' => 10,
            'CURLOPT_CONNECTTIMEOUT' => 5,
            'CURLOPT_FOLLOWLOCATION' => false,
            'CURLOPT_MAXREDIRS' => 0,
        ];

        if ($curlclient === null) {
            $endpoint = videotrack_resolve_public_preview_endpoint($currenturl);
            if ($endpoint === null) {
                $fallback = ['mp4url' => $url, 'duration' => 0];
                $requestcache[$url] = $fallback;
                return $fallback;
            }
            if (empty($CFG->proxyhost) && filter_var($endpoint['host'], FILTER_VALIDATE_IP) === false) {
                $pinnedip = (strpos($endpoint['ip'], ':') !== false) ? ('[' . $endpoint['ip'] . ']') : $endpoint['ip'];
                $curlopts['CURLOPT_RESOLVE'] = [$endpoint['host'] . ':' . $endpoint['port'] . ':' . $pinnedip];
            }
        }

        $curl = $curlclient ?? new curl();
        $curl->setopt($curlopts);
        $body = $curl->get($currenturl);
        $info = is_array($curl->get_info()) ? $curl->get_info() : [];
        $httpcode = isset($info['http_code']) ? (int)$info['http_code'] : 200;

        if ($hop === 0 && in_array($httpcode, [301, 302, 303, 307, 308], true)) {
            $redirecturl = trim((string)($info['redirect_url'] ?? ''));
            if ($redirecturl === '' && is_array($curl->getResponse())) {
                foreach ($curl->getResponse() as $hname => $hval) {
                    if (strtolower((string)$hname) === 'location' && is_string($hval)) {
                        $redirecturl = trim($hval);
                        break;
                    }
                }
            }
            if ($redirecturl !== '' && strpos($redirecturl, '/') === 0 && strpos($redirecturl, '//') !== 0) {
                $redirecturl = 'https://app.heygen.com' . $redirecturl;
            }
            if ($redirecturl !== '' && videotrack_is_allowed_heygen_url($redirecturl)) {
                $currenturl = $redirecturl;
                continue;
            }
        }

        $content = is_string($body) ? $body : '';
        break;
    }

    // Cap scanned payload at 2 MB to avoid excessive regex work on unexpectedly large responses.
    if (strlen($content) > 2097152) {
        $content = substr($content, 0, 2097152);
    }

    $mp4url = videotrack_parse_heygen_mp4_from_html($content, $currenturl);
    $duration = videotrack_parse_heygen_duration_from_html($content);

    if ($duration <= 0 && $mp4url !== '' && $curlclient === null) {
        $duration = videotrack_probe_heygen_mp4_header_duration($mp4url);
    }

    $result = [
        'mp4url' => ($mp4url !== '') ? $mp4url : $url,
        'duration' => $duration,
    ];

    if ($curlclient === null) {
        $requestcache[$url] = $result;
    }

    return $result;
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

    $meta = videotrack_extract_heygen_metadata($url, $curlclient);
    return $meta['mp4url'];
}

/**
 * Checks whether a HeyGen CDN MP4 URL is missing required CloudFront signatures or is expired / near expiry.
 *
 * Legacy static HeyGen URLs outside /video/transcode/ without expiration parameters never expire and return false,
 * whereas /video/transcode/ streams require an unexpired CloudFront signature and self-heal if unsigned or expired.
 *
 * @param string $url Candidate HeyGen CDN MP4 URL.
 * @param int|null $now Optional current Unix timestamp override for testing.
 * @param int $leeway Refresh safety margin in seconds before hard expiration.
 * @return bool True if unsigned transcode stream or signed and expired (or expiring within $leeway seconds).
 */
function videotrack_is_heygen_url_expired(string $url, ?int $now = null, int $leeway = 3600): bool {
    if (!videotrack_is_heygen_cdn_url($url)) {
        return false;
    }

    $lowerpath = strtolower((string)parse_url($url, PHP_URL_PATH));
    $istranscode = (strpos($lowerpath, '/video/transcode/') !== false);

    $query = (string)parse_url($url, PHP_URL_QUERY);
    if ($query === '') {
        return $istranscode;
    }

    parse_str($query, $params);
    if (
        $istranscode
        && empty($params['Signature'])
        && empty($params['Policy'])
        && empty($params['X-Amz-Signature'])
    ) {
        return true;
    }

    $now = $now ?? time();
    $margin = max(0, $leeway);

    if (isset($params['Expires']) && is_scalar($params['Expires'])) {
        $rawexp = trim((string)$params['Expires']);
        if ($rawexp !== '' && ctype_digit($rawexp)) {
            return $now >= ((int)$rawexp - $margin);
        }
    }

    if (
        isset($params['X-Amz-Date'], $params['X-Amz-Expires'])
        && is_scalar($params['X-Amz-Date'])
        && is_scalar($params['X-Amz-Expires'])
    ) {
        $amzdate = \DateTimeImmutable::createFromFormat(
            'Ymd\THis\Z',
            trim((string)$params['X-Amz-Date']),
            new \DateTimeZone('UTC')
        );
        $amzttl = trim((string)$params['X-Amz-Expires']);
        if ($amzdate instanceof \DateTimeImmutable && $amzttl !== '' && ctype_digit($amzttl)) {
            $expiresat = $amzdate->getTimestamp() + (int)$amzttl;
            return $now >= ($expiresat - $margin);
        }
    }

    return false;
}

/**
 * Ensures a videotrack record's HeyGen URL is resolved to a fresh CDN MP4 stream, transparently refreshing expired
 * CloudFront signatures from the canonical https://app.heygen.com/videos/{id} page when needed.
 *
 * Non-HeyGen URLs and unexpired HeyGen CDN URLs return immediately with zero network or database overhead.
 *
 * @param stdClass $videotrack Activity record (containing id, videourl, and optional manualtime).
 * @param curl|null $curlclient Optional curl client override for unit testing.
 * @param int|null $now Optional Unix timestamp override for unit testing.
 * @return string Sanitized video URL (with refreshed HeyGen MP4 URL when applicable).
 */
function videotrack_ensure_fresh_heygen_url(
    stdClass $videotrack,
    ?curl $curlclient = null,
    ?int $now = null
): string {
    global $DB;

    $rawurl = html_entity_decode(trim((string)($videotrack->videourl ?? '')));
    if ($rawurl === '') {
        return '';
    }
    $clean = videotrack_sanitize_video_url($rawurl);
    if ($clean === '') {
        return '';
    }

    $pageurl = '';
    if (videotrack_is_allowed_heygen_url($clean)) {
        $pageurl = $clean;
    } else if (
        videotrack_is_obfuscated_heygen_files_url($clean)
        || (videotrack_is_heygen_cdn_url($clean) && videotrack_is_heygen_url_expired($clean, $now))
    ) {
        $heygenid = videotrack_extract_heygen_video_id($clean);
        if ($heygenid !== '') {
            $pageurl = 'https://app.heygen.com/videos/' . $heygenid;
        }
    }

    if ($pageurl === '') {
        return $clean;
    }

    $meta = videotrack_extract_heygen_metadata($pageurl, $curlclient);
    $freshmp4 = (string)($meta['mp4url'] ?? '');
    if ($freshmp4 === '' || $freshmp4 === $pageurl || !videotrack_is_heygen_cdn_url($freshmp4)) {
        return $clean;
    }

    $videotrack->videourl = $freshmp4;
    if (!empty($videotrack->id)) {
        $DB->set_field('videotrack', 'videourl', $freshmp4, ['id' => (int)$videotrack->id]);
        if ((int)($videotrack->manualtime ?? 0) <= 0 && !empty($meta['duration']) && (int)$meta['duration'] > 0) {
            $videotrack->manualtime = (int)$meta['duration'];
            $DB->set_field('videotrack', 'manualtime', (int)$meta['duration'], ['id' => (int)$videotrack->id]);
        }
    }

    return $freshmp4;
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
    $videotrack->externalnotice = isset($videotrack->externalnotice) ? (!empty($videotrack->externalnotice) ? 1 : 0) : 1;
    $videotrack->targetpercent = isset($videotrack->targetpercent) ? (int)$videotrack->targetpercent : 0;

    if (isset($videotrack->manualtime_h) || isset($videotrack->manualtime_m) || isset($videotrack->manualtime_s)) {
        $h = (int)($videotrack->manualtime_h ?? 0);
        $m = (int)($videotrack->manualtime_m ?? 0);
        $s = (int)($videotrack->manualtime_s ?? 0);
        $videotrack->manualtime = ($h * 3600) + ($m * 60) + $s;
    }

    if (!empty($videotrack->videourl)) {
        $cleaninput = videotrack_sanitize_video_url((string)$videotrack->videourl);
        if ($cleaninput !== '' && videotrack_is_allowed_heygen_url($cleaninput)) {
            $heygenmeta = videotrack_extract_heygen_metadata($cleaninput);
            $videotrack->videourl = $heygenmeta['mp4url'];
            if ((int)($videotrack->manualtime ?? 0) <= 0 && (int)$heygenmeta['duration'] > 0) {
                $videotrack->manualtime = (int)$heygenmeta['duration'];
            }
        } else {
            $videotrack->videourl = videotrack_process_video_url($videotrack->videourl);
            if (
                (int)($videotrack->manualtime ?? 0) <= 0
                && empty($videotrack->isgdrive)
                && videotrack_extract_youtube_id($videotrack->videourl) !== ''
            ) {
                $ytduration = videotrack_extract_youtube_duration($videotrack->videourl);
                if ($ytduration > 0) {
                    $videotrack->manualtime = $ytduration;
                }
            }
        }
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

    videotrack_sync_cached_thumbnail((string)($videotrack->videourl ?? ''), $context);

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
    $videotrack->externalnotice = isset($videotrack->externalnotice) ? (!empty($videotrack->externalnotice) ? 1 : 0) : 1;
    if (isset($videotrack->targetpercent)) {
        $videotrack->targetpercent = (int)$videotrack->targetpercent;
    }

    if (isset($videotrack->manualtime_h) || isset($videotrack->manualtime_m) || isset($videotrack->manualtime_s)) {
        $h = (int)($videotrack->manualtime_h ?? 0);
        $m = (int)($videotrack->manualtime_m ?? 0);
        $s = (int)($videotrack->manualtime_s ?? 0);
        $videotrack->manualtime = ($h * 3600) + ($m * 60) + $s;
    }

    if (!empty($videotrack->videourl)) {
        $cleaninput = videotrack_sanitize_video_url((string)$videotrack->videourl);
        if ($cleaninput !== '' && videotrack_is_allowed_heygen_url($cleaninput)) {
            $heygenmeta = videotrack_extract_heygen_metadata($cleaninput);
            $videotrack->videourl = $heygenmeta['mp4url'];
            if ((int)($videotrack->manualtime ?? 0) <= 0 && (int)$heygenmeta['duration'] > 0) {
                $videotrack->manualtime = (int)$heygenmeta['duration'];
            }
        } else {
            $videotrack->videourl = videotrack_process_video_url($videotrack->videourl);
            if (
                (int)($videotrack->manualtime ?? 0) <= 0
                && empty($videotrack->isgdrive)
                && videotrack_extract_youtube_id($videotrack->videourl) !== ''
            ) {
                $ytduration = videotrack_extract_youtube_duration($videotrack->videourl);
                if ($ytduration > 0) {
                    $videotrack->manualtime = $ytduration;
                }
            }
        }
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

    videotrack_sync_cached_thumbnail((string)($videotrack->videourl ?? ''), $context);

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
    $DB->delete_records('videotrack_sessions', ['videotrackid' => $videotrack->id]);

    $cm = get_coursemodule_from_instance('videotrack', $id);
    if ($cm) {
        $context = context_module::instance($cm->id);
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, 'mod_videotrack', 'video');
        $fs->delete_area_files($context->id, 'mod_videotrack', 'captions');
        $fs->delete_area_files($context->id, 'mod_videotrack', 'transcription');
        $fs->delete_area_files($context->id, 'mod_videotrack', 'thumbnail');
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
    if (!in_array($filearea, ['video', 'captions', 'transcription', 'thumbnail'], true)) {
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

    if ($filearea === 'video') {
        global $USER;
        videotrack_record_local_video_stream((int)$cm->instance, (int)($USER->id ?? 0));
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
