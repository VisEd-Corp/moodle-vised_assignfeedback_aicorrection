<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Receives correction simulation results.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing
define('NO_MOODLE_COOKIES', true);
define('NO_DEBUG_DISPLAY', true);

require_once(__DIR__ . '/bootstrap.php');

use assignfeedback_aicorrection\simulation_manager;
use assignfeedback_aicorrection\webhook_handler;

/** @param int $status @param string $result */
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
