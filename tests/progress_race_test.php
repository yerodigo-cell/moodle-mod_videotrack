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
 * Concurrency regression tests for overlapping progress, session token, view, and reaction requests.
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack;

use mod_videotrack\external\issue_playback_token;
use mod_videotrack\external\save_progress;
use mod_videotrack\external\save_reaction;
use mod_videotrack\local\progress_lock;
use mod_videotrack\tests\race_lock_factory;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/videotrack/lib.php');
require_once($CFG->dirroot . '/mod/videotrack/tests/fixtures/race_pause_points.php');
require_once($CFG->dirroot . '/mod/videotrack/tests/fixtures/race_lock_factory.php');

/**
 * Verifies per-learner lock serialisation across concurrent progress, token, view, and reaction writes.
 *
 * @covers \mod_videotrack\external\save_progress
 * @covers \mod_videotrack\external\issue_playback_token
 * @covers \mod_videotrack\external\save_reaction
 * @covers \mod_videotrack\local\progress_lock
 * @covers ::videotrack_handle_view_progress
 */
final class progress_race_test extends \advanced_testcase {
    /** @var \moodle_database|null Original database driver while the Fiber-pausing copy is active. */
    private $realdb = null;

    /**
     * Installs the Fiber-aware lock factory before each test on PHP 8.1+.
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        if (!class_exists('\Fiber')) {
            $this->markTestSkipped('Fibers require PHP 8.1 or newer.');
        }
        $this->resetAfterTest();
        race_lock_factory::reset();
        $CFG->lock_factory = '\\' . race_lock_factory::class;
    }

    /**
     * Restores the real database driver and clears test locks.
     */
    protected function tearDown(): void {
        $this->restore_db();
        race_lock_factory::reset();
        parent::tearDown();
    }

