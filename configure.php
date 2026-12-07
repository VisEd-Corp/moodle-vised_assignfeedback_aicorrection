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

require_once(__DIR__ . '/bootstrap.php');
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

/**
 * Helper to read/write assign_plugin_config for assignfeedback_aicorrection.
 */
$getpluginconfig = static function(int $assignid, string $name, $default = null) use ($DB) {
    $val = $DB->get_field('assign_plugin_config', 'value', [
        'assignment' => $assignid,
        'plugin' => 'aicorrection',
        'subtype' => 'assignfeedback',
        'name' => $name,
    ], IGNORE_MISSING);
    return ($val === false || $val === null) ? $default : $val;
};

$setpluginconfig = static function(int $assignid, string $name, string $value) use ($DB): void {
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
?>
<div class="assignfeedback-aicorrection-queue-card p-4">
    <h3 class="h5 mb-3"><?php echo s(format_string($course->shortname . ' — ' . $assignment->name)); ?></h3>
    <p class="text-muted small mb-4"><?php echo s(get_string('submissionrequirements_desc', helper::COMPONENT)); ?></p>

    <form method="post" action="<?php echo $baseurl->out(false); ?>">
        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">

        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="form-check form-switch pt-2">
                    <input class="form-check-input" type="checkbox" id="aic_enabled" name="enabled" value="1" <?php echo $enabled === '1' ? 'checked' : ''; ?>>
                    <label class="form-check-label fw-semibold" for="aic_enabled">
                        <?php echo s(get_string('enabled', helper::COMPONENT)); ?>
                    </label>
                </div>
                <div class="form-text text-muted"><?php echo s(get_string('enabled_help', helper::COMPONENT)); ?></div>
            </div>

            <div class="col-md-4">
                <label class="form-label fw-semibold" for="aic_mode"><?php echo s(get_string('mode', helper::COMPONENT)); ?></label>
                <select id="aic_mode" name="mode" class="form-select">
                    <option value="supervised" <?php echo $mode === 'supervised' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('mode_supervised', helper::COMPONENT)); ?>
                    </option>
                    <option value="autocorrected" <?php echo $mode === 'autocorrected' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('mode_autocorrected', helper::COMPONENT)); ?>
                    </option>
                </select>
            </div>

            <div class="col-md-4">
                <label class="form-label fw-semibold" for="aic_promptmode"><?php echo s(get_string('promptmode', helper::COMPONENT)); ?></label>
                <select id="aic_promptmode" name="promptmode" class="form-select">
                    <option value="standard" <?php echo $promptmode === 'standard' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('promptmode_standard', helper::COMPONENT)); ?>
                    </option>
                    <option value="custom" <?php echo $promptmode === 'custom' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('promptmode_custom', helper::COMPONENT)); ?>
                    </option>
                </select>
            </div>
        </div>

        <div class="mb-4">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="aic_retryworkflow" name="retryworkflow" value="1" <?php echo $retryworkflow === '1' ? 'checked' : ''; ?>>
                <label class="form-check-label fw-semibold" for="aic_retryworkflow">
                    <?php echo s(get_string('retryworkflow', helper::COMPONENT)); ?>
                </label>
                <div class="form-text text-muted"><?php echo s(get_string('retryworkflow_desc', helper::COMPONENT)); ?></div>
            </div>
        </div>

        <!-- Standard Prompt Configuration -->
        <div id="assignfeedback-aicorrection-standard-section" style="<?php echo $promptmode === 'custom' ? 'display:none;' : ''; ?>">
            <hr class="my-4">
            <h4 class="h6 fw-bold mb-3"><?php echo s(get_string('promptmode_standard', helper::COMPONENT)); ?></h4>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="aic_institution"><?php echo s(get_string('institution', helper::COMPONENT)); ?></label>
                <input type="text" id="aic_institution" name="institution" class="form-control" maxlength="255"
                       value="<?php echo s((string) ($evaluationconfig['institution'] ?? 'vised')); ?>">
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="aic_additionalinstructions"><?php echo s(get_string('additionalinstructions', helper::COMPONENT)); ?></label>
                <textarea id="aic_additionalinstructions" name="additionalinstructions" class="form-control" rows="4"><?php echo s((string) ($evaluationconfig['additional_instructions'] ?? '')); ?></textarea>
                <div class="form-text text-muted"><?php echo s(get_string('additionalinstructions_help', helper::COMPONENT)); ?></div>
            </div>

            <label class="form-label fw-semibold"><?php echo s(get_string('standardpoints', helper::COMPONENT)); ?></label>
            <div class="form-text text-muted mb-2"><?php echo s(get_string('standardpoints_help', helper::COMPONENT)); ?></div>
            <div class="row g-2 mb-3">
                <?php foreach (evaluation_config::standard_section_fields() as $field => $canonical): ?>
                    <div class="col-6 col-md-2">
                        <label class="form-label small text-muted" for="aic_pts_<?php echo s($field); ?>">
                            <?php echo s(get_string('section_' . $field, helper::COMPONENT)); ?>
                        </label>
                        <input type="number" step="0.5" min="0" max="100"
                               id="aic_pts_<?php echo s($field); ?>"
                               name="points_<?php echo s($field); ?>"
                               class="form-control"
                               value="<?php echo s((string) ($itempoints[$canonical] ?? 0)); ?>">
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Custom Prompt Configuration -->
        <div id="assignfeedback-aicorrection-custom-section" style="<?php echo $promptmode === 'custom' ? '' : 'display:none;'; ?>">
            <hr class="my-4">
            <h4 class="h6 fw-bold mb-3"><?php echo s(get_string('promptmode_custom', helper::COMPONENT)); ?></h4>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="aic_projecttype"><?php echo s(get_string('projecttype', helper::COMPONENT)); ?></label>
                <input type="text" id="aic_projecttype" name="projecttype" class="form-control" maxlength="100"
                       value="<?php echo s((string) ($evaluationconfig['project_type'] ?? '')); ?>">
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="aic_evaluationobjective"><?php echo s(get_string('evaluationobjective', helper::COMPONENT)); ?></label>
                <textarea id="aic_evaluationobjective" name="evaluationobjective" class="form-control" rows="3"><?php echo s((string) ($evaluationconfig['evaluation_objective'] ?? '')); ?></textarea>
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="aic_correctioninstructions"><?php echo s(get_string('correctioninstructions', helper::COMPONENT)); ?></label>
                <textarea id="aic_correctioninstructions" name="correctioninstructions" class="form-control" rows="4"><?php echo s((string) ($evaluationconfig['correction_instructions'] ?? '')); ?></textarea>
            </div>

            <div class="mb-3">
                <label class="form-label fw-semibold" for="aic_rubricjson"><?php echo s(get_string('rubricjsonlabel', helper::COMPONENT)); ?></label>
                <textarea id="aic_rubricjson" name="rubricjson" class="form-control font-monospace" rows="6"><?php
                    echo s((string) json_encode(
                        $evaluationconfig['rubric'] ?? [],
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                    ));
                ?></textarea>
            </div>
        </div>

        <div class="mt-4 pt-2 border-top">
            <button type="submit" class="btn btn-primary"><?php echo s(get_string('savechanges')); ?></button>
        </div>
    </form>
</div>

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
<?php
echo $OUTPUT->footer();
