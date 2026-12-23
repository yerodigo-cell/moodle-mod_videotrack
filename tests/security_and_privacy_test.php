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
 * Security and privacy regression tests for mod_videotrack.
 *
 * Covers:
 * - GHSA-737q-wff7-99cp / GHSA-5f2h-pr35-63gr / VTRK-SEC-001 (chained per-segment playback tokens and plausibility checks)
 * - GHSA-99jq-26fw-j9jf / VTRK-SEC-003 (strict Google Drive HTTPS host check and no load completion)
 * - mod_videotrack/VTRK-SEC-002 (strict HeyGen HTTPS host allowlist)
 * - mod_videotrack/VTRK-PRIV-001 & VTRK-PRIV-002 (Privacy API tables, external media link, and external media consent gate)
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack;

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\external_location;
use core_privacy\local\metadata\types\user_preference;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use invalid_parameter_exception;
use mod_videotrack\external\get_reactions;
use mod_videotrack\external\issue_playback_token;
use mod_videotrack\external\resolve_heygen_metadata;
use mod_videotrack\external\save_external_consent;
use mod_videotrack\external\save_progress;
use mod_videotrack\external\save_reaction;
use mod_videotrack\privacy\provider;
use required_capability_exception;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/videotrack/lib.php');

/**
 * Security and privacy tests for mod_videotrack.
 *
 * @covers \mod_videotrack\external\get_reactions
 * @covers \mod_videotrack\external\issue_playback_token
 * @covers \mod_videotrack\external\resolve_heygen_metadata
 * @covers \mod_videotrack\external\save_external_consent
 * @covers \mod_videotrack\external\save_progress
 * @covers \mod_videotrack\external\save_reaction
 * @covers \mod_videotrack\privacy\provider
 */
final class security_and_privacy_test extends provider_testcase {
    /**
     * Helper to insert a VideoTrack activity into an existing course.
     *
     * @param \stdClass $course Course object.
     * @param array $options Activity options.
     * @return array [$videotrack, $cm]
     */
    private function create_videotrack_in_course(\stdClass $course, array $options = []): array {
        global $DB;

        $now = time();
        $record = (object) array_merge([
            'course' => $course->id,
            'name' => 'Test VideoTrack',
            'intro' => 'Intro',
            'introformat' => FORMAT_HTML,
            'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'targetpercent' => 80,
            'isgdrive' => 0,
            'manualtime' => 60,
            'timecreated' => $now,
            'timemodified' => $now,
        ], $options);

        $record->id = $DB->insert_record('videotrack', $record);

        $module = $DB->get_record('modules', ['name' => 'videotrack'], '*', MUST_EXIST);
        $cm = (object) [
            'course' => $course->id,
            'module' => $module->id,
            'instance' => $record->id,
            'section' => 0,
            'added' => $now,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => COMPLETION_VIEW_REQUIRED,
        ];
        $cm->id = add_course_module($cm);
        course_add_cm_to_section($course->id, $cm->id, 0);

        $cm = get_coursemodule_from_id('videotrack', $cm->id, 0, false, MUST_EXIST);
        return [$record, $cm];
    }

    /**
     * Helper to create a course, enrolled student and VideoTrack activity.
     *
     * @param array $options Activity options.
     * @return array [$course, $student, $videotrack, $cm]
     */
    private function setup_activity(array $options = []): array {
        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        [$record, $cm] = $this->create_videotrack_in_course($course, $options);
        return [$course, $student, $record, $cm];
    }

