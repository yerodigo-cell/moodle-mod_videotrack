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
 * A lock factory for tests that run concurrent requests as Fibers of one process.
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\tests;

use core\lock\lock;

/**
 * Exclusive locks between Fibers of one process.
 *
 * The site's own factories cannot stand in: PostgreSQL advisory locks are re-entrant within one
 * connection, so a second Fiber would be granted a lock the first one holds. Here a request that
 * finds the lock held suspends with 'lock' and asks again when resumed; outside a Fiber it is
 * refused at once, which is how a test holds the lock while a request runs.
 */
class race_lock_factory implements \core\lock\lock_factory {
    /** @var array Keys of the locks held, as keys. */
    private static $held = [];

    /** @var string The lock type. */
    private $type;

    /**
     * Constructor.
     *
     * @param string $type The lock type.
     */
    public function __construct($type) {
        $this->type = $type;
    }

    /**
     * Whether a wait can time out.
     *
     * @return bool
     */
    public function supports_timeout() {
        return true;
    }

    /**
     * Whether a lock is released when its process ends.
     *
     * @return bool
     */
    public function supports_auto_release() {
        return true;
    }

    /**
     * Whether a holder may take the same lock again (asked by Moodle 4.0 and 4.1).
     *
     * @return bool
     */
    public function supports_recursion() {
        return false;
    }

    /**
     * Whether the factory can be used.
     *
     * @return bool
     */
    public function is_available() {
        return true;
    }

    /**
     * Take a lock, suspending the running Fiber while another holder keeps it.
     *
     * @param string $resource
     * @param int $timeout
     * @param int $maxlifetime
     * @return lock|false
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        $key = $this->type . '/' . $resource;
        while (isset(self::$held[$key])) {
            if (\Fiber::getCurrent() === null) {
                return false;
            }
            \Fiber::suspend('lock');
        }
        self::$held[$key] = true;
        return new lock($key, $this);
    }

    /**
     * Release a lock.
     *
     * @param lock $lock
     * @return bool
     */
    public function release_lock(lock $lock) {
        unset(self::$held[$lock->get_key()]);
        return true;
    }

    /**
     * Extend a lock (declared by Moodle 4.0 and 4.1).
     *
     * @param lock $lock
     * @param int $maxlifetime
     * @return bool
     */
    public function extend_lock(lock $lock, $maxlifetime = 86400) {
        return false;
    }

    /**
     * Forget every lock, between tests.
     */
    public static function reset(): void {
        self::$held = [];
    }
}
