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
 * Dedicated Assignment Configuration tab for AI Correction.
 * Scoped so each teacher can only view and configure assignments in their own courses.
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

use assignfeedback_aicorrection\activity_pages;
use assignfeedback_aicorrection\evaluation_config;
use assignfeedback_aicorrection\helper;
use assignfeedback_aicorrection\queue_manager;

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
    $PAGE->set_url(new moodle_url('/mod/assign/feedback/aicorrection/configure.php'));
    $PAGE->set_pagelayout('standard');
    $PAGE->set_title(get_string('activitytab_configuration', helper::COMPONENT));
    $PAGE->set_heading(get_string('pluginname', helper::COMPONENT));
    echo $OUTPUT->header();
    echo activity_pages::tabs(0, 'configuration');
    if ($missingnotice) {
        echo $OUTPUT->notification(get_string('missingassignment', helper::COMPONENT), 'warning', false);
    }
    echo $OUTPUT->notification(get_string('noaccessibleassignments', helper::COMPONENT), 'warning', false);
    echo $OUTPUT->footer();
    exit;
}

if (!$cm) {
    $cm = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
}
$course = get_course($cm->course);
$context = context_module::instance($cm->id);
$assignment = $DB->get_record('assign', ['id' => $cm->instance], '*', IGNORE_MISSING);
if (!$assignment) {
    $fallbackcmid = activity_pages::default_accessible_cmid((int) $USER->id);
    redirect(
        new moodle_url('/mod/assign/feedback/aicorrection/configure.php', $fallbackcmid > 0 && $fallbackcmid !== $cmid ? ['id' => $fallbackcmid] : []),
        get_string('missingassignment', helper::COMPONENT),
        null,
        \core\output\notification::NOTIFY_WARNING
    );
}

require_login($course, false, $cm);
require_capability('mod/assign:grade', $context);

$baseurl = new moodle_url('/mod/assign/feedback/aicorrection/configure.php', ['id' => $cmid]);
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_cm($cm, $course);
$PAGE->set_title(get_string('activitytab_configuration', helper::COMPONENT));
$PAGE->set_heading(format_string($assignment->name));
$PAGE->navbar->add(get_string('activitytab_configuration', helper::COMPONENT));

// Helper to read/write assign_plugin_config for assignfeedback_aicorrection.
$getpluginconfig = static function (int $assignid, string $name, $default = null) use ($DB) {
    $val = $DB->get_field('assign_plugin_config', 'value', [
        'assignment' => $assignid,
        'plugin' => 'aicorrection',
        'subtype' => 'assignfeedback',
        'name' => $name,
    ], IGNORE_MISSING);
    return ($val === false || $val === null) ? $default : $val;
};

$setpluginconfig = static function (int $assignid, string $name, string $value) use ($DB): void {
    $existing = $DB->get_record('assign_plugin_config', [
        'assignment' => $assignid,
        'plugin' => 'aicorrection',
        'subtype' => 'assignfeedback',
        'name' => $name,
    ], '*', IGNORE_MISSING);
    if ($existing) {
        $existing->value = $value;
        $DB->update_record('assign_plugin_config', $existing);
    } else {
        $DB->insert_record('assign_plugin_config', (object) [
            'assignment' => $assignid,
            'plugin' => 'aicorrection',
            'subtype' => 'assignfeedback',
            'name' => $name,
            'value' => $value,
        ]);
    }
};

