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
 * Lightweight authenticated JSON polling endpoint for attempt status, queue monitor, and logs.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('AJAX_SCRIPT', true);
require_once(__DIR__ . '/bootstrap.php');
// phpcs:enable moodle.Files.MoodleInternal.MoodleInternalGlobalState

use assignfeedback_aicorrection\activity_logger;
use assignfeedback_aicorrection\queue_manager;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$senderror = static function (int $code, string $message): void {
    http_response_code($code);
    echo json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (!isloggedin() || isguestuser()) {
    $senderror(401, 'Authentication required');
}

$mode = optional_param('mode', 'attempt', PARAM_ALPHA);

if ($mode === 'attempt') {
    $assignmentid = required_param('assignmentid', PARAM_INT);
    $userid = required_param('userid', PARAM_INT);
    $attemptnumber = optional_param('attemptnumber', 0, PARAM_INT);

    $cm = get_coursemodule_from_instance('assign', $assignmentid, 0, false, IGNORE_MISSING);
    if (!$cm) {
        $senderror(404, 'Assignment not found');
    }
    $cmctx = context_module::instance((int) $cm->id);
    $isown = ((int) $USER->id === $userid) && has_capability('mod/assign:view', $cmctx);
    if (!$isown && !queue_manager::can_access_assignment($assignmentid, (int) $USER->id)) {
        $senderror(403, 'Forbidden');
    }

    \core\session\manager::write_close();

    $record = $DB->get_record_sql(
        "SELECT c.status, c.grade100, c.timemodified
           FROM {assignfeedback_aicorrection} c
           JOIN {assign_grades} g ON g.id = c.grade
          WHERE c.assignment = :assignment
            AND g.userid = :userid
            AND g.attemptnumber = :attemptnumber",
        [
            'assignment' => $assignmentid,
            'userid' => $userid,
            'attemptnumber' => $attemptnumber,
        ],
        IGNORE_MISSING
    );

    if (!$record) {
        echo json_encode([
            'status' => 'pending',
            'ispending' => true,
            'grade100' => null,
            'timemodified' => 0,
        ]);
        exit;
    }

    $ispending = in_array((string) $record->status, ['queued', 'awaitingcorrection'], true);
    echo json_encode([
        'status' => (string) $record->status,
        'ispending' => $ispending,
        'grade100' => $record->grade100 === null ? null : (float) $record->grade100,
        'timemodified' => (int) $record->timemodified,
    ]);
    exit;
}

if ($mode === 'queue') {
    $assignmentid = optional_param('assignmentid', 0, PARAM_INT);
    $actorid = (int) $USER->id;

    if ($assignmentid > 0) {
        if (!queue_manager::can_access_assignment($assignmentid, $actorid)) {
            $senderror(403, 'Forbidden');
        }
    } else {
        $accessible = queue_manager::get_accessible_assignments($actorid, false);
        if (empty($accessible) && !queue_manager::is_global_manager($actorid)) {
            $senderror(403, 'Forbidden');
        }
    }

    \core\session\manager::write_close();

    $items = queue_manager::fetch_queue_items($assignmentid, $actorid);
    $pendingcorrections = 0;
    $pendingpublications = 0;
    foreach ($items as $item) {
        if (in_array($item->visualstatus, ['processing', 'pending_correction', 'failed'], true)) {
            $pendingcorrections++;
        } else if ($item->visualstatus === 'pending_publication') {
            $pendingpublications++;
        }
    }

    echo json_encode([
        'now' => time(),
        'pendingcorrections' => $pendingcorrections,
        'pendingpublications' => $pendingpublications,
        'items' => queue_manager::serialize_items($items),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($mode === 'logs') {
    $cmid = optional_param('id', 0, PARAM_INT);
    $actorid = (int) $USER->id;
    $assignmentids = [];
    $assignmentlabels = [];

    if ($cmid > 0) {
        $cm = get_coursemodule_from_id('assign', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            $senderror(404, 'Assignment not found');
        }
        $cmctx = context_module::instance((int) $cm->id);
        if (!has_capability('mod/assign:grade', $cmctx) && !queue_manager::is_global_manager($actorid)) {
            $senderror(403, 'Forbidden');
        }
        $assignmentids = [(int) $cm->instance];
        $course = get_course($cm->course);
        $assignment = $DB->get_record('assign', ['id' => $cm->instance], 'id, name', IGNORE_MISSING);
        if ($assignment && $course) {
            $assignmentlabels[(int) $assignment->id] = format_string($course->shortname) . ' · ' . format_string($assignment->name);
        }
    } else {
        $accessible = queue_manager::get_accessible_assignments($actorid, true);
        if (empty($accessible)) {
            $accessible = queue_manager::get_accessible_assignments($actorid, false);
        }
        if (empty($accessible) && !queue_manager::is_global_manager($actorid)) {
            $senderror(403, 'Forbidden');
        }
        foreach ($accessible as $a) {
            $assignmentids[] = (int) $a->id;
            $assignmentlabels[(int) $a->id] = format_string($a->courseshortname, true, ['context' => context_system::instance()])
                . ' · '
                . format_string($a->name, true, ['context' => context_system::instance()]);
        }
    }

    $level = optional_param('level', '', PARAM_ALPHA);
    $eventtype = optional_param('eventtype', '', PARAM_ALPHANUMEXT);
    $userid = optional_param('userid', 0, PARAM_INT);
    $jobid = (string) preg_replace('/[^A-Za-z0-9_-]/', '', optional_param('jobid', '', PARAM_RAW_TRIMMED));
    $days = optional_param('days', 7, PARAM_INT);
    $errorsonly = optional_param('errorsonly', 0, PARAM_BOOL);
    $page = max(0, optional_param('page', 0, PARAM_INT));

    if (!in_array($level, array_merge([''], activity_logger::levels()), true)) {
        $level = '';
    }
    if (!in_array($days, [0, 1, 7, 30, 90], true)) {
        $days = 7;
    }

    \core\session\manager::write_close();

    $data = activity_logger::query_dashboard($assignmentids, [
        'level' => $level,
        'eventtype' => $eventtype,
        'userid' => $userid,
        'jobid' => $jobid,
        'days' => $days,
        'errorsonly' => $errorsonly,
        'page' => $page,
        'perpage' => 50,
    ], $assignmentlabels);

    echo json_encode([
        'now' => time(),
        'total' => $data['count'],
        'cards' => $data['cards'],
        'heartbeat' => $data['heartbeat'],
        'rows' => $data['rows'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$senderror(400, 'Unsupported poll mode');
