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
 * Web service function for saving a reaction.
 *
 * @package    mod_videotrack
 * @copyright  2026 EduPlugins Studio
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_videotrack\external;

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use invalid_parameter_exception;
use mod_videotrack\local\progress_lock;
use stdClass;

defined('MOODLE_INTERNAL') || die();

if (!class_exists(external_api::class)) {
    global $CFG;
    require_once($CFG->libdir . '/externallib.php');
    class_alias('external_api', external_api::class);
    class_alias('external_function_parameters', external_function_parameters::class);
    class_alias('external_single_structure', external_single_structure::class);
    class_alias('external_value', external_value::class);
}

/**
 * Save reaction external API.
 */
class save_reaction extends external_api {
    /**
     * Strict allowlist of supported reaction codes.
     */
    public const ALLOWED_REACTIONS = [
        'like',
        'heart',
        'laugh',
        'wow',
        'clap',
        'ok',
        'raisedhands',
        'thinking',
        'rocket',
    ];

    /**
     * Maximum number of stored reactions per user per video instance to prevent table flooding.
     */
    public const MAX_USER_REACTIONS_PER_VIDEO = 100;

    /**
     * Returns description of method parameters
     *
     * @return external_function_parameters
     */
    public static function execute_parameters() {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'The course module ID.'),
            'reaction' => new external_value(PARAM_ALPHA, 'The reaction code (e.g. heart, like).'),
            'timeoffset' => new external_value(PARAM_INT, 'The time offset in seconds where the reaction occurred.'),
        ]);
    }

    /**
     * Executes the save reaction action.
     *
     * @param int $cmid
     * @param string $reaction
     * @param int $timeoffset
     * @return array
     */
    public static function execute($cmid, $reaction, $timeoffset) {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'reaction' => $reaction,
            'timeoffset' => $timeoffset,
        ]);

        $cmid = $params['cmid'];
        $reaction = $params['reaction'];
        $timeoffset = $params['timeoffset'];

        if (!in_array($reaction, self::ALLOWED_REACTIONS, true)) {
            throw new invalid_parameter_exception('Invalid reaction code.');
        }
        if ($timeoffset < 0) {
            throw new invalid_parameter_exception('Reaction time offset out of range.');
        }

        $cm = get_coursemodule_from_id('videotrack', $cmid, 0, false, MUST_EXIST);
        $videotrack = $DB->get_record('videotrack', ['id' => $cm->instance], 'id', MUST_EXIST);

        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/videotrack:view', $context);

        $videotrackid = (int)$videotrack->id;
        $userid = (int)$USER->id;
        $lock = progress_lock::acquire_key('reaction_' . $videotrackid . '_' . $userid, progress_lock::VIEW_TIMEOUT);
        if (!$lock) {
            return [
                'success' => false,
                'reactionid' => 0,
            ];
        }

        try {
            progress_lock::mark_primary('videotrack_reactions');
            $usercount = $DB->count_records('videotrack_reactions', [
                'videotrackid' => $videotrackid,
                'userid' => $userid,
            ]);
            if ($usercount >= self::MAX_USER_REACTIONS_PER_VIDEO) {
                return [
                    'success' => false,
                    'reactionid' => 0,
                ];
            }

            // Save the reaction.
            $record = new stdClass();
            $record->videotrackid = $videotrackid;
            $record->userid = $userid;
            $record->reaction = $reaction;
            $record->timeoffset = $timeoffset;
            $record->timecreated = time();

            $record->id = $DB->insert_record('videotrack_reactions', $record);
        } finally {
            $lock->release();
        }

        return [
            'success' => true,
            'reactionid' => $record->id,
        ];
    }

    /**
     * Returns description of method result value
     *
     * @return external_single_structure
     */
    public static function execute_returns() {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'True if successful.'),
            'reactionid' => new external_value(PARAM_INT, 'ID of the saved reaction.'),
        ]);
    }
}
