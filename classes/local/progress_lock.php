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
 * Per-learner lock and primary-database read helper for concurrent progress and session writes.
 *
 * @package    mod_videotrack
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\local;

/**
 * Serialises concurrent writers of one learner's progress, playback session, or reaction state.
 */
final class progress_lock {
    /** @var int Maximum seconds a progress or token request waits for the lock. */
    public const SAVE_TIMEOUT = 5;

    /** @var int Maximum seconds a view bootstrap or lightweight quota write waits for the lock. */
    public const VIEW_TIMEOUT = 2;

    /**
     * Acquires the exclusive lock for one learner on one VideoTrack activity instance.
     *
     * @param int $videotrackid The activity instance ID.
     * @param int $userid The learner user ID.
     * @param int $timeout Maximum seconds to wait for the lock.
     * @return \core\lock\lock|false The acquired lock to release in a finally block, or false if not granted.
     */
    public static function acquire(int $videotrackid, int $userid, int $timeout = self::SAVE_TIMEOUT) {
        return self::acquire_key('progress_' . $videotrackid . '_' . $userid, $timeout);
    }

    /**
     * Acquires an exclusive lock under the mod_videotrack_progress lock type for a named resource key.
     *
     * @param string $resource Resource key scoped to the caller's validated user and activity.
     * @param int $timeout Maximum seconds to wait for the lock.
     * @return \core\lock\lock|false The acquired lock to release in a finally block, or false if not granted.
     */
    public static function acquire_key(string $resource, int $timeout = self::SAVE_TIMEOUT) {
        $factory = \core\lock\lock_config::get_lock_factory('mod_videotrack_progress');
        return $factory->get_lock($resource, $timeout);
    }

    /**
     * Marks a plugin table for primary-database reads when the Moodle site uses read replicas.
     *
     * @param string $table Unprefixed Moodle table name.
     * @return void
     */
    public static function mark_primary(string $table): void {
        global $DB;

        if (method_exists($DB, 'mark_tables_for_primary')) {
            $DB->mark_tables_for_primary($table);
        }
    }

    /**
     * Reads one learner's videotrack_progress record from the primary database.
     *
     * @param int $videotrackid The activity instance ID.
     * @param int $userid The learner user ID.
     * @return \stdClass|false The progress row, or false when none exists.
     */
    public static function read(int $videotrackid, int $userid) {
        global $DB;

        self::mark_primary('videotrack_progress');
        return $DB->get_record('videotrack_progress', [
            'videotrackid' => $videotrackid,
            'userid' => $userid,
        ]);
    }
}
