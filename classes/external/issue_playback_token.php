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
 * Web service function for issuing short-lived chained per-segment playback tokens.
 *
 * @package    mod_videotrack
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\external;

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use invalid_parameter_exception;
use mod_videotrack\local\progress_lock;
use stdClass;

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
 * Issues short-lived per-segment playback tokens bound to an initialized view session (GHSA-737q-wff7-99cp).
 */
class issue_playback_token extends external_api {
    /**
     * Time-to-live in seconds for each short-lived segment playback token.
     */
    public const TOKEN_TTL_SECONDS = 45;

    /**
     * Maximum lifetime in seconds for an idle player view session.
     */
    public const SESSION_MAX_IDLE_SECONDS = 43200;

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module ID.'),
            'sessionkey' => new external_value(PARAM_ALPHANUM, 'The view session key initialized by view.php.'),
            'prevtoken' => new external_value(
                PARAM_ALPHANUM,
                'Previous short-lived segment token when chaining to the next segment.',
                VALUE_DEFAULT,
                ''
            ),
            'currenttime' => new external_value(
                PARAM_INT,
                'Current player playback position in seconds.',
                VALUE_DEFAULT,
                0
            ),
        ]);
    }

    /**
     * Issues an initial or chained short-lived playback token for the next video segment.
     *
     * @param int $cmid Course module ID.
     * @param string $sessionkey View session key.
     * @param string $prevtoken Previous segment token (empty when starting or resuming after pause).
     * @param int $currenttime Current player position in seconds.
     * @return array Token payload.
     */
    public static function execute($cmid, $sessionkey, $prevtoken = '', $currenttime = 0) {
        global $CFG, $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'sessionkey' => $sessionkey,
            'prevtoken' => $prevtoken,
            'currenttime' => $currenttime,
        ]);

        $cmid = (int)$params['cmid'];
        $sessionkey = (string)$params['sessionkey'];
        $prevtoken = (string)$params['prevtoken'];
        $currenttime = (int)$params['currenttime'];

        if ($currenttime < 0) {
            throw new invalid_parameter_exception('Playback position cannot be negative.');
        }

        $cm = get_coursemodule_from_id('videotrack', $cmid, 0, false, MUST_EXIST);
        $videotrack = $DB->get_record(
            'videotrack',
            ['id' => $cm->instance],
            'id, videourl, targetpercent, isgdrive, manualtime, timemodified',
            MUST_EXIST
        );

        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/videotrack:view', $context);

        require_once($CFG->dirroot . '/mod/videotrack/lib.php');

        if (preg_match('/^[a-f0-9]{48}$/', $sessionkey) !== 1) {
            return self::failure_response();
        }

        $targetpercent = (int)$videotrack->targetpercent;
        $duration = videotrack_resolve_authoritative_duration($videotrack, $context->id);
        if ($targetpercent > 0 && $duration <= 0) {
            return self::failure_response();
        }

        $useslocalfile = ($targetpercent > 0) && videotrack_uses_local_video_file($videotrack, $context->id);
        $videotrackid = (int)$videotrack->id;
        $userid = (int)$USER->id;

        $lock = progress_lock::acquire($videotrackid, $userid, progress_lock::SAVE_TIMEOUT);
        if (!$lock) {
            return self::failure_response();
        }

        try {
            $now = time();
            progress_lock::mark_primary('videotrack_sessions');
            $session = $DB->get_record('videotrack_sessions', [
                'sessionkey' => $sessionkey,
                'videotrackid' => $videotrackid,
                'userid' => $userid,
            ]);

            if (!$session || ($now - (int)$session->timemodified) > self::SESSION_MAX_IDLE_SECONDS) {
                return self::failure_response();
            }

            // For locally uploaded Moodle video files, require server-recorded pluginfile stream delivery.
            if ($useslocalfile && (int)$session->streamedat < max(1, (int)($videotrack->timemodified ?? 0))) {
                return self::failure_response();
            }

            $effectiveduration = ($duration > 0) ? $duration : max(60, $currenttime + 15);
            $segmentlength = save_progress::get_segment_length($effectiveduration);

            $hasunexpiredgrant = !empty($session->activegrant) && $now <= (int)$session->grantexpires;

            if ($prevtoken === '' || !$hasunexpiredgrant) {
                // Start or resume lease strictly from the already server-verified playback position.
                $basepos = min($effectiveduration, max((int)$session->verifiedposition, (int)$session->anchorposition));
                $nextpos = min($effectiveduration, $basepos + $segmentlength);
                $span = max(1, $nextpos - $basepos);
                $rawtoken = bin2hex(random_bytes(16));
                $expiresat = $now + self::TOKEN_TTL_SECONDS;

                $update = new stdClass();
                $update->id = $session->id;
                $update->clockanchorpos = $basepos;
                $update->clockanchortime = $now;
                $update->prevgrant = null;
                $update->prevgrantposition = $basepos;
                $update->activegrant = hash('sha256', $rawtoken);
                $update->grantposition = $nextpos;
                $update->grantexpires = $expiresat;
                $update->lasttokenat = $now;
                $update->lastgrantspan = $span;
                $update->timemodified = $now;
                $DB->update_record('videotrack_sessions', $update);

                return [
                    'success' => true,
                    'playbacktoken' => $rawtoken,
                    'grantposition' => $nextpos,
                    'segmentlength' => $segmentlength,
                    'nextafter' => self::min_elapsed_for_span($span),
                    'expiresat' => $expiresat,
                ];
            }

            if (
                preg_match('/^[a-f0-9]{32}$/', $prevtoken) !== 1
                || !hash_equals((string)$session->activegrant, hash('sha256', $prevtoken))
            ) {
                return self::failure_response();
            }

            $prevgrantpos = (int)$session->grantposition;

            // If the final segment is already unlocked, allow refreshing the short-lived token TTL before final flush.
            if ($prevgrantpos >= $effectiveduration) {
                $rawtoken = bin2hex(random_bytes(16));
                $expiresat = $now + self::TOKEN_TTL_SECONDS;

                $update = new stdClass();
                $update->id = $session->id;
                $update->prevgrant = $session->activegrant;
                $update->prevgrantposition = $prevgrantpos;
                $update->activegrant = hash('sha256', $rawtoken);
                $update->grantexpires = $expiresat;
                $update->timemodified = $now;
                $DB->update_record('videotrack_sessions', $update);

                return [
                    'success' => true,
                    'playbacktoken' => $rawtoken,
                    'grantposition' => $prevgrantpos,
                    'segmentlength' => $segmentlength,
                    'nextafter' => 1,
                    'expiresat' => $expiresat,
                ];
            }

            // Enforce real wall-clock playback pacing on the prior segment before unlocking the next segment.
            $stepelapsed = max(0, $now - (int)$session->lasttokenat);
            $minstep = self::min_elapsed_for_span(max(1, (int)$session->lastgrantspan));
            if ($stepelapsed < $minstep) {
                return self::failure_response();
            }

            $totalelapsed = max(0, $now - (int)$session->clockanchortime);
            $maxunlocked = ((float)$totalelapsed * save_progress::MAX_PLAYBACK_RATE) + 1.8;
            if (($prevgrantpos - (int)$session->clockanchorpos) > $maxunlocked) {
                return self::failure_response();
            }

            $nextpos = min($effectiveduration, $prevgrantpos + $segmentlength);
            $span = max(1, $nextpos - $prevgrantpos);
            $rawtoken = bin2hex(random_bytes(16));
            $expiresat = $now + self::TOKEN_TTL_SECONDS;

            $update = new stdClass();
            $update->id = $session->id;
            $update->prevgrant = $session->activegrant;
            $update->prevgrantposition = $prevgrantpos;
            $update->verifiedposition = max((int)$session->verifiedposition, $prevgrantpos);
            $update->activegrant = hash('sha256', $rawtoken);
            $update->grantposition = $nextpos;
            $update->grantexpires = $expiresat;
            $update->lasttokenat = $now;
            $update->lastgrantspan = $span;
            $update->timemodified = $now;
            $DB->update_record('videotrack_sessions', $update);

            return [
                'success' => true,
                'playbacktoken' => $rawtoken,
                'grantposition' => $nextpos,
                'segmentlength' => $segmentlength,
                'nextafter' => self::min_elapsed_for_span($span),
                'expiresat' => $expiresat,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Computes the minimum wall-clock seconds required before chaining past a segment of length $span.
     *
     * @param int $span Segment span in seconds.
     * @return int Minimum elapsed seconds (>= 1).
     */
    public static function min_elapsed_for_span(int $span): int {
        if ($span <= 2) {
            return 1;
        }
        return max(1, (int)floor(($span - 1.2) / save_progress::MAX_PLAYBACK_RATE));
    }

    /**
     * Returns an empty rejected token response structure.
     *
     * @return array
     */
    private static function failure_response(): array {
        return [
            'success' => false,
            'playbacktoken' => '',
            'grantposition' => 0,
            'segmentlength' => 0,
            'nextafter' => 0,
            'expiresat' => 0,
        ];
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns() {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'True if a segment token was issued.'),
            'playbacktoken' => new external_value(PARAM_ALPHANUM, 'Short-lived segment verification token.'),
            'grantposition' => new external_value(PARAM_INT, 'Maximum playback position in seconds covered by this token.'),
            'segmentlength' => new external_value(PARAM_INT, 'Segment length in seconds.'),
            'nextafter' => new external_value(PARAM_INT, 'Minimum seconds before requesting the next segment token.'),
            'expiresat' => new external_value(PARAM_INT, 'Unix timestamp when this token expires.'),
        ]);
    }
}
