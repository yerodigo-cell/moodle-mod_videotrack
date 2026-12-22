# VideoTrack (`mod_videotrack`)

**VideoTrack** is a modern Moodle activity module designed to embed educational videos and accurately track students' viewing progress. It allows teachers to condition activity completion on students watching a minimum percentage of the video, prevent fast-forwarding, enforce window focus, and display the player as a standard page, an interactive popup card, or an inline player directly on the course page.



## Key Features

* **Flexible Video Sources:** Supports local MP4/video file uploads as well as external links from **YouTube**, **YouTube Shorts**, **HeyGen** (strict HTTPS host resolution), direct MP4/WebM URLs, and **Google Drive** (with optional manual duration tracking).
* **Three Course Page Display Modes:**
  1. **Standard activity page:** Opens the video player on its own dedicated activity page.
  2. **Card on course page (Popup modal):** Renders a modern video thumbnail card with live progress bar directly on the course page (compatible with standard course formats and `format_tiles`) that opens the player in a responsive modal popup.
  3. **Player embedded directly on course page:** Embeds the full interactive player inline on the course page with automatic height synchronization and quick teacher shortcuts for Settings and Progress Report.
* **Focus Mode (Auto-Pause on Tab/Window Switch):** When enabled, automatically pauses video playback whenever the student switches browser tabs or application windows, displaying a live status indicator in the card header.
* **Playback Control (No Forwarding):** Prevents students from skipping ahead past their furthest watched timestamp when a required completion percentage is active.
* **In-Player Viewing Progress & Target Marker:** Displays a dual-layer progress timeline directly on the playback bar (marking current playback, furthest watched range when rewinding, and a discreet target-percentage marker) paired with a flush-left translucent status tab showing the accumulated percentage pill and completion status on hover or pause.
* **Smart Streaming-Style Resume:** Remembers each student's exact playback position (`highesttime` and `highestpercent`) and displays a one-click *"Resume"* overlay across sessions (plus a frosted-glass manual timestamp hint for Google Drive embeds).
* **Unified Subtitles & Captions (`CC`):** Built-in support for uploading **WebVTT (`.vtt`)** and **SubRip (`.srt`)** subtitle files, rendered uniformly across Chrome, Safari, Firefox, Edge, and mobile browsers.
* **Accessible Video Transcription (`.txt` / `<details>`):** Teachers can upload a plain-text (`.txt`) transcription file rendered below the player inside a native, keyboard- and screen-reader-friendly HTML `<details>` accordion across all video sources (including YouTube and Google Drive) and display modes, with automatic encoding/line-ending normalization and Moodle backup/restore support.
* **Interactive Emoji Reactions:** Students can react in real time using a floating emoji bar, placing visual reaction markers along the video timeline.
* **Custom Accent Colour (Native Colour Picker):** Teachers can choose the accent colour visually using the browser's native HTML5 colour picker (`<input type="color">`, defaulting to `#0ea5e9` while preserving existing saved hex colours) to match course or institutional branding across the progress bar, seek bar, buttons, transcription accents, and report badges.
* **Server-Side Security & GDPR Privacy Compliance:**
  * Server-verified playback sessions (`{videotrack_sessions}`) with short-lived, sequentially chained per-segment playback tokens (`mod_videotrack_issue_playback_token`), local `pluginfile.php` media-delivery verification, and strict `1.0x` wall-clock plausibility checks in `mod_videotrack_save_progress`.
  * Strict HTTPS host allowlist, public-IP DNS pinning, and TLS peer verification for HeyGen (`app.heygen.com` and `resource2.heygen.ai`, with automatic SSR duration detection and clean permanent transcode MP4 extraction) and Google Drive (`drive.google.com`), plus local Moodle thumbnail caching and DNS-pinned SSRF-protected byte-range card previews (`preview.php`).
  * Pre-load external media privacy notice (enabled by default in activity settings, with per-student *"Don't show again"* preference) and full Moodle Privacy API coverage (`core_privacy`) for `videotrack_progress`, `videotrack_reactions`, `videotrack_sessions`, `mod_videotrack_external_consent`, and external video providers (`add_external_location_link`).

---

## How to Use It

### 1. Adding a VideoTrack Activity
1. Turn on **Edit mode** in your Moodle course.
2. Click **Add an activity or resource** and select **VideoTrack**.
3. Enter an **Activity name** and either paste a **Video URL (External)** or upload a **Video File (Local)**.
4. *(Optional)* Upload a `.vtt` or `.srt` subtitle file under **Captions (VTT or SRT file)**.
5. *(Optional)* Upload a `.txt` transcription file under **Transcription (TXT file)** to display a collapsible **Transcription** area (`<details>`) in the card footer below the player (closed by default, keyboard/screen-reader accessible, and synced with popup/inline iframe sizing).

### 2. Configuring Display and Playback Options
Under the **Display and playback** section:
1. **Course page display:** Choose between *Standard activity page*, *Card on course page (opens player in popup)*, or *Player embedded directly on course page*.
2. **Accent colour:** Click the native browser colour picker (`<input type="color">`) to visually pick a colour (defaults to sky-blue `#0ea5e9`, no manual hex typing required).
3. **Focus mode:** Enable this checkbox if you want the video to automatically pause when the student leaves the active tab or window.

### 3. Setting Up Activity Completion Conditions
1. Expand the **Completion conditions** section in the activity settings.
2. Select **Add requirements** (or *Show activity as complete when conditions are met*).
3. Check **Student must watch at least** and specify the required **Required percentage (%)** (default is `80%`).
   * *Note:* If you uncheck this condition, the video runs in **Free exploration mode** (`0%`), allowing students to fast-forward freely.
4. Save the activity. Completion is automatically recorded once the student watches the required percentage.

### 4. Viewing the Teacher Progress Report
1. Open the **Progress Report** from the activity secondary navigation tab (or via the bar-chart icon button on embedded/popup players).
2. Review each enrolled student's avatar, highest percentage watched, completion badge, and last access timestamp.

---

## Running Automated Tests (PHPUnit)

VideoTrack includes automated security and privacy regression tests in `tests/security_and_privacy_test.php`:

```bash
vendor/bin/phpunit --testdox mod/videotrack/tests/security_and_privacy_test.php
```
