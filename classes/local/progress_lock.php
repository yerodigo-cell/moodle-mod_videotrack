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
 * The lock and the read that every writer of a learner's progress row shares.
 *
 * @package    mod_videotrack
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\local;

/**
 * Serialises the writers of one learner's videotrack_progress row.
 *
 * A save reads the row, decides from it and writes it. Two requests of the same learner (two tabs,
 * two devices, or a request the browser abandoned while the server still ran it) could both read
 * the row before either wrote, and the later write put back what the earlier one had replaced: a
 * completion turned back to 0 or never recorded. Every writer that decides from the row holds this
 * lock between its read and its write, and reads the row with {@see self::read()}.
 */
final class progress_lock {
    /** @var int Seconds a save waits for the lock before it answers that nothing was saved. */
    public const SAVE_TIMEOUT = 5;

    /** @var int Seconds the activity page waits to create the learner's first row. */
    public const VIEW_TIMEOUT = 2;

    /**
     * Take the lock of one learner's row.
     *
     * @param int $videotrackid The activity instance id.
     * @param int $userid The learner.
     * @param int $timeout Seconds to wait.
     * @return \core\lock\lock|false The lock, to release in a finally block, or false when it was not granted.
     */
    public static function acquire(int $videotrackid, int $userid, int $timeout) {
        $factory = \core\lock\lock_config::get_lock_factory('mod_videotrack_progress');
        return $factory->get_lock('progress_' . $videotrackid . '_' . $userid, $timeout);
    }

    /**
     * Read the learner's row from the primary database.
     *
     * Under the lock the row must be the one the previous holder committed: on a site with a read
     * replica a plain read can return a copy from before that commit.
     *
     * @param int $videotrackid The activity instance id.
     * @param int $userid The learner.
     * @return \stdClass|false The row, or false when the learner has none.
     */
    public static function read(int $videotrackid, int $userid) {
        global $DB;

        if (method_exists($DB, 'mark_tables_for_primary')) {
            $DB->mark_tables_for_primary('videotrack_progress');
        }
        return $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrackid,
            'userid' => $userid,
        ]);
    }
}
