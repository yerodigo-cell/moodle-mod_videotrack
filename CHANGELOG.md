# Changelog — VideoTrack (`mod_videotrack`)

All notable changes to this project are documented in this file.

## [1.7.5] - 2026-12-22

### Player UI & UX Enhancements
* **Integrated In-Player Viewing Progress, Flush-Left Status Tab & Auto-Sized Popup Modal (`2026122200`):**
  * Moved viewing progress tracking directly into the custom player timeline (`#vt-seek-slider` in `templates/player.mustache`, `styles.css`, `view.php`, `amd/src/controls.js`, `amd/src/tracker.js`) with a dual-layer accent gradient (`--vt-progress` solid accent for current playback and `--vt-accent-soft` translucent accent preserving the furthest watched range when rewinding) and a discreet target-percentage marker (`#vt-target-marker`) that fades out automatically upon completion, retaining the footer progress bar solely as a fallback for Google Drive embeds without custom controls.
  * Added a flush-left translucent frosted-glass status tab (`#vt-progress-overlay`) inside the video frame—shown when paused or on pointer/touch activity—featuring a live accumulated percentage pill (`#vt-progress-text`) alongside the watch requirement and transitioning dynamically to the localized completion message (`successmsg`) with an emerald pill once server-verified completion is recorded.
  * Simplified the localized resume button label (`resumebutton` in `lang/en/videotrack.php` and `lang/es/videotrack.php`) to *"Resume"* / *"Reanudar"* and enabled dynamic content-fitted height synchronization for desktop and mobile course popup modals (`applyPopupSizing` in `templates/player.mustache`, `amd/src/course.js`, and `styles.css`) to eliminate excess bottom whitespace.

