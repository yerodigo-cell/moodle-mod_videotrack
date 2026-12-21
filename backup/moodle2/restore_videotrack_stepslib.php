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

/**
 * Structure step to restore one videotrack activity.
 *
 * @package    mod_videotrack
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_videotrack_activity_structure_step extends restore_activity_structure_step {
    /**
     * Define the structure.
     *
     * @return array
     */
    protected function define_structure() {
        $paths = [];
        $userinfo = $this->get_setting_value('userinfo');

        $paths[] = new restore_path_element('videotrack', '/activity/videotrack');
        if ($userinfo) {
            $paths[] = new restore_path_element('videotrack_progress', '/activity/videotrack/progresses/progress');
            $paths[] = new restore_path_element('videotrack_reaction', '/activity/videotrack/reactions/reaction');
        }

        return $this->prepare_activity_structure($paths);
    }

    /**
     * Process the videotrack data.
     *
     * @param array $data The data to process.
     */
    protected function process_videotrack($data) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/videotrack/lib.php');

        $data = (object)$data;

        $data->course = $this->get_courseid();
        $data->videourl = videotrack_sanitize_video_url($data->videourl ?? '');
        $data->targetpercent = isset($data->targetpercent) ? max(0, min(100, (int)$data->targetpercent)) : 80;
        $data->isgdrive = !empty($data->isgdrive) ? 1 : 0;
        $data->manualtime = isset($data->manualtime) ? max(0, (int)$data->manualtime) : 0;
        $data->focusmode = !empty($data->focusmode) ? 1 : 0;
        $data->accentcolor = videotrack_sanitize_accentcolor($data->accentcolor ?? '');
        $data->displaymode = isset($data->displaymode) ? max(0, min(2, (int)$data->displaymode)) : 0;
        $data->externalnotice = isset($data->externalnotice) ? (!empty($data->externalnotice) ? 1 : 0) : 1;
        $data->timecreated = $this->apply_date_offset($data->timecreated);
        $data->timemodified = $this->apply_date_offset($data->timemodified);

        // Insert videotrack record.
        $newitemid = $DB->insert_record('videotrack', $data);

        // Map old ID to new ID.
        $this->apply_activity_instance($newitemid);
    }

    /**
     * Process a restored learner progress record when userinfo is enabled.
     *
     * @param array $data Restored progress element data.
     */
    protected function process_videotrack_progress($data) {
        global $DB;

        $data = (object)$data;
        $userid = $this->get_mappingid('user', $data->userid ?? 0);
        $videotrackid = $this->get_new_parentid('videotrack');
        if (empty($userid) || empty($videotrackid)) {
            return;
        }

        if ($DB->record_exists('videotrack_progress', ['videotrackid' => $videotrackid, 'userid' => $userid])) {
            return;
        }

        $record = (object)[
            'videotrackid' => $videotrackid,
            'userid' => $userid,
            'highestpercent' => isset($data->highestpercent) ? max(0, min(100, (int)$data->highestpercent)) : 0,
            'highesttime' => isset($data->highesttime) ? max(0, (int)$data->highesttime) : 0,
            'iscompleted' => !empty($data->iscompleted) ? 1 : 0,
            'timecreated' => $this->apply_date_offset($data->timecreated ?? time()),
            'timemodified' => $this->apply_date_offset($data->timemodified ?? time()),
        ];

        $DB->insert_record('videotrack_progress', $record);
    }

    /**
     * Process a restored video reaction record when userinfo is enabled.
     *
     * @param array $data Restored reaction element data.
     */
    protected function process_videotrack_reaction($data) {
        global $DB;

        $data = (object)$data;
        $userid = $this->get_mappingid('user', $data->userid ?? 0);
        $videotrackid = $this->get_new_parentid('videotrack');
        if (empty($userid) || empty($videotrackid)) {
            return;
        }

        $reaction = trim((string)($data->reaction ?? ''));
        if (!in_array($reaction, \mod_videotrack\external\save_reaction::ALLOWED_REACTIONS, true)) {
            return;
        }

        $record = (object)[
            'videotrackid' => $videotrackid,
            'userid' => $userid,
            'reaction' => $reaction,
            'timeoffset' => isset($data->timeoffset) ? max(0, (int)$data->timeoffset) : 0,
            'timecreated' => $this->apply_date_offset($data->timecreated ?? time()),
        ];

        $DB->insert_record('videotrack_reactions', $record);
    }

    /**
     * After execute process.
     */
    protected function after_execute() {
        // Restore files associated with 'intro', 'video', 'captions', 'transcription', and 'thumbnail' fileareas.
        $this->add_related_files('mod_videotrack', 'intro', null);
        $this->add_related_files('mod_videotrack', 'video', null);
        $this->add_related_files('mod_videotrack', 'captions', null);
        $this->add_related_files('mod_videotrack', 'transcription', null);
        $this->add_related_files('mod_videotrack', 'thumbnail', null);
    }
}