    /**
     * Creates a course with completion, an enrolled learner, a 100s VideoTrack activity (90% target), and optional baseline row.
     *
     * @param int $percent Initial highestpercent on videotrack_progress.
     * @param int $time Initial highesttime in seconds on videotrack_progress.
     * @param bool $withrow False to start without a videotrack_progress row.
     * @return array [$course, $student, $videotrack, $cm]
     */
    private function setup_activity(int $percent, int $time, bool $withrow = true): array {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $now = time();
        $videotrack = (object) [
            'course' => $course->id,
            'name' => 'Race Test Video',
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'videourl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'targetpercent' => 90,
            'isgdrive' => 0,
            'manualtime' => 100,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $videotrack->id = $DB->insert_record('videotrack', $videotrack);

        $module = $DB->get_record('modules', ['name' => 'videotrack'], '*', MUST_EXIST);
        $cm = (object) [
            'course' => $course->id,
            'module' => $module->id,
            'instance' => $videotrack->id,
            'section' => 0,
            'added' => $now,
            'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionview' => COMPLETION_VIEW_NOT_REQUIRED,
        ];
        $cm->id = add_course_module($cm);
        course_add_cm_to_section($course->id, $cm->id, 0);
        $cm = get_coursemodule_from_id('videotrack', $cm->id, 0, false, MUST_EXIST);

        if ($withrow) {
            $DB->insert_record('videotrack_progress', (object) [
                'videotrackid' => $videotrack->id,
                'userid' => $student->id,
                'highestpercent' => $percent,
                'highesttime' => $time,
                'iscompleted' => 0,
                'timecreated' => $now - 300,
                'timemodified' => $now - 60,
            ]);
        }

        $this->setUser($student);
        return [$course, $student, $videotrack, $cm];
    }

    /**
     * Mints an independent playback session and steps sequential 1.0x segment tokens up to $targetpos.
     *
     * @param \stdClass $videotrack Activity record.
     * @param \stdClass $cm Course module record.
     * @param int $userid Learner user ID.
     * @param int $anchorpos Starting verified position for this tab session.
     * @param int $targetpos Target playback second to unlock.
     * @return array [$sessionkey, $playbacktoken]
     */
    private function mint_session_token(
        \stdClass $videotrack,
        \stdClass $cm,
        int $userid,
        int $anchorpos,
        int $targetpos
    ): array {
        global $DB;

        $context = \context_module::instance($cm->id);
        $anchorprogress = (object) [
            'highestpercent' => $anchorpos,
            'highesttime' => $anchorpos,
        ];
        $sessionkey = videotrack_create_playback_session($videotrack, $context, $userid, $anchorprogress);
        $first = issue_playback_token::execute($cm->id, $sessionkey, '', $anchorpos);
        $this->assertTrue($first['success']);
        $token = $first['playbacktoken'];
        $currentpos = $anchorpos;

        while (true) {
            $session = $DB->get_record('videotrack_sessions', ['sessionkey' => $sessionkey], '*', MUST_EXIST);
            $grantpos = (int)$session->grantposition;
            if ($targetpos <= $grantpos) {
                $delta = max(2, $targetpos - $currentpos);
                $this->age_session_clock($sessionkey, $delta);
                return [$sessionkey, $token];
            }

            $step = max(1, $grantpos - $currentpos);
            $this->age_session_clock($sessionkey, $step);
            $currentpos = $grantpos;

            $next = issue_playback_token::execute($cm->id, $sessionkey, $token, $currentpos);
            $this->assertTrue($next['success']);
            $token = $next['playbacktoken'];
        }
    }

    /**
     * Shifts a playback session's timestamps backward to simulate real elapsed wall-clock time.
     *
     * @param string $sessionkey Playback session key.
     * @param int $seconds Elapsed wall-clock seconds.
     * @return void
     */
    private function age_session_clock(string $sessionkey, int $seconds): void {
        global $DB;

        $session = $DB->get_record('videotrack_sessions', ['sessionkey' => $sessionkey], '*', MUST_EXIST);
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

    /**
     * Replaces global $DB with a runtime subclass of the active driver that suspends Fibers on the watched table.
     *
     * @param string $watchedtable Unprefixed table name to pause on.
     * @return void
     */
    private function use_pausing_db(string $watchedtable = 'videotrack_progress'): void {
        global $DB;

        $class = get_class($DB);
        $sub = 'videotrack_race_' . str_replace('\\', '_', $class);
        if (!class_exists($sub, false)) {
            $file = make_request_directory() . '/' . $sub . '.php';
            file_put_contents(
                $file,
                '<?php class ' . $sub . ' extends \\' . ltrim($class, '\\')
                . ' { use \\mod_videotrack\\tests\\race_pause_points; }'
            );
            require_once($file);
        }
        $sub::$watchedtable = $watchedtable;
        $copy = (new \ReflectionClass($sub))->newInstanceWithoutConstructor();
        for ($rc = new \ReflectionClass($class); $rc; $rc = $rc->getParentClass()) {
            foreach ($rc->getProperties() as $prop) {
                if ($prop->isStatic() || $prop->getDeclaringClass()->getName() !== $rc->getName()) {
                    continue;
                }
                if (!$prop->isInitialized($DB)) {
                    continue;
                }
                $name = $prop->getName();
                $value = $prop->getValue($DB);
                \Closure::bind(function () use ($name, $value) {
                    $this->$name = $value;
                }, $copy, $rc->getName())();
            }
        }
        $this->realdb = $DB;
        $DB = $copy;
    }

    /**
     * Restores the original database driver instance.
     *
     * @return void
     */
    private function restore_db(): void {
        global $DB;

        if ($this->realdb !== null) {
            $DB = $this->realdb;
            $this->realdb = null;
        }
    }

    /**
     * Wraps a save_progress::execute call inside an unstarted Fiber.
     *
     * @param int $cmid Course module ID.
     * @param int $percent Reported percentage.
     * @param int $time Reported playback position in seconds.
     * @param string $token Chained segment playback token.
     * @return \Fiber
     */
    private function save_request(int $cmid, int $percent, int $time, string $token = ''): \Fiber {
        return new \Fiber(function () use ($cmid, $percent, $time, $token) {
            return save_progress::execute($cmid, $percent, $time, $token);
        });
    }

    /**
     * Runs a Fiber until it reaches one of the requested pause labels, blocks on a lock, or terminates.
     *
     * @param \Fiber $request Request Fiber.
     * @param array $stopat Pause labels to stop at (read or write).
     * @return string Pause label where execution stopped, lock, or done.
     */
    private function advance(\Fiber $request, array $stopat): string {
        if ($request->isTerminated()) {
            return 'done';
        }
        do {
            $label = $request->isStarted() ? $request->resume() : $request->start();
            if ($request->isTerminated()) {
                return 'done';
            }
        } while ($label !== 'lock' && !in_array($label, $stopat, true));
        return $label;
    }

    /**
     * Replays the player's one-second forced-save retry when a serialised save lands in the same Unix second.
     *
     * @param \Fiber $request Completed Fiber.
     * @param \stdClass $cm Course module record.
     * @param \stdClass $videotrack Activity record.
     * @param \stdClass $student Learner record.
     * @param int $percent Reported percentage.
     * @param int $time Reported playback position in seconds.
     * @param string $token Chained segment playback token.
     * @return void
     */
    private function retry_if_refused(
        \Fiber $request,
        \stdClass $cm,
        \stdClass $videotrack,
        \stdClass $student,
        int $percent,
        int $time,
        string $token
    ): void {
        global $DB;

        if ($request->getReturn()['success']) {
            return;
        }
        $DB->execute(
            'UPDATE {videotrack_progress} SET timemodified = timemodified - 2 WHERE videotrackid = :v AND userid = :u',
            ['v' => $videotrack->id, 'u' => $student->id]
        );
        $this->assertTrue(save_progress::execute($cm->id, $percent, $time, $token)['success']);
    }

    /**
     * Reads the learner's stored progress row and Moodle core completion state.
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $student Learner user record.
     * @param \stdClass $videotrack Activity record.
     * @param \stdClass $cm Course module record.
     * @return array [highestpercent, iscompleted, completionstate]
     */
    private function state(\stdClass $course, \stdClass $student, \stdClass $videotrack, \stdClass $cm): array {
        global $DB;

        $row = $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ], '*', MUST_EXIST);
        $completion = new \completion_info(get_course($course->id));
        $data = $completion->get_data($cm, false, $student->id);
        return [(int)$row->highestpercent, (int)$row->iscompleted, (int)$data->completionstate];
    }

