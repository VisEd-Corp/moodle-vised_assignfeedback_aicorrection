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
 * Teacher interface for correction simulations.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/bootstrap.php');
// phpcs:enable moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');

use assignfeedback_aicorrection\evaluation_config;
use assignfeedback_aicorrection\form\simulation_form;
use assignfeedback_aicorrection\activity_pages;
use assignfeedback_aicorrection\helper;
use assignfeedback_aicorrection\simulation_manager;

require_login();
$requestedcmid = optional_param('id', 0, PARAM_INT);
$missingnotice = false;
$cm = null;
if ($requestedcmid > 0) {
    $cm = get_coursemodule_from_id('assign', $requestedcmid, 0, false, IGNORE_MISSING);
    if (!$cm) {
        $missingnotice = true;
    }
}
$cmid = $cm ? (int) $cm->id : activity_pages::default_accessible_cmid((int) $USER->id);
if ($cmid <= 0) {
    $PAGE->set_context(context_system::instance());
    $PAGE->set_url(new moodle_url('/mod/assign/feedback/aicorrection/simulate.php'));
    $PAGE->set_pagelayout('standard');
    $PAGE->set_title(get_string('simulatecorrection', helper::COMPONENT));
    $PAGE->set_heading(get_string('pluginname', helper::COMPONENT));
    echo $OUTPUT->header();
    echo activity_pages::tabs(0, 'simulation');
    if ($missingnotice) {
        echo $OUTPUT->notification(get_string('missingassignment', helper::COMPONENT), 'warning', false);
    }
    echo $OUTPUT->notification(get_string('noaccessibleassignments', helper::COMPONENT), 'warning', false);
    echo $OUTPUT->footer();
    exit;
}
$simulationid = optional_param('simulationid', 0, PARAM_INT);

if (!$cm) {
    $cm = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
}
$course = get_course($cm->course);
$context = context_module::instance($cm->id);
$assignment = $DB->get_record('assign', ['id' => $cm->instance], '*', IGNORE_MISSING);
if (!$assignment) {
    redirect(
        new moodle_url('/mod/assign/feedback/aicorrection/simulate.php'),
        get_string('missingassignment', helper::COMPONENT),
        null,
        \core\output\notification::NOTIFY_WARNING
    );
}

require_login($course, false, $cm);
require_capability('mod/assign:grade', $context);

$PAGE->set_url(new moodle_url('/mod/assign/feedback/aicorrection/simulate.php', [
    'id' => $cmid,
    'simulationid' => $simulationid ?: null,
]));
$PAGE->set_context($context);
$PAGE->set_cm($cm, $course);
$PAGE->set_title(get_string('simulatecorrection', helper::COMPONENT));
$PAGE->set_heading(format_string($assignment->name));
$PAGE->navbar->add(get_string('simulatecorrection', helper::COMPONENT));

$form = new simulation_form(null, ['cmid' => $cmid]);
if ($form->is_cancelled()) {
    redirect(new moodle_url('/mod/assign/view.php', ['id' => $cmid]));
}

if ($data = $form->get_data()) {
    $simulation = simulation_manager::create(
        (int) $assignment->id,
        (int) $USER->id,
        (int) $context->id,
        (int) $data->samplepdf
    );
    redirect(new moodle_url('/mod/assign/feedback/aicorrection/simulate.php', [
        'id' => $cmid,
        'simulationid' => $simulation->id,
    ]));
}

$simulation = null;
if ($simulationid > 0) {
    $simulation = $DB->get_record('assignfeedback_aicorrection_sim', [
        'id' => $simulationid,
        'assignment' => $assignment->id,
    ], '*', IGNORE_MISSING);
}

