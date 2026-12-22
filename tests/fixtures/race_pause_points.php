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
 * Database driver pause-point trait for interleaving concurrent requests in PHPUnit Fibers.
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\tests;

/**
 * Suspends the running Fiber right before every read or write on the watched plugin table.
 */
trait race_pause_points {
    /** @var string Unprefixed Moodle table name watched for Fiber suspension. */
    public static string $watchedtable = 'videotrack_progress';

    /**
     * Suspends before reading a single record from the watched table.
     *
     * @param string $table Unprefixed table name.
     * @param array $conditions Field-value conditions.
     * @param string $fields Columns to select.
     * @param int $strictness Missing-record strictness flag.
     * @return mixed
     */
    public function get_record($table, array $conditions, $fields = '*', $strictness = IGNORE_MISSING) {
        self::race_pause($table, 'read');
        return parent::get_record($table, $conditions, $fields, $strictness);
    }

    /**
     * Suspends before counting records on the watched table.
     *
     * @param string $table Unprefixed table name.
     * @param array|null $conditions Field-value conditions.
     * @return int
     */
    public function count_records($table, ?array $conditions = null) {
        self::race_pause($table, 'read');
        return parent::count_records($table, $conditions);
    }

    /**
     * Suspends before updating a record on the watched table.
     *
     * @param string $table Unprefixed table name.
     * @param mixed $dataobject Record fields to update.
     * @param bool $bulk Bulk update flag.
     * @return bool
     */
    public function update_record($table, $dataobject, $bulk = false) {
        self::race_pause($table, 'write');
        return parent::update_record($table, $dataobject, $bulk);
    }

    /**
     * Suspends before inserting a record into the watched table.
     *
     * @param string $table Unprefixed table name.
     * @param mixed $dataobject Record fields to insert.
     * @param bool $returnid Whether to return the inserted ID.
     * @param bool $bulk Bulk insert flag.
     * @return mixed
     */
    public function insert_record($table, $dataobject, $returnid = true, $bulk = false) {
        self::race_pause($table, 'write');
        return parent::insert_record($table, $dataobject, $returnid, $bulk);
    }

    /**
     * Suspends before executing a raw SQL mutation against the watched table.
     *
     * @param string $sql SQL statement.
     * @param array|null $params Bound SQL parameters.
     * @return bool
     */
    public function execute($sql, ?array $params = null) {
        $matched = strpos($sql, '{' . self::$watchedtable . '}') !== false ? self::$watchedtable : '';
        self::race_pause($matched, 'write');
        return parent::execute($sql, $params);
    }

    /**
     * Suspends the active Fiber when accessing the currently watched table.
     *
     * @param string $table Accessed table name.
     * @param string $what Access phase label.
     * @return void
     */
    private static function race_pause(string $table, string $what): void {
        if ($table === self::$watchedtable && \Fiber::getCurrent() !== null) {
            \Fiber::suspend($what);
        }
    }

    /**
     * Prevents the cloned wrapper driver from closing the underlying test database connection.
     */
    public function __destruct() {
    }
}
