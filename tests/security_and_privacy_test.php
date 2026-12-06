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
 * - GHSA-5f2h-pr35-63gr / VTRK-SEC-001 (progress range and per-increment plausibility checks)
 * - GHSA-99jq-26fw-j9jf / VTRK-SEC-003 (strict Google Drive HTTPS host check and no load completion)
 * - mod_videotrack/VTRK-SEC-002 (strict HeyGen HTTPS host allowlist)
 * - mod_videotrack/VTRK-PRIV-001 (Privacy API and activity deletion coverage for reactions)
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use invalid_parameter_exception;
use mod_videotrack\external\get_reactions;
use mod_videotrack\external\save_progress;
use mod_videotrack\external\save_reaction;
use mod_videotrack\privacy\provider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/videotrack/lib.php');

/**
 * Security and privacy tests for mod_videotrack.
 *
 * @covers \mod_videotrack\external\get_reactions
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

        [, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 600,
        ]);
        $this->setUser($student);

        // Initialize baseline at 0% / 0s.
        $initres = save_progress::execute($cm->id, 0, 0);
        $this->assertTrue($initres['success']);

        // Immediate same-second report (elapsed < 1s) must be rejected.
        $burstres = save_progress::execute($cm->id, 5, 30);
        $this->assertFalse($burstres['success']);

        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $progress->timecreated -= 60;
        $progress->timemodified -= 60;
        $DB->update_record('videotrack_progress', $progress);

        // Claiming 80% when currenttime=60s (10% of 600s) must be rejected.
        $inflatedres = save_progress::execute($cm->id, 80, 60);
        $this->assertFalse($inflatedres['success']);

        // Slightly rounded client percent (15% vs 10% derived) stores the server-derived 10%.
        $validres = save_progress::execute($cm->id, 15, 60);
        $this->assertTrue($validres['success']);

        $updated = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
        $this->assertEquals(10, (int)$updated->highestpercent);
        $this->assertEquals(60, (int)$updated->highesttime);
        $this->assertEquals(0, (int)$updated->iscompleted);
    }

    /**
     * VTRK-SEC-001: Normal incremental playback sequence completes the activity when duration is configured.
     */
    public function test_save_progress_incremental_playback_completes_activity(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity([
            'targetpercent' => 80,
            'manualtime' => 20,
        ]);
        $this->setUser($student);

        // Initialize baseline at 0% / 0s and simulate 10 seconds elapsed.
        $initres = save_progress::execute($cm->id, 0, 0);
        $this->assertTrue($initres['success']);

        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $progress->timecreated -= 10;
        $progress->timemodified -= 10;
        $DB->update_record('videotrack_progress', $progress);

        // Step 1: 40% watched (8s on a 20s video).
        $res1 = save_progress::execute($cm->id, 40, 8);
        $this->assertTrue($res1['success']);

        // Simulate 10 more seconds of wall-clock time before the next report.
        $progress = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
        $progress->timecreated -= 10;
        $progress->timemodified -= 10;
        $DB->update_record('videotrack_progress', $progress);

        // Step 2: 80% watched (16s on a 20s video after 20s total elapsed).
        $res2 = save_progress::execute($cm->id, 80, 16);
        $this->assertTrue($res2['success']);

        $updated = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
        $this->assertEquals(1, (int)$updated->iscompleted);
        $this->assertEquals(80, (int)$updated->highestpercent);

        $completion = new \completion_info($course);
        $compdata = $completion->get_data($cm, false, $student->id);
        $this->assertEquals(COMPLETION_COMPLETE, (int)$compdata->completionstate);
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
        $now = time();
        $DB->insert_record('videotrack_progress', (object)[
            'videotrackid' => $vtd->id,
            'userid' => $student->id,
            'highestpercent' => 30,
            'highesttime' => 0,
            'iscompleted' => 0,
            'timecreated' => $now - 30,
            'timemodified' => $now - 10,
        ]);

        foreach ([[35, 19, 4], [39, 21, 2], [43, 23, 2], [58, 31, 8], [81, 43, 12]] as [$pct, $sec, $wait]) {
            $progd = $DB->get_record('videotrack_progress', [
                'videotrackid' => $vtd->id,
                'userid' => $student->id,
            ], '*', MUST_EXIST);
            $progd->timecreated -= $wait;
            $progd->timemodified -= $wait;
            $DB->update_record('videotrack_progress', $progd);

            $res = save_progress::execute($cmd->id, $pct, $sec);
            $this->assertTrue($res['success']);
            $saved = $DB->get_record('videotrack_progress', ['id' => $progd->id], '*', MUST_EXIST);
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

        // Legitimate 15s clip watched to 12s (80%) completes even though manualtime=0 (< 60s).
        $this->assertTrue(save_progress::execute($cm->id, 0, 0)['success']);
        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $progress->timecreated -= 12;
        $progress->timemodified -= 12;
        $DB->update_record('videotrack_progress', $progress);

        $res = save_progress::execute($cm->id, 80, 12);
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

        $this->assertTrue(save_progress::execute($cm->id, 0, 0)['success']);
        $progress = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);

        // Inflated 80% claim at 4s on a 20s WebM file must be rejected.
        $progress->timecreated -= 4;
        $progress->timemodified -= 4;
        $DB->update_record('videotrack_progress', $progress);
        $this->assertFalse(save_progress::execute($cm->id, 80, 4)['success']);

        // Legitimate 80% at 16s after 16s elapsed completes the activity.
        $progress = $DB->get_record('videotrack_progress', ['id' => $progress->id], '*', MUST_EXIST);
        $progress->timecreated -= 12;
        $progress->timemodified -= 12;
        $DB->update_record('videotrack_progress', $progress);
        $this->assertTrue(save_progress::execute($cm->id, 80, 16)['success']);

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
}