echo $OUTPUT->header();
echo activity_pages::tabs($cmid, 'simulation');
if ($missingnotice) {
    echo $OUTPUT->notification(get_string('missingassignment', helper::COMPONENT), 'warning', false);
}
echo activity_pages::assignment_selector($cmid, '/mod/assign/feedback/aicorrection/simulate.php', false);
echo $OUTPUT->heading(get_string('simulatecorrection', helper::COMPONENT));
echo $OUTPUT->notification(get_string('simulationnotice', helper::COMPONENT), 'info', false);

if ($simulation) {
    $statuskey = 'simulationstatus_' . $simulation->status;
    $status = get_string_manager()->string_exists($statuskey, helper::COMPONENT)
        ? get_string($statuskey, helper::COMPONENT)
        : s($simulation->status);

    $criteria = [];
    $decodedcriteria = json_decode((string) $simulation->itemscores, true);
    if (is_array($decodedcriteria)) {
        foreach ($decodedcriteria as $criterion) {
            if (!is_array($criterion)) {
                continue;
            }
            $criteria[] = [
                'name' => (string) ($criterion['name'] ?? $criterion['criterion_id'] ?? ''),
                'score' => isset($criterion['score'])
                    ? format_float((float) $criterion['score'], 2, true)
                    : '—',
                'maximum' => isset($criterion['max_score'])
                    ? format_float((float) $criterion['max_score'], 2, true)
                    : '—',
                'feedback' => (string) ($criterion['feedback'] ?? ''),
                'hasfeedback' => !empty($criterion['feedback']),
            ];
        }
    }

    $pending = in_array($simulation->status, ['queued', 'awaitingcorrection'], true);
    echo $OUTPUT->render_from_template('assignfeedback_aicorrection/simulation', [
        'status' => $status,
        'statusclass' => $simulation->status === 'failed'
            ? 'danger'
            : ($simulation->status === 'completed' ? 'success' : 'secondary'),
        'pending' => $pending,
        'completed' => $simulation->status === 'completed',
        'failed' => $simulation->status === 'failed',
        'error' => (string) $simulation->errormessage,
        'hasscore' => $simulation->grade100 !== null,
        'score' => $simulation->grade100 === null
            ? ''
            : format_float((float) $simulation->grade100, 1, true),
        'hasfeedback' => !empty($simulation->feedbackhtml),
        'feedback' => empty($simulation->feedbackhtml)
            ? ''
            : format_text($simulation->feedbackhtml, FORMAT_HTML, ['noclean' => false]),
        'hascriteria' => !empty($criteria),
        'criteria' => $criteria,
        'configjson' => json_encode(
            json_decode($simulation->configsnapshot, true),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ),
        'jobid' => s((string) $simulation->jobid),
        'confighash' => s((string) $simulation->confighash),
        'serviceconfighash' => s((string) $simulation->serviceconfighash),
        'runtimefingerprint' => s((string) $simulation->runtimefingerprint),
        'approvalhash' => s((string) $simulation->approvalhash),
        'processingtime' => $simulation->processingtime === null
            ? ''
            : format_float((float) $simulation->processingtime, 2, true),
        'hasprocessingtime' => $simulation->processingtime !== null,
    ]);

    if ($pending) {
        $reloadurl = new moodle_url('/mod/assign/feedback/aicorrection/simulate.php', [
            'id' => $cmid,
            'simulationid' => $simulation->id,
        ]);
        $PAGE->requires->js_init_code(
            'window.setTimeout(function() { window.location.replace('
                . json_encode($reloadurl->out(false)) . '); }, 5000);'
        );
    }
}

$config = evaluation_config::for_assignment((int) $assignment->id);
echo $OUTPUT->heading(get_string('savedconfiguration', helper::COMPONENT), 3);
echo html_writer::tag(
    'pre',
    s((string) json_encode(
        evaluation_config::to_payload($config),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    )),
    ['class' => 'border rounded bg-light p-3 overflow-auto']
);

echo $OUTPUT->heading(get_string('newsimulation', helper::COMPONENT), 3);
$form->display();
echo $OUTPUT->footer();
