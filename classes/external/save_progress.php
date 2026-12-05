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
     * Maximum allowed percentage jump in a single report when duration is unknown.
     */
    public const MAX_SINGLE_PERCENT_JUMP = 25;

    /**
     * Maximum tolerated playback speed multiplier for wall-clock plausibility checks.
     */
    public const MAX_PLAYBACK_RATE = 1.5;

    /**
     * Cumulative grace window in seconds across a viewing session from baseline creation.
     */
    public const CLOCK_GRACE_SECONDS = 5;

    /**
     * Small per-step grace window in seconds for network/rounding jitter when time has elapsed.
     */
    public const STEP_GRACE_SECONDS = 2;

    /**
     * Minimum server-side reference duration in seconds enforced when manualtime is not configured.
     */
    public const DEFAULT_UNCONFIGURED_DURATION = 15;

    /**
     * Maximum rounding tolerance in percentage points when duration is not configured.
     */
    public const UNCONFIGURED_PERCENT_TOLERANCE = 3;

    /**
     * Returns description of method parameters
     *
     * @return external_function_parameters
     */
    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module ID.'),
            'percent' => new external_value(PARAM_INT, 'The progress percentage achieved.'),
            'currenttime' => new external_value(PARAM_INT, 'The highest time in seconds reached.', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Executes the save progress action.
     *
     * @param int $cmid
     * @param int $percent
     * @param int $currenttime
     * @return array
     */
    public static function execute($cmid, $percent, $currenttime = 0) {
        global $DB, $USER, $CFG;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'percent' => $percent,
            'currenttime' => $currenttime,
        ]);

        $cmid = $params['cmid'];
        $percent = $params['percent'];
        $currenttime = $params['currenttime'];

        // 1. Server-side range validation (Closes mod_videotrack/VTRK-SEC-001).
        if ($percent < 0 || $percent > 100 || $currenttime < 0) {
            throw new invalid_parameter_exception('Progress out of range.');
        }

        $cm = get_coursemodule_from_id('videotrack', $cmid, 0, false, MUST_EXIST);
        $videotrack = $DB->get_record(
            'videotrack',
            ['id' => $cm->instance],
            'id, videourl, targetpercent, manualtime',
            MUST_EXIST
        );

        $context = context_module::instance($cm->id);

        self::validate_context($context);
        require_capability('mod/videotrack:view', $context);

        $now = time();
        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $USER->id,
        ]);

        // 2. Server-side plausibility check against prior progress (VTRK-SEC-001).
        $targetpercent = (int)$videotrack->targetpercent;
        $duration = isset($videotrack->manualtime) ? (int)$videotrack->manualtime : 0;
        if ($duration <= 0 && trim((string)($videotrack->videourl ?? '')) === '') {
            require_once($CFG->dirroot . '/mod/videotrack/lib.php');
            $duration = videotrack_detect_local_video_duration($context->id);
        }

        if (!self::is_progress_plausible($progress ?: null, $percent, $currenttime, $targetpercent, $duration, $now)) {
            if (!$progress) {
                $baseline = new stdClass();
                $baseline->videotrackid = $videotrack->id;
                $baseline->userid = $USER->id;
                $baseline->highestpercent = 0;
                $baseline->highesttime = 0;
                $baseline->iscompleted = 0;
                $baseline->timecreated = $now;
                $baseline->timemodified = $now;
                $DB->insert_record('videotrack_progress', $baseline);
            }
            return ['success' => false];
        }

        $prevpercent = $progress ? (int)$progress->highestpercent : 0;
        $prevtime = ($progress && isset($progress->highesttime)) ? (int)$progress->highesttime : 0;

        if ($targetpercent > 0) {
            $validatedtime = self::compute_validated_playback_time(
                $progress ?: null,
                $currenttime,
                $now,
                $percent,
                $duration
            );
            if ($duration > 0) {
                $verifiedpercent = self::compute_percent_from_time($validatedtime, $duration);
                $effectivepercent = max($prevpercent, $verifiedpercent);
            } else {
                $derivedincrement = self::derive_unconfigured_increment(
                    $progress ?: null,
                    $validatedtime,
                    $percent,
                    $now
                );
                $effectivepercent = min(100, $prevpercent + $derivedincrement);
            }
            $newtime = max($prevtime, $validatedtime);
        } else {
            $effectivepercent = max($prevpercent, $percent);
            $newtime = max($prevtime, $currenttime);
        }

        $completed = ($targetpercent <= 0 || $effectivepercent >= $targetpercent) ? 1 : 0;

        if ($progress) {
            $haschanges = ($effectivepercent > $prevpercent)
                || ($newtime > $prevtime)
                || ($completed && empty($progress->iscompleted));

            if ($haschanges) {
                $progress->highestpercent = $effectivepercent;
                $progress->highesttime = $newtime;
                if ($completed) {
                    $progress->iscompleted = 1;
                }
                $progress->timemodified = $now;
                $DB->update_record('videotrack_progress', $progress);
            }
        } else {
            $progress = new stdClass();
            $progress->videotrackid = $videotrack->id;
            $progress->userid = $USER->id;
            $progress->highestpercent = $effectivepercent;
            $progress->highesttime = $newtime;
            $progress->iscompleted = $completed;
            $progress->timecreated = $now;
            $progress->timemodified = $now;
            $DB->insert_record('videotrack_progress', $progress);
        }

        // Update Moodle completion when target is reached.
        if (!empty($progress->iscompleted)) {
            $course = get_course($cm->course);
            require_once($CFG->libdir . '/completionlib.php');
            $completion = new completion_info($course);
            if ($completion->is_enabled($cm)) {
                $completion->set_module_viewed($cm);
                $completion->update_state($cm, COMPLETION_COMPLETE, $USER->id);
            }
        }

        return ['success' => true];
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
        if ($currenttime >= $duration || ($duration > 2 && ($duration - $currenttime) <= 2)) {
            return 100;
        }
        return min(100, max(0, intdiv($currenttime * 100, $duration)));
    }

    /**
     * Checks whether the reported progress increment is plausible given prior state and wall-clock time.
     *
     * @param stdClass|null $progress Existing progress record from DB, or null if first report.
     * @param int $percent Reported percentage (0..100).
     * @param int $currenttime Reported playback position in seconds (>= 0).
     * @param int $targetpercent Configured target percentage for the activity.
     * @param int $duration Configured duration in seconds (manualtime), or 0 if unknown.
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
        $prevtime = self::resolve_effective_prevtime($prevpercent, $rawprevtime, $percent, $currenttime, $duration);
        $percentdelta = $percent - $prevpercent;
        $timedelta = $currenttime - $prevtime;

        // Idempotent flush that does not advance stored progress or playback position.
        if ($percentdelta <= 0 && ($currenttime - $rawprevtime) <= 0) {
            return true;
        }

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

        // When duration is known on the server, verify progress directly against validated playback time.
        $validatedtime = self::compute_validated_playback_time($progress, $currenttime, $now, $percent, $duration);
        if ($duration > 0) {
            $derivedpercent = self::compute_percent_from_time($validatedtime, $duration);
            if ($percentdelta > 0 && ($derivedpercent <= $prevpercent || $percent > ($derivedpercent + 5))) {
                return false;
            }
            return true;
        }

        // When duration is unknown, validate every percentage increment against server-validated position and elapsed time.
        if ($percentdelta > 0) {
            if ($percentdelta > self::MAX_SINGLE_PERCENT_JUMP) {
                return false;
            }
            if ($currenttime <= 0 || $timedelta <= 0 || $validatedtime <= $prevtime) {
                return false;
            }
            $minduration = self::resolve_minimum_unconfigured_duration($progress);
            $maxderivedpercent = min(100, intdiv($validatedtime * 100, $minduration));
            if (
                $maxderivedpercent <= $prevpercent
                || $percent > ($maxderivedpercent + self::UNCONFIGURED_PERCENT_TOLERANCE)
            ) {
                return false;
            }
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
     * Resolves the minimum server-side reference duration (in seconds) when manualtime is not configured.
     *
     * @param stdClass|null $progress Existing progress record from DB, or null if none.
     * @return int Minimum reference duration in seconds (>= DEFAULT_UNCONFIGURED_DURATION).
     */
    public static function resolve_minimum_unconfigured_duration(?stdClass $progress): int {
        if ($progress === null) {
            return self::DEFAULT_UNCONFIGURED_DURATION;
        }

        $prevpercent = (int)$progress->highestpercent;
        $prevtime = isset($progress->highesttime) ? (int)$progress->highesttime : 0;
        if ($prevpercent <= 0 || $prevtime <= 0) {
            return self::DEFAULT_UNCONFIGURED_DURATION;
        }

        $historicalfloor = (int)floor((max(0, $prevtime - 1) * 100.0) / ($prevpercent + 1));
        return max(self::DEFAULT_UNCONFIGURED_DURATION, $historicalfloor);
    }

    /**
     * Derives the percentage increment on the server from validated playback position and elapsed time when manualtime is 0.
     *
     * @param stdClass|null $progress Existing progress record from DB, or null if none.
     * @param int $validatedtime Server-validated playback position in seconds.
     * @param int $reportedpercent Client-reported percentage used only to infer longer durations.
     * @param int $now Current server timestamp.
     * @return int Verified percentage increment (0..MAX_SINGLE_PERCENT_JUMP).
     */
    public static function derive_unconfigured_increment(
        ?stdClass $progress,
        int $validatedtime,
        int $reportedpercent,
        int $now
    ): int {
        if ($progress === null || $validatedtime <= 0 || $reportedpercent <= 0) {
            return 0;
        }

        $prevpercent = (int)$progress->highestpercent;
        $prevtime = isset($progress->highesttime) ? (int)$progress->highesttime : 0;
        $elapsed = max(0, $now - (int)$progress->timemodified);
        if ($elapsed < 1 || $validatedtime <= $prevtime) {
            return 0;
        }

        // 1. Server-only upper bound derived strictly from validated position, elapsed time, and server minimum duration.
        $minduration = self::resolve_minimum_unconfigured_duration($progress);
        $servermaxtotal = min(100, max(0, intdiv($validatedtime * 100, $minduration)));

        // 2. If the video is longer than minduration, infer the longer duration so long videos do not complete early;
        // client-reported percent can only increase effective duration and can never inflate servermaxtotal.
        $impliedduration = (int)floor(($validatedtime * 100.0) / $reportedpercent);
        if ($impliedduration > $minduration) {
            $longertotal = min($reportedpercent, min(100, max(0, intdiv($validatedtime * 100, $impliedduration))));
            $verifiedtotal = min($servermaxtotal, $longertotal);
        } else {
            $verifiedtotal = $servermaxtotal;
        }

        if ($verifiedtotal <= $prevpercent) {
            return 0;
        }

        return min(self::MAX_SINGLE_PERCENT_JUMP, $verifiedtotal - $prevpercent);
    }

    /**
     * Returns description of method result value
     *
     * @return external_single_structure
     */
    public static function execute_returns() {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'True if successful.'),
        ]);
    }
}
