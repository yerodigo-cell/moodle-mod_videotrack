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

$string['accentcolor'] = 'Accent colour';
$string['accentcolor_help'] = 'Select a colour to customize the progress bar and player highlights (the default sky-blue colour is #0ea5e9).';
$string['backtocourse'] = 'Back to course';
$string['captionsfile'] = 'Captions (VTT or SRT file)';
$string['captionsfile_help'] = 'Upload a WebVTT (.vtt) or SubRip (.srt) file to display subtitles or captions on the video player.';
$string['close'] = 'Close';
$string['completed'] = 'Completed';
$string['completiondetail:targetpercent'] = 'Watch at least {$a}% of the video';
$string['completionwatch'] = 'Student must watch at least';
$string['ctrl_fullscreen'] = 'Fullscreen';
$string['ctrl_mute'] = 'Mute / Unmute';
$string['ctrl_playpause'] = 'Play / Pause';
$string['ctrl_subtitles'] = 'Subtitles / CC';
$string['defaultuserinitial'] = 'U';
$string['displayandplayback'] = 'Display and playback';
$string['displaymode'] = 'Course page display';
$string['displaymode_help'] = 'Choose how the video activity is presented on the course page: as a standard activity link, as a summary card that opens the player in a popup modal, or with the video player embedded directly on the course page.';
$string['displaymode_inline'] = 'Player embedded directly on course page';
$string['displaymode_page'] = 'Standard activity page';
$string['displaymode_popup'] = 'Card on course page (opens player in popup)';
$string['duration_detected'] = 'Duration detected automatically: {$a}';
$string['duration_detecting'] = 'Detecting video duration...';
$string['duration_manual_hint'] = 'Automatic duration detection is not available for this source. Please enter the total duration (HH:MM:SS).';
$string['error_durationrequired'] = 'Please enter a total video duration greater than 00:00:00 when a required watch percentage is enabled.';
$string['error_gdrivemanualrequired'] = 'For Google Drive videos with a required watch percentage, you must enable manual time tracking and set the video duration, or disable the watch percentage condition.';
$string['error_gdrivemanualtime'] = 'Please enter a total video duration greater than 00:00:00 when manual time tracking is enabled.';
$string['error_invalidcolor'] = 'Please enter a valid hex colour code (e.g. #0f6cbf).';
$string['error_invalidpercent'] = 'Please enter a valid percentage between 1 and 100.';
$string['error_nouploadorurl'] = 'You must either provide a Video URL or upload a Video File.';
$string['eventcoursemoduleviewed'] = 'VideoTrack course module viewed';
$string['externalmedia_loadbtn'] = 'Load external video';
$string['externalmedia_notice'] = 'This activity loads video directly from {$a}. Continuing will connect your browser to that external provider, which will receive your IP address and standard browser request headers.';
$string['externalmedia_remember'] = 'Don\'t show again for {$a}';
$string['externalmedia_title'] = 'External video content';
$string['externalnotice'] = 'External media privacy notice';
$string['externalnotice_desc'] = 'Show a notice before connecting the student\'s browser to an external video provider (YouTube, Google Drive, or external URL)';
$string['externalnotice_help'] = 'When enabled (recommended for third-party providers), students see a brief disclosure naming the external host before the video loads, with an option not to show it again for that provider. Uncheck this only if the media host belongs to your own institution or is already covered by your platform privacy policy.';
$string['focusmode'] = 'Focus mode';
$string['focusmode_badge'] = 'Focus Mode';
$string['focusmode_desc'] = 'Automatically pause the video when switching browser tabs or windows (for Google Drive videos, this pauses the progress bar instead of the video player)';
$string['focusmode_help'] = 'When enabled, the video will automatically pause if the student switches to another browser tab or application window, displaying a Focus Mode indicator in the top-right header of the card. Note: Due to Google Drive player restrictions, for Google Drive videos this mode pauses the progress bar timer rather than the video itself.';
$string['focusmode_paused'] = 'Paused — Keep this window active';
$string['gdrivedisclaimer'] = 'For a better experience and accurate tracking, we strongly recommend uploading your video to YouTube or attaching the MP4 file directly to Moodle. Manual tracking for Google Drive is provided only as a fallback alternative.';
$string['gdrivenotrack'] = 'This video is embedded from Google Drive. Progress tracking is disabled for this player.';
$string['highestpercent'] = 'Highest Percent Watched';
$string['isgdrive'] = 'Enable manual time tracking (Google Drive)';
$string['isgdrive_help'] = 'Check this box if you are embedding a Google Drive video or another player that does not support automatic tracking. It will calculate progress based on the time the student stays active on this page.';
$string['lastaccess'] = 'Last Access';
$string['manualresumehint'] = 'Google Drive videos require manual seeking. Please play the video and jump to the saved timestamp.';
$string['manualresumetitle'] = 'Progress Saved';
$string['manualtime'] = 'Total video duration (HH:MM:SS)';
$string['manualtime_help'] = 'Total duration of the video in hours, minutes, and seconds. For YouTube, HeyGen, direct video URLs, and uploaded MP4/WebM files, this is detected automatically when possible; you can also enter or adjust it manually. Required whenever a minimum watch percentage is enabled.';
$string['manualtime_hours_label'] = 'Hours';
$string['manualtime_hours_placeholder'] = 'hh';
$string['manualtime_minutes_label'] = 'Minutes';
$string['manualtime_minutes_placeholder'] = 'mm';
$string['manualtime_seconds_label'] = 'Seconds';
$string['manualtime_seconds_placeholder'] = 'ss';
$string['modulename'] = 'VideoTrack';
$string['modulename_help'] = 'The VideoTrack activity allows you to embed a video and require the student to watch a specific percentage.';
$string['modulenameplural'] = 'VideoTracks';
$string['nohtml5video'] = 'Your browser does not support HTML5 video.';
$string['noresponses'] = 'No progress recorded yet for this video.';
$string['pluginadministration'] = 'VideoTrack administration';
$string['pluginname'] = 'VideoTrack';
$string['privacy:metadata:external_video_provider'] = 'When a teacher configures an external video URL (such as YouTube, Google Drive, or an external media server), the student\'s browser connects directly to that external host after confirming the external-media notice.';
$string['privacy:metadata:external_video_provider:ipaddress'] = 'The student\'s IP address transmitted by their browser when fetching the external video stream or player.';
$string['privacy:metadata:external_video_provider:useragent'] = 'Standard browser connection headers (such as User-Agent and Referer) sent when loading the external media.';
$string['privacy:metadata:external_video_provider:videourl'] = 'The configured external media URL requested by the student\'s browser.';
$string['privacy:metadata:preference:external_consent'] = 'Stores the list of external video provider hosts for which the user chose not to display the external-media notice again.';
$string['privacy:metadata:videotrack_progress'] = 'Stores the video playback progress and completion status for each user.';
$string['privacy:metadata:videotrack_progress:highestpercent'] = 'The highest percentage of the video the user has watched.';
$string['privacy:metadata:videotrack_progress:highesttime'] = 'The highest playback time in seconds reached by the user.';
$string['privacy:metadata:videotrack_progress:iscompleted'] = 'Whether the user has completed the required target percent.';
$string['privacy:metadata:videotrack_progress:timecreated'] = 'The time the progress record was created.';
$string['privacy:metadata:videotrack_progress:timemodified'] = 'The time the progress record was last modified.';
$string['privacy:metadata:videotrack_progress:userid'] = 'The ID of the user.';
$string['privacy:metadata:videotrack_reactions'] = 'Information about user reactions during video playback.';
$string['privacy:metadata:videotrack_reactions:reaction'] = 'The reaction type submitted by the user.';
$string['privacy:metadata:videotrack_reactions:timecreated'] = 'The timestamp when the reaction was recorded.';
$string['privacy:metadata:videotrack_reactions:timeoffset'] = 'The video timestamp in seconds where the reaction occurred.';
$string['privacy:metadata:videotrack_reactions:userid'] = 'The ID of the user who submitted the reaction.';
$string['privacy:metadata:videotrack_sessions'] = 'Stores ephemeral server-verified playback session state and segment token timestamps.';
$string['privacy:metadata:videotrack_sessions:anchorposition'] = 'The initial verified playback position in seconds when the player session started.';
$string['privacy:metadata:videotrack_sessions:grantexpires'] = 'The expiration timestamp of the active short-lived playback segment token.';
$string['privacy:metadata:videotrack_sessions:grantposition'] = 'The highest playback position in seconds unlocked by the active segment token.';
$string['privacy:metadata:videotrack_sessions:streamedat'] = 'The timestamp when local video stream delivery was verified for the session.';
$string['privacy:metadata:videotrack_sessions:timecreated'] = 'The timestamp when the playback session was created.';
$string['privacy:metadata:videotrack_sessions:timemodified'] = 'The timestamp when the playback session was last updated.';
$string['privacy:metadata:videotrack_sessions:userid'] = 'The ID of the user viewing the player session.';
$string['privacy:metadata:videotrack_sessions:verifiedposition'] = 'The highest server-verified playback position in seconds reached during the session.';
$string['privacy:reactions'] = 'Video reactions';
$string['privacy:sessions'] = 'Playback verification sessions';
$string['progressfree'] = 'This video is for free exploration. You can watch it and skip ahead at your own pace.';
$string['progresshint'] = 'You must watch at least <strong>{$a}%</strong> of the video to complete this activity.';
$string['progresstitle'] = 'Viewing progress';
$string['report'] = 'Progress Report';
$string['resumebutton'] = 'Resume from {$a}';
$string['student'] = 'Student';
$string['subtitles'] = 'Subtitles';
$string['successmsg'] = 'Congratulations! You have reached the required percentage. You may now continue.';
$string['targetpercent'] = 'Required percentage (%)';
$string['targetpercent_help'] = 'The percentage of the video the student must watch to complete the activity (default is 80%). Uncheck this condition if you want the video to be free and allow fast-forwarding without restrictions.';
$string['transcription'] = 'Transcription';
$string['transcriptionfile'] = 'Transcription (TXT file)';
$string['transcriptionfile_help'] = 'Upload a plain text (.txt) file containing the full transcription of the video. It will be displayed below the player inside an accessible, collapsible section.';
$string['videoerror'] = 'Video error code: {$a}';
$string['videofile'] = 'Video File (Local)';
$string['videofile_help'] = 'Upload your MP4 video file here. Note: If you enter an external URL above, it will be prioritized over this file.';
$string['videotrack:addinstance'] = 'Add a new VideoTrack';
$string['videotrack:view'] = 'View VideoTrack';
$string['videotrack:viewreport'] = 'View progress report';
$string['videourl'] = 'Video URL (External)';
$string['videourl_help'] = 'Paste the YouTube, HeyGen, or direct MP4 URL here. If you prefer to upload a file directly to Moodle, leave this blank and use the file uploader below.';
$string['watchvideo'] = 'Watch video';
