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
 * Concurrent writes of one learner's videotrack_progress row.
 *
 * Two PHP workers serving the same learner (two tabs, two devices, or a request the browser gave
 * up on while the server still ran it) each read the row, decide and write. Each request runs here
 * in a Fiber; a copy of the database driver suspends the running Fiber just before every read or
 * write of videotrack_progress, and a lock factory suspends it while another request holds the
 * lock, so a test chooses the interleaving two workers can produce.
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack;

use mod_videotrack\external\save_progress;
use mod_videotrack\tests\race_lock_factory;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/videotrack/lib.php');
require_once($CFG->dirroot . '/mod/videotrack/tests/fixtures/race_pause_points.php');
require_once($CFG->dirroot . '/mod/videotrack/tests/fixtures/race_lock_factory.php');

/**
 * Concurrent writes of one learner's progress.
 *
 * @covers \mod_videotrack\external\save_progress
 * @covers \mod_videotrack\local\progress_lock
 * @covers ::videotrack_handle_view_progress
 */
final class progress_race_test extends \advanced_testcase {
    /** @var \moodle_database|null The real driver while the pausing copy stands in for it. */
    private $realdb = null;

    /**
     * Fibers need PHP 8.1; every request takes the Fiber-aware lock factory.
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        if (!class_exists('\Fiber')) {
            $this->markTestSkipped('Fibers need PHP 8.1.');
        }
        $this->resetAfterTest();
        race_lock_factory::reset();
        $CFG->lock_factory = '\\' . race_lock_factory::class;
    }

    /**
     * Put the real driver back whatever happened.
     */
    protected function tearDown(): void {
        $this->restore_db();
        race_lock_factory::reset();
        parent::tearDown();
    }

    /**
     * A course with completion, an enrolled learner, an activity (90 % to complete, 100 s long)
     * and the learner's row, last written a minute ago.
     *
     * @param int $percent The row's highestpercent.
     * @param int $time The row's highesttime.
     * @param bool $withrow False for a learner who has no row yet.
     * @return array [$course, $student, $videotrack, $cm]
     */
    private function setup_activity(int $percent, int $time, bool $withrow = true): array {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $now = time();
        $videotrack = (object) [
            'course' => $course->id,
            'name' => 'Race',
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
     * Replace $DB with a copy of the same driver class that pauses at videotrack_progress.
     */
    private function use_pausing_db(): void {
        global $DB;

        $class = get_class($DB);
        $sub = 'videotrack_race_' . str_replace('\\', '_', $class);
        if (!class_exists($sub, false)) {
            // The driver class is known only at run time: declare the subclass in a file of this request.
            $file = make_request_directory() . '/' . $sub . '.php';
            file_put_contents($file, '<?php class ' . $sub . ' extends \\' . ltrim($class, '\\') .
                ' { use \\mod_videotrack\\tests\\race_pause_points; }');
            require_once($file);
        }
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
     * Put the real driver back.
     */
    private function restore_db(): void {
        global $DB;

        if ($this->realdb !== null) {
            $DB = $this->realdb;
            $this->realdb = null;
        }
    }

    /**
     * One save_progress request, not started yet.
     *
     * @param int $cmid
     * @param int $percent
     * @param int $time
     * @return \Fiber
     */
    private function save_request(int $cmid, int $percent, int $time): \Fiber {
        return new \Fiber(function () use ($cmid, $percent, $time) {
            return save_progress::execute($cmid, $percent, $time);
        });
    }

    /**
     * Run a request until it pauses at one of the given points, waits for the lock, or ends.
     *
     * @param \Fiber $request
     * @param array $stopat Pause points to stop at: 'read', 'write'.
     * @return string Where it stopped: one of $stopat, 'lock' or 'done'.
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
     * What the page does with a refused save it forced (the completion, the end, a pause): ask again
     * once, a second later.
     *
     * A save serialised behind another one of the same second is refused by the plausibility rule
     * (at least one second between advancing reports); the player retries a forced save after 1.05 s.
     *
     * @param \Fiber $request The finished request.
     * @param \stdClass $cm
     * @param \stdClass $videotrack
     * @param \stdClass $student
     * @param int $percent What the request sent.
     * @param int $time What the request sent.
     */
    private function retry_if_refused(
        \Fiber $request,
        \stdClass $cm,
        \stdClass $videotrack,
        \stdClass $student,
        int $percent,
        int $time
    ): void {
        global $DB;

        if ($request->getReturn()['success']) {
            return;
        }
        $DB->execute(
            'UPDATE {videotrack_progress} SET timemodified = timemodified - 2 WHERE videotrackid = :v AND userid = :u',
            ['v' => $videotrack->id, 'u' => $student->id]
        );
        $this->assertTrue(save_progress::execute($cm->id, $percent, $time)['success']);
    }

    /**
     * The learner's row and core's completion state.
     *
     * @param \stdClass $course
     * @param \stdClass $student
     * @param \stdClass $videotrack
     * @param \stdClass $cm
     * @return array [highestpercent, iscompleted, core completionstate]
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
     * Control: the two saves one after the other leave the activity complete.
     *
     * The tab at 90 % (the target) is served first, then the tab at 88 %: the order that lost
     * the completion when the two overlapped.
     */
    public function test_the_same_saves_one_after_the_other_keep_the_completion(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);

        $this->assertTrue(save_progress::execute($cm->id, 90, 90)['success']);
        $this->assertTrue(save_progress::execute($cm->id, 88, 88)['success']);

        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
    }

    /**
     * A save that read the row before another one completed it does not write that old row back.
     *
     * Tab A (88 %) reads 85 %; tab B (90 %) arrives meanwhile. Without a lock B completed the
     * activity and A then wrote 88 % and iscompleted 0 over it.
     */
    public function test_a_save_that_read_before_a_completion_does_not_undo_it(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);
        $this->use_pausing_db();

        $a = $this->save_request($cm->id, 88, 88);
        $b = $this->save_request($cm->id, 90, 90);
        $this->assertSame('write', $this->advance($a, ['write']));
        $bfirst = $this->advance($b, []);
        $this->advance($a, []);
        $this->advance($b, []);
        $this->restore_db();
        $this->assertTrue($a->getReturn()['success']);
        $this->retry_if_refused($b, $cm, $videotrack, $student, 90, 90);

        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
        $this->assertSame('lock', $bfirst, 'B must wait for the lock A holds between its read and its write.');
    }

    /**
     * A completion is recorded even when another save writes between the completing write and
     * core's read of the row.
     *
     * Without a lock, B wrote 90 % complete, A wrote 88 % and iscompleted 0 over it, and core's
     * custom completion then read 88 %: the completion was never recorded.
     */
    public function test_a_completion_is_recorded_when_another_save_overlaps(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);
        $this->use_pausing_db();

        $a = $this->save_request($cm->id, 88, 88);
        $b = $this->save_request($cm->id, 90, 90);
        $this->assertSame('write', $this->advance($a, ['write']));
        $this->advance($b, ['write']);
        $this->advance($b, ['read']);
        $this->advance($a, []);
        $this->advance($b, []);
        $this->restore_db();
        $this->retry_if_refused($b, $cm, $videotrack, $student, 90, 90);

        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
    }