    /**
     * Shifts stored progress and playback session timestamps backward to simulate real elapsed wall-clock playback.
     *
     * @param int $videotrackid Activity ID.
     * @param int $userid User ID.
     * @param string $sessionkey Session key.
     * @param int $seconds Elapsed wall-clock seconds to simulate.
     */
    private function simulate_elapsed_playback_seconds(
        int $videotrackid,
        int $userid,
        string $sessionkey,
        int $seconds
    ): void {
        global $DB;

        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrackid,
            'userid' => $userid,
        ]);
        if ($progress) {
            $progress->timecreated -= $seconds;
            $progress->timemodified -= $seconds;
            $DB->update_record('videotrack_progress', $progress);
        }

        $session = $DB->get_record('videotrack_sessions', [
            'sessionkey' => $sessionkey,
            'videotrackid' => $videotrackid,
            'userid' => $userid,
        ]);
        if ($session) {
            $session->timecreated -= $seconds;
            $session->timemodified -= $seconds;
            if ((int)$session->clockanchortime > 0) {
                $session->clockanchortime -= $seconds;
            }
            if ((int)$session->lasttokenat > 0) {
                $session->lasttokenat -= $seconds;
            }
            $DB->update_record('videotrack_sessions', $session);
        }
    }

    /**
     * Simulates an active player stepping sequentially through 1.0x segment tokens up to $targettime.
     *
     * @param int $cmid Course module ID.
     * @param int $videotrackid Activity ID.
     * @param int $userid User ID.
     * @param string $sessionkey View session key.
     * @param string $token Current active token (or empty string on first segment).
     * @param int $currentpos Current simulated player position in seconds.
     * @param int $targettime Target playback position in seconds to play through at 1.0x.
     * @return string Latest short-lived segment token covering $targettime.
     */
    private function play_segments_to_position(
        int $cmid,
        int $videotrackid,
        int $userid,
        string $sessionkey,
        string $token,
        int $currentpos,
        int $targettime
    ): string {
        global $DB;

        if ($token === '') {
            $first = issue_playback_token::execute($cmid, $sessionkey, '', $currentpos);
            $this->assertTrue($first['success']);
            $token = $first['playbacktoken'];
        }

        while (true) {
            $session = $DB->get_record('videotrack_sessions', ['sessionkey' => $sessionkey], '*', MUST_EXIST);
            $grantpos = (int)$session->grantposition;
            if ($targettime <= $grantpos) {
                $delta = max(0, $targettime - $currentpos);
                if ($delta > 0) {
                    $this->simulate_elapsed_playback_seconds($videotrackid, $userid, $sessionkey, $delta);
                }
                return $token;
            }

            $step = max(1, $grantpos - $currentpos);
            $this->simulate_elapsed_playback_seconds($videotrackid, $userid, $sessionkey, $step);
            $currentpos = $grantpos;

            $next = issue_playback_token::execute($cmid, $sessionkey, $token, $currentpos);
            $this->assertTrue($next['success']);
            $token = $next['playbacktoken'];
        }
    }

    /**
     * VTRK-SEC-001: Rejects negative percent (-1) with invalid_parameter_exception.
     */
    public function test_save_progress_rejects_negative_percent(): void {
        [, $student, , $cm] = $this->setup_activity();
        $this->setUser($student);

        $this->expectException(invalid_parameter_exception::class);
        save_progress::execute($cm->id, -1, 0);
    }

    /**
     * VTRK-SEC-001: Rejects percent above 100 (101) with invalid_parameter_exception.
     */
    public function test_save_progress_rejects_percent_above_100(): void {
        [, $student, , $cm] = $this->setup_activity();
        $this->setUser($student);

        $this->expectException(invalid_parameter_exception::class);
        save_progress::execute($cm->id, 101, 0);
    }

    /**
     * VTRK-SEC-001: Rejects negative currenttime (-1) with invalid_parameter_exception.
     */
    public function test_save_progress_rejects_negative_currenttime(): void {
        [, $student, , $cm] = $this->setup_activity();
        $this->setUser($student);

        $this->expectException(invalid_parameter_exception::class);
        save_progress::execute($cm->id, 10, -1);
    }

    /**
     * VTRK-SEC-001: Calling save_progress with percent=100 and no prior progress keeps the activity incomplete.
     */
    public function test_save_progress_single_jump_to_100_stays_incomplete(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 60,
        ]);
        $this->setUser($student);

        $result = save_progress::execute($cm->id, 100, 0);
        $this->assertFalse($result['success']);

        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ]);
        $this->assertNotEmpty($progress);
        $this->assertEquals(0, (int)$progress->iscompleted);
        $this->assertEquals(0, (int)$progress->highestpercent);

        $completion = new \completion_info($course);
        $compdata = $completion->get_data($cm, false, $student->id);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$compdata->completionstate);
    }

    /**
     * VTRK-SEC-001: Sending 50% then 100% with currenttime=0 stays incomplete with and without manualtime.
     */
    public function test_save_progress_two_step_50_100_with_zero_time_stays_incomplete(): void {
        global $DB;

        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $completion = new \completion_info($course);

        foreach ([0, 600] as $manualtime) {
            [$videotrack, $cm] = $this->create_videotrack_in_course($course, [
                'targetpercent' => 80,
                'manualtime' => $manualtime,
            ]);

            $res1 = save_progress::execute($cm->id, 50, 0);
            $this->assertFalse($res1['success']);

            $res2 = save_progress::execute($cm->id, 100, 0);
            $this->assertFalse($res2['success']);

            // Even after waiting 60 seconds, 50% / 100% with currenttime=0 must still be rejected.
            $progress = $DB->get_record('videotrack_progress', [
                'videotrackid' => $videotrack->id,
                'userid' => $student->id,
            ], '*', MUST_EXIST);
            $progress->timecreated -= 60;
            $progress->timemodified -= 60;
            $DB->update_record('videotrack_progress', $progress);

            $res3 = save_progress::execute($cm->id, 50, 0);
            $this->assertFalse($res3['success']);

            $res4 = save_progress::execute($cm->id, 100, 0);
            $this->assertFalse($res4['success']);

            $updated = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
            $this->assertEquals(0, (int)$updated->iscompleted);
            $this->assertEquals(0, (int)$updated->highestpercent);

            $compdata = $completion->get_data($cm, false, $student->id);
            $this->assertEquals(COMPLETION_INCOMPLETE, (int)$compdata->completionstate);
        }
    }

    /**
     * VTRK-SEC-001: A single 50% report when targetpercent is 50 must not complete the activity.
     */
    public function test_save_progress_single_50_jump_with_target_50_stays_incomplete(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 50,
            'manualtime' => 600,
        ]);
        $this->setUser($student);

        $res = save_progress::execute($cm->id, 50, 0);
        $this->assertFalse($res['success']);

        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEquals(0, (int)$progress->iscompleted);
        $this->assertEquals(0, (int)$progress->highestpercent);

        $completion = new \completion_info($course);
        $compdata = $completion->get_data($cm, false, $student->id);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$compdata->completionstate);
    }

    /**
     * VTRK-SEC-001: Rejects same-second bursts and derives stored percent from accepted playback time.
     */
    public function test_save_progress_rejects_rapid_burst_and_derives_percent_from_manualtime(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 600,
        ]);
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        $progress = videotrack_handle_view_progress($videotrack, $course, $cm, (int)$student->id, false);
        $sessionkey = videotrack_create_playback_session($videotrack, $context, (int)$student->id, $progress);
        $tok1 = issue_playback_token::execute($cm->id, $sessionkey, '', 0);
        $this->assertTrue($tok1['success']);

        // Immediate same-second report (elapsed < 1s) must be rejected even with a valid token.
        $burstres = save_progress::execute($cm->id, 5, 10, $tok1['playbacktoken']);
        $this->assertFalse($burstres['success']);

        // Advance through sequential 15s segments up to 60s at 1.0x real playback speed.
        $tok60 = $this->play_segments_to_position(
            $cm->id,
            (int)$videotrack->id,
            (int)$student->id,
            $sessionkey,
            $tok1['playbacktoken'],
            0,
            60
        );

        // Claiming 80% when currenttime=60s (10% of 600s) must be rejected.
        $inflatedres = save_progress::execute($cm->id, 80, 60, $tok60);
        $this->assertFalse($inflatedres['success']);

        // Slightly rounded client percent (15% vs 10% derived) stores the server-derived 10%.
        $validres = save_progress::execute($cm->id, 15, 60, $tok60);
        $this->assertTrue($validres['success']);

        $updated = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
        $this->assertEquals(10, (int)$updated->highestpercent);
        $this->assertEquals(60, (int)$updated->highesttime);
        $this->assertEquals(0, (int)$updated->iscompleted);
    }

    /**
     * VTRK-SEC-001: Normal incremental playback sequence with chained segment tokens completes the activity.
     */
    public function test_save_progress_incremental_playback_completes_activity(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 20,
        ]);
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        $progress = videotrack_handle_view_progress($videotrack, $course, $cm, (int)$student->id, false);
        $sessionkey = videotrack_create_playback_session($videotrack, $context, (int)$student->id, $progress);

        // Step 1: 40% watched (8s on a 20s video) via sequential segment tokens.
        $tok8 = $this->play_segments_to_position(
            $cm->id,
            (int)$videotrack->id,
            (int)$student->id,
            $sessionkey,
            '',
            0,
            8
        );
        $res1 = save_progress::execute($cm->id, 40, 8, $tok8);
        $this->assertTrue($res1['success']);

        // Step 2: 80% watched (16s on a 20s video) via sequential segment tokens.
        $tok16 = $this->play_segments_to_position(
            $cm->id,
            (int)$videotrack->id,
            (int)$student->id,
            $sessionkey,
            $tok8,
            8,
            16
        );
        $res2 = save_progress::execute($cm->id, 80, 16, $tok16);
        $this->assertTrue($res2['success']);

        $updated = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
        $this->assertEquals(1, (int)$updated->iscompleted);
        $this->assertEquals(80, (int)$updated->highestpercent);

        $completion = new \completion_info($course);
        $compdata = $completion->get_data($cm, false, $student->id);
        $this->assertEquals(COMPLETION_COMPLETE, (int)$compdata->completionstate);
    }

    /**
     * GHSA-737q-wff7-99cp / VTRK-SEC-001: Rejects headless 1.4x clock reports on an activity with known duration without player.
     */
    public function test_save_progress_rejects_headless_1_4x_clock_reports_with_known_duration(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 30,
        ]);
        $context = \context_module::instance($cm->id);
        $this->setUser($student);
        $completion = new \completion_info($course);

        // 1. Direct 1.4x wall-clock pacing over 20 seconds on a 30s video WITHOUT player tokens must be rejected at every step.
        $initres = save_progress::execute($cm->id, 0, 0);
        $this->assertTrue($initres['success']);

        // Advance at 1.4x clock speed: +5s -> 7s (23%), +5s -> 14s (46%), +5s -> 21s (70%), +5s -> 28s (93%/100%).
        foreach ([[7, 23, 5], [14, 46, 5], [21, 70, 5], [28, 93, 5]] as [$sec, $pct, $wait]) {
            $progress = $DB->get_record('videotrack_progress', [
                'videotrackid' => $videotrack->id,
                'userid' => $student->id,
            ], '*', MUST_EXIST);
            $progress->timecreated -= $wait;
            $progress->timemodified -= $wait;
            $DB->update_record('videotrack_progress', $progress);

            $res = save_progress::execute($cm->id, $pct, $sec);
            $this->assertFalse($res['success']);
        }

        // 2. Even 1.0x wall-clock pacing over a full 30 seconds WITHOUT player tokens must also stay at 0% and incomplete.
        foreach ([[10, 33, 10], [20, 66, 10], [30, 100, 10]] as [$sec, $pct, $wait]) {
            $progress = $DB->get_record('videotrack_progress', [
                'videotrackid' => $videotrack->id,
                'userid' => $student->id,
            ], '*', MUST_EXIST);
            $progress->timecreated -= $wait;
            $progress->timemodified -= $wait;
            $DB->update_record('videotrack_progress', $progress);

            $res = save_progress::execute($cm->id, $pct, $sec);
            $this->assertFalse($res['success']);
        }

        $afterheadless = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEquals(0, (int)$afterheadless->highestpercent);
        $this->assertEquals(0, (int)$afterheadless->highesttime);
        $this->assertEquals(0, (int)$afterheadless->iscompleted);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$completion->get_data($cm, false, $student->id)->completionstate);

        // 3. Even if view.php initialized a sessionkey, attempting to chain tokens / report at 1.4x (20s for 28s) is rejected.
        $sessionkey = videotrack_create_playback_session($videotrack, $context, (int)$student->id, $afterheadless);
        $grant = issue_playback_token::execute($cm->id, $sessionkey, '', 0);
        $this->assertTrue($grant['success']);
        $curtoken = $grant['playbacktoken'];

        // Try to step 5 segments of 5s each waiting only 3s per segment (~1.67x) or 20s total (~1.4x to 28s).
        $chainedall = true;
        for ($i = 0; $i < 5; $i++) {
            $this->simulate_elapsed_playback_seconds((int)$videotrack->id, (int)$student->id, $sessionkey, 3);
            $next = issue_playback_token::execute($cm->id, $sessionkey, $curtoken, ($i + 1) * 5);
            if (!$next['success']) {
                $chainedall = false;
                break;
            }
            $curtoken = $next['playbacktoken'];
        }
        $this->assertFalse($chainedall);

        $fastsave = save_progress::execute($cm->id, 93, 28, $curtoken);
        $this->assertFalse($fastsave['success']);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$completion->get_data($cm, false, $student->id)->completionstate);
    }

    /**
     * VTRK-SEC-001: Rejects any positive progress increment when server has no trustworthy duration (manualtime=0).
     */
    public function test_save_progress_rejects_advancing_reports_when_duration_is_unknown(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 0,
        ]);
        $this->setUser($student);

        // Baseline initialization at 0% / 0s is allowed.
        $initres = save_progress::execute($cm->id, 0, 0);
        $this->assertTrue($initres['success']);

        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);

        // 9-second console bypass sequence [[4, 25], [7, 46], [10, 66], [13, 86]] must be rejected at every step.
        foreach ([[4, 25, 3], [7, 46, 2], [10, 66, 2], [13, 86, 2]] as [$sec, $pct, $wait]) {
            $progress = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
            $progress->timecreated -= $wait;
            $progress->timemodified -= $wait;
            $DB->update_record('videotrack_progress', $progress);

            $res = save_progress::execute($cm->id, $pct, $sec);
            $this->assertFalse($res['success']);
        }

        // Longer spaced sequence without configured duration must also remain at 0% and incomplete.
        foreach ([20, 40, 60, 80] as $step) {
            $progress = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
            $progress->timecreated -= 20;
            $progress->timemodified -= 20;
            $DB->update_record('videotrack_progress', $progress);

            $res = save_progress::execute($cm->id, $step, $step);
            $this->assertFalse($res['success']);
        }

        $updated = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
        $this->assertEquals(0, (int)$updated->iscompleted);
        $this->assertEquals(0, (int)$updated->highestpercent);
        $this->assertEquals(0, (int)$updated->highesttime);

        $completion = new \completion_info($course);
        $compdata = $completion->get_data($cm, false, $student->id);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$compdata->completionstate);
    }

    /**
     * VTRK-SEC-001: Rejects small-time accumulated increments without duration and verifies 53s configured resume flow.
     */
    public function test_save_progress_rejects_small_time_accumulated_increments_without_duration(): void {
        global $DB;

        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $completion = new \completion_info($course);

        // 1. Sequence (25, 1), (50, 2), (75, 3), (100, 4) spaced >1s apart must be rejected.
        [$vta, $cma] = $this->create_videotrack_in_course($course, [
            'targetpercent' => 80,
            'manualtime' => 0,
        ]);
        $this->assertTrue(save_progress::execute($cma->id, 0, 0)['success']);

        foreach ([[25, 1], [50, 2], [75, 3], [100, 4]] as [$pct, $sec]) {
            $proga = $DB->get_record('videotrack_progress', [
                'videotrackid' => $vta->id,
                'userid' => $student->id,
            ], '*', MUST_EXIST);
            $proga->timecreated -= 2;
            $proga->timemodified -= 2;
            $DB->update_record('videotrack_progress', $proga);

            $res = save_progress::execute($cma->id, $pct, $sec);
            $this->assertFalse($res['success']);
        }

        $updateda = $DB->get_record('videotrack_progress', [
            'videotrackid' => $vta->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEquals(0, (int)$updateda->highestpercent);
        $this->assertEquals(0, (int)$updateda->highesttime);
        $this->assertEquals(0, (int)$updateda->iscompleted);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$completion->get_data($cma, false, $student->id)->completionstate);

        // 2. Grace-window sequence (25, 4), (50, 6), (75, 8), (100, 10) spaced 1s apart must also be rejected.
        [$vtb, $cmb] = $this->create_videotrack_in_course($course, [
            'targetpercent' => 80,
            'manualtime' => 0,
        ]);
        $this->assertTrue(save_progress::execute($cmb->id, 0, 0)['success']);

        foreach ([[25, 4], [50, 6], [75, 8], [100, 10]] as [$pct, $sec]) {
            $progb = $DB->get_record('videotrack_progress', [
                'videotrackid' => $vtb->id,
                'userid' => $student->id,
            ], '*', MUST_EXIST);
            $progb->timecreated -= 1;
            $progb->timemodified -= 1;
            $DB->update_record('videotrack_progress', $progb);

            $res = save_progress::execute($cmb->id, $pct, $sec);
            $this->assertFalse($res['success']);
        }

        $updatedb = $DB->get_record('videotrack_progress', [
            'videotrackid' => $vtb->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEquals(0, (int)$updatedb->highestpercent);
        $this->assertEquals(0, (int)$updatedb->iscompleted);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$completion->get_data($cmb, false, $student->id)->completionstate);

        // 3. Legitimate 53-second external video (manualtime=53) resumed from legacy highesttime=0 row completes at 80%.
        [$vtd, $cmd] = $this->create_videotrack_in_course($course, [
            'videourl' => 'https://resource2.heygen.ai/transcoded/avatar53s.mp4',
            'targetpercent' => 80,
            'manualtime' => 53,
        ]);
        $ctxd = \context_module::instance($cmd->id);
        $now = time();
        $legacyrow = (object)[
            'videotrackid' => $vtd->id,
            'userid' => $student->id,
            'highestpercent' => 30,
            'highesttime' => 0,
            'iscompleted' => 0,
            'timecreated' => $now - 30,
            'timemodified' => $now - 10,
        ];
        $legacyrow->id = $DB->insert_record('videotrack_progress', $legacyrow);

        $sessionkeyd = videotrack_create_playback_session($vtd, $ctxd, (int)$student->id, $legacyrow);
        $tokd = '';
        $curposd = 15;

        foreach ([[35, 19], [39, 21], [43, 23], [58, 31], [81, 43]] as [$pct, $sec]) {
            $tokd = $this->play_segments_to_position(
                $cmd->id,
                (int)$vtd->id,
                (int)$student->id,
                $sessionkeyd,
                $tokd,
                $curposd,
                $sec
            );
            $curposd = $sec;

            $res = save_progress::execute($cmd->id, $pct, $sec, $tokd);
            $this->assertTrue($res['success']);
            $saved = $DB->get_record('videotrack_progress', ['id' => $legacyrow->id], '*', MUST_EXIST);
            $this->assertEquals($pct, (int)$saved->highestpercent);
        }

        $this->assertEquals(COMPLETION_COMPLETE, (int)$completion->get_data($cmd, false, $student->id)->completionstate);
    }

    /**
     * VTRK-SEC-003: Google Drive detection requires exact HTTPS drive.google.com host, not substring matches.
     */
    public function test_gdrive_url_detection_requires_exact_https_host(): void {
        $untrusted = [
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&ref=drive.google.com',
            'https://evil.example.com/drive.google.com/file',
            'https://evil.example.com/#drive.google.com',
            'https://drive.google.com.evil.com/file/d/abc/view',
            'http://drive.google.com/file/d/abc/view',
        ];

        foreach ($untrusted as $url) {
            $this->assertFalse(videotrack_is_gdrive_url($url));
        }

        $this->assertTrue(videotrack_is_gdrive_url('https://drive.google.com/file/d/abc/view'));
        $this->assertTrue(videotrack_is_gdrive_url('https://drive.google.com/open?id=abc123'));
    }

    /**
     * VTRK-SEC-003: Opening an activity must never auto-complete on load when targetpercent > 0.
     */
    public function test_view_progress_does_not_complete_on_load_for_gdrive_substring_or_untracked_drive(): void {
        global $DB;

        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $completion = new \completion_info($course);

        // Activity A: YouTube URL with drive.google.com only in query string, targetpercent 80.
        [$vta, $cma] = $this->create_videotrack_in_course($course, [
            'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&ref=drive.google.com',
            'targetpercent' => 80,
            'isgdrive' => 0,
            'manualtime' => 0,
        ]);
        $proga = videotrack_handle_view_progress($vta, $course, $cma, (int)$student->id, videotrack_is_gdrive_url($vta->videourl));
        $this->assertNotNull($proga);
        $this->assertEquals(0, (int)$proga->highestpercent);
        $this->assertEquals(0, (int)$proga->iscompleted);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$completion->get_data($cma, false, $student->id)->completionstate);

        // Activity B: Real Google Drive URL with targetpercent 80 and manual tracking disabled.
        [$vtb, $cmb] = $this->create_videotrack_in_course($course, [
            'videourl' => 'https://drive.google.com/file/d/abc/view',
            'targetpercent' => 80,
            'isgdrive' => 0,
            'manualtime' => 0,
        ]);
        $progb = videotrack_handle_view_progress($vtb, $course, $cmb, (int)$student->id, videotrack_is_gdrive_url($vtb->videourl));
        $this->assertNull($progb);
        $this->assertFalse($DB->record_exists('videotrack_progress', [
            'videotrackid' => $vtb->id,
            'userid' => $student->id,
        ]));
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$completion->get_data($cmb, false, $student->id)->completionstate);

        // Activity C: Real Google Drive URL with manual tracking enabled (manualtime=600) creates a 0% baseline.
        [$vtc, $cmc] = $this->create_videotrack_in_course($course, [
            'videourl' => 'https://drive.google.com/file/d/abc/view',
            'targetpercent' => 80,
            'isgdrive' => 1,
            'manualtime' => 600,
        ]);
        $progc = videotrack_handle_view_progress($vtc, $course, $cmc, (int)$student->id, videotrack_is_gdrive_url($vtc->videourl));
        $this->assertNotNull($progc);
        $this->assertEquals(0, (int)$progc->highestpercent);
        $this->assertEquals(0, (int)$progc->highesttime);
        $this->assertEquals(0, (int)$progc->iscompleted);
        $this->assertEquals(COMPLETION_INCOMPLETE, (int)$completion->get_data($cmc, false, $student->id)->completionstate);

        // Activity D: Real Google Drive URL with targetpercent=0 (free / view-only mode) completes on view.
        [$vtd, $cmd] = $this->create_videotrack_in_course($course, [
            'videourl' => 'https://drive.google.com/file/d/abc/view',
            'targetpercent' => 0,
            'isgdrive' => 0,
            'manualtime' => 0,
        ]);
        videotrack_handle_view_progress($vtd, $course, $cmd, (int)$student->id, videotrack_is_gdrive_url($vtd->videourl));
        $this->assertEquals(COMPLETION_COMPLETE, (int)$completion->get_data($cmd, false, $student->id)->completionstate);
    }

    /**
     * VTRK-SEC-002: No HTTP request is made when app.heygen.com is only in query/path/fragment or private/loopback hosts.
     */
    public function test_heygen_url_validation_blocks_untrusted_and_private_hosts(): void {
        $mockcurl = $this->createMock(\curl::class);
        $mockcurl->expects($this->never())->method('get');

        $untrustedurls = [
            'https://127.0.0.1/?app.heygen.com',
            'http://localhost/?app.heygen.com',
            'http://169.254.169.254/latest/meta-data/?app.heygen.com',
            'https://evil.example.com/app.heygen.com/video',
            'https://evil.example.com/#app.heygen.com',
            'http://app.heygen.com/videos/123',
        ];

        foreach ($untrustedurls as $url) {
            $this->assertFalse(videotrack_is_allowed_heygen_url($url));
            $this->assertSame($url, videotrack_extract_heygen_url($url, $mockcurl));
        }
    }

    /**
     * VTRK-SEC-002: Request is made only when the host is exactly app.heygen.com over HTTPS.
     */
    public function test_heygen_url_validation_allows_exact_https_heygen_host(): void {
        $validurl = 'https://app.heygen.com/videos/abc123';
        $expectedmp4 = 'https://resource2.heygen.ai/transcoded/video123.mp4';

        $this->assertTrue(videotrack_is_allowed_heygen_url($validurl));

        $mockcurl = $this->createMock(\curl::class);
        $mockcurl->expects($this->once())
            ->method('get')
            ->with($validurl)
            ->willReturn('<html><body>"' . $expectedmp4 . '"</body></html>');

        $resolved = videotrack_extract_heygen_url($validurl, $mockcurl);
        $this->assertSame($expectedmp4, $resolved);

        // Lookalike hosts such as resource2.heygen.ai.attacker.example must be rejected.
        $mocklookalike = $this->createMock(\curl::class);
        $mocklookalike->expects($this->once())
            ->method('setopt')
            ->with($this->callback(function (array $opts): bool {
                return !empty($opts['CURLOPT_SSL_VERIFYPEER'])
                    && isset($opts['CURLOPT_SSL_VERIFYHOST'])
                    && (int)$opts['CURLOPT_SSL_VERIFYHOST'] === 2;
            }));
        $mocklookalike->expects($this->once())
            ->method('get')
            ->with($validurl)
            ->willReturn('<html><body>"https://resource2.heygen.ai.attacker.example/x.mp4"</body></html>');

        $this->assertSame($validurl, videotrack_extract_heygen_url($validurl, $mocklookalike));
    }

    /**
     * HeyGen SSR rejects obfuscated files2 URLs, extracts clean resource2 transcode MP4 + duration, and self-heals rows.
     */
    public function test_heygen_ssr_clean_resource2_transcode_duration_extraction_and_self_healing(): void {
        global $DB;

        $videoid = 'c0d7cb5c2b6a4d1bb6346fc96bc30351';
        $versiondir = 'vfddebec69b15488ca686acc02328db4c';
        $shareurl = 'https://app.heygen.com/videos/experiences-present-perfect-review-' . $videoid;
        $canonicalurl = 'https://app.heygen.com/videos/' . $videoid;
        $baretranscodemp4 = 'https://resource2.heygen.ai/video/transcode/'
            . $videoid . '/' . $versiondir . '/1920x1080_caption.mp4';
        $expectedsignedmp4 = $baretranscodemp4
            . '?response-content-disposition=attachment%3B+filename%2A%3DUTF-8%27%27Experiences_1080p_caption.mp4%3B'
            . '&Expires=1999999999&Signature=ValidSig1080__&Key-Pair-Id=K3H8X2ML80PLF9';
        $legacystaticmp4 = 'https://resource2.heygen.ai/aws_pacific/avatar_tmp/3163830fef4b40d8b3f8eb7269a0dc18/'
            . $videoid . '.mp4';

        $this->assertSame($videoid, videotrack_extract_heygen_video_id($shareurl));
        $this->assertSame($videoid, videotrack_extract_heygen_video_id($canonicalurl));
        $this->assertSame($videoid, videotrack_extract_heygen_video_id('https://app.heygen.com/embeds/' . $videoid));
        $this->assertSame($videoid, videotrack_extract_heygen_video_id($baretranscodemp4));
        $this->assertSame($videoid, videotrack_extract_heygen_video_id($expectedsignedmp4));
        $this->assertSame(76, videotrack_parse_iso8601_duration('PT1M16S'));
        $this->assertSame(3723, videotrack_parse_iso8601_duration('PT1H2M3.9S'));
        $this->assertSame(0, videotrack_parse_iso8601_duration('PT'));

        $obfuscatedfiles2 = 'https://files2.heygen.ai/aws_pacific/avatar_tmp/3163830fef4b40d8b3f8eb7269a0dc18/'
            . $versiondir . '/' . $videoid
            . '.mp4?response-content-disposition=attachment%3B+filename%2A%3DUTF-8%27%27Experiences.mp4%3B'
            . '&Expires=1999999999&Signature=Obfuscated403Sig__&Key-Pair-Id=K3H8X2ML80PLF9';
        $signedcaption1080 = str_replace('&', '\\u0026', $expectedsignedmp4);
        $signednocap720 = 'https://resource2.heygen.ai/video/transcode/'
            . $videoid . '/' . $versiondir . '/1280x720_nocap.mp4?Expires=1999999999\\u0026Signature=Sig720__';

        $ssrhtml = '<!doctype html><html><head>'
            . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"VideoObject",'
            . '"name":"Experiences: Present Perfect Review","duration":"PT1M16S",'
            . '"url":"' . $canonicalurl . '"}</script></head><body>'
            . '<script>window.__reactRouterContext.streamController.enqueue("['
            . '\\"videos-obfuscate-signed-url\\",\\"video_url\\",\\"'
            . str_replace('&', '\\u0026', $obfuscatedfiles2) . '\\",'
            . '\\"video_url_caption\\",\\"' . $signedcaption1080 . '\\",'
            . '\\"720p\\",\\"' . $signednocap720 . '\\"]");</script></body></html>';

        $mockcurl = $this->createMock(\curl::class);
        $mockcurl->expects($this->once())
            ->method('get')
            ->with($shareurl)
            ->willReturn($ssrhtml);

        $meta = videotrack_extract_heygen_metadata($shareurl, $mockcurl);
        $this->assertSame($expectedsignedmp4, $meta['mp4url']);
        $this->assertSame(76, $meta['duration']);
        $this->assertTrue(videotrack_is_heygen_cdn_url($expectedsignedmp4));
        $this->assertFalse(videotrack_is_heygen_cdn_url($obfuscatedfiles2));
        $this->assertTrue(videotrack_is_obfuscated_heygen_files_url($obfuscatedfiles2));
        $this->assertSame($videoid, videotrack_extract_heygen_video_id($obfuscatedfiles2));
        $this->assertSame($expectedsignedmp4, videotrack_validate_preview_video_url($expectedsignedmp4));
        $this->assertFalse(videotrack_is_heygen_cdn_url('https://resource2.heygen.ai.attacker.example/' . $videoid . '.mp4'));

        // Unsigned /video/transcode/ URLs are treated as expired so stripped DB rows self-heal; legacy static paths do not expire.
        $this->assertTrue(videotrack_is_heygen_url_expired($baretranscodemp4, 1800000000));
        $this->assertFalse(videotrack_is_heygen_url_expired($expectedsignedmp4, 1800000000));
        $this->assertTrue(videotrack_is_heygen_url_expired($expectedsignedmp4, 1999999999));
        $this->assertFalse(videotrack_is_heygen_url_expired($legacystaticmp4, 1999999999));

        // Activity previously saved with an obfuscated files2.heygen.ai URL self-heals to signed resource2.heygen.ai MP4.
        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'videourl' => $obfuscatedfiles2,
            'manualtime' => 0,
        ]);
        $coursecontext = \context_course::instance($course->id);
        $modulecontext = \context_module::instance($cm->id);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $healcurl = $this->createMock(\curl::class);
        $healcurl->expects($this->once())
            ->method('get')
            ->with($canonicalurl)
            ->willReturn($ssrhtml);

        $healedurl = videotrack_ensure_fresh_heygen_url($videotrack, $healcurl, 1800000000);
        $this->assertSame($expectedsignedmp4, $healedurl);
        $reloaded = $DB->get_record('videotrack', ['id' => $videotrack->id], '*', MUST_EXIST);
        $this->assertSame($expectedsignedmp4, $reloaded->videourl);
        $this->assertSame(76, (int)$reloaded->manualtime);

        // Activity previously saved with a stripped unsigned /video/transcode/ URL also self-heals automatically.
        $DB->set_field('videotrack', 'videourl', $baretranscodemp4, ['id' => $videotrack->id]);
        $reloaded->videourl = $baretranscodemp4;
        $healbarecurl = $this->createMock(\curl::class);
        $healbarecurl->expects($this->once())
            ->method('get')
            ->with($canonicalurl)
            ->willReturn($ssrhtml);
        $this->assertSame($expectedsignedmp4, videotrack_ensure_fresh_heygen_url($reloaded, $healbarecurl, 1800000000));

        // While the CloudFront signature is unexpired, subsequent loads make zero outbound network requests.
        $nevercurl = $this->createMock(\curl::class);
        $nevercurl->expects($this->never())->method('get');
        $this->assertSame($expectedsignedmp4, videotrack_ensure_fresh_heygen_url($reloaded, $nevercurl, 1800000000));

        // Students cannot invoke mod_videotrack_resolve_heygen_metadata; teachers can, and non-HeyGen hosts are ignored.
        $this->setUser($student);
        try {
            resolve_heygen_metadata::execute($coursecontext->id, $shareurl);
            $this->fail('Expected required_capability_exception for student calling resolve_heygen_metadata.');
        } catch (required_capability_exception $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->setUser($teacher);
        $nonheygen = resolve_heygen_metadata::execute($modulecontext->id, 'https://cdn.example.com/video.mp4');
        $this->assertFalse($nonheygen['resolved']);
        $this->assertSame(0, $nonheygen['duration']);
        $this->assertSame('', $nonheygen['mp4url']);
    }

    /**
     * YouTube Shorts and youtu.be Short links extract exact duration while ignoring feed items, live streams, and non-YT URLs.
     */
    public function test_youtube_shorts_duration_extraction_and_redirect_handling(): void {
        $shortid = 'SiiamXn0DH8';
        $shorturl = 'https://www.youtube.com/shorts/' . $shortid . '?si=ShareToken123';
        $shorthtml = '<!doctype html><html><head>'
            . '<meta itemprop="duration" content="PT0M28S"></head><body>'
            . '<script>var ytInitialPlayerResponse = {'
            . '"videoDetails":{"videoId":"' . $shortid . '","title":"Airbrush {Short}","lengthSeconds":"27"},'
            . '"streamingData":{"approxDurationMs":"27413"}'
            . '}; var nextShort = {"videoDetails":{"videoId":"0s13fc2zhTA","lengthSeconds":"46"}};</script>'
            . '</body></html>';

        // 1. Direct Shorts HTML prioritizes target videoId lengthSeconds (27s) over recommended feed items (46s) and rounded ISO.
        $this->assertSame(27, videotrack_parse_youtube_duration_from_html($shorthtml, $shortid));

        // 2. Falls back cleanly to approxDurationMs and meta itemprop duration when videoDetails is absent.
        $approxonly = '{"streamingData":{"approxDurationMs":"46890"}}';
        $this->assertSame(46, videotrack_parse_youtube_duration_from_html($approxonly, $shortid));
        $metaonly = '<html><head><meta content="PT0M17S" itemprop="duration"></head></html>';
        $this->assertSame(17, videotrack_parse_youtube_duration_from_html($metaonly, $shortid));

        // 3. Live streams with zero lengthSeconds return 0 so fixed-duration completion is not misconfigured.
        $livehtml = '{"videoDetails":{"videoId":"' . $shortid . '","lengthSeconds":"0","isLiveContent":true}}';
        $this->assertSame(0, videotrack_parse_youtube_duration_from_html($livehtml, $shortid));

        // 4. Direct /shorts/{id} URL requests hardcoded https://www.youtube.com/shorts/{id} in a single hop.
        $directcurl = $this->createMock(\curl::class);
        $directcurl->expects($this->once())
            ->method('get')
            ->with('https://www.youtube.com/shorts/' . $shortid)
            ->willReturn($shorthtml);
        $directcurl->method('get_info')->willReturn(['http_code' => 200]);
        $this->assertSame(27, videotrack_extract_youtube_duration($shorturl, $directcurl));

        // 5. Short shared via youtu.be/{id} receives HTTP 303 on /watch and resolves via hardcoded /shorts/{id}.
        $youtubecurl = new class ($shortid, $shorthtml) extends \curl {
            /** @var string Target Short ID. */
            private string $id;

            /** @var string Canned Shorts HTML. */
            private string $html;

            /** @var array Requested URLs. */
            public array $requested = [];

            /**
             * Constructor.
             *
             * @param string $id Short ID.
             * @param string $html Shorts HTML payload.
             */
            public function __construct(string $id, string $html) {
                $this->id = $id;
                $this->html = $html;
            }

            /**
             * No-op option setter for offline stub.
             *
             * @param array $options Curl options.
             */
            public function setopt($options = []) {
            }

            /**
             * Simulates YouTube 303 redirect from /watch?v={id} to /shorts/{id} (even with untrusted Location header).
             *
             * @param string $url Target URL.
             * @param array $params Unused params.
             * @param array $options Unused options.
             * @return string
             */
            public function get($url, $params = [], $options = []) {
                $this->requested[] = $url;
                if ($url === 'https://www.youtube.com/watch?v=' . $this->id) {
                    $this->info = ['http_code' => 303, 'redirect_url' => 'http://evil.example.com/'];
                    return '';
                }
                if ($url === 'https://www.youtube.com/shorts/' . $this->id) {
                    $this->info = ['http_code' => 200];
                    return $this->html;
                }
                $this->info = ['http_code' => 404];
                return '';
            }

            /**
             * Returns canned curl info.
             *
             * @return array
             */
            public function get_info() {
                return $this->info ?? [];
            }
        };

        $this->assertSame(27, videotrack_extract_youtube_duration('https://youtu.be/' . $shortid, $youtubecurl));
        $this->assertSame([
            'https://www.youtube.com/watch?v=' . $shortid,
            'https://www.youtube.com/shorts/' . $shortid,
        ], $youtubecurl->requested);

        // 6. Non-YouTube URLs make zero outbound HTTP requests and return 0.
        $nevercurl = $this->createMock(\curl::class);
        $nevercurl->expects($this->never())->method('get');
        $this->assertSame(0, videotrack_extract_youtube_duration('https://evil.example.com/shorts/' . $shortid, $nevercurl));
    }

    /**
     * Report helper enforces separate-groups mode and excludes suspended enrolments.
     */
    public function test_report_users_enforces_separate_groups_and_active_enrolments(): void {
        global $DB;

        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course([
            'groupmode' => SEPARATEGROUPS,
            'groupmodeforce' => 1,
        ]);

        $groupa = $this->getDataGenerator()->create_group(['courseid' => $course->id, 'name' => 'Group A']);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $course->id, 'name' => 'Group B']);

        $studenta = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $studentb = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $suspended = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($suspended->id, $course->id, 'student', 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $teachera = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $teachernogroup = $this->getDataGenerator()->create_and_enrol($course, 'teacher');

        groups_add_member($groupa->id, $studenta->id);
        groups_add_member($groupa->id, $suspended->id);
        groups_add_member($groupa->id, $teachera->id);
        groups_add_member($groupb->id, $studentb->id);

        [, $cm] = $this->create_videotrack_in_course($course);
        $context = \context_module::instance($cm->id);

        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);
        assign_capability('moodle/site:accessallgroups', CAP_PREVENT, $teacherrole->id, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        // Non-editing teacher restricted to Group A sees only active students in Group A.
        $this->setUser($teachera);
        $visiblea = videotrack_get_report_users($context, $cm, [], (int)$groupa->id);
        $this->assertArrayHasKey($studenta->id, $visiblea);
        $this->assertArrayNotHasKey($studentb->id, $visiblea);
        $this->assertArrayNotHasKey($suspended->id, $visiblea);
        $this->assertArrayNotHasKey($teachera->id, $visiblea);

        // Non-editing teacher with no group membership and without accessallgroups sees nobody.
        $this->setUser($teachernogroup);
        $visiblenone = videotrack_get_report_users($context, $cm, [], 0);
        $this->assertSame([], $visiblenone);
    }

    /**
     * VTRK-PRIV-001: Reactions are covered by Privacy API metadata, discovery, export, deletion and instance deletion.
     */
    public function test_privacy_provider_and_instance_deletion_cover_reactions(): void {
        global $DB;

        [, $student, $videotrack, $cm] = $this->setup_activity();
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        // 1. Metadata includes videotrack_reactions.
        $collection = new collection('mod_videotrack');
        $collection = provider::get_metadata($collection);
        $tables = [];
        foreach ($collection->get_collection() as $item) {
            $tables[] = $item->get_name();
        }
        $this->assertContains('videotrack_reactions', $tables);

        // 2. Save a reaction without any progress row.
        save_reaction::execute($cm->id, 'heart', 15);
        $this->assertEquals(1, $DB->count_records('videotrack_reactions', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ]));

        // 3. Context and user discovery find the user via their reaction.
        $contextlist = provider::get_contexts_for_userid($student->id);
        $this->assertContainsEquals($context->id, $contextlist->get_contextids());

        $userlist = new userlist($context, 'mod_videotrack');
        provider::get_users_in_context($userlist);
        $this->assertContainsEquals($student->id, $userlist->get_userids());

        // 4. Export user data includes the reaction.
        $approved = new approved_contextlist($student, 'mod_videotrack', [$context->id]);
        provider::export_user_data($approved);
        $writer = writer::with_context($context);
        $this->assertTrue($writer->has_any_data());
        $exported = $writer->get_data([get_string('privacy:reactions', 'mod_videotrack')]);
        $this->assertNotEmpty($exported->reactions);
        $this->assertEquals('heart', $exported->reactions[0]->reaction);

        // 5. Delete data for user removes their reaction.
        provider::delete_data_for_user($approved);
        $this->assertEquals(0, $DB->count_records('videotrack_reactions', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ]));

        // 6. Re-insert and test delete_data_for_users.
        save_reaction::execute($cm->id, 'like', 25);
        $approvedusers = new approved_userlist($context, 'mod_videotrack', [$student->id]);
        provider::delete_data_for_users($approvedusers);
        $this->assertEquals(0, $DB->count_records('videotrack_reactions', ['videotrackid' => $videotrack->id]));

        // 7. Re-insert and test videotrack_delete_instance() deletes reactions.
        save_reaction::execute($cm->id, 'clap', 30);
        $this->assertEquals(1, $DB->count_records('videotrack_reactions', ['videotrackid' => $videotrack->id]));
        videotrack_delete_instance($videotrack->id);
        $this->assertEquals(0, $DB->count_records('videotrack_reactions', ['videotrackid' => $videotrack->id]));
    }

    /**
     * VTRK-SEC-004: Reactions API rejects non-allowlisted codes and negative offsets, and skips corrupt DB rows.
     */
    public function test_reactions_reject_unallowed_codes_and_negative_offsets_and_skip_corrupt_rows(): void {
        global $DB;

        [, $student, $videotrack, $cm] = $this->setup_activity();
        $this->setUser($student);

        foreach (['123', 'like_1', 'invalidcode'] as $badcode) {
            try {
                save_reaction::execute($cm->id, $badcode, 10);
                $this->fail('Expected invalid_parameter_exception for reaction: ' . $badcode);
            } catch (invalid_parameter_exception $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        try {
            save_reaction::execute($cm->id, 'heart', -5);
            $this->fail('Expected invalid_parameter_exception for negative timeoffset.');
        } catch (invalid_parameter_exception $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // Insert a legacy/corrupt row directly and ensure get_reactions filters it out safely.
        $DB->insert_record('videotrack_reactions', (object) [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
            'reaction' => '123',
            'timeoffset' => 10,
            'timecreated' => time(),
        ]);
        save_reaction::execute($cm->id, 'rocket', 12);

        $res = get_reactions::execute($cm->id);
        $cleaned = \core_external\external_api::clean_returnvalue(get_reactions::execute_returns(), $res);
        $this->assertCount(1, $cleaned['reactions']);
        $this->assertSame('rocket', $cleaned['reactions'][0]['reaction']);
    }

    /**
     * VTRK-SEC-005: URL sanitizers enforce HTTP/HTTPS schemes and exact YouTube host/ID formats.
     */
    public function test_youtube_and_video_url_sanitization_strictly_validates_hosts_and_schemes(): void {
        $badurls = [
            'javascript:alert(1)',
            'data:text/html,<h1>xss</h1>',
            'file:///etc/passwd',
            'https://user:pass@example.com/video.mp4',
        ];
        foreach ($badurls as $bad) {
            $this->assertSame('', videotrack_sanitize_video_url($bad));
        }
        $this->assertSame('https://example.com/video.mp4', videotrack_sanitize_video_url('https://example.com/video.mp4'));

        // Substring spoofing and malformed 11-char IDs must be rejected.
        $this->assertSame('', videotrack_extract_youtube_id('https://evil.example.com/youtube.com?v=dQw4w9WgXcQ'));
        $this->assertSame('', videotrack_extract_youtube_id('https://cdn.example.com/youtu.be/dQw4w9WgXcQ'));
        $this->assertSame('', videotrack_extract_youtube_id('https://www.youtube.com/watch?v=dQw4w9WgXc"'));

        // Valid YouTube watch, shorts, and youtu.be URLs return the exact 11-char ID.
        $this->assertSame('dQw4w9WgXcQ', videotrack_extract_youtube_id('https://www.youtube.com/watch?v=dQw4w9WgXcQ'));
        $this->assertSame('dQw4w9WgXcQ', videotrack_extract_youtube_id('https://www.youtube.com/shorts/dQw4w9WgXcQ'));
        $this->assertSame('dQw4w9WgXcQ', videotrack_extract_youtube_id('https://youtu.be/dQw4w9WgXcQ?t=5'));
    }

    /**
     * VTRK-SEC-006: mod_videotrack_pluginfile denies direct file access when mod/videotrack:view is prohibited.
     */
    public function test_pluginfile_blocks_user_without_view_capability(): void {
        global $DB;

        [$course, $student, , $cm] = $this->setup_activity();
        $context = \context_module::instance($cm->id);
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        assign_capability('mod/videotrack:view', CAP_PROHIBIT, $studentrole->id, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        $this->setUser($student);
        $result = mod_videotrack_pluginfile($course, $cm, $context, 'video', [0, 'lecture.mp4'], false);
        $this->assertFalse($result);
        $txresult = mod_videotrack_pluginfile($course, $cm, $context, 'transcription', [0, 'transcript.txt'], false);
        $this->assertFalse($txresult);
    }

    /**
     * Transcription helper normalizes encodings, template escapes HTML, and delete_instance cleans files.
     */
    public function test_transcription_text_normalization_xss_escaping_and_cleanup(): void {
        global $OUTPUT, $PAGE;

        $bom = chr(0xEF) . chr(0xBB) . chr(0xBF);
        $raw = $bom . "Line one\r\n\r\n\r\n\r\nLine two\rLine three\0";
        $this->assertSame("Line one\n\nLine two\nLine three", videotrack_prepare_transcription_text($raw));

        $win1252 = 'Introducci' . chr(0xF3) . 'n al m' . chr(0xF3) . 'dulo';
        $this->assertSame('Introducción al módulo', videotrack_prepare_transcription_text($win1252));
        $this->assertSame('', videotrack_prepare_transcription_text("   \r\n\t  "));

        [, $student, $videotrack, $cm] = $this->setup_activity();
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        $fs = get_file_storage();
        $filerecord = [
            'contextid' => $context->id,
            'component' => 'mod_videotrack',
            'filearea' => 'transcription',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'transcript.txt',
        ];
        $xssraw = "First line\r\n<script>alert(1)</script>";
        $storedfile = $fs->create_file_from_string($filerecord, $xssraw);
        $prepared = videotrack_prepare_transcription_text($storedfile->get_content());

        $PAGE->set_url('/mod/videotrack/view.php', ['id' => $cm->id]);
        $PAGE->set_context($context);
        $html = $OUTPUT->render_from_template('mod_videotrack/player', [
            'cmid' => $cm->id,
            'activityname' => 'Test Video',
            'videourl' => 'https://example.com/video.mp4',
            'hastranscription' => ($prepared !== ''),
            'transcriptiontext' => $prepared,
            'transcriptiontitle' => get_string('transcription', 'mod_videotrack'),
        ]);

        $this->assertStringContainsString('<details id="vt-transcription-details"', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        videotrack_delete_instance($videotrack->id);
        $this->assertTrue($fs->is_area_empty($context->id, 'mod_videotrack', 'transcription'));
    }

    /**
     * Color picker helper expands shorthand hex values and falls back to #0ea5e9.
     */
    public function test_normalize_colorpicker_hex_handles_shorthand_and_defaults(): void {
        $this->assertSame('#0ea5e9', videotrack_normalize_colorpicker_hex(''));
        $this->assertSame('#0ea5e9', videotrack_normalize_colorpicker_hex(null));
        $this->assertSame('#0ea5e9', videotrack_normalize_colorpicker_hex('not-a-color'));
        $this->assertSame('#00aaff', videotrack_normalize_colorpicker_hex('#0AF'));
        $this->assertSame('#0f6cbf', videotrack_normalize_colorpicker_hex('0F6CBF'));
        $this->assertSame('#ec4899', videotrack_normalize_colorpicker_hex('#EC4899'));
    }

    /**
     * VTRK-SEC-001: Local uploaded MP4 files auto-resolve exact server duration even when manualtime=0.
     */
    public function test_save_progress_detects_uploaded_mp4_duration_when_manualtime_is_zero(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'videourl' => '',
            'targetpercent' => 80,
            'manualtime' => 0,
        ]);
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        // Build a minimal ISO BMFF MP4 header with timescale=1000 and duration=15000 (15 seconds).
        $ftyp = pack('Na4a4N', 16, 'ftyp', 'isom', 512);
        $mvhdpayload = chr(0) . str_repeat(chr(0), 3) . pack('NNNN', 0, 0, 1000, 15000) . str_repeat(chr(0), 80);
        $mvhd = pack('Na4', 8 + strlen($mvhdpayload), 'mvhd') . $mvhdpayload;
        $moov = pack('Na4', 8 + strlen($mvhd), 'moov') . $mvhd;
        $mp4bytes = $ftyp . $moov;

        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_videotrack',
            'filearea' => 'video',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'clip15s.mp4',
        ], $mp4bytes);

        $this->assertSame(15, videotrack_detect_local_video_duration($context->id));

        $progress = videotrack_handle_view_progress($videotrack, $course, $cm, (int)$student->id, false);
        $sessionkey = videotrack_create_playback_session($videotrack, $context, (int)$student->id, $progress);

        // Before pluginfile.php delivers the local video stream, token issuance must be rejected.
        $nostream = issue_playback_token::execute($cm->id, $sessionkey, '', 0);
        $this->assertFalse($nostream['success']);

        // Simulate pluginfile.php serving the uploaded MP4 stream to the student.
        videotrack_record_local_video_stream((int)$videotrack->id, (int)$student->id);

        // Legitimate 15s clip watched to 12s (80%) via segment tokens completes even though manualtime=0 (< 60s).
        $tok12 = $this->play_segments_to_position(
            $cm->id,
            (int)$videotrack->id,
            (int)$student->id,
            $sessionkey,
            '',
            0,
            12
        );
        $res = save_progress::execute($cm->id, 80, 12, $tok12);
        $this->assertTrue($res['success']);

        $completion = new \completion_info($course);
        $this->assertEquals(COMPLETION_COMPLETE, (int)$completion->get_data($cm, false, $student->id)->completionstate);
    }

    /**
     * Backup and restore with userinfo preserves videotrack_progress and valid videotrack_reactions.
     */
    public function test_backup_and_restore_preserves_learner_progress_and_reactions_with_userinfo(): void {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        [$course, $student, $videotrack] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 60,
            'displaymode' => 1,
            'accentcolor' => '#ec4899',
        ]);

        $now = time();
        $DB->insert_record('videotrack_progress', (object)[
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
            'highestpercent' => 85,
            'highesttime' => 51,
            'iscompleted' => 1,
            'timecreated' => $now - 60,
            'timemodified' => $now,
        ]);
        $DB->insert_record('videotrack_reactions', (object)[
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
            'reaction' => 'heart',
            'timeoffset' => 18,
            'timecreated' => $now,
        ]);
        $DB->insert_record('videotrack_reactions', (object)[
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
            'reaction' => 'invalid_code',
            'timeoffset' => 20,
            'timecreated' => $now,
        ]);

        $this->setAdminUser();
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $usersetting = $bc->get_plan()->get_setting('users');
        if ($usersetting->get_status() === \base_setting::NOT_LOCKED) {
            $usersetting->set_value(true);
        }
        $bc->execute_plan();
        $results = $bc->get_results();
        $backupfile = $results['backup_destination'];
        $bc->destroy();

        $backupdir = 'test_videotrack_restore_' . uniqid();
        $extractpath = make_backup_temp_directory($backupdir);
        $fb = get_file_packer('application/vnd.moodle.backup');
        $fb->extract_to_pathname($backupfile, $extractpath);
        $backupfile->delete();

        $newcourseid = \restore_dbops::create_new_course('Restored Course', 'RESTORED_VT', $course->category);
        $rc = new \restore_controller(
            $backupdir,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $restoreusers = $rc->get_plan()->get_setting('users');
        if ($restoreusers->get_status() === \base_setting::NOT_LOCKED) {
            $restoreusers->set_value(true);
        }
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();

        $restoredvt = $DB->get_record('videotrack', ['course' => $newcourseid], '*', MUST_EXIST);
        $restoredprog = $DB->get_record('videotrack_progress', [
            'videotrackid' => $restoredvt->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $this->assertEquals(85, (int)$restoredprog->highestpercent);
        $this->assertEquals(51, (int)$restoredprog->highesttime);
        $this->assertEquals(1, (int)$restoredprog->iscompleted);

        $restoredreactions = array_values($DB->get_records('videotrack_reactions', [
            'videotrackid' => $restoredvt->id,
            'userid' => $student->id,
        ]));
        $this->assertCount(1, $restoredreactions);
        $this->assertSame('heart', $restoredreactions[0]->reaction);
        $this->assertEquals(18, (int)$restoredreactions[0]->timeoffset);
    }

    /**
     * Card and inline display modes render course-page player markup without forcing showdescription on.
     */
    public function test_displaymode_respects_unchecked_showdescription(): void {
        global $DB;

        [$course, $student, , $cm] = $this->setup_activity([
            'intro' => 'Internal description text',
            'displaymode' => 1,
        ]);
        $this->setUser($student);
        rebuild_course_cache($course->id, true);

        $cminfo = get_fast_modinfo($course->id, $student->id)->get_cm($cm->id);
        $this->assertEquals(0, (int)$cminfo->showdescription);
        $content = $cminfo->get_formatted_content(['overflowdiv' => true, 'noclean' => true]);
        $this->assertStringContainsString('vt-course-card', $content);
        $this->assertStringNotContainsString('Internal description text', $content);

        $DB->set_field('course_modules', 'showdescription', 1, ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);

        $cminfowithdesc = get_fast_modinfo($course->id, $student->id)->get_cm($cm->id);
        $this->assertEquals(1, (int)$cminfowithdesc->showdescription);
        $contentwithdesc = $cminfowithdesc->get_formatted_content(['overflowdiv' => true, 'noclean' => true]);
        $this->assertStringContainsString('Internal description text', $contentwithdesc);
        $this->assertStringContainsString('vt-course-card', $contentwithdesc);
    }

    /**
     * Local uploaded WebM files auto-resolve exact server duration from EBML Segment/Info headers.
     */
    public function test_save_progress_detects_uploaded_webm_duration_when_manualtime_is_zero(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'videourl' => '',
            'targetpercent' => 80,
            'manualtime' => 0,
        ]);
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        // Build a minimal EBML/WebM header with Segment (unknown streaming size), TimestampScale=1000000, Duration=20000.0 (20s).
        $ebmlhdr = "\x1A\x45\xDF\xA3\x84\x42\x82\x81\x77";
        $timescaleel = "\x2A\xD7\xB1\x83\x0F\x42\x40";
        $durationel = "\x44\x89\x84" . pack('G', 20000.0);
        $infobody = $timescaleel . $durationel;
        $infoel = "\x15\x49\xA9\x66" . chr(0x80 | strlen($infobody)) . $infobody;
        $webmbytes = $ebmlhdr . "\x18\x53\x80\x67\x01\xFF\xFF\xFF\xFF\xFF\xFF\xFF" . $infoel;

        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'mod_videotrack',
            'filearea' => 'video',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'clip20s.webm',
        ], $webmbytes);

        $this->assertSame(20, videotrack_detect_local_video_duration($context->id));

        $progress = videotrack_handle_view_progress($videotrack, $course, $cm, (int)$student->id, false);
        $sessionkey = videotrack_create_playback_session($videotrack, $context, (int)$student->id, $progress);
        videotrack_record_local_video_stream((int)$videotrack->id, (int)$student->id);

        // Inflated 80% claim at 4s on a 20s WebM file must be rejected.
        $tok4 = $this->play_segments_to_position(
            $cm->id,
            (int)$videotrack->id,
            (int)$student->id,
            $sessionkey,
            '',
            0,
            4
        );
        $this->assertFalse(save_progress::execute($cm->id, 80, 4, $tok4)['success']);

        // Legitimate 80% at 16s after 16s elapsed via sequential segment tokens completes the activity.
        $tok16 = $this->play_segments_to_position(
            $cm->id,
            (int)$videotrack->id,
            (int)$student->id,
            $sessionkey,
            $tok4,
            4,
            16
        );
        $this->assertTrue(save_progress::execute($cm->id, 80, 16, $tok16)['success']);

        $completion = new \completion_info($course);
        $this->assertEquals(COMPLETION_COMPLETE, (int)$completion->get_data($cm, false, $student->id)->completionstate);
    }

    /**
     * Form validation requires duration when targetpercent > 0 unless server can detect local draft video duration.
     */
    public function test_mod_form_validation_requires_duration_for_unverified_sources(): void {
        global $CFG, $PAGE;

        require_once($CFG->dirroot . '/mod/videotrack/mod_form.php');

        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $PAGE->set_course($course);
        $PAGE->set_url('/course/modedit.php', ['add' => 'videotrack', 'course' => $course->id]);

        $module = $GLOBALS['DB']->get_record('modules', ['name' => 'videotrack'], '*', MUST_EXIST);
        $data = new \stdClass();
        $data->course = $course->id;
        $data->section = 0;
        $data->module = $module->id;
        $data->modulename = 'videotrack';
        $data->instance = '';
        $data->add = 'videotrack';
        $data->update = 0;
        $data->return = 0;
        $data->sr = 0;
        $data->cmidnumber = '';

        $mform = new \mod_videotrack_mod_form($data, 0, null, $course);

        $base = [
            'name' => 'Tracked Lecture',
            'modulename' => 'videotrack',
            'instance' => 0,
            'coursemodule' => 0,
            'cmidnumber' => '',
            'availabilityconditionsjson' => '',
            'introeditor' => ['text' => 'Intro', 'format' => FORMAT_HTML, 'itemid' => 0],
            'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'video' => file_get_unused_draft_itemid(),
            'captions' => 0,
            'transcription' => 0,
            'isgdrive' => 0,
            'manualtime_h' => 0,
            'manualtime_m' => 0,
            'manualtime_s' => 0,
            'displaymode' => 0,
            'accentcolor' => '#0ea5e9',
            'focusmode' => 0,
            'completionunlocked' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => 1,
            'targetpercentenabled' => 1,
            'targetpercent' => 80,
        ];

        // 1. YouTube URL with targetpercent=80 and 00:00:00 duration fails validation.
        $err1 = $mform->validation($base, []);
        $this->assertArrayHasKey('manualtime_group', $err1);

        // 2. YouTube URL with targetpercent=80 and positive duration passes.
        $withdur = array_merge($base, ['manualtime_m' => 3, 'manualtime_s' => 32]);
        $err2 = $mform->validation($withdur, []);
        $this->assertArrayNotHasKey('manualtime_group', $err2);

        // 3. YouTube URL in free exploration mode (targetpercentenabled=0) passes without duration.
        $freemode = array_merge($base, ['targetpercentenabled' => 0]);
        $err3 = $mform->validation($freemode, []);
        $this->assertArrayNotHasKey('manualtime_group', $err3);

        // 4. Uploaded local MP4 with readable duration passes even with 00:00:00 in manualtime fields.
        $userctx = \context_user::instance($teacher->id);
        $mp4draft = file_get_unused_draft_itemid();
        $ftyp = pack('Na4a4N', 16, 'ftyp', 'isom', 512);
        $mvhdpayload = chr(0) . str_repeat(chr(0), 3) . pack('NNNN', 0, 0, 1000, 25000) . str_repeat(chr(0), 80);
        $mvhd = pack('Na4', 8 + strlen($mvhdpayload), 'mvhd') . $mvhdpayload;
        $moov = pack('Na4', 8 + strlen($mvhd), 'moov') . $mvhd;
        get_file_storage()->create_file_from_string([
            'contextid' => $userctx->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $mp4draft,
            'filepath' => '/',
            'filename' => 'local25s.mp4',
        ], $ftyp . $moov);

        $localmp4 = array_merge($base, ['videourl' => '', 'video' => $mp4draft]);
        $err4 = $mform->validation($localmp4, []);
        $this->assertArrayNotHasKey('manualtime_group', $err4);

        // 5. Uploaded local video with unreadable header (.ogv stub) and 00:00:00 fails validation.
        $ogvdraft = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => $userctx->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $ogvdraft,
            'filepath' => '/',
            'filename' => 'unreadable.ogv',
        ], str_repeat('OggS', 16));

        $localogv = array_merge($base, ['videourl' => '', 'video' => $ogvdraft]);
        $err5 = $mform->validation($localogv, []);
        $this->assertArrayHasKey('manualtime_group', $err5);
    }

    /**
     * Course module instance list viewed event triggers with course context.
     */
    public function test_instance_list_viewed_event_triggers(): void {
        $this->resetAfterTest(true);
        $course = $this->getDataGenerator()->create_course();
        $coursecontext = \context_course::instance($course->id);

        $sink = $this->redirectEvents();
        $event = \mod_videotrack\event\course_module_instance_list_viewed::create([
            'context' => $coursecontext,
        ]);
        $event->add_record_snapshot('course', $course);
        $event->trigger();
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(\mod_videotrack\event\course_module_instance_list_viewed::class, $events[0]);
        $this->assertEquals($coursecontext->id, $events[0]->contextid);
    }

    /**
     * VTRK-PRIV-002 (Issue #12): Privacy API declares external providers & sessions, and player gates external media URLs.
     */
    public function test_privacy_provider_declares_external_media_and_template_gates_external_urls(): void {
        global $DB, $OUTPUT, $PAGE;

        [, $student, $videotrack, $cm] = $this->setup_activity([
            'videourl' => 'https://cdn.example.com/lecture.mp4',
        ]);
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        // 1. Metadata includes videotrack_sessions table, external_video_provider link, and external_consent user preference.
        $collection = provider::get_metadata(new collection('mod_videotrack'));
        $tablenames = [];
        $externallinks = [];
        $preferences = [];
        foreach ($collection->get_collection() as $item) {
            if ($item instanceof database_table) {
                $tablenames[] = $item->get_name();
            } else if ($item instanceof external_location) {
                $externallinks[] = $item->get_name();
            } else if ($item instanceof user_preference) {
                $preferences[] = $item->get_name();
            }
        }
        $this->assertContains('videotrack_sessions', $tablenames);
        $this->assertContains('external_video_provider', $externallinks);
        $this->assertContains('mod_videotrack_external_consent', $preferences);
        $this->assertEquals(
            1,
            (int)$DB->get_field('videotrack', 'externalnotice', ['id' => $videotrack->id], MUST_EXIST)
        );

        // Per-provider student consent preference is isolated by host and exported via Privacy API.
        $this->assertFalse(videotrack_has_external_media_consent((int)$student->id, 'cdn.example.com'));
        $consentres = save_external_consent::execute($cm->id);
        $this->assertTrue($consentres['success']);
        $this->assertTrue(videotrack_has_external_media_consent((int)$student->id, 'cdn.example.com'));
        $this->assertFalse(videotrack_has_external_media_consent((int)$student->id, 'youtube.com'));
        provider::export_user_preferences((int)$student->id);
        $exportedprefs = writer::with_context(\context_system::instance())->get_user_preferences('mod_videotrack');
        $this->assertObjectHasProperty('mod_videotrack_external_consent', $exportedprefs);
        $this->assertSame('cdn.example.com', $exportedprefs->mod_videotrack_external_consent->value);

        // 2. Session records are discovered, exported without token hashes, and deleted by Privacy API & delete_instance.
        videotrack_create_playback_session($videotrack, $context, (int)$student->id);
        $this->assertEquals(1, $DB->count_records('videotrack_sessions', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ]));

        $contextlist = provider::get_contexts_for_userid((int)$student->id);
        $this->assertContainsEquals($context->id, $contextlist->get_contextids());

        $userlist = new userlist($context, 'mod_videotrack');
        provider::get_users_in_context($userlist);
        $this->assertContainsEquals($student->id, $userlist->get_userids());

        $approved = new approved_contextlist($student, 'mod_videotrack', [$context->id]);
        provider::export_user_data($approved);
        $exported = writer::with_context($context)->get_data([get_string('privacy:sessions', 'mod_videotrack')]);
        $this->assertNotEmpty($exported->sessions);
        $this->assertObjectNotHasProperty('sessionkey', $exported->sessions[0]);
        $this->assertObjectNotHasProperty('activegrant', $exported->sessions[0]);

        provider::delete_data_for_user($approved);
        $this->assertEquals(0, $DB->count_records('videotrack_sessions', ['videotrackid' => $videotrack->id]));

        // 3. Course card thumbnail helper uses local Moodle preview.php proxy rather than connecting browsers to third-party CDN.
        $extthumb = videotrack_resolve_subtile_thumb($videotrack, (int)$cm->id);
        $this->assertSame('video', $extthumb['thumbtype']);
        $this->assertStringContainsString('/mod/videotrack/preview.php?id=' . $cm->id, $extthumb['thumburl']);
        $this->assertStringNotContainsString('cdn.example.com', $extthumb['thumburl']);

        // 4. Player template renders external consent gate and defers external URLs into data-external-src.
        $PAGE = new \moodle_page();
        $PAGE->set_url('/mod/videotrack/view.php', ['id' => $cm->id]);
        $PAGE->set_context($context);
        $exturl = 'https://cdn.example.com/lecture.mp4';
        $providerlabel = videotrack_resolve_external_provider_label($exturl, false, false);
        $this->assertSame('cdn.example.com', $providerlabel);

        $exthtml = $OUTPUT->render_from_template('mod_videotrack/player', [
            'cmid' => $cm->id,
            'activityname' => 'External Video',
            'videourl' => $exturl,
            'isexternalmedia' => true,
            'externalprovider' => $providerlabel,
            'externalmediatitle' => get_string('externalmedia_title', 'mod_videotrack'),
            'externalmedianotice' => get_string('externalmedia_notice', 'mod_videotrack', $providerlabel),
            'externalmediaremember' => get_string('externalmedia_remember', 'mod_videotrack', $providerlabel),
            'externalmedialoadbtn' => get_string('externalmedia_loadbtn', 'mod_videotrack'),
        ]);
        $this->assertStringContainsString('id="vt-external-consent-gate"', $exthtml);
        $this->assertStringContainsString('id="vt-remember-external-chk"', $exthtml);
        $this->assertStringContainsString('data-external-src="https://cdn.example.com/lecture.mp4"', $exthtml);
        $this->assertStringNotContainsString('<source src="https://cdn.example.com/lecture.mp4"', $exthtml);

        $gdrivehtml = $OUTPUT->render_from_template('mod_videotrack/player', [
            'cmid' => $cm->id,
            'activityname' => 'Drive Video',
            'videourl' => 'https://drive.google.com/file/d/abc123/preview',
            'isgdrive' => true,
            'isexternalmedia' => true,
            'externalprovider' => 'Google Drive (drive.google.com)',
            'externalmediatitle' => get_string('externalmedia_title', 'mod_videotrack'),
            'externalmedianotice' => get_string('externalmedia_notice', 'mod_videotrack', 'Google Drive (drive.google.com)'),
            'externalmedialoadbtn' => get_string('externalmedia_loadbtn', 'mod_videotrack'),
        ]);
        $this->assertStringContainsString('id="vt-external-consent-gate"', $gdrivehtml);
        $this->assertStringContainsString('src="about:blank" data-external-src="https://drive.google.com/', $gdrivehtml);
    }

    /**
     * VTRK-PRIV-002: YouTube/Drive thumbnails cache locally via pluginfile.php while blocking SSRF redirects and SVG/HTML.
     */
    public function test_server_cached_thumbnails_serve_locally_and_block_ssrf_and_svg(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'displaymode' => 1,
        ]);
        $context = \context_module::instance($cm->id);
        $this->setUser($student);

        // 1. Source resolver strictly maps only validated YouTube and Google Drive IDs to hardcoded HTTPS hosts.
        $this->assertSame(
            'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            videotrack_resolve_external_thumbnail_source('https://www.youtube.com/watch?v=dQw4w9WgXcQ')
        );
        $this->assertSame(
            'https://drive.google.com/thumbnail?id=1AbCdEfGhIjKlMnOp&sz=w640',
            videotrack_resolve_external_thumbnail_source('https://drive.google.com/file/d/1AbCdEfGhIjKlMnOp/preview')
        );
        $this->assertSame('', videotrack_resolve_external_thumbnail_source('https://cdn.example.com/lecture.mp4'));
        $this->assertSame('', videotrack_resolve_external_thumbnail_source('http://127.0.0.1/internal.jpg'));

        // 2. Google Drive redirect allowlist permits only HTTPS googleusercontent.com on port 443.
        $this->assertTrue(videotrack_is_allowed_gdrive_thumb_redirect('https://lh3.googleusercontent.com/d/1AbCdEf=w640'));
        $this->assertFalse(videotrack_is_allowed_gdrive_thumb_redirect('http://lh3.googleusercontent.com/d/1AbCdEf'));
        $this->assertFalse(videotrack_is_allowed_gdrive_thumb_redirect('https://googleusercontent.com.evil.com/x.jpg'));
        $this->assertFalse(videotrack_is_allowed_gdrive_thumb_redirect('https://169.254.169.254/latest/meta-data/'));

        // Build a deterministic 32x32 binary PNG payload.
        $ihdr = pack('NNCCCCC', 32, 32, 8, 2, 0, 0, 0);
        $pngchunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };
        $rawscanlines = str_repeat("\x00" . str_repeat("\x0e\xa5\xe9", 32), 32);
        $validpng = "\x89PNG\r\n\x1a\n"
            . $pngchunk('IHDR', $ihdr)
            . $pngchunk('IDAT', gzcompress($rawscanlines))
            . $pngchunk('IEND', '');

        $buildstubcurl = static function (array $map): \curl {
            return new class ($map) extends \curl {
                /** @var array Canned URL response map. */
                private array $map;

                /**
                 * Constructor.
                 *
                 * @param array $map URL to [code, body, headers] map.
                 */
                public function __construct(array $map) {
                    $this->map = $map;
                }

                /**
                 * No-op option setter for offline stub.
                 *
                 * @param array $options Curl options.
                 */
                public function setopt($options = []) {
                }

                /**
                 * Returns canned response body for $url.
                 *
                 * @param string $url Target URL.
                 * @param array $params Unused params.
                 * @param array $options Unused options.
                 * @return string Response body.
                 */
                public function get($url, $params = [], $options = []) {
                    $entry = $this->map[$url] ?? [404, '', []];
                    $this->info = ['http_code' => $entry[0], 'redirect_url' => $entry[2]['Location'] ?? ''];
                    $this->response = $entry[2] ?? [];
                    return $entry[1];
                }

                /**
                 * Returns canned curl info.
                 *
                 * @return array
                 */
                public function get_info() {
                    return $this->info ?? [];
                }
            };
        };

        // 3. Rejects non-raster SVG/HTML payloads so stored XSS via pluginfile.php is impossible.
        $svgcurl = $buildstubcurl([
            'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg' => [200, '<svg><script>alert(1)</script></svg>', []],
        ]);
        $this->assertNull(videotrack_sync_cached_thumbnail($videotrack->videourl, $context, $svgcurl));

        // 4. Caches valid YouTube raster image locally and serves it from Moodle pluginfile.php (zero i.ytimg.com leak).
        $ytcurl = $buildstubcurl([
            'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg' => [200, $validpng, []],
        ]);
        $storedyt = videotrack_sync_cached_thumbnail($videotrack->videourl, $context, $ytcurl);
        $this->assertNotNull($storedyt);

        $ytthumb = videotrack_resolve_subtile_thumb($videotrack, (int)$cm->id);
        $this->assertSame('image', $ytthumb['thumbtype']);
        $this->assertStringContainsString('/pluginfile.php/', $ytthumb['thumburl']);
        $this->assertStringContainsString('/mod_videotrack/thumbnail/0/', $ytthumb['thumburl']);
        $this->assertStringNotContainsString('ytimg.com', $ytthumb['thumburl']);

        // 5. Google Drive 302 redirect to evil host fails; 302 to lh3.googleusercontent.com caches locally.
        [$vtdrive, $cmdrive] = $this->create_videotrack_in_course($course, [
            'videourl' => 'https://drive.google.com/file/d/1AbCdEfGhIjKlMnOp/preview',
            'isgdrive' => 1,
            'manualtime' => 60,
            'displaymode' => 1,
        ]);
        $ctxdrive = \context_module::instance($cmdrive->id);

        $evilredirect = $buildstubcurl([
            'https://drive.google.com/thumbnail?id=1AbCdEfGhIjKlMnOp&sz=w640' => [
                302,
                '',
                ['Location' => 'https://evil.example.com/steal.png'],
            ],
            'https://evil.example.com/steal.png' => [200, $validpng, []],
        ]);
        $this->assertNull(videotrack_sync_cached_thumbnail($vtdrive->videourl, $ctxdrive, $evilredirect));

        $goodredirect = $buildstubcurl([
            'https://drive.google.com/thumbnail?id=1AbCdEfGhIjKlMnOp&sz=w640' => [
                302,
                '',
                ['Location' => 'https://lh3.googleusercontent.com/d/1AbCdEfGhIjKlMnOp=w640'],
            ],
            'https://lh3.googleusercontent.com/d/1AbCdEfGhIjKlMnOp=w640' => [200, $validpng, []],
        ]);
        $storeddrive = videotrack_sync_cached_thumbnail($vtdrive->videourl, $ctxdrive, $goodredirect);
        $this->assertNotNull($storeddrive);
        $drivethumb = videotrack_resolve_subtile_thumb($vtdrive, (int)$cmdrive->id);
        $this->assertSame('image', $drivethumb['thumbtype']);
        $this->assertStringContainsString('/mod_videotrack/thumbnail/0/', $drivethumb['thumburl']);
        $this->assertStringNotContainsString('drive.google.com', $drivethumb['thumburl']);

        // 6. Direct external MP4/HeyGen preview URL & SSRF DNS-pinning validators block private IPs, ports, and non-video bytes.
        $this->assertSame(
            'https://resource2.heygen.ai/video/transcode/abc/1920x1080_caption.mp4',
            videotrack_validate_preview_video_url('https://resource2.heygen.ai/video/transcode/abc/1920x1080_caption.mp4')
        );
        $this->assertSame('', videotrack_validate_preview_video_url('https://www.youtube.com/watch?v=dQw4w9WgXcQ'));
        $this->assertSame('', videotrack_validate_preview_video_url('https://drive.google.com/file/d/abc/preview'));
        $this->assertSame('', videotrack_validate_preview_video_url('https://example.com/not-a-video.html'));
        $this->assertSame('', videotrack_validate_preview_video_url('http://127.0.0.1/internal.mp4'));
        $this->assertSame('', videotrack_validate_preview_video_url('http://localhost/internal.mp4'));
        $this->assertSame('', videotrack_validate_preview_video_url('https://cdn.example.com:8443/customport.mp4'));

        $this->assertFalse(videotrack_is_public_ip_address('127.0.0.1'));
        $this->assertFalse(videotrack_is_public_ip_address('10.0.0.5'));
        $this->assertFalse(videotrack_is_public_ip_address('172.18.0.2'));
        $this->assertFalse(videotrack_is_public_ip_address('169.254.169.254'));
        $this->assertFalse(videotrack_is_public_ip_address('::1'));
        $this->assertFalse(videotrack_is_public_ip_address('::ffff:127.0.0.1'));
        $this->assertTrue(videotrack_is_public_ip_address('93.184.216.34'));

        $this->assertNull(videotrack_resolve_public_preview_endpoint('https://nip.example.com/a.mp4', ['127.0.0.1']));
        $this->assertNull(
            videotrack_resolve_public_preview_endpoint('https://dual.example.com/a.mp4', ['93.184.216.34', '10.0.0.2'])
        );
        $this->assertNull(videotrack_resolve_public_preview_endpoint('https://cdn.example.com:8080/a.mp4', ['93.184.216.34']));
        $resolved = videotrack_resolve_public_preview_endpoint('https://cdn.example.com/a.mp4', ['93.184.216.34']);
        $this->assertSame(['host' => 'cdn.example.com', 'port' => 443, 'ip' => '93.184.216.34'], $resolved);

        $this->assertTrue(videotrack_has_valid_video_container_header(pack('Na4a4N', 16, 'ftyp', 'isom', 512)));
        $this->assertTrue(videotrack_has_valid_video_container_header("\x1A\x45\xDF\xA3\x84\x42\x82\x81\x77\x00\x00\x00"));
        $this->assertFalse(videotrack_has_valid_video_container_header('{"secret":"internal-json-response"}'));
        $this->assertFalse(videotrack_has_valid_video_container_header('<html><body>Error</body></html>'));

        // 7. Deleting the activity removes cached thumbnail files from Moodle file storage.
        $fs = get_file_storage();
        videotrack_delete_instance($videotrack->id);
        $this->assertTrue($fs->is_area_empty($context->id, 'mod_videotrack', 'thumbnail'));
    }
}
