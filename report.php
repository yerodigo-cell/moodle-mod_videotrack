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

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/enrollib.php');

$id = required_param('id', PARAM_INT); // CM ID.

// 1. Get instance and course data.
$cm = get_coursemodule_from_id('videotrack', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$videotrack = $DB->get_record('videotrack', ['id' => $cm->instance], '*', MUST_EXIST);

// 2. Secure access control (Course teachers or admins only).
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/videotrack:viewreport', $context);

// 3. Configure the Moodle page with course tabs support.
$PAGE->set_url('/mod/videotrack/report.php', ['id' => $cm->id]);
$PAGE->set_title(get_string('report', 'mod_videotrack'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->requires->css(new moodle_url('/mod/videotrack/styles.css'));

// Keep the report tab active.
$PAGE->navbar->add(get_string('report', 'mod_videotrack'));

$rawaccent = videotrack_sanitize_accentcolor($videotrack->accentcolor ?? '');
$accentcolor = ($rawaccent !== '') ? $rawaccent : '#0ea5e9';
$courseurl = (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false);
$backlabel = get_string('backtocourse', 'mod_videotrack');

echo $OUTPUT->header();

echo html_writer::start_div('vt-report-card', ['style' => '--vt-accent: ' . $accentcolor . ';']);
echo '  <div class="vt-report-top">';
echo '    <div class="vt-report-title-wrap">';
echo '      <span class="vt-report-dot"></span>';
echo '      <h3 class="vt-report-heading">' . format_string($videotrack->name) . ' — ' .
    s(get_string('report', 'mod_videotrack')) . '</h3>';
echo '    </div>';
echo '    <a href="' . s($courseurl) . '" class="vt-report-back-btn" title="' . s($backlabel) .
    '" aria-label="' . s($backlabel) . '">';
echo '      <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4" ' .
    'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">';
echo '        <line x1="19" y1="12" x2="5" y2="12"></line>';
echo '        <polyline points="12 19 5 12 12 5"></polyline>';
echo '      </svg>';
echo '    </a>';
echo '  </div>';

if (groups_get_activity_groupmode($cm) != NOGROUPS) {
    echo '<div class="vt-report-groups">';
    groups_print_activity_menu($cm, $PAGE->url);
    echo '</div>';
}

// Fetch all progress records for this activity at once to prevent DB queries inside the loop.
$allprogress = $DB->get_records(
    'videotrack_progress',
    ['videotrackid' => $videotrack->id],
    '',
    'userid, id, highestpercent, iscompleted, timemodified'
);

// 4. Find active enrolled users in the course respecting separate-groups mode.
$users = videotrack_get_report_users($context, $cm, $allprogress);

$targetpercent = (int)$videotrack->targetpercent;

if (empty($users)) {
    echo '<div class="vt-report-empty">';
    echo $OUTPUT->notification(get_string('noresponses', 'mod_videotrack'), 'info');
    echo '</div>';
} else {
    $table = new html_table();
    $table->head = [
        get_string('student', 'mod_videotrack'),
        get_string('highestpercent', 'mod_videotrack'),
        get_string('completed', 'mod_videotrack'),
        get_string('lastaccess', 'mod_videotrack'),
    ];
    $table->attributes['class'] = 'generaltable mod_videotrack_report';

    foreach ($users as $user) {
        $progress = $allprogress[$user->id] ?? null;

        $fullname = trim(($user->firstname ?? '') . ' ' . ($user->lastname ?? ''));
        try {
            $defaultname = fullname($user);
            if (is_string($defaultname) && trim($defaultname) !== '') {
                $fullname = $defaultname;
            }
        } catch (Throwable $e) {
            // Keep safe firstname and lastname fallback if theme overrides fullname improperly.
            $fullname = trim(($user->firstname ?? '') . ' ' . ($user->lastname ?? ''));
        }

        $initials = core_text::strtoupper(
            core_text::substr(trim((string)($user->firstname ?? '')), 0, 1) .
            core_text::substr(trim((string)($user->lastname ?? '')), 0, 1)
        );
        if ($initials === '') {
            $initials = get_string('defaultuserinitial', 'mod_videotrack');
        }
        $fallbackavatar = '<span class="userinitials size-38">' . s($initials) . '</span>';

        $userpicture = $fallbackavatar;
        try {
            $pic = $OUTPUT->user_picture($user, ['size' => 38, 'link' => false]);
            if (is_string($pic) && trim($pic) !== '') {
                $userpicture = $pic;
            }
        } catch (Throwable $e) {
            $userpicture = $fallbackavatar;
        }

        // Student cell with avatar and name.
        $studentcell = html_writer::div(
            $userpicture . html_writer::span(s($fullname)),
            'vt-report-student'
        );

        $percent = $progress ? max(0, min(100, (int)$progress->highestpercent)) : 0;
        $isdone = false;
        if ($progress) {
            $isdone = !empty($progress->iscompleted)
                || ($targetpercent > 0 && $percent >= $targetpercent)
                || ($targetpercent <= 0 && $percent > 0);
        }

        // Modern smooth pill progress bar + percentage badge.
        $progressbar = '<div class="vt-report-progress-cell">' .
            '<div class="vt-report-track" role="progressbar" aria-valuenow="' . $percent . '" ' .
            'aria-valuemin="0" aria-valuemax="100">' .
            '<div class="vt-report-fill" style="width: ' . $percent . '%;"></div>' .
            '</div>' .
            '<span class="vt-report-pct-badge">' . $percent . '%</span>' .
            '</div>';

        // Modern status pill badge.
        if ($isdone) {
            $completedcell = '<span class="vt-report-status-pill vt-report-status-done">' .
                '<i class="fa fa-check-circle" aria-hidden="true"></i> ' .
                s(get_string('yes', 'moodle')) .
                '</span>';
        } else {
            $completedcell = '<span class="vt-report-status-pill vt-report-status-pending">' .
                '<i class="fa fa-clock-o" aria-hidden="true"></i> ' .
                s(get_string('no', 'moodle')) .
                '</span>';
        }

        // Formatted last access date.
        $lastaccesscell = '<span class="vt-report-date">—</span>';
        if ($progress && !empty($progress->timemodified) && $percent > 0) {
            $formatteddate = userdate($progress->timemodified, get_string('strftimedatetime', 'langconfig'));
            $lastaccesscell = '<span class="vt-report-date">' . s($formatteddate) . '</span>';
        }

        $table->data[] = [
            $studentcell,
            $progressbar,
            $completedcell,
            $lastaccesscell,
        ];
    }

    echo '<div class="vt-report-table-wrap">';
    echo html_writer::table($table);
    echo '</div>';
}

echo html_writer::end_div();

echo $OUTPUT->footer();