$formerrors = [];
if (data_submitted() && confirm_sesskey()) {
    $enabled = optional_param('enabled', 0, PARAM_BOOL) ? '1' : '0';
    $mode = optional_param('mode', 'supervised', PARAM_ALPHA);
    if (!in_array($mode, ['supervised', 'autocorrected'], true)) {
        $mode = 'supervised';
    }
    $retryworkflow = optional_param('retryworkflow', 0, PARAM_BOOL) ? '1' : '0';

    $defaultpts = evaluation_config::default_item_points();
    $formdata = (object) [
        'assignfeedback_aicorrection_promptmode' => optional_param('promptmode', 'standard', PARAM_ALPHA),
        'assignfeedback_aicorrection_institution' => optional_param('institution', 'vised', PARAM_TEXT),
        'assignfeedback_aicorrection_additionalinstructions' => optional_param('additionalinstructions', '', PARAM_RAW),
        'assignfeedback_aicorrection_points_title' => optional_param('points_title', $defaultpts['Title'], PARAM_FLOAT),
        'assignfeedback_aicorrection_points_abstract' => optional_param('points_abstract', $defaultpts['Abstract'], PARAM_FLOAT),
        'assignfeedback_aicorrection_points_introduction' => optional_param('points_introduction', $defaultpts['Introduction'], PARAM_FLOAT),
        'assignfeedback_aicorrection_points_development' => optional_param('points_development', $defaultpts['Development and Analysis'], PARAM_FLOAT),
        'assignfeedback_aicorrection_points_conclusion' => optional_param('points_conclusion', $defaultpts['Conclusion'], PARAM_FLOAT),
        'assignfeedback_aicorrection_points_references' => optional_param('points_references', $defaultpts['References'], PARAM_FLOAT),
        'assignfeedback_aicorrection_projecttype' => optional_param('projecttype', '', PARAM_TEXT),
        'assignfeedback_aicorrection_evaluationobjective' => optional_param('evaluationobjective', '', PARAM_RAW),
        'assignfeedback_aicorrection_correctioninstructions' => optional_param('correctioninstructions', '', PARAM_RAW),
        'assignfeedback_aicorrection_rubricjson' => optional_param('rubricjson', '[]', PARAM_RAW),
    ];

    $evalconfig = evaluation_config::from_form($formdata);
    $formerrors = evaluation_config::validate($evalconfig);

    if (empty($formerrors)) {
        $setpluginconfig((int) $assignment->id, 'enabled', $enabled);
        $setpluginconfig((int) $assignment->id, 'mode', $mode);
        $setpluginconfig((int) $assignment->id, 'retryworkflow', $retryworkflow);
        $setpluginconfig((int) $assignment->id, 'promptmode', $evalconfig['prompt_mode']);
        $setpluginconfig((int) $assignment->id, 'institution', $evalconfig['institution'] ?? 'vised');
        $setpluginconfig((int) $assignment->id, 'additionalinstructions', $evalconfig['additional_instructions'] ?? '');
        $setpluginconfig((int) $assignment->id, 'itempoints', json_encode($evalconfig['item_points'] ?? []));
        $setpluginconfig((int) $assignment->id, 'projecttype', $evalconfig['project_type'] ?? '');
        $setpluginconfig((int) $assignment->id, 'evaluationobjective', $evalconfig['evaluation_objective'] ?? '');
        $setpluginconfig((int) $assignment->id, 'correctioninstructions', $evalconfig['correction_instructions'] ?? '');
        $setpluginconfig(
            (int) $assignment->id,
            'rubricjson',
            json_encode($evalconfig['rubric'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        if ($enabled === '1' && $retryworkflow === '1') {
            $DB->update_record('assign', (object) [
                'id' => $assignment->id,
                'maxattempts' => ASSIGN_UNLIMITED_ATTEMPTS,
                'attemptreopenmethod' => ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL,
                'timemodified' => time(),
            ]);
        }

        redirect(
            $baseurl,
            get_string('changessaved'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
}

$enabled = (string) $getpluginconfig((int) $assignment->id, 'enabled', (string) get_config(helper::COMPONENT, 'default'));
$mode = (string) $getpluginconfig(
    (int) $assignment->id,
    'mode',
    helper::default_publication_mode()
);
$retryworkflow = (string) $getpluginconfig((int) $assignment->id, 'retryworkflow', '1');
$evaluationconfig = evaluation_config::for_assignment((int) $assignment->id);
$promptmode = $evaluationconfig['prompt_mode'] ?? 'standard';
$itempoints = $evaluationconfig['item_points'] ?? [];

echo $OUTPUT->header();
echo activity_pages::tabs($cmid, 'configuration');
if ($missingnotice) {
    echo $OUTPUT->notification(get_string('missingassignment', helper::COMPONENT), 'warning', false);
}
echo activity_pages::assignment_selector($cmid, '/mod/assign/feedback/aicorrection/configure.php', false);
echo $OUTPUT->notification(get_string('configindividualnotice', helper::COMPONENT), 'info', false);

if (!empty($formerrors)) {
    echo $OUTPUT->notification(implode('<br>', array_map('s', $formerrors)), 'error', false);
}

$headingtitle = s(format_string($course->shortname . ' — ' . $assignment->name));
$desctext = s(get_string('submissionrequirements_desc', helper::COMPONENT));
$enabledchecked = $enabled === '1' ? ' checked' : '';
$modesupselected = $mode === 'supervised' ? ' selected' : '';
$modeautoselected = $mode === 'autocorrected' ? ' selected' : '';
$promptstdselected = $promptmode === 'standard' ? ' selected' : '';
$promptcstselected = $promptmode === 'custom' ? ' selected' : '';
$retrychecked = $retryworkflow === '1' ? ' checked' : '';
$stdstyle = $promptmode === 'custom' ? 'display:none;' : '';
$cststyle = $promptmode === 'custom' ? '' : 'display:none;';

echo '<div class="assignfeedback-aicorrection-queue-card p-4">';
echo '<h3 class="h5 mb-3">' . $headingtitle . '</h3>';
echo '<p class="text-muted small mb-4">' . $desctext . '</p>';
echo '<form method="post" action="' . $baseurl->out(false) . '">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';

echo '<div class="row g-3 mb-4">';
echo '<div class="col-md-4"><div class="form-check form-switch pt-2">';
echo '<input class="form-check-input" type="checkbox" id="aic_enabled" name="enabled" value="1"' . $enabledchecked . '>';
echo '<label class="form-check-label fw-semibold" for="aic_enabled">'
    . s(get_string('enabled', helper::COMPONENT)) . '</label>';
echo '</div><div class="form-text text-muted">' . s(get_string('enabled_help', helper::COMPONENT)) . '</div></div>';

echo '<div class="col-md-4">';
echo '<label class="form-label fw-semibold" for="aic_mode">' . s(get_string('mode', helper::COMPONENT)) . '</label>';
echo '<select id="aic_mode" name="mode" class="form-select">';
echo '<option value="supervised"' . $modesupselected . '>'
    . s(get_string('mode_supervised', helper::COMPONENT)) . '</option>';
echo '<option value="autocorrected"' . $modeautoselected . '>'
    . s(get_string('mode_autocorrected', helper::COMPONENT)) . '</option>';
echo '</select></div>';

echo '<div class="col-md-4">';
echo '<label class="form-label fw-semibold" for="aic_promptmode">'
    . s(get_string('promptmode', helper::COMPONENT)) . '</label>';
echo '<select id="aic_promptmode" name="promptmode" class="form-select">';
echo '<option value="standard"' . $promptstdselected . '>'
    . s(get_string('promptmode_standard', helper::COMPONENT)) . '</option>';
echo '<option value="custom"' . $promptcstselected . '>'
    . s(get_string('promptmode_custom', helper::COMPONENT)) . '</option>';
echo '</select></div>';
echo '</div>';

echo '<div class="mb-4"><div class="form-check">';
echo '<input class="form-check-input" type="checkbox" id="aic_retryworkflow" name="retryworkflow" value="1"'
    . $retrychecked . '>';
echo '<label class="form-check-label fw-semibold" for="aic_retryworkflow">'
    . s(get_string('retryworkflow', helper::COMPONENT)) . '</label>';
echo '<div class="form-text text-muted">' . s(get_string('retryworkflow_desc', helper::COMPONENT)) . '</div>';
echo '</div></div>';

// Standard prompt configuration.
echo '<div id="assignfeedback-aicorrection-standard-section" style="' . $stdstyle . '">';
echo '<hr class="my-4"><h4 class="h6 fw-bold mb-3">'
    . s(get_string('promptmode_standard', helper::COMPONENT)) . '</h4>';
echo '<div class="mb-3">';
echo '<label class="form-label fw-semibold" for="aic_institution">'
    . s(get_string('institution', helper::COMPONENT)) . '</label>';
echo '<input type="text" id="aic_institution" name="institution" class="form-control" maxlength="255" value="'
    . s((string) ($evaluationconfig['institution'] ?? 'vised')) . '">';
echo '</div>';

echo '<div class="mb-3">';
echo '<label class="form-label fw-semibold" for="aic_additionalinstructions">'
    . s(get_string('additionalinstructions', helper::COMPONENT)) . '</label>';
echo '<textarea id="aic_additionalinstructions" name="additionalinstructions" class="form-control" rows="4">'
    . s((string) ($evaluationconfig['additional_instructions'] ?? '')) . '</textarea>';
echo '<div class="form-text text-muted">'
    . s(get_string('additionalinstructions_help', helper::COMPONENT)) . '</div>';
echo '</div>';

echo '<label class="form-label fw-semibold">' . s(get_string('standardpoints', helper::COMPONENT)) . '</label>';
echo '<div class="form-text text-muted mb-2">'
    . s(get_string('standardpoints_help', helper::COMPONENT)) . '</div>';
echo '<div class="row g-2 mb-3">';
foreach (evaluation_config::standard_section_fields() as $field => $canonical) {
    echo '<div class="col-6 col-md-2">';
    echo '<label class="form-label small text-muted" for="aic_pts_' . s($field) . '">'
        . s(get_string('section_' . $field, helper::COMPONENT)) . '</label>';
    echo '<input type="number" step="0.5" min="0" max="100" id="aic_pts_' . s($field) . '" '
        . 'name="points_' . s($field) . '" class="form-control" value="'
        . s((string) ($itempoints[$canonical] ?? 0)) . '">';
    echo '</div>';
}
echo '</div></div>';

// Custom prompt configuration.
echo '<div id="assignfeedback-aicorrection-custom-section" style="' . $cststyle . '">';
echo '<hr class="my-4"><h4 class="h6 fw-bold mb-3">'
    . s(get_string('promptmode_custom', helper::COMPONENT)) . '</h4>';
echo '<div class="mb-3">';
echo '<label class="form-label fw-semibold" for="aic_projecttype">'
    . s(get_string('projecttype', helper::COMPONENT)) . '</label>';
echo '<input type="text" id="aic_projecttype" name="projecttype" class="form-control" maxlength="100" value="'
    . s((string) ($evaluationconfig['project_type'] ?? '')) . '">';
echo '</div>';

echo '<div class="mb-3">';
echo '<label class="form-label fw-semibold" for="aic_evaluationobjective">'
    . s(get_string('evaluationobjective', helper::COMPONENT)) . '</label>';
echo '<textarea id="aic_evaluationobjective" name="evaluationobjective" class="form-control" rows="3">'
    . s((string) ($evaluationconfig['evaluation_objective'] ?? '')) . '</textarea>';
echo '</div>';

echo '<div class="mb-3">';
echo '<label class="form-label fw-semibold" for="aic_correctioninstructions">'
    . s(get_string('correctioninstructions', helper::COMPONENT)) . '</label>';
echo '<textarea id="aic_correctioninstructions" name="correctioninstructions" class="form-control" rows="4">'
    . s((string) ($evaluationconfig['correction_instructions'] ?? '')) . '</textarea>';
echo '</div>';

$rubricpretty = s((string) json_encode(
    $evaluationconfig['rubric'] ?? [],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
));
echo '<div class="mb-3">';
echo '<label class="form-label fw-semibold" for="aic_rubricjson">'
    . s(get_string('rubricjsonlabel', helper::COMPONENT)) . '</label>';
echo '<textarea id="aic_rubricjson" name="rubricjson" class="form-control font-monospace" rows="6">'
    . $rubricpretty . '</textarea>';
echo '</div></div>';

echo '<div class="mt-4 pt-2 border-top">';
echo '<button type="submit" class="btn btn-primary">' . s(get_string('savechanges')) . '</button>';
echo '</div></form></div>';

echo <<<'SCRIPT'
<script>
(function() {
    const modeSel = document.getElementById('aic_promptmode');
    const stdSec = document.getElementById('assignfeedback-aicorrection-standard-section');
    const cstSec = document.getElementById('assignfeedback-aicorrection-custom-section');
    if (modeSel && stdSec && cstSec) {
        modeSel.addEventListener('change', () => {
            if (modeSel.value === 'custom') {
                stdSec.style.display = 'none';
                cstSec.style.display = '';
            } else {
                stdSec.style.display = '';
                cstSec.style.display = 'none';
            }
        });
    }
})();
</script>
SCRIPT;

echo $OUTPUT->footer();
