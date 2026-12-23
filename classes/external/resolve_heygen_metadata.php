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
 * Web service function for resolving direct MP4 URL and duration metadata from an allowlisted HeyGen link.
 *
 * @package    mod_videotrack
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\external;

use context;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use invalid_parameter_exception;

defined('MOODLE_INTERNAL') || die();

if (!class_exists(external_api::class)) {
    global $CFG;
    require_once($CFG->libdir . '/externallib.php');
    class_alias('external_api', external_api::class);
    class_alias('external_function_parameters', external_function_parameters::class);
    class_alias('external_single_structure', external_single_structure::class);
    class_alias('external_value', external_value::class);
}

/**
 * Resolves duration and direct CDN stream metadata for HeyGen URLs in the activity settings form.
 */
class resolve_heygen_metadata extends external_api {
    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters() {
        return new external_function_parameters([
            'contextid' => new external_value(PARAM_INT, 'The course or module context ID.'),
            'url' => new external_value(PARAM_URL, 'Candidate HeyGen video URL.'),
        ]);
    }

    /**
     * Extracts duration and direct CDN MP4 metadata for an allowlisted HeyGen URL on behalf of an editing teacher.
     *
     * @param int $contextid Course or module context ID.
     * @param string $url Candidate HeyGen URL.
     * @return array
     */
    public static function execute($contextid, $url) {
        global $CFG;

        $params = self::validate_parameters(self::execute_parameters(), [
            'contextid' => $contextid,
            'url' => $url,
        ]);

        $context = context::instance_by_id((int)$params['contextid'], MUST_EXIST);
        if ((int)$context->contextlevel !== CONTEXT_COURSE && (int)$context->contextlevel !== CONTEXT_MODULE) {
            throw new invalid_parameter_exception('Invalid context level for HeyGen metadata resolution.');
        }

        self::validate_context($context);
        if ((int)$context->contextlevel === CONTEXT_COURSE) {
            require_capability('mod/videotrack:addinstance', $context);
        } else {
            get_coursemodule_from_id('videotrack', $context->instanceid, 0, false, MUST_EXIST);
            require_capability('moodle/course:manageactivities', $context);
        }

        require_once($CFG->dirroot . '/mod/videotrack/lib.php');

        $cleanurl = videotrack_sanitize_video_url((string)$params['url']);
        if ($cleanurl === '') {
            return [
                'resolved' => false,
                'duration' => 0,
                'mp4url' => '',
            ];
        }

        if (videotrack_is_allowed_heygen_url($cleanurl)) {
            $meta = videotrack_extract_heygen_metadata($cleanurl);
            $rawmp4 = (string)($meta['mp4url'] ?? '');
            $mp4url = ($rawmp4 !== '' && $rawmp4 !== $cleanurl && videotrack_is_heygen_cdn_url($rawmp4))
                ? $rawmp4
                : '';
            $duration = max(0, (int)($meta['duration'] ?? 0));

            return [
                'resolved' => ($mp4url !== '' || $duration > 0),
                'duration' => $duration,
                'mp4url' => $mp4url,
            ];
        }

        if (videotrack_extract_youtube_id($cleanurl) !== '') {
            $ytduration = max(0, videotrack_extract_youtube_duration($cleanurl));
            return [
                'resolved' => ($ytduration > 0),
                'duration' => $ytduration,
                'mp4url' => '',
            ];
        }

        return [
            'resolved' => false,
            'duration' => 0,
            'mp4url' => '',
        ];
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns() {
        return new external_single_structure([
            'resolved' => new external_value(PARAM_BOOL, 'True if HeyGen metadata was resolved.'),
            'duration' => new external_value(PARAM_INT, 'Detected duration in whole seconds, or 0.'),
            'mp4url' => new external_value(PARAM_URL, 'Validated HTTPS HeyGen CDN MP4 URL, or empty string.'),
        ]);
    }
}
