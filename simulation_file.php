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
 * Serves a teacher-provided simulation PDF to the correction service.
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

use assignfeedback_aicorrection\simulation_file_token;
use assignfeedback_aicorrection\simulation_manager;

$token = required_param('token', PARAM_RAW);
$simulationid = simulation_file_token::verify($token);
if ($simulationid === null) {
    send_file_not_found();
}

$simulation = $DB->get_record('assignfeedback_aicorrection_sim', ['id' => $simulationid], '*', IGNORE_MISSING);
if (!$simulation) {
    send_file_not_found();
}

$cm = get_coursemodule_from_instance('assign', $simulation->assignment, 0, false, IGNORE_MISSING);
if (!$cm) {
    send_file_not_found();
}

$context = context_module::instance($cm->id);
$file = simulation_manager::get_file($simulationid, $context->id);
if (!$file) {
    send_file_not_found();
}

send_stored_file($file, 0, 0, true, ['filename' => 'sample.pdf']);
