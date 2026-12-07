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
 * Serves one submission PDF to the correction service against a signed token.
 *
 * Deliberately not behind `require_login()`: the caller is the correction
 * service, which has no Moodle session. Authorisation comes from the token,
 * which is signed, expiring, and scoped to a single submission.
 *
 * This endpoint exists because `webservice/pluginfile.php` is unreachable in
 * production — Cloudflare blocks `/webservice/*` — and because a web service
 * token would grant far more than one file.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', false);

require_once(__DIR__ . '/bootstrap.php');
require_once($CFG->libdir . '/filelib.php');

use assignfeedback_aicorrection\file_token;
use assignfeedback_aicorrection\helper;

$token = required_param('token', PARAM_RAW);

$submissionid = file_token::verify($token);
if ($submissionid === null) {
    // Same response for forged, tampered and expired tokens: distinguishing
    // them would tell a prober which part they got right.
    send_file_not_found();
}

$submission = $DB->get_record('assign_submission', ['id' => $submissionid], '*', IGNORE_MISSING);
if (empty($submission)) {
    send_file_not_found();
}

$file = helper::get_submission_pdf($submission);
if (empty($file)) {
    send_file_not_found();
}

// forcedownload: the service fetches this programmatically, and inline
// rendering would be meaningless. lifetime 0: the token expires, so the
// response must not be cached by an intermediary beyond it.
send_stored_file($file, 0, 0, true, ['filename' => 'submission.pdf']);
