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
 * Receives correction results from the ai-correction service.
 *
 * Deliberately not behind `require_login()`: the caller is the service, which
 * has no Moodle session. Authorisation is the HMAC signature over the raw body
 * plus a replay window, verified before anything is read from the payload.
 *
 * Lives outside `/webservice/`, which Cloudflare blocks on the production site.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);

require_once(__DIR__ . '/bootstrap.php');
use assignfeedback_aicorrection\webhook_handler;

/**
 * Answer and stop.
 *
 * @param int $status HTTP status
 * @param string $result short machine-readable outcome
 * @return void
 */
function assignfeedback_aicorrection_respond(int $status, string $result): void {
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode(['result' => $result]);
    die();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    assignfeedback_aicorrection_respond(405, 'method_not_allowed');
}

// The exact bytes that were signed. Reading this before anything else, and
// never re-encoding it, is what makes verification possible at all.
$rawbody = file_get_contents('php://input');

$signature = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
$timestamp = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';

if (!webhook_handler::verify_signature($rawbody, $signature, $timestamp)) {
    // No detail: telling the caller whether the secret, the window or the digest
    // was wrong would help forge the next attempt.
    assignfeedback_aicorrection_respond(401, 'invalid_signature');
}

$payload = json_decode($rawbody, true);
if (!is_array($payload)) {
    assignfeedback_aicorrection_respond(400, 'invalid_payload');
}

try {
    $result = webhook_handler::handle($payload);
} catch (\Throwable $e) {
    // 500 so the service retries with backoff. The message is logged rather
    // than returned, since the caller cannot act on our internals.
    debugging(
        'assignfeedback_aicorrection webhook failed: ' . $e->getMessage(),
        DEBUG_DEVELOPER
    );
    assignfeedback_aicorrection_respond(500, 'internal_error');
}

// `notfound` answers 200 on purpose: the delivery was authentic and there is
// nothing to retry, so a 4xx would make the service keep trying — and its
// retry logic treats 4xx as final anyway, which would hide the condition.
assignfeedback_aicorrection_respond(200, $result);
