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
require_once($CFG->libdir . '/completionlib.php');

$id = required_param('id', PARAM_INT);
$inpopup = optional_param('inpopup', 0, PARAM_BOOL);
$embed = optional_param('embed', 0, PARAM_BOOL);
$isembed = ($inpopup || $embed);

$cm = get_coursemodule_from_id('videotrack', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$videotrack = $DB->get_record('videotrack', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/videotrack:view', $context);

$PAGE->set_cm($cm, $course, $videotrack);
$PAGE->set_url('/mod/videotrack/view.php', [
    'id' => $cm->id,
    'embed' => (int)$embed,
    'inpopup' => (int)$inpopup,
]);
$PAGE->set_title(format_string($videotrack->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);
$PAGE->requires->css(new moodle_url('/mod/videotrack/styles.css'));

if ($isembed) {
    $PAGE->set_pagelayout('embedded');
    if (isset($PAGE->activityheader)) {
        $PAGE->activityheader->disable();
    }
}

// Trigger Moodle course_module_viewed event for reports and external plugins (e.g. Level Up XP).
$event = \mod_videotrack\event\course_module_viewed::create([
    'objectid' => $videotrack->id,
    'context' => $context,
    'courseid' => $course->id,
    'other' => [
        'instanceid' => $videotrack->id,
        'cmid' => $cm->id,
    ],
]);
$event->add_record_snapshot('course_modules', $cm);
$event->add_record_snapshot('videotrack', $videotrack);
$event->trigger();

$videourl = videotrack_ensure_fresh_heygen_url($videotrack);
$isgdrive = videotrack_is_gdrive_url($videourl);
$ytid = (!$isgdrive && $videourl !== '') ? videotrack_extract_youtube_id($videourl) : '';
$isyoutube = ($ytid !== '');

$fs = get_file_storage();

$videomimetype = '';
$islocalvideo = false;
if ($videourl === '') {
    $files = $fs->get_area_files($context->id, 'mod_videotrack', 'video', 0, 'sortorder', false);
    foreach ($files as $f) {
        if (!$f->is_directory() && strpos($f->get_mimetype(), 'video/') === 0) {
            $videomimetype = $f->get_mimetype();
            $videourl = moodle_url::make_pluginfile_url(
                $f->get_contextid(),
                $f->get_component(),
                $f->get_filearea(),
                $f->get_itemid(),
                $f->get_filepath(),
                $f->get_filename()
            )->out();
            $isyoutube = false;
            $islocalvideo = true;
            break;
        }
    }
} else if (!$isyoutube && !$isgdrive) {
    $urlpath = strtolower((string)parse_url($videourl, PHP_URL_PATH));
    if (substr($urlpath, -4) === '.mp4') {
        $videomimetype = 'video/mp4';
    }
}

$hasexternalurl = (!$islocalvideo && $videourl !== '');
$externalprovider = $hasexternalurl
    ? videotrack_resolve_external_provider_label($videourl, $isyoutube, $isgdrive)
    : '';
$providerkey = $hasexternalurl
    ? videotrack_resolve_external_provider_key($videourl, $isyoutube, $isgdrive)
    : '';
$noticeenabled = !isset($videotrack->externalnotice) || !empty($videotrack->externalnotice);
$hasstudentconsent = ($providerkey !== '')
    && videotrack_has_external_media_consent((int)$USER->id, $providerkey);
$isexternalmedia = ($hasexternalurl && $noticeenabled && !$hasstudentconsent);

$captionsurl = '';
$captionfiles = $fs->get_area_files($context->id, 'mod_videotrack', 'captions', 0, 'sortorder', false);
foreach ($captionfiles as $cf) {
    if (!$cf->is_directory()) {
        $captionsurl = moodle_url::make_pluginfile_url(
            $cf->get_contextid(),
            $cf->get_component(),
            $cf->get_filearea(),
            $cf->get_itemid(),
            $cf->get_filepath(),
            $cf->get_filename()
        )->out();
        break;
    }
}

$transcriptiontext = '';
$transcriptionfiles = $fs->get_area_files($context->id, 'mod_videotrack', 'transcription', 0, 'sortorder', false);
foreach ($transcriptionfiles as $tf) {
    if (!$tf->is_directory()) {
        $transcriptiontext = videotrack_prepare_transcription_text($tf->get_content());
        break;
    }
}

$manualtime = (int)($videotrack->manualtime ?? 0);
$authoritativeduration = videotrack_resolve_authoritative_duration($videotrack, $context->id);
$effectiveduration = ($authoritativeduration > 0) ? $authoritativeduration : $manualtime;
$segmentlength = \mod_videotrack\external\save_progress::get_segment_length($effectiveduration);
$ismanualtrack = !empty($videotrack->isgdrive) && $manualtime > 0;
$focusmode = !empty($videotrack->focusmode);

$progress = videotrack_handle_view_progress($videotrack, $course, $cm, (int)$USER->id, $isgdrive);
$sessionkey = (!$isgdrive || $ismanualtrack)
    ? videotrack_create_playback_session($videotrack, $context, (int)$USER->id, $progress)
    : '';

$currentpercent = $progress ? (int)$progress->highestpercent : 0;
$highesttime = ($progress && isset($progress->highesttime)) ? (int)$progress->highesttime : 0;
$iscompleted = $progress ? (bool)$progress->iscompleted : false;

$rawaccent = videotrack_sanitize_accentcolor($videotrack->accentcolor ?? '');
$hascustomaccent = ($rawaccent !== '' && $rawaccent !== '#0ea5e9');
$accentcolor = $hascustomaccent ? videotrack_normalize_colorpicker_hex($rawaccent) : '#0ea5e9';
$accentr = hexdec(substr($accentcolor, 1, 2));
$accentg = hexdec(substr($accentcolor, 3, 2));
$accentb = hexdec(substr($accentcolor, 5, 2));
$accentyiq = (($accentr * 299) + ($accentg * 587) + ($accentb * 114)) / 1000;
$accentcontrast = ($accentyiq >= 165) ? '#0f172a' : '#ffffff';
$accentsoft = sprintf('rgba(%d, %d, %d, 0.55)', $accentr, $accentg, $accentb);

$isfree = ((int)$videotrack->targetpercent <= 0);
$targetpctint = max(0, min(100, (int)$videotrack->targetpercent));
$showtargetmarker = (!$isfree && !$iscompleted && $targetpctint > 0 && $targetpctint < 100);
$markerpx = round(6 - (0.12 * $targetpctint), 2);
$targetmarkerleft = ($markerpx >= 0)
    ? ('calc(' . $targetpctint . '% + ' . $markerpx . 'px)')
    : ('calc(' . $targetpctint . '% - ' . abs($markerpx) . 'px)');

$formattedtime = ($highesttime >= 3600)
    ? sprintf("%02d:%02d:%02d", intdiv($highesttime, 3600), intdiv($highesttime % 3600, 60), $highesttime % 60)
    : sprintf("%02d:%02d", intdiv($highesttime, 60), $highesttime % 60);

// Capability checks: editing teachers see Settings; roles with viewreport see Progress Report.
$canmanage = has_capability('moodle/course:manageactivities', $context);
$canviewreport = has_capability('mod/videotrack:viewreport', $context);
$hasactions = ($canmanage || $canviewreport);
$settingsurl = $canmanage ? (new moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]))->out(false) : '';
$reporturl = $canviewreport ? (new moodle_url('/mod/videotrack/report.php', ['id' => $cm->id]))->out(false) : '';

// Hide the "Back to course" button when rendered embedded or inside the course modal popup.
$courseurl = $isembed ? '' : (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false);

$templatecontext = [
    'cmid' => $cm->id,
    'activityname' => format_string($videotrack->name),
    'isembed' => (bool)$isembed,
    'inpopup' => (bool)$inpopup,
    'courseurl' => $courseurl,
    'canmanage' => $canmanage,
    'hasactions' => $hasactions,
    'settingsurl' => $settingsurl,
    'reporturl' => $reporturl,
    'settingslabel' => get_string('settings'),
    'reportlabel' => get_string('report', 'mod_videotrack'),
    'backtocoursetext' => get_string('backtocourse', 'mod_videotrack'),
    'videourl' => $videourl,
    'videomimetype' => $videomimetype,
    'captionsurl' => $captionsurl,
    'captionslang' => substr(current_language(), 0, 2) ?: 'en',
    'hascaptions' => !empty($captionsurl),
    'hastranscription' => ($transcriptiontext !== ''),
    'transcriptiontext' => $transcriptiontext,
    'transcriptiontitle' => get_string('transcription', 'mod_videotrack'),
    'isyoutube' => $isyoutube,
    'isgdrive' => $isgdrive,
    'isexternalmedia' => $isexternalmedia,
    'externalprovider' => $externalprovider,
    'externalmediatitle' => get_string('externalmedia_title', 'mod_videotrack'),
    'externalmedianotice' => $isexternalmedia
        ? get_string('externalmedia_notice', 'mod_videotrack', $externalprovider)
        : '',
    'externalmediaremember' => $isexternalmedia
        ? get_string('externalmedia_remember', 'mod_videotrack', $externalprovider)
        : '',
    'externalmedialoadbtn' => get_string('externalmedia_loadbtn', 'mod_videotrack'),
    'focusmode' => $focusmode,
    'focusmodebadge' => get_string('focusmode_badge', 'mod_videotrack'),
    'focusmodepaused' => get_string('focusmode_paused', 'mod_videotrack'),
    'accentcolor' => $accentcolor,
    'accentsoft' => $accentsoft,
    'accentcontrast' => $accentcontrast,
    'hascustomaccent' => $hascustomaccent,
    'showprogressbar' => (!$isgdrive || $ismanualtrack),
    'showtargetmarker' => $showtargetmarker,
    'targetmarkerleft' => $targetmarkerleft,
    'ytid' => $ytid,
    'targetpercent' => $videotrack->targetpercent,
    'currentpercent' => $currentpercent,
    'highesttime' => $highesttime,
    'iscompleted' => $iscompleted,
    'isfree' => $isfree,
    'showresumebutton' => ($currentpercent > 0 && $currentpercent < 100),
    'progresstitle' => get_string('progresstitle', 'mod_videotrack'),
    'progressfree' => $isfree,
    'progresshint' => $isfree
        ? get_string('progressfree', 'mod_videotrack')
        : get_string('progresshint', 'mod_videotrack', $videotrack->targetpercent),
    'successmsg' => get_string('successmsg', 'mod_videotrack'),
    'resumebtntext' => get_string('resumebutton', 'mod_videotrack'),
    'resumetime' => $formattedtime,
    'manualresumetitle' => get_string('manualresumetitle', 'mod_videotrack'),
    'manualresumehint' => get_string('manualresumehint', 'mod_videotrack'),
    'gdrivenotrack' => get_string('gdrivenotrack', 'mod_videotrack'),
];

if (!$isgdrive || $ismanualtrack || $focusmode) {
    $PAGE->requires->js_call_amd('mod_videotrack/tracker', 'init', [
        $cm->id,
        (int)$videotrack->targetpercent,
        $isyoutube,
        $ytid,
        $currentpercent,
        $highesttime,
        $ismanualtrack,
        $effectiveduration,
        $focusmode,
        $sessionkey,
        $segmentlength,
        $isexternalmedia,
    ]);
}

echo $OUTPUT->header();

echo $OUTPUT->render_from_template('mod_videotrack/player', $templatecontext);

echo $OUTPUT->footer();
