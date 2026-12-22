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
 * Web service function for saving video progress.
 *
 * @package    mod_videotrack
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\external;

use completion_info;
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
 * Save progress external API.
 */
class save_progress extends external_api {
    /**
     * Maximum tolerated playback speed multiplier for 1.0x player wall-clock plausibility checks.
     */
    public const MAX_PLAYBACK_RATE = 1.08;

    /**
     * Cumulative grace window in seconds across a continuous playback segment chain.
     */
    public const CLOCK_GRACE_SECONDS = 2;

    /**
     * Small per-step grace window in seconds for network/integer rounding jitter when time has elapsed.
     */
    public const STEP_GRACE_SECONDS = 1;

    /**
     * Returns description of method parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module ID.'),
            'percent' => new external_value(PARAM_INT, 'The progress percentage achieved.'),
            'currenttime' => new external_value(PARAM_INT, 'The highest time in seconds reached.', VALUE_DEFAULT, 0),
            'playbacktoken' => new external_value(
                PARAM_ALPHANUM,
                'Short-lived per-segment playback verification token.',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Executes the save progress action.
     *
     * @param int $cmid
     * @param int $percent
     * @param int $currenttime
     * @param string $playbacktoken
     * @return array
     */
    public static function execute($cmid, $percent, $currenttime = 0, $playbacktoken = '') {
        global $DB, $USER, $CFG;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'percent' => $percent,
            'currenttime' => $currenttime,
            'playbacktoken' => $playbacktoken,
        ]);

        $cmid = (int)$params['cmid'];
        $percent = (int)$params['percent'];
        $currenttime = (int)$params['currenttime'];
        $playbacktoken = (string)$params['playbacktoken'];

        // 1. Server-side range validation (Closes mod_videotrack/VTRK-SEC-001).
        if ($percent < 0 || $percent > 100 || $currenttime < 0) {
            throw new invalid_parameter_exception('Progress out of range.');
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

        // 2. Server-side playback token and plausibility verification (GHSA-737q-wff7-99cp / VTRK-SEC-001).
        $targetpercent = (int)$videotrack->targetpercent;
        $duration = videotrack_resolve_authoritative_duration($videotrack, $context->id);
        $videotrackid = (int)$videotrack->id;
        $userid = (int)$USER->id;

        // 3. Serialise reads, plausibility decisions, and writes per (activity, learner) under a core lock.
        $lock = progress_lock::acquire($videotrackid, $userid, progress_lock::SAVE_TIMEOUT);
        if (!$lock) {
            return self::stored_answer(false, progress_lock::read($videotrackid, $userid) ?: null);
        }

        try {
            $now = time();
            $progress = progress_lock::read($videotrackid, $userid);
            $prevpercent = $progress ? (int)$progress->highestpercent : 0;
            $prevtime = ($progress && isset($progress->highesttime)) ? (int)$progress->highesttime : 0;
            $isadvancing = ($percent > $prevpercent) || ($currenttime > $prevtime);
            $session = null;

            if ($targetpercent > 0 && $isadvancing) {
                if (!$progress) {
                    $progress = self::insert_zero_baseline($videotrackid, $userid, $now);
                    return self::stored_answer(false, $progress);
                }

                if ($duration <= 0) {
                    return self::stored_answer(false, $progress);
                }

                progress_lock::mark_primary('videotrack_sessions');
                $grant = self::resolve_verified_session_grant($videotrack, $context, $userid, $playbacktoken, $now);
                if ($grant === null) {
                    return self::stored_answer(false, $progress);
                }

                [$session, $grantedpos] = $grant;

                if ($grantedpos >= $duration && $currenttime > $duration) {
                    $currenttime = $duration;
                }
                if ($currenttime > $grantedpos) {
                    return self::stored_answer(false, $progress);
                }

                $sessiondelta = $currenttime - (int)$session->clockanchorpos;
                if ($sessiondelta > 0) {
                    $sessionelapsed = max(0, $now - (int)$session->clockanchortime);
                    if ($sessionelapsed < 1) {
                        return self::stored_answer(false, $progress);
                    }
                    $maxsessionadvance = ($sessionelapsed * self::MAX_PLAYBACK_RATE) + self::CLOCK_GRACE_SECONDS;
                    if ($sessiondelta > $maxsessionadvance) {
                        return self::stored_answer(false, $progress);
                    }
                }
            }

            if (!self::is_progress_plausible($progress ?: null, $percent, $currenttime, $targetpercent, $duration, $now)) {
                if (!$progress) {
                    $progress = self::insert_zero_baseline($videotrackid, $userid, $now);
                }
                return self::stored_answer(false, $progress);
            }

            if ($targetpercent > 0) {
                $validatedtime = self::compute_validated_playback_time(
                    $progress ?: null,
                    $currenttime,
                    $now,
                    $percent,
                    $duration
                );
                if ($session !== null) {
                    $maxbysession = (int)$session->clockanchorpos
                        + (int)ceil(max(0, $now - (int)$session->clockanchortime) * self::MAX_PLAYBACK_RATE)
                        + 1;
                    $validatedtime = min($validatedtime, $maxbysession);
                }
                $verifiedpercent = self::compute_percent_from_time($validatedtime, $duration);
                $effectivepercent = max($prevpercent, $verifiedpercent);
                $newtime = max($prevtime, $validatedtime);
            } else {
                $effectivepercent = max($prevpercent, $percent);
                $newtime = max($prevtime, $currenttime);
            }

            $completed = ($targetpercent <= 0 || ($duration > 0 && $effectivepercent >= $targetpercent)) ? 1 : 0;

            if ($progress) {
                $haschanges = ($effectivepercent > $prevpercent)
                    || ($newtime > $prevtime)
                    || ($completed && empty($progress->iscompleted));

                if ($haschanges) {
                    // Write only the columns decided here so a completed row is never reset to zero.
                    $update = new stdClass();
                    $update->id = $progress->id;
                    $update->highestpercent = $effectivepercent;
                    $update->highesttime = $newtime;
                    if ($completed) {
                        $update->iscompleted = 1;
                    }
                    $update->timemodified = $now;
                    $DB->update_record('videotrack_progress', $update);
                    foreach ((array)$update as $field => $value) {
                        $progress->$field = $value;
                    }
                }
            } else {
                $progress = new stdClass();
                $progress->videotrackid = $videotrackid;
                $progress->userid = $userid;
                $progress->highestpercent = $effectivepercent;
                $progress->highesttime = $newtime;
                $progress->iscompleted = $completed;
                $progress->timecreated = $now;
                $progress->timemodified = $now;
                $progress->id = $DB->insert_record('videotrack_progress', $progress);
            }

            if ($session !== null && $newtime > (int)$session->verifiedposition) {
                $DB->execute(
                    'UPDATE {videotrack_sessions}
                        SET verifiedposition = :verifiedposition,
                            timemodified = :timemodified
                      WHERE id = :id AND verifiedposition < :minpos',
                    [
                        'verifiedposition' => $newtime,
                        'timemodified' => $now,
                        'id' => $session->id,
                        'minpos' => $newtime,
                    ]
                );
            }
        } finally {
            $lock->release();
        }

        // Update Moodle completion after releasing the lock so core re-reads the committed row.
        if (!empty($progress->iscompleted)) {
            $course = get_course($cm->course);
            require_once($CFG->libdir . '/completionlib.php');
            $completion = new completion_info($course);
            if ($completion->is_enabled($cm)) {
                $completion->set_module_viewed($cm);
                $completion->update_state($cm, COMPLETION_COMPLETE, $userid);
            }
        }

        return self::stored_answer(true, $progress);
    }

    /**
     * Builds the save response reporting whether this request was stored and what the learner's row now holds.
     *
     * @param bool $success Whether the reported progress was stored.
     * @param stdClass|null $progress Current videotrack_progress record, or null when none exists.
     * @return array
     */
    private static function stored_answer(bool $success, ?stdClass $progress): array {
        return [
            'success' => $success,
            'percent' => $progress ? (int)$progress->highestpercent : 0,
            'time' => $progress ? (int)$progress->highesttime : 0,
            'completed' => $progress ? !empty($progress->iscompleted) : false,
        ];
    }

    /**
     * Returns the server segment length in seconds for a given video duration.
     *
     * @param int $duration Authoritative duration in seconds.
     * @return int Segment length in seconds (>= 2).
     */
    public static function get_segment_length(int $duration): int {
        if ($duration <= 0) {
            return 5;
        }
        if ($duration <= 30) {
            return max(2, min(5, max(1, intdiv($duration, 3))));
        }
        if ($duration <= 300) {
            return 10;
        }
        return 15;
    }

    /**
     * Verifies a short-lived segment token against active view sessions for this user and activity.
     *
     * @param stdClass $videotrack Activity record.
     * @param context_module $context Module context.
     * @param int $userid User ID.
     * @param string $playbacktoken Raw hex token presented by the player.
     * @param int $now Current server Unix timestamp.
     * @return array|null [$session, $grantedposition] if verified, or null if rejected.
     */
    private static function resolve_verified_session_grant(
        stdClass $videotrack,
        context_module $context,
        int $userid,
        string $playbacktoken,
        int $now
    ): ?array {
        global $DB;

        if ($playbacktoken === '' || preg_match('/^[a-f0-9]{32}$/', $playbacktoken) !== 1) {
            return null;
        }

        $tokenhash = hash('sha256', $playbacktoken);
        $sessions = $DB->get_records(
            'videotrack_sessions',
            ['videotrackid' => $videotrack->id, 'userid' => $userid],
            'id DESC',
            '*',
            0,
            5
        );

        if (empty($sessions)) {
            return null;
        }

        $requireslocalstream = videotrack_uses_local_video_file($videotrack, $context->id);
        $minstreamtime = max(1, (int)($videotrack->timemodified ?? 0));

        foreach ($sessions as $session) {
            if ($now > (int)$session->grantexpires || (int)$session->clockanchortime <= 0) {
                continue;
            }
            if ($requireslocalstream && (int)$session->streamedat < $minstreamtime) {
                continue;
            }
            if (!empty($session->activegrant) && hash_equals((string)$session->activegrant, $tokenhash)) {
                return [$session, (int)$session->grantposition];
            }
            if (!empty($session->prevgrant) && hash_equals((string)$session->prevgrant, $tokenhash)) {
                return [$session, (int)$session->prevgrantposition];
            }
        }

        return null;
    }

    /**
     * Inserts an untouched 0% / 0s progress baseline record without granting playback session state.
     *
     * @param int $videotrackid Videotrack instance ID.
     * @param int $userid User ID.
     * @param int $now Current Unix timestamp.
     * @return stdClass Inserted baseline row.
     */
    private static function insert_zero_baseline(int $videotrackid, int $userid, int $now): stdClass {
        global $DB;

        $baseline = new stdClass();
        $baseline->videotrackid = $videotrackid;
        $baseline->userid = $userid;
        $baseline->highestpercent = 0;
        $baseline->highesttime = 0;
        $baseline->iscompleted = 0;
        $baseline->timecreated = $now;
        $baseline->timemodified = $now;
        $baseline->id = $DB->insert_record('videotrack_progress', $baseline);
        return $baseline;
    }

    /**
     * Computes the server-verified progress percentage from playback time when duration is known.
     *
     * @param int $currenttime Reported playback position in seconds.
     * @param int $duration Configured video duration in seconds.
     * @return int Clamped percentage (0..100).
     */
    public static function compute_percent_from_time(int $currenttime, int $duration): int {
        if ($duration <= 0 || $currenttime <= 0) {
            return 0;
        }
        $endtolerance = min(3, max(1, intdiv($duration, 10)));
        if ($currenttime >= $duration || ($duration > 2 && ($duration - $currenttime) <= $endtolerance)) {
            return 100;
        }
        return min(100, max(0, intdiv($currenttime * 100, $duration)));
    }

    /**
     * Checks whether the reported progress increment is plausible given prior state, duration, and wall-clock time.
     *
     * @param stdClass|null $progress Existing progress record from DB, or null if first report.
     * @param int $percent Reported percentage (0..100).
     * @param int $currenttime Reported playback position in seconds (>= 0).
     * @param int $targetpercent Configured target percentage for the activity.
     * @param int $duration Authoritative server-known duration in seconds (> 0 required for positive increments).
     * @param int $now Current server timestamp.
     * @return bool True if plausible, false if rejected.
     */
    public static function is_progress_plausible(
        ?stdClass $progress,
        int $percent,
        int $currenttime,
        int $targetpercent,
        int $duration,
        int $now
    ): bool {
        // Free exploration mode (targetpercent <= 0) does not enforce restricted completion.
        if ($targetpercent <= 0) {
            return true;
        }

        // Require an initialized baseline before accepting any non-zero progress.
        if ($progress === null) {
            return ($percent === 0 && $currenttime === 0);
        }

        $prevpercent = (int)$progress->highestpercent;
        $rawprevtime = isset($progress->highesttime) ? (int)$progress->highesttime : 0;
        $percentdelta = $percent - $prevpercent;

        // Idempotent flush that does not advance stored progress or playback position.
        if ($percentdelta <= 0 && ($currenttime - $rawprevtime) <= 0) {
            return true;
        }

        // Do not grant positive progress or completion when the server has no trustworthy duration.
        if ($duration <= 0) {
            return false;
        }

        $prevtime = self::resolve_effective_prevtime($prevpercent, $rawprevtime, $percent, $currenttime, $duration);
        $timedelta = $currenttime - $prevtime;

        // Require at least 1 second of server wall-clock time between advancing reports.
        $elapsed = max(0, $now - (int)$progress->timemodified);
        if ($elapsed < 1) {
            return false;
        }

        $timecreated = !empty($progress->timecreated) ? (int)$progress->timecreated : (int)$progress->timemodified;
        $totalelapsed = max(0, $now - $timecreated);
        $legacyoffset = ($rawprevtime === 0 && $prevtime > 0) ? $prevtime : 0;

        // Enforce per-step and cumulative wall-clock playback speed bounds on reported time.
        if ($timedelta > 0) {
            $maxstepadvance = ($elapsed * self::MAX_PLAYBACK_RATE) + self::STEP_GRACE_SECONDS;
            if ($timedelta > $maxstepadvance) {
                return false;
            }
            $maxcumulativeadvance = $legacyoffset + ($totalelapsed * self::MAX_PLAYBACK_RATE) + self::CLOCK_GRACE_SECONDS;
            if ($currenttime > $maxcumulativeadvance) {
                return false;
            }
        }

        // Verify progress directly against server-validated playback time and known duration.
        $validatedtime = self::compute_validated_playback_time($progress, $currenttime, $now, $percent, $duration);
        $derivedpercent = self::compute_percent_from_time($validatedtime, $duration);
        if ($percentdelta > 0 && ($derivedpercent <= $prevpercent || $percent > ($derivedpercent + 5))) {
            return false;
        }

        return true;
    }

    /**
     * Infers the baseline playback position for legacy rows that stored highestpercent > 0 with highesttime = 0.
     *
     * @param int $prevpercent Previously stored percentage.
     * @param int $rawprevtime Previously stored highesttime in seconds.
     * @param int $percent Currently reported percentage.
     * @param int $currenttime Currently reported playback position in seconds.
     * @param int $duration Known server duration in seconds, or 0 if unconfigured.
     * @return int Effective prior playback position in seconds.
     */
    private static function resolve_effective_prevtime(
        int $prevpercent,
        int $rawprevtime,
        int $percent,
        int $currenttime,
        int $duration
    ): int {
        if ($rawprevtime > 0 || $prevpercent <= 0 || $currenttime <= 0) {
            return $rawprevtime;
        }
        if ($duration > 0) {
            return min($currenttime, (int)floor(($prevpercent / 100.0) * $duration));
        }
        if ($percent > $prevpercent) {
            return min($currenttime, (int)floor(($currenttime * $prevpercent) / $percent));
        }
        return 0;
    }

    /**
     * Computes the server-validated playback position bounded by per-step and cumulative wall-clock elapsed time.
     *
     * @param stdClass|null $progress Existing progress record from DB, or null if none.
     * @param int $currenttime Client-reported playback position in seconds.
     * @param int $now Current server timestamp.
     * @param int $percent Client-reported percentage (used only to align legacy highesttime=0 rows).
     * @param int $duration Known server duration in seconds, or 0 if unconfigured.
     * @return int Validated playback position in seconds (>= 0).
     */
    public static function compute_validated_playback_time(
        ?stdClass $progress,
        int $currenttime,
        int $now,
        int $percent = 0,
        int $duration = 0
    ): int {
        if ($progress === null || $currenttime <= 0) {
            return 0;
        }

        $prevpercent = (int)$progress->highestpercent;
        $rawprevtime = isset($progress->highesttime) ? (int)$progress->highesttime : 0;
        $prevtime = self::resolve_effective_prevtime($prevpercent, $rawprevtime, $percent, $currenttime, $duration);
        $elapsed = max(0, $now - (int)$progress->timemodified);
        if ($elapsed < 1) {
            return $rawprevtime;
        }

        $timecreated = !empty($progress->timecreated) ? (int)$progress->timecreated : (int)$progress->timemodified;
        $totalelapsed = max(0, $now - $timecreated);
        $legacyoffset = ($rawprevtime === 0 && $prevtime > 0) ? $prevtime : 0;

        $maxstep = (int)ceil($elapsed * self::MAX_PLAYBACK_RATE) + 1;
        $maxtotal = $legacyoffset + (int)ceil($totalelapsed * self::MAX_PLAYBACK_RATE) + 1;
        $validatedstep = min(max(0, $currenttime - $prevtime), $maxstep);

        return min($prevtime + $validatedstep, $maxtotal);
    }

    /**
     * Returns description of method result value.
     *
     * @return external_single_structure
     */
    public static function execute_returns() {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'True if successful.'),
            'percent' => new external_value(PARAM_INT, 'The highest percentage stored for the user.'),
            'time' => new external_value(PARAM_INT, 'The highest playback time in seconds stored for the user.'),
            'completed' => new external_value(PARAM_BOOL, 'Whether the stored progress meets the activity target.'),
        ]);
    }
}
