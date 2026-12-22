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
 * Fiber-aware lock factory for deterministic single-process concurrency tests.
 *
 * @package    mod_videotrack
 * @category   test
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\tests;

use core\lock\lock;

/**
 * Exclusive lock factory between Fibers running inside one PHPUnit process.
 */
class race_lock_factory implements \core\lock\lock_factory {
    /** @var array Map of currently held lock keys. */
    private static $held = [];

    /** @var string Lock type prefix. */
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
     * Returns whether lock acquisition supports a timeout.
     *
     * @return bool
     */
    public function supports_timeout() {
        return true;
    }

    /**
     * Returns whether locks auto-release on process termination.
     *
     * @return bool
     */
    public function supports_auto_release() {
        return true;
    }

    /**
     * Returns whether a lock holder may acquire the same lock recursively.
     *
     * @return bool
     */
    public function supports_recursion() {
        return false;
    }

    /**
     * Returns whether this lock factory is available.
     *
     * @return bool
     */
    public function is_available() {
        return true;
    }

    /**
     * Acquires a lock, suspending the active Fiber while another holder owns the key.
     *
     * @param string $resource Lock resource identifier.
     * @param int $timeout Maximum wait time in seconds.
     * @param int $maxlifetime Maximum lock lifetime in seconds.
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
     * Releases an acquired lock.
     *
     * @param lock $lock Lock instance to release.
     * @return bool
     */
    public function release_lock(lock $lock) {
        unset(self::$held[$lock->get_key()]);
        return true;
    }

    /**
     * Extends a held lock lifetime (legacy Moodle interface method).
     *
     * @param lock $lock Lock instance.
     * @param int $maxlifetime New lifetime in seconds.
     * @return bool
     */
    public function extend_lock(lock $lock, $maxlifetime = 86400) {
        return false;
    }

    /**
     * Clears all held lock keys between tests.
     *
     * @return void
     */
    public static function reset(): void {
        self::$held = [];
    }
}