### Concurrency & Progress Integrity Fixes
* **Serialised Concurrent Learner Progress, Token, View & Reaction Writes (`PR #13` / `2026122101`):**
  * Added `\mod_videotrack\local\progress_lock` (`classes/local/progress_lock.php`) backed by Moodle's Lock API (`\core\lock\lock_config`, lock type `mod_videotrack_progress`) and primary-database reads (`mark_tables_for_primary()`) so overlapping requests of the same learner (across multiple devices/sessions or within one browser on sites with `$CFG->enable_read_only_sessions = true`) cannot clobber completions, playback token chains, or reaction quotas.
  * Updated `classes/external/save_progress.php` (`mod_videotrack_save_progress`) to read, validate, and write under the per-`(activity, learner)` lock, update only the decided columns on `{videotrack_progress}` (never resetting `iscompleted = 1` back to `0`), update `{videotrack_sessions}.verifiedposition` atomically without overwriting active segment grants, evaluate Moodle core completion after releasing the lock (with primary-DB reads in `custom_completion::get_state()`), and return the authoritative stored `percent`, `time`, and `completed` fields.
  * Updated `videotrack_handle_view_progress()` (`lib.php`) to create the initial baseline row under the same lock and refresh untouched `0%` rows with a conditional `UPDATE ... WHERE highestpercent = 0 AND highesttime = 0 AND iscompleted = 0` so opening the activity while an advancing save commits never resets progress to `0`.
  * Hardened `issue_playback_token.php`, `videotrack_create_playback_session()`, `videotrack_record_local_video_stream()`, `videotrack_record_external_media_consent()`, and `save_reaction.php` with lock serialisation and atomic/partial updates so concurrent token chaining, HTTP byte-range streaming, consent saves, and reaction quota checks (`MAX_USER_REACTIONS_PER_VIDEO`) remain race-free.
  * Updated `mod_videotrack/tracker` (`amd/src/tracker.js` / `amd/build/tracker.min.js`) to reveal the completion checkmark (`#vt-success-msg`) only when the server confirms `completed: true` and synchronise `lastSavedPercent` / course-page notifications with the stored percentage returned by the server.
  * **Backing PHPUnit tests (`tests/progress_race_test.php`, Fiber-interleaved concurrency suite, credits to `@uaiblaine` for the initial PR #13 report and Fiber test design):**
    * `test_the_same_saves_one_after_the_other_keep_the_completion`
    * `test_a_save_that_read_before_a_completion_does_not_undo_it`
    * `test_a_completion_is_recorded_when_another_save_overlaps`
    * `test_a_view_during_the_first_save_keeps_the_progress`
    * `test_a_first_view_during_the_first_save_creates_one_row`
    * `test_a_save_without_the_lock_writes_nothing`
    * `test_the_answer_reports_the_stored_progress`
    * `test_concurrent_token_chain_and_progress_save_preserve_active_grant`
    * `test_concurrent_reaction_saves_enforce_per_user_quota`

### HeyGen SSR, YouTube Shorts & Automatic Duration Detection
* **Automatic Duration Detection & Timeline Fallback for YouTube Shorts (`/shorts/{id}` & `youtu.be` Short Links):**
  * Added server-side YouTube watch and Shorts duration extraction (`videotrack_extract_youtube_duration()` / `videotrack_parse_youtube_duration_from_html()` in `lib.php`), prioritizing the exact `videoDetails.lengthSeconds` matching the validated 11-character YouTube ID (ignoring recommended feed Shorts and returning `0` for active/upcoming live streams) with fallbacks to `streamingData.approxDurationMs`, `<meta itemprop="duration">`, and Schema.org `VideoObject` JSON-LD, strictly requesting hardcoded `https://www.youtube.com/shorts/{id}` and `https://www.youtube.com/watch?v={id}` endpoints with `CURLOPT_FOLLOWLOCATION` disabled, TLS peer verification, and public-IP DNS pinning (`CURLOPT_RESOLVE`).
  * Extended `mod_videotrack_resolve_heygen_metadata` (`classes/external/resolve_heygen_metadata.php`), `mod_form::validation()` (`mod_form.php`), `videotrack_add_instance()`, and `videotrack_update_instance()` (`lib.php`) with automatic YouTube/Shorts duration resolution, paired with muted `YT.Player` probing and authenticated server fallback in `mod_videotrack/form` (`amd/src/form.js`, `amd/build/form.min.js`) to handle YouTube Shorts embeds that omit `videoDurationSeconds` until playback starts.
  * Exposed `window.videotrackConfiguredDuration` across `mod_videotrack/tracker`, `mod_videotrack/controls`, and `mod_videotrack/reactions` (`amd/src/{tracker,controls,reactions}.js`, `amd/build/*.min.js`) so timeline seek limits, time display, and reaction markers work reliably before `YT.Player.getDuration()` resolves.
  * **Backing PHPUnit test (`tests/security_and_privacy_test.php`):**
    * `test_youtube_shorts_duration_extraction_and_redirect_handling`
* **Support for New HeyGen SSR Video Links (`resource2.heygen.ai/video/transcode/...`), CloudFront Signature Renewal & Automatic Duration Detection:**
  * Updated HeyGen stream extraction (`videotrack_extract_heygen_metadata()` / `videotrack_parse_heygen_mp4_from_html()` / `videotrack_canonicalize_heygen_cdn_mp4_url()` in `lib.php`) to ignore obfuscated `files2.heygen.ai` SSR URLs (`videos-obfuscate-signed-url`, which return HTTP 403 outside HeyGen's JS runtime) and extract signed `resource2.heygen.ai` / `resource.heygen.ai` MP4 transcode URLs (preserving CloudFront `Expires`/`Signature`/`Key-Pair-Id` query strings required for HTTP 206 streaming and prioritizing signed `1080p`/`_caption.mp4` variants matching the requested 32-hex video ID) while maintaining strict HTTPS host validation, TLS peer verification, and public-IP DNS pinning.
  * Added automatic HeyGen video duration extraction (`videotrack_parse_heygen_duration_from_html()` / `videotrack_parse_iso8601_duration()` in `lib.php`) from Schema.org `VideoObject` JSON-LD (`PT...`) and SSR metadata, exposed to the activity settings form via a new teacher-gated AJAX web service `mod_videotrack_resolve_heygen_metadata` (`classes/external/resolve_heygen_metadata.php`, `db/services.php`, `amd/src/form.js`, `amd/build/form.min.js`) and enforced as a server-side fallback in `mod_form::validation()`, `videotrack_add_instance()`, and `videotrack_update_instance()`.
  * Added transparent self-healing and signature renewal (`videotrack_ensure_fresh_heygen_url()` / `videotrack_is_heygen_url_expired()`) across `view.php`, `preview.php`, `mod_form.php`, `save_external_consent.php`, and `videotrack_resolve_subtile_thumb()` so unresolved `app.heygen.com` URLs, previously saved `files2.heygen.ai` URLs, unsigned `/video/transcode/` URLs, and near-expiry signed URLs automatically refresh to a valid signed `resource2.heygen.ai` MP4 stream.
  * Updated HTML5 external media loading and error feedback (`templates/player.mustache`, `amd/src/controls.js`, `amd/build/controls.min.js`) so accepting the external media notice switches `<video>` from `preload="none"` to `preload="metadata"` (ensuring *"Resume from..."* works seamlessly) and `<source>` network/HTTP load failures display the localized player error banner instead of a blank `0:00 / 0:00` frame.
  * **Backing PHPUnit test (`tests/security_and_privacy_test.php`):**
    * `test_heygen_ssr_clean_resource2_transcode_duration_extraction_and_self_healing`

### Security & Privacy Fixes
* **Server-Verified Per-Segment Playback Tokens (`GHSA-737q-wff7-99cp` / `mod_videotrack/VTRK-SEC-001`):**
  * Added server-tracked playback view sessions (`{videotrack_sessions}`, initialized by `videotrack_create_playback_session()` in `view.php`) and a new AJAX web service `mod_videotrack_issue_playback_token` (`classes/external/issue_playback_token.php`) that issues short-lived (`45s` TTL), sequentially chained per-segment playback tokens bound to `userid`, `videotrackid`, segment window, and real `1.0x` wall-clock pacing (`MAX_PLAYBACK_RATE = 1.08`).
  * Recorded server-side media delivery proof (`videotrack_record_local_video_stream()`) inside `mod_videotrack_pluginfile()` when serving locally uploaded Moodle video files, and required verified stream delivery before issuing or accepting segment tokens on local video activities.
  * Updated `classes/external/save_progress.php` (`mod_videotrack_save_progress`) to require an unexpired, server-issued `playbacktoken` covering the reported `currenttime` whenever `targetpercent > 0`, rejecting headless wall-clock-paced API calls made without an active player session.
  * Updated `mod_videotrack/tracker` (`amd/src/tracker.js` / `amd/build/tracker.min.js`) to request and chain short-lived segment tokens during active playback and clamp restricted playback rate to `1.0x`.
  * **Backing PHPUnit tests (`tests/security_and_privacy_test.php`):**
    * `test_save_progress_rejects_headless_1_4x_clock_reports_with_known_duration`
    * `test_save_progress_detects_uploaded_mp4_duration_when_manualtime_is_zero`
    * `test_save_progress_incremental_playback_completes_activity`
* **External Media Privacy Disclosure, Remembered Choice & Local Thumbnail Caching (`Issue #12` / `mod_videotrack/VTRK-PRIV-002`):**
  * Declared external video host data transfers via `$collection->add_external_location_link('external_video_provider', ...)`, per-user external provider consent via `$collection->add_user_preference('mod_videotrack_external_consent', ...)` (`user_preference_provider`), and `{videotrack_sessions}` across `classes/privacy/provider.php` and `videotrack_delete_instance()`, with full EN/ES localization.
  * Added an interactive external-media privacy notice gate (`#vt-external-consent-gate` in `templates/player.mustache`, `view.php`, `amd/src/tracker.js`, and `styles.css`) enabled by default via the new *External media privacy notice* activity setting (`externalnotice = 1` in `mod_form.php`), disclosing the external provider host before loading YouTube, Google Drive, or third-party direct video URLs and offering a per-student *"Don't show again for {provider}"* preference (`mod_videotrack_save_external_consent`).
  * Added server-side thumbnail caching (`videotrack_sync_cached_thumbnail()` in `lib.php`, `thumbnail` filearea in `mod_videotrack_pluginfile()`, and backup/restore support) for YouTube and Google Drive, plus an authenticated, bounded (`<= 1.5 MB` per range) Moodle byte-range preview proxy (`preview.php` / `videotrack_validate_preview_video_url()` / `videotrack_resolve_public_preview_endpoint()`) with public-IP DNS pinning (`CURLOPT_RESOLVE`) and binary video container magic-byte validation for HeyGen and external direct MP4/WebM cards so all course-page thumbnails render from Moodle's own origin without exposing student browsers to third-party hosts.
  * **Backing PHPUnit tests (`tests/security_and_privacy_test.php`):**
    * `test_privacy_provider_declares_external_media_and_template_gates_external_urls`
    * `test_server_cached_thumbnails_serve_locally_and_block_ssrf_and_svg`

---

## [1.7.4] - 2026-12-06

### Security, Validation & Moodle Compliance Fixes
* **Enforced Authoritative Server Video Duration (`mod_videotrack/VTRK-SEC-001` / `GHSA-5f2h-pr35-63gr`):**
  * Removed the `DEFAULT_UNCONFIGURED_DURATION = 15s` fallback heuristic in `classes/external/save_progress.php` so `is_progress_plausible()` and `execute()` reject any positive progress increment when a watch-percentage target is enabled (`targetpercent > 0`) and the server has no trustworthy duration.
  * Exposed `manualtime_group` for all video sources in `mod_form.php`, added automatic client-side duration detection (`mod_videotrack/form` AMD module in `amd/src/form.js`) for YouTube links, direct video URLs, and draft uploads, and enforced a positive duration in `mod_form::validation()` whenever `targetpercent > 0` and the server cannot detect the uploaded file duration directly.
  * Extended server-side binary duration parsing (`videotrack_detect_local_video_duration()` / `videotrack_detect_area_video_duration()` in `lib.php`) to read EBML `Segment/Info` headers for uploaded **WebM/Matroska** videos in addition to ISO BMFF (`MP4`/`MOV`/`M4V`).
  * **Backing PHPUnit tests (`tests/security_and_privacy_test.php`):**
    * `test_save_progress_rejects_advancing_reports_when_duration_is_unknown`
    * `test_save_progress_detects_uploaded_webm_duration_when_manualtime_is_zero`
    * `test_mod_form_validation_requires_duration_for_unverified_sources`
* **Localization, CSP & Event Logging Refinements:**
  * Localized `hh`/`mm`/`ss` duration input placeholders (`mod_form.php`) and fallback avatar initial (`report.php`) across `lang/en/videotrack.php` and `lang/es/videotrack.php`.
  * Moved static `report.php` CSS rules into `styles.css` and migrated activity form colour-picker synchronization out of `js_init_code()` and inline `oninput`/`onchange` attributes into `mod_videotrack/form`.
  * Added `mod_videotrack\event\course_module_instance_list_viewed` event trigger in `index.php` (`test_instance_list_viewed_event_triggers`).

---

## [1.7.3] - 2026-12-06

### Security, Validation & Moodle Compliance Fixes
* **Additional `GHSA-5f2h-pr35-63gr` (`mod_videotrack/VTRK-SEC-001` / Issue #9) Hardening (completed in `1.7.4`):** Eliminated direct client-supplied `percent` storage when `manualtime` is not configured (`0`) in `classes/external/save_progress.php`, removed the `prevpercent >= 5 && prevtime >= 5` gate in `is_progress_plausible()`, tightened wall-clock playback rate bounds (`MAX_PLAYBACK_RATE = 1.5`), and auto-resolved exact server duration from uploaded local MP4/MOV/M4V files (`videotrack_detect_local_video_duration()`).
  * **Backing PHPUnit tests (`tests/security_and_privacy_test.php`):**
    * `test_save_progress_rejects_small_time_accumulated_increments_without_duration`
    * `test_save_progress_detects_uploaded_mp4_duration_when_manualtime_is_zero`
* **HeyGen TLS Verification & Strict `.mp4` Host Validation:** Enforced `CURLOPT_SSL_VERIFYPEER => true` and `CURLOPT_SSL_VERIFYHOST => 2` in `videotrack_extract_heygen_url()` and validated extracted `.mp4` URLs against the exact `resource2.heygen.ai` HTTPS host (`test_heygen_url_validation_allows_exact_https_heygen_host`).
* **Separate-Groups & Active Enrolment Enforcement in Progress Report:** Added `FEATURE_GROUPS` support and `videotrack_get_report_users()` in `lib.php` / `report.php` so non-editing teachers without `moodle/site:accessallgroups` only see active learners in their own group (`test_report_users_enforces_separate_groups_and_active_enrolments`), and marked `mod/videotrack:viewreport` with `RISK_PERSONAL` in `db/access.php`.
* **Course-Page AMD Migration, `MutationObserver` & N+1 Query Elimination:**
  * Migrated course-page JavaScript out of `js_init_code()` into a compiled AMD module (`mod_videotrack/course` in `amd/src/course.js`) loaded exclusively on course/section view pages (`course-view-*`, `section-view-*`), replacing the 400 ms `setInterval` polling loop with a `MutationObserver` and removing inline `onclick`/`onerror`/`onloadeddata`/`onload` HTML attributes.
  * Cached display-mode and thumbnail metadata in `cached_cm_info::$customdata` and consolidated learner progress lookups into a single per-request SQL query (`videotrack_get_course_progress_map()`).
* **Full `userinfo` Backup & Restore Support:** Added `videotrack_progress` and `videotrack_reactions` backup/restore support when `userinfo` is enabled (`test_backup_and_restore_preserves_learner_progress_and_reactions_with_userinfo`) and removed unused block-backup methods from `backup_videotrack_activity_task`.
* **Moodle Core Architecture, Localization & Code Quality Fixes:**
  * Removed runtime DDL helper `videotrack_ensure_schema_columns()` (schema is managed exclusively via `db/install.xml` and `db/upgrade.php`).
  * Removed direct writes and forced `showdescription = 1` overrides on `course_modules.showdescription` so teachers can keep *"Display description on course page"* unchecked in card/inline display modes (with client-side fallback rendering in `mod_videotrack/course` for course formats that omit `cm` content when `showdescription` is off), and HTML-escaped `onclick` attributes in `cached_cm_info` / `cm_info`.
  * Removed site-wide `core_filetypes::add_type('srt')` mutation and respected `$COURSE->maxbytes` across all `filemanager` elements in `mod_form.php`.
  * Fixed duplicate click dispatches and immediate replay of newly submitted reactions on reaction buttons and the resume button in `templates/player.mustache` and `amd/src/reactions.js`.
  * Localized remaining hard-coded player control labels, HTML5 fallback message, video error notice, and Privacy API reaction subcontext across `lang/en/videotrack.php` and `lang/es/videotrack.php`.
  * Restricted `vt-progress` `postMessage` target origin to `window.location.origin` in `amd/src/tracker.js`, replaced `chr(92)` dynamic class strings with literal class references, and passed release tag inputs via `env:` in `.github/workflows/release.yml`.
  * Enabled Moodle default private HTTP browser caching (`$lifetime = null`) for locally uploaded videos and captions in `mod_videotrack_pluginfile()` and marked AJAX web services with `readonlysession => true` in `db/services.php` to avoid session lock contention during MP4 byte-range streaming.
  * Redesigned the Google Drive manual resume notice (`#vt-resume-hint-alert`) in `templates/player.mustache`, `styles.css`, and `view.php` as an Apple-style frosted-glass floating overlay inside the video frame with circular accent icon, title, highlighted timestamp pill, and localized guidance.

---

## [1.7.2] - 2026-11-28

### New Features & Accessibility
* **Accessible Video Transcription (`.txt` + HTML `<details>`):** Added a **Transcription (TXT file)** uploader in `mod_form.php` (`transcription` file area) with `.txt` validation, full Moodle backup/restore support, automatic encoding/line-ending normalization (`videotrack_prepare_transcription_text()`), XSS-safe rendering inside a collapsible native `<details id="vt-transcription-details">` accordion in `templates/player.mustache`, and automatic iframe height synchronization in inline/popup display modes.
* **Native Browser Colour Picker for Accent Colour:** Replaced the plain hex text input for **Accent colour** in `mod_form.php` with an HTML5 `<input type="color">` picker (`videotrack_normalize_colorpicker_hex()`), keeping `#0ea5e9` as the default and preserving saved custom colours.

### Security & Validation Fixes
* **Additional `GHSA-5f2h-pr35-63gr` / `mod_videotrack/VTRK-SEC-001` Hardening (fully closed in `1.7.3`):** Removed the 50-point increment gate in `classes/external/save_progress.php` (`is_progress_plausible()`) so wall-clock and playback-time validation applies to every increment. Requires an initialized baseline, enforces per-step and cumulative session wall-clock bounds (`timecreated` and `timemodified`), blocks same-second bursts (`elapsed < 1s`), derives stored progress directly from `currenttime` via `compute_percent_from_time()` when `manualtime` is configured, and limits unknown-duration jumps to `25%` with advancing `currenttime` consistency checks.
  * **Backing PHPUnit tests (`tests/security_and_privacy_test.php`):**
    * `test_save_progress_rejects_negative_percent`
    * `test_save_progress_rejects_percent_above_100`
    * `test_save_progress_rejects_negative_currenttime`
    * `test_save_progress_single_jump_to_100_stays_incomplete`
    * `test_save_progress_two_step_50_100_with_zero_time_stays_incomplete`
    * `test_save_progress_single_50_jump_with_target_50_stays_incomplete`
    * `test_save_progress_rejects_rapid_burst_and_derives_percent_from_manualtime`
    * `test_save_progress_incremental_playback_completes_activity`
    * `test_save_progress_incremental_playback_completes_activity_unknown_duration`
* **Closes `GHSA-99jq-26fw-j9jf` (`mod_videotrack/VTRK-SEC-003`):** Replaced substring matching (`strpos('drive.google.com')`) with strict HTTPS host parsing (`videotrack_is_gdrive_url()`) across `view.php` and `lib.php`, removed the automatic `100%` completion-on-load branch in `view.php` when `targetpercent > 0` (`videotrack_handle_view_progress()`), ensured Google Drive manual timer activities create an initial `0%` progress baseline on view, and added validation in `mod_form.php` requiring teachers using `https://drive.google.com` with a watch percentage requirement to enable manual tracking with a non-zero duration (or disable the percentage condition).
  * **Backing PHPUnit tests (`tests/security_and_privacy_test.php`):**
    * `test_gdrive_url_detection_requires_exact_https_host`
    * `test_view_progress_does_not_complete_on_load_for_gdrive_substring_or_untracked_drive`
* **Hardened Reactions Web Services (`save_reaction` & `get_reactions`):** Enforced a strict allowlist of the 9 supported reaction codes (`PARAM_ALPHA`), rejected negative `timeoffset` values, added per-user/per-video reaction caps and query limits, and filtered out invalid rows in `get_reactions` to prevent cross-user `invalid_response_exception` failures (`test_reactions_reject_unallowed_codes_and_negative_offsets_and_skip_corrupt_rows`).
* **Strict URL Sanitization, `pluginfile` Capability Check & `postMessage` Origin Hardening:** Added `videotrack_sanitize_video_url()` (`http`/`https` without credentials) and `videotrack_extract_youtube_id()` (exact YouTube host + `/^[A-Za-z0-9_-]{11}$/`), enforced `has_capability('mod/videotrack:view')` in `mod_videotrack_pluginfile()` (`test_pluginfile_blocks_user_without_view_capability`), restricted `vt-resize` `postMessage` to same-origin (`window.location.origin`) with bounded heights, sanitized restored `.mbz` fields in `restore_videotrack_stepslib.php`, aligned report visibility links with `mod/videotrack:viewreport`, and removed GET-time database writes in `report.php`.

### Playback, Compatibility & Build Updates (since `v1.7.1`)
* **Moodle 4.2+ External API Compatibility:** Added `core_external` namespace support with fallback aliases to `externallib.php` for Moodle 4.1–5.x compatibility.
* **Playback & Subtitle Refinements:** Prevented seeking bypass on page reload, ignored native Zoom captions inside HTML5 video containers, refined end-of-video `100%` completion rounding, and synchronized Moodle Grunt-compiled AMD bundles in `amd/build/`.

---

## [1.7.1] - 2026-11-05

### Bug Fixes & UI Refinements
* **External Direct `.mp4` Playback Fix:** Fixed an issue where external direct `.mp4` video URLs hosted on third-party or institutional servers without CORS headers failed to play due to the `crossorigin="anonymous"` attribute on the HTML5 `<video>` element.
* **Google Drive Focus Mode Reset Fix:** Fixed an issue where switching browser tabs or windows with Focus Mode enabled caused Google Drive embedded videos to reload and restart from `0:00`. Focus Mode now pauses the progress bar timer while preserving the video playback position, and clarified this behavior in the activity form settings.
* **Moodle 5.3 Popup & Embed Navigation Fix:** Suppressed the native `Previous / Next` activity navigation bar and extra bottom whitespace injected inside modal popup and inline embedded players in Moodle 5.2/5.3+.
* **Moodle 4.1 Course Card Container Fix:** Removed the default grey background box and extra padding around `.course-description-item` in Moodle 4.1 when using Popup Card or Inline Embed display modes.
* **Header Completion Check Badge:** Replaced the bottom completion banner with a compact green check badge in the top-right card header (`#vt-success-msg`) to prevent layout shifts during playback.
* **Custom Accent Styling on Player Controls:** Extended custom accent colour support (`--vt-accent`) to the *Resume* button and the HTML5/YouTube seek bar timeline when a custom colour is configured.
* **Refined Timeline Emoji Markers & Report Avatars:** Removed double shadows on timeline reaction emojis for crisp rendering, and improved circular avatar/initials alignment and `Throwable` theme safety in `report.php`.

---

## [1.7] - 2026-10-31

### New Features
* **Course Page Display Modes:** Added three flexible display options in activity settings (*Course page display*):
  1. *Standard activity page* (classic dedicated view).
  2. *Card on course page (opens player in popup)* with automatic video/YouTube/Drive thumbnail extraction, live progress bar, and full `format_tiles` support.
  3. *Player embedded directly on course page* with responsive auto-resizing iframe and quick teacher action buttons (*Settings* and *Progress Report*).
* **Focus Mode (Auto-Pause on Tab/Window Switch):** Added optional Focus Mode that automatically pauses playback whenever the student switches browser tabs or application windows, featuring a live header status indicator and fullscreen transition protection.
* **Unified Subtitles & Closed Captions (`CC`):** Added native support for uploading **WebVTT (`.vtt`)** and **SubRip (`.srt`)** subtitle files with automatic on-the-fly `.srt` to `.vtt` conversion and a unified cross-browser caption overlay.
* **Custom Accent Colour (`--vt-accent`):** Teachers can customize the hex accent colour to match their course or institutional branding.
* **Smart 100% Completion Rounding & Queued Saves:** Normalized progress at `>= 98%` (or within the last `1.2s` of playback) to `100%` and added a queued AJAX flush (`videotrackFlushProgress`) when pausing or closing the popup modal.

### Security, Privacy & Compatibility
* **Initial `mod_videotrack/VTRK-SEC-001` Mitigation (Issue #9, fully closed in `1.7.3` via `GHSA-5f2h-pr35-63gr`):** Added strict server-side range validation (`0..100`) and single-jump plausibility checks (`is_progress_plausible()`) in `classes/external/save_progress.php`.
* **Closes `mod_videotrack/VTRK-SEC-002`:** Enforced strict HTTPS host allowlist validation (`app.heygen.com`) via `parse_url()` in `lib.php`, disabled cURL redirects, and ensured URL resolution runs only on instance save/update.
* **Closes `mod_videotrack/VTRK-PRIV-001`:** Added full Moodle Privacy API (`core_privacy`) coverage for `videotrack_reactions` (metadata, context/user discovery, export, and deletion) and cleaned up reaction records in `videotrack_delete_instance()`.
* **Automated PHPUnit Test Suite:** Added 7 security and privacy regression tests in `tests/security_and_privacy_test.php`.
* **Cross-Version & Database Compatibility:** Improved compatibility with **Moodle 4.1 – 4.5 and 5.2 / 5.3+**, **PHP 8.1–8.4**, **MariaDB**, and **PostgreSQL**.