    /**
     * Control: sequential saves at 90% then 88% preserve completion.
     */
    public function test_the_same_saves_one_after_the_other_keep_the_completion(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);
        [, $toka] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 88);
        [, $tokb] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 90);

        $this->assertTrue(save_progress::execute($cm->id, 90, 90, $tokb)['success']);
        $this->assertTrue(save_progress::execute($cm->id, 88, 88, $toka)['success']);

        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
    }

    /**
     * An overlapping 88% save does not overwrite a 90% completion back to 88% / incomplete.
     */
    public function test_a_save_that_read_before_a_completion_does_not_undo_it(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);
        [, $toka] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 88);
        [, $tokb] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 90);
        $this->use_pausing_db();

        $a = $this->save_request($cm->id, 88, 88, $toka);
        $b = $this->save_request($cm->id, 90, 90, $tokb);
        $this->assertSame('write', $this->advance($a, ['write']));
        $bfirst = $this->advance($b, []);
        $this->advance($a, []);
        $this->advance($b, []);
        $this->restore_db();

        $this->assertTrue($a->getReturn()['success']);
        $this->retry_if_refused($b, $cm, $videotrack, $student, 90, 90, $tokb);

        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
        $this->assertSame('lock', $bfirst, 'Concurrent save B must wait for the lock held by save A.');
    }

    /**
     * Moodle core completion still records complete when another save overlaps around completion evaluation.
     */
    public function test_a_completion_is_recorded_when_another_save_overlaps(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);
        [, $toka] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 88);
        [, $tokb] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 90);
        $this->use_pausing_db();

        $a = $this->save_request($cm->id, 88, 88, $toka);
        $b = $this->save_request($cm->id, 90, 90, $tokb);
        $this->assertSame('write', $this->advance($a, ['write']));
        $this->advance($b, ['write']);
        $this->advance($b, ['read']);
        $this->advance($a, []);
        $this->advance($b, []);
        $this->restore_db();

        $this->retry_if_refused($b, $cm, $videotrack, $student, 90, 90, $tokb);

        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
    }

    /**
     * Opening the activity while the first advancing save commits does not reset stored progress to zero.
     */
    public function test_a_view_during_the_first_save_keeps_the_progress(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity(0, 0);
        [, $tok45] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 0, 45);
        $created = (int)$DB->get_field('videotrack_progress', 'timecreated', ['videotrackid' => $videotrack->id]);
        $this->use_pausing_db();

        $view = new \Fiber(function () use ($videotrack, $course, $cm, $student) {
            return videotrack_handle_view_progress($videotrack, $course, $cm, (int)$student->id, false);
        });
        $save = $this->save_request($cm->id, 45, 45, $tok45);
        $this->assertSame('write', $this->advance($view, ['write']));
        $this->assertSame('done', $this->advance($save, []));
        $this->assertSame('done', $this->advance($view, []));
        $this->restore_db();

        $this->assertTrue($save->getReturn()['success']);
        $this->assertSame([45, 0, COMPLETION_INCOMPLETE], $this->state($course, $student, $videotrack, $cm));
        $this->assertSame(
            $created,
            (int)$DB->get_field('videotrack_progress', 'timecreated', ['videotrackid' => $videotrack->id])
        );
    }

    /**
     * Opening the activity for the first time while a baseline save creates the row produces exactly one row.
     */
    public function test_a_first_view_during_the_first_save_creates_one_row(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity(0, 0, false);
        $this->use_pausing_db();

        $save = $this->save_request($cm->id, 0, 0);
        $view = new \Fiber(function () use ($videotrack, $course, $cm, $student) {
            return videotrack_handle_view_progress($videotrack, $course, $cm, (int)$student->id, false);
        });
        $this->assertSame('write', $this->advance($save, ['write']));
        $this->assertSame('lock', $this->advance($view, ['write']), 'The view bootstrap must wait for the baseline save lock.');
        $this->assertSame('done', $this->advance($save, []));
        $this->assertSame('done', $this->advance($view, []));
        $this->restore_db();

        $this->assertTrue($save->getReturn()['success']);
        $this->assertSame(1, $DB->count_records('videotrack_progress', ['videotrackid' => $videotrack->id]));
    }

    /**
     * A save that cannot acquire the learner lock writes nothing and reports current stored state.
     */
    public function test_a_save_without_the_lock_writes_nothing(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);
        [, $tok90] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 90);

        $lock = progress_lock::acquire((int)$videotrack->id, (int)$student->id, 0);
        $this->assertNotFalse($lock);
        try {
            $refused = save_progress::execute($cm->id, 90, 90, $tok90);
        } finally {
            $lock->release();
        }
        $this->assertFalse($refused['success']);
        $this->assertSame([85, 85, false], [$refused['percent'], $refused['time'], $refused['completed']]);
        $this->assertSame([85, 0, COMPLETION_INCOMPLETE], $this->state($course, $student, $videotrack, $cm));

        $this->assertTrue(save_progress::execute($cm->id, 90, 90, $tok90)['success']);
        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
    }

    /**
     * Save responses always report the authoritative stored row values on both refusals and clamped saves.
     */
    public function test_the_answer_reports_the_stored_progress(): void {
        [, $student, $videotrack, $cm] = $this->setup_activity(85, 85);
        [, $tok90] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 85, 90);

        // Claiming 100% at 86s exceeds the 5-point tolerance over derived 86% and is refused.
        $refused = save_progress::execute($cm->id, 100, 86, $tok90);
        $this->assertFalse($refused['success']);
        $this->assertSame([85, 85, false], [$refused['percent'], $refused['time'], $refused['completed']]);

        // Claiming 95% at 90s stores the server-derived 90% and reports 90% / completed.
        $stored = save_progress::execute($cm->id, 95, 90, $tok90);
        $this->assertTrue($stored['success']);
        $this->assertSame([90, 90, true], [$stored['percent'], $stored['time'], $stored['completed']]);
    }

    /**
     * Overlapping save_progress and issue_playback_token requests serialise and keep the newly chained grant intact.
     */
    public function test_concurrent_token_chain_and_progress_save_preserve_active_grant(): void {
        global $DB;

        [, $student, $videotrack, $cm] = $this->setup_activity(75, 75);
        [$sessionkey, $tok1] = $this->mint_session_token($videotrack, $cm, (int)$student->id, 75, 85);
        $this->age_session_clock($sessionkey, 10);
        $this->use_pausing_db('videotrack_progress');

        $save = $this->save_request($cm->id, 80, 80, $tok1);
        $chain = new \Fiber(function () use ($cm, $sessionkey, $tok1) {
            return issue_playback_token::execute($cm->id, $sessionkey, $tok1, 85);
        });

        $this->assertSame('write', $this->advance($save, ['write']));
        $this->assertSame('lock', $this->advance($chain, []), 'Token chaining must wait for an in-flight progress save.');
        $this->assertSame('done', $this->advance($save, []));
        $this->assertSame('done', $this->advance($chain, []));
        $this->restore_db();

        $this->assertTrue($save->getReturn()['success']);
        $chainres = $chain->getReturn();
        $this->assertTrue($chainres['success']);

        $session = $DB->get_record('videotrack_sessions', ['sessionkey' => $sessionkey], '*', MUST_EXIST);
        $this->assertSame(hash('sha256', $chainres['playbacktoken']), (string)$session->activegrant);
        $this->assertSame(95, (int)$session->grantposition);
    }

    /**
     * Concurrent save_reaction requests at the per-user reaction limit cannot exceed MAX_USER_REACTIONS_PER_VIDEO.
     */
    public function test_concurrent_reaction_saves_enforce_per_user_quota(): void {
        global $DB;

        [, $student, $videotrack, $cm] = $this->setup_activity(0, 0);
        $cap = save_reaction::MAX_USER_REACTIONS_PER_VIDEO;
        $now = time();
        for ($i = 0; $i < $cap - 1; $i++) {
            $DB->insert_record('videotrack_reactions', (object) [
                'videotrackid' => $videotrack->id,
                'userid' => $student->id,
                'reaction' => 'like',
                'timeoffset' => $i,
                'timecreated' => $now,
            ]);
        }

        $this->use_pausing_db('videotrack_reactions');
        $r1 = new \Fiber(function () use ($cm) {
            return save_reaction::execute($cm->id, 'like', 50);
        });
        $r2 = new \Fiber(function () use ($cm) {
            return save_reaction::execute($cm->id, 'heart', 55);
        });

        $this->assertSame('write', $this->advance($r1, ['write']));
        $this->assertSame('lock', $this->advance($r2, ['write']), 'Concurrent reaction save must wait on the quota lock.');
        $this->assertSame('done', $this->advance($r1, []));
        $this->assertSame('done', $this->advance($r2, []));
        $this->restore_db();

        $this->assertTrue($r1->getReturn()['success']);
        $this->assertFalse($r2->getReturn()['success']);
        $this->assertSame($cap, $DB->count_records('videotrack_reactions', [
            'videotrackid' => $videotrack->id,
            'userid' => $student->id,
        ]));
    }
}
