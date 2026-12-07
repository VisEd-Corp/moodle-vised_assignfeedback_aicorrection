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
 * Receives correction simulation results.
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

use assignfeedback_aicorrection\simulation_manager;
use assignfeedback_aicorrection\webhook_handler;

/**
 * Send JSON webhook response and terminate execution.
 *
 * @param int $status HTTP status code
 * @param string $result Machine-readable outcome code
 */
function assignfeedback_aicorrection_simulation_respond(int $status, string $result): void {
    header('Content-Type: application/json');
    http_response_code($status);
    echo json_encode(['result' => $result]);
    die();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    assignfeedback_aicorrection_simulation_respond(405, 'method_not_allowed');
}

$rawbody = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';
$timestamp = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';
if (!webhook_handler::verify_signature($rawbody, $signature, $timestamp)) {
    assignfeedback_aicorrection_simulation_respond(401, 'invalid_signature');
}

$payload = json_decode($rawbody, true);
if (!is_array($payload)) {
    assignfeedback_aicorrection_simulation_respond(400, 'invalid_payload');
}

try {
    $result = simulation_manager::handle_webhook($payload);
} catch (\Throwable $e) {
    debugging('assignfeedback_aicorrection simulation webhook failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
    assignfeedback_aicorrection_simulation_respond(500, 'internal_error');
}

assignfeedback_aicorrection_simulation_respond(200, $result);
