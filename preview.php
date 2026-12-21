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
 * Authenticated, bounded byte-range preview proxy for external direct MP4/WebM course cards.
 *
 * Allows course-page <video preload="metadata"> cards (including HeyGen and external MP4 links)
 * to render a real keyframe thumbnail from Moodle's own origin without exposing student IP
 * addresses or browser headers to third-party servers prior to the privacy gate (VTRK-PRIV-002).
 *
 * @package     mod_videotrack
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/filelib.php');

$id = required_param('id', PARAM_INT);

$cm = get_coursemodule_from_id('videotrack', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$videotrack = $DB->get_record('videotrack', ['id' => $cm->instance], 'id, videourl, isgdrive, manualtime', MUST_EXIST);

try {
    require_login($course, true, $cm, false, true);
} catch (require_login_exception $e) {
    unset($e);
    http_response_code(403);
    exit;
}

$context = context_module::instance($cm->id);
if (!has_capability('mod/videotrack:view', $context)) {
    http_response_code(403);
    exit;
}

\core\session\manager::write_close();

$freshurl = videotrack_ensure_fresh_heygen_url($videotrack);
$targeturl = videotrack_validate_preview_video_url($freshurl, false);
if ($targeturl === '') {
    http_response_code(404);
    exit;
}

// Bound every byte-range slice to at most 1.5 MB so upstream responses can never exhaust PHP memory.
$maxchunk = 1572864;
$start = 0;
$end = $maxchunk - 1;
$rangeheader = (isset($_SERVER['HTTP_RANGE']) && is_string($_SERVER['HTTP_RANGE']))
    ? trim($_SERVER['HTTP_RANGE'])
    : '';

if ($rangeheader !== '' && preg_match('/^bytes=(\d+)-(\d*)$/', $rangeheader, $rm) === 1) {
    $start = max(0, (int)$rm[1]);
    if ($rm[2] !== '') {
        $requestedend = max($start, (int)$rm[2]);
        $end = min($requestedend, $start + $maxchunk - 1);
    } else {
        $end = $start + $maxchunk - 1;
    }
}
$wantbytes = ($end - $start) + 1;

$currenturl = $targeturl;
$buffer = '';
$overflowed = false;
$httpcode = 0;
$respheaders = [];

for ($hop = 0; $hop <= 2; $hop++) {
    $endpoint = videotrack_resolve_public_preview_endpoint($currenturl);
    if ($endpoint === null) {
        http_response_code(403);
        exit;
    }

    $buffer = '';
    $overflowed = false;
    $curl = new curl();
    $curl->resetHeader();
    $curl->setHeader(['Range: bytes=' . $start . '-' . $end]);
    $curlopts = [
        'CURLOPT_USERAGENT' => 'MoodleVideoTrackPreviewProxy/1.0',
        'CURLOPT_SSL_VERIFYPEER' => true,
        'CURLOPT_SSL_VERIFYHOST' => 2,
        'CURLOPT_TIMEOUT' => 8,
        'CURLOPT_CONNECTTIMEOUT' => 4,
        'CURLOPT_FOLLOWLOCATION' => false,
        'CURLOPT_MAXREDIRS' => 0,
        'CURLOPT_WRITEFUNCTION' => static function ($ch, string $chunk) use (&$buffer, &$overflowed, $wantbytes): int {
            unset($ch);
            $remaining = $wantbytes - strlen($buffer);
            if ($remaining <= 0) {
                $overflowed = true;
                return 0;
            }
            if (strlen($chunk) > $remaining) {
                $buffer .= substr($chunk, 0, $remaining);
                $overflowed = true;
                return 0;
            }
            $buffer .= $chunk;
            return strlen($chunk);
        },
    ];
    // Pin resolved public IP in cURL when connecting directly (no outbound HTTP proxy) to defeat DNS rebinding.
    if (empty($CFG->proxyhost) && filter_var($endpoint['host'], FILTER_VALIDATE_IP) === false) {
        $pinnedip = (strpos($endpoint['ip'], ':') !== false) ? ('[' . $endpoint['ip'] . ']') : $endpoint['ip'];
        $curlopts['CURLOPT_RESOLVE'] = [$endpoint['host'] . ':' . $endpoint['port'] . ':' . $pinnedip];
    }
    $curl->setopt($curlopts);

    $curl->get($currenturl);
    $info = is_array($curl->get_info()) ? $curl->get_info() : [];
    $httpcode = isset($info['http_code']) ? (int)$info['http_code'] : 0;
    $respheaders = is_array($curl->getResponse()) ? $curl->getResponse() : [];

    if (!in_array($httpcode, [301, 302, 303, 307, 308], true)) {
        break;
    }

    $nexturl = (string)($info['redirect_url'] ?? '');
    if ($nexturl === '') {
        foreach ($respheaders as $hname => $hval) {
            if (strtolower((string)$hname) === 'location' && is_string($hval)) {
                $nexturl = trim($hval);
                break;
            }
        }
    }

    $nextclean = videotrack_sanitize_video_url($nexturl);
    if ($nextclean === '') {
        http_response_code(404);
        exit;
    }
    $currenturl = $nextclean;
}

if ($buffer === '' || (!in_array($httpcode, [200, 206], true) && !$overflowed)) {
    http_response_code(404);
    exit;
}

$upstreamtype = '';
$upstreamrange = '';
$upstreamlen = 0;
foreach ($respheaders as $hname => $hval) {
    if (!is_string($hval)) {
        continue;
    }
    $lname = strtolower((string)$hname);
    if ($lname === 'content-type') {
        $upstreamtype = strtolower(trim($hval));
    } else if ($lname === 'content-range') {
        $upstreamrange = trim($hval);
    } else if ($lname === 'content-length') {
        $upstreamlen = max(0, (int)trim($hval));
    }
}

// Require a binary video/octet-stream Content-Type and verify container magic bytes on offset-0 fetches.
$basecontenttype = trim(explode(';', $upstreamtype)[0]);
$allowedupstreamtypes = ($basecontenttype === 'application/octet-stream' || $basecontenttype === 'binary/octet-stream')
    || strpos($basecontenttype, 'video/') === 0;

if (
    !$allowedupstreamtypes
    || ($start === 0 && !videotrack_has_valid_video_container_header($buffer))
) {
    http_response_code(415);
    exit;
}

$urlpath = strtolower((string)parse_url($targeturl, PHP_URL_PATH));
$mimetype = 'video/mp4';
if (substr($urlpath, -5) === '.webm') {
    $mimetype = 'video/webm';
} else if (substr($urlpath, -4) === '.ogg' || substr($urlpath, -4) === '.ogv') {
    $mimetype = 'video/ogg';
} else if (substr($urlpath, -4) === '.mov') {
    $mimetype = 'video/quicktime';
}

$buflen = strlen($buffer);
if ($upstreamrange !== '' && preg_match('/^bytes\s+(\d+)-(\d+)\/(\d+|\*)$/i', $upstreamrange, $crm) === 1) {
    $actualend = (int)$crm[1] + $buflen - 1;
    header('HTTP/1.1 206 Partial Content');
    header('Content-Range: bytes ' . (int)$crm[1] . '-' . $actualend . '/' . $crm[3]);
} else if ($overflowed && $start === 0) {
    $totalspec = ($upstreamlen >= $buflen) ? (string)$upstreamlen : '*';
    header('HTTP/1.1 206 Partial Content');
    header('Content-Range: bytes 0-' . ($buflen - 1) . '/' . $totalspec);
} else {
    header('HTTP/1.1 200 OK');
}

header('Content-Type: ' . $mimetype);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox; default-src 'none'");
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=86400');
header('Content-Length: ' . $buflen);

echo $buffer;
exit;
