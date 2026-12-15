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
 * Pause points that let a test interleave two requests at each access to videotrack_progress.
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\tests;

/**
 * Mixed into a subclass of the site's database driver: suspends the running Fiber just before
 * every read or write of videotrack_progress, so a test decides which request goes next.
 *
 * Outside a Fiber nothing is suspended, so the fixture code of a test runs as usual.
 */
trait race_pause_points {
    /**
     * Suspend before the read, then read.
     *
     * @param string $table
     * @param array $conditions
     * @param string $fields
     * @param int $strictness
     * @return mixed
     */
    public function get_record($table, array $conditions, $fields = '*', $strictness = IGNORE_MISSING) {
        self::race_pause($table, 'read');
        return parent::get_record($table, $conditions, $fields, $strictness);
    }

    /**
     * Suspend before the write, then write.
     *
     * @param string $table
     * @param mixed $dataobject
     * @param bool $bulk
     * @return mixed
     */
    public function update_record($table, $dataobject, $bulk = false) {
        self::race_pause($table, 'write');
        return parent::update_record($table, $dataobject, $bulk);
    }

    /**
     * Suspend before the insert, then insert.
     *
     * @param string $table
     * @param mixed $dataobject
     * @param bool $returnid
     * @param bool $bulk
     * @return mixed
     */
    public function insert_record($table, $dataobject, $returnid = true, $bulk = false) {
        self::race_pause($table, 'write');
        return parent::insert_record($table, $dataobject, $returnid, $bulk);
    }

    /**
     * Suspend before a raw statement on videotrack_progress, then run it.
     *
     * @param string $sql
     * @param array|null $params
     * @return mixed
     */
    public function execute($sql, ?array $params = null) {
        self::race_pause(strpos($sql, '{videotrack_progress}') !== false ? 'videotrack_progress' : '', 'write');
        return parent::execute($sql, $params);
    }

    /**
     * Suspend the current Fiber, if any, before an access to videotrack_progress.
     *
     * @param string $table
     * @param string $what
     * @return void
     */
    private static function race_pause(string $table, string $what): void {
        if ($table === 'videotrack_progress' && \Fiber::getCurrent() !== null) {
            \Fiber::suspend($what);
        }
    }

    /**
     * The connection belongs to the driver this copy was made from: never dispose of it here.
     */
    public function __destruct() {
    }
}
