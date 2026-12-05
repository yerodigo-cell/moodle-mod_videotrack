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
 * VideoTrack (mod_videotrack)
 *
 * @package     mod_videotrack
 * @copyright   2026 EduPlugins Studio
 * @license     http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/videotrack/backup/moodle2/backup_videotrack_stepslib.php');

/**
 * Task class for backup.
 *
 * @package    mod_videotrack
 * @copyright   2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_videotrack_activity_task extends backup_activity_task {
    /**
     * Define the settings for the activity.
     */
    protected function define_my_settings() {
        // No custom settings.
    }

    /**
     * Define the steps for the activity.
     */
    protected function define_my_steps() {
        $this->add_step(new backup_videotrack_activity_structure_step('videotrack_structure', 'videotrack.xml'));
    }

    /**
     * Encodes internal activity links to make them transportable across backups.
     *
     * @param string $content The content to encode.
     * @return string The encoded content links.
     */
    public static function encode_content_links($content) {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, '/');

        // Link to the VideoTrack activity index list.
        $search = "/(" . $base . "\/mod\/videotrack\/index.php\?id\=)([0-9]+)/";
        $content = preg_replace($search, '$@VIDEOTRACKINDEX*$2@$', $content);

        // Link to an individual VideoTrack view page.
        $search = "/(" . $base . "\/mod\/videotrack\/view.php\?id\=)([0-9]+)/";
        $content = preg_replace($search, '$@VIDEOTRACKVIEWBYID*$2@$', $content);

        return $content;
    }
}