    /**
     * Opening the activity again while the first save is on its way keeps what the save wrote.
     *
     * The view refreshes the start time of an untouched row; without a guard it wrote back the
     * whole untouched row it had read, over the save's 45 %.
     */
    public function test_a_view_during_the_first_save_keeps_the_progress(): void {
        global $DB;

        [$course, $student, $videotrack, $cm] = $this->setup_activity(0, 0);
        $created = (int)$DB->get_field('videotrack_progress', 'timecreated', ['videotrackid' => $videotrack->id]);
        $this->use_pausing_db();

        $view = new \Fiber(function () use ($videotrack, $course, $cm, $student) {
            return videotrack_handle_view_progress($videotrack, $course, $cm, (int)$student->id, false);
        });
        $save = $this->save_request($cm->id, 45, 45);
        $this->assertSame('write', $this->advance($view, ['write']));
        $this->assertSame('done', $this->advance($save, []));
        $this->assertSame('done', $this->advance($view, []));
        $this->restore_db();

        $this->assertTrue($save->getReturn()['success']);
        $this->assertSame([45, 0, COMPLETION_INCOMPLETE], $this->state($course, $student, $videotrack, $cm));
        // The view read an untouched row, but the row it would refresh is no longer untouched: its start stays.
        $this->assertSame(
            $created,
            (int)$DB->get_field('videotrack_progress', 'timecreated', ['videotrackid' => $videotrack->id])
        );
    }

    /**
     * Opening the activity for the first time while the player's first save creates the row adds no second row.
     *
     * Both create the learner's row when they find none; the table's unique index refuses the second insert.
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
        $this->assertSame('lock', $this->advance($view, ['write']), 'The view must wait for the save that is creating the row.');
        $this->assertSame('done', $this->advance($save, []));
        $this->assertSame('done', $this->advance($view, []));
        $this->restore_db();

        $this->assertTrue($save->getReturn()['success']);
        $this->assertSame(1, $DB->count_records('videotrack_progress', ['videotrackid' => $videotrack->id]));
    }

    /**
     * A save that cannot take the lock writes nothing and says so; the same save with the lock free
     * is stored.
     */
    public function test_a_save_without_the_lock_writes_nothing(): void {
        [$course, $student, $videotrack, $cm] = $this->setup_activity(85, 85);

        $lock = \mod_videotrack\local\progress_lock::acquire((int)$videotrack->id, (int)$student->id, 0);
        $this->assertNotFalse($lock);
        try {
            $refused = save_progress::execute($cm->id, 90, 90);
        } finally {
            $lock->release();
        }
        $this->assertFalse($refused['success']);
        $this->assertSame([85, 0, COMPLETION_INCOMPLETE], $this->state($course, $student, $videotrack, $cm));

        $this->assertTrue(save_progress::execute($cm->id, 90, 90)['success']);
        $this->assertSame([90, 1, COMPLETION_COMPLETE], $this->state($course, $student, $videotrack, $cm));
    }

    /**
     * The answer carries what the row holds, which the page takes as saved: on a refusal, and when
     * the server stored less than the page sent.
     */
    public function test_the_answer_reports_the_stored_progress(): void {
        [, , , $cm] = $this->setup_activity(85, 85);

        // The page claims 100 % at 86 s, which is worth 86 %: more than five points above, refused.
        $refused = save_progress::execute($cm->id, 100, 86);
        $this->assertFalse($refused['success']);
        $this->assertSame([85, 85, false], [$refused['percent'], $refused['time'], $refused['completed']]);

        // The page says 95 %, its position (90 s) is worth 90 %: the row keeps 90 %, complete.
        $stored = save_progress::execute($cm->id, 95, 90);
        $this->assertTrue($stored['success']);
        $this->assertSame([90, 90, true], [$stored['percent'], $stored['time'], $stored['completed']]);
    }
}
