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
 * AI correction feedback plugin.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Publish the score and feedback as soon as the service returns them.
 */
define('ASSIGNFEEDBACK_AICORRECTION_MODE_AUTO', 'autocorrected');

/**
 * Hold the result for a teacher to review before the student sees it.
 */
define('ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED', 'supervised');

/**
 * Library class for the AI correction feedback plugin.
 *
 * Grading authority note: this plugin stores and displays the Score returned by
 * the service for one Attempt. It does not decide pass/fail, Letter Grade or
 * GPA — those come from the Program's Grade Range — and it does not combine
 * Attempts. The service is explicit about this and never sends those fields.
 */
class assign_feedback_aicorrection extends assign_feedback_plugin {

    /**
     * Get the name of the plugin, as shown in the UI.
     *
     * @return string
     */
    public function get_name() {
        return get_string('pluginname', 'assignfeedback_aicorrection');
    }

    /**
     * Per-assignment settings shown when editing the assignment.
     *
     * @param MoodleQuickForm $mform
     * @return void
     */
    public function get_settings(MoodleQuickForm $mform) {
        global $OUTPUT, $PAGE;

        $storedmode = $this->get_config('mode');
        $sitepublicationmode = (string) get_config(
            'assignfeedback_aicorrection',
            'defaultpublicationmode'
        );
        $default = $storedmode ?: (
            $sitepublicationmode === ASSIGNFEEDBACK_AICORRECTION_MODE_AUTO
                ? ASSIGNFEEDBACK_AICORRECTION_MODE_AUTO
                : ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED
        );

        $assignmentid = $this->assignment->has_instance()
            ? (int) $this->assignment->get_instance()->id
            : 0;
        $evaluationconfig = $assignmentid > 0
            ? \assignfeedback_aicorrection\evaluation_config::for_assignment($assignmentid)
            : \assignfeedback_aicorrection\evaluation_config::defaults();

        $options = [
            ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED =>
                get_string('mode_supervised', 'assignfeedback_aicorrection'),
            ASSIGNFEEDBACK_AICORRECTION_MODE_AUTO =>
                get_string('mode_autocorrected', 'assignfeedback_aicorrection'),
        ];

        $mform->addElement(
            'select',
            'assignfeedback_aicorrection_mode',
            get_string('mode', 'assignfeedback_aicorrection'),
            $options
        );
        $mform->addHelpButton(
            'assignfeedback_aicorrection_mode',
            'mode',
            'assignfeedback_aicorrection'
        );
        $mform->setDefault('assignfeedback_aicorrection_mode', $default);
        $mform->hideIf(
            'assignfeedback_aicorrection_mode',
            'assignfeedback_aicorrection_enabled',
            'notchecked'
        );

        $mform->addElement(
            'static',
            'assignfeedback_aicorrection_submissionrequirements',
            get_string('submissionrequirements', 'assignfeedback_aicorrection'),
            get_string('submissionrequirements_desc', 'assignfeedback_aicorrection')
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_submissionrequirements',
            'assignfeedback_aicorrection_enabled',
            'notchecked'
        );

        $retryworkflow = $this->get_config('retryworkflow');
        $mform->addElement(
            'advcheckbox',
            'assignfeedback_aicorrection_retryworkflow',
            get_string('retryworkflow', 'assignfeedback_aicorrection'),
            get_string('retryworkflow_desc', 'assignfeedback_aicorrection')
        );
        $mform->setDefault(
            'assignfeedback_aicorrection_retryworkflow',
            $retryworkflow === false ? 1 : (int) $retryworkflow
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_retryworkflow',
            'assignfeedback_aicorrection_enabled',
            'notchecked'
        );

        $mform->addElement(
            'select',
            'assignfeedback_aicorrection_promptmode',
            get_string('promptmode', 'assignfeedback_aicorrection'),
            [
                \assignfeedback_aicorrection\evaluation_config::MODE_STANDARD =>
                    get_string('promptmode_standard', 'assignfeedback_aicorrection'),
                \assignfeedback_aicorrection\evaluation_config::MODE_CUSTOM =>
                    get_string('promptmode_custom', 'assignfeedback_aicorrection'),
            ]
        );
        $mform->addHelpButton(
            'assignfeedback_aicorrection_promptmode',
            'promptmode',
            'assignfeedback_aicorrection'
        );
        $mform->setDefault(
            'assignfeedback_aicorrection_promptmode',
            $evaluationconfig['prompt_mode']
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_promptmode',
            'assignfeedback_aicorrection_enabled',
            'notchecked'
        );

        // Standard-mode configuration. The six fields mirror the canonical
        // paper sections understood by ai-correction and keep their order.
        $mform->addElement(
            'text',
            'assignfeedback_aicorrection_institution',
            get_string('institution', 'assignfeedback_aicorrection'),
            ['maxlength' => 255, 'size' => 40]
        );
        $mform->setType('assignfeedback_aicorrection_institution', PARAM_TEXT);
        $mform->setDefault(
            'assignfeedback_aicorrection_institution',
            $evaluationconfig['institution'] ?? 'vised'
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_institution',
            'assignfeedback_aicorrection_promptmode',
            'neq',
            \assignfeedback_aicorrection\evaluation_config::MODE_STANDARD
        );

        $mform->addElement(
            'textarea',
            'assignfeedback_aicorrection_additionalinstructions',
            get_string('additionalinstructions', 'assignfeedback_aicorrection'),
            ['rows' => 5, 'maxlength' => 20000, 'class' => 'w-100']
        );
        $mform->addHelpButton(
            'assignfeedback_aicorrection_additionalinstructions',
            'additionalinstructions',
            'assignfeedback_aicorrection'
        );
        $mform->setType('assignfeedback_aicorrection_additionalinstructions', PARAM_RAW);
        $mform->setDefault(
            'assignfeedback_aicorrection_additionalinstructions',
            $evaluationconfig['additional_instructions'] ?? ''
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_additionalinstructions',
            'assignfeedback_aicorrection_promptmode',
            'neq',
            \assignfeedback_aicorrection\evaluation_config::MODE_STANDARD
        );

        $pointelements = [];
        foreach (\assignfeedback_aicorrection\evaluation_config::standard_section_fields()
                as $field => $canonical) {
            $name = 'assignfeedback_aicorrection_points_' . $field;
            $pointelements[] = $mform->createElement(
                'text',
                $name,
                get_string('section_' . $field, 'assignfeedback_aicorrection'),
                [
                    'size' => 4,
                    'maxlength' => 6,
                    'aria-label' => get_string('section_' . $field, 'assignfeedback_aicorrection'),
                ]
            );
            $mform->setType($name, PARAM_FLOAT);
            $mform->setDefault($name, $evaluationconfig['item_points'][$canonical] ?? 0);
        }
        $mform->addGroup(
            $pointelements,
            'assignfeedback_aicorrection_standardpoints',
            get_string('standardpoints', 'assignfeedback_aicorrection'),
            [' '],
            false
        );
        $mform->addHelpButton(
            'assignfeedback_aicorrection_standardpoints',
            'standardpoints',
            'assignfeedback_aicorrection'
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_standardpoints',
            'assignfeedback_aicorrection_promptmode',
            'neq',
            \assignfeedback_aicorrection\evaluation_config::MODE_STANDARD
        );

        // Custom-mode text fields. The rubric itself is an accessible editor
        // backed by a JSON hidden field, initialized below by the AMD module.
        $mform->addElement(
            'text',
            'assignfeedback_aicorrection_projecttype',
            get_string('projecttype', 'assignfeedback_aicorrection'),
            ['maxlength' => 100, 'size' => 50]
        );
        $mform->setType('assignfeedback_aicorrection_projecttype', PARAM_TEXT);
        $mform->setDefault(
            'assignfeedback_aicorrection_projecttype',
            $evaluationconfig['project_type'] ?? ''
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_projecttype',
            'assignfeedback_aicorrection_promptmode',
            'neq',
            \assignfeedback_aicorrection\evaluation_config::MODE_CUSTOM
        );

        $mform->addElement(
            'textarea',
            'assignfeedback_aicorrection_evaluationobjective',
            get_string('evaluationobjective', 'assignfeedback_aicorrection'),
            ['rows' => 4, 'maxlength' => 5000, 'class' => 'w-100']
        );
        $mform->setType('assignfeedback_aicorrection_evaluationobjective', PARAM_RAW);
        $mform->setDefault(
            'assignfeedback_aicorrection_evaluationobjective',
            $evaluationconfig['evaluation_objective'] ?? ''
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_evaluationobjective',
            'assignfeedback_aicorrection_promptmode',
            'neq',
            \assignfeedback_aicorrection\evaluation_config::MODE_CUSTOM
        );

        $mform->addElement(
            'textarea',
            'assignfeedback_aicorrection_correctioninstructions',
            get_string('correctioninstructions', 'assignfeedback_aicorrection'),
            ['rows' => 5, 'maxlength' => 20000, 'class' => 'w-100']
        );
        $mform->setType('assignfeedback_aicorrection_correctioninstructions', PARAM_RAW);
        $mform->setDefault(
            'assignfeedback_aicorrection_correctioninstructions',
            $evaluationconfig['correction_instructions'] ?? ''
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_correctioninstructions',
            'assignfeedback_aicorrection_promptmode',
            'neq',
            \assignfeedback_aicorrection\evaluation_config::MODE_CUSTOM
        );

        $rubricjson = json_encode(
            $evaluationconfig['rubric'] ?? [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $mform->addElement(
            'hidden',
            'assignfeedback_aicorrection_rubricjson',
            $rubricjson ?: '[]'
        );
        $mform->setType('assignfeedback_aicorrection_rubricjson', PARAM_RAW);

        $rubriceditor = $OUTPUT->render_from_template(
            'assignfeedback_aicorrection/rubric_editor',
            ['maxcriteria' => \assignfeedback_aicorrection\evaluation_config::MAX_CRITERIA]
        );
        $mform->addElement(
            'static',
            'assignfeedback_aicorrection_rubriceditor',
            get_string('rubric', 'assignfeedback_aicorrection'),
            $rubriceditor
        );
        $mform->hideIf(
            'assignfeedback_aicorrection_rubriceditor',
            'assignfeedback_aicorrection_promptmode',
            'neq',
            \assignfeedback_aicorrection\evaluation_config::MODE_CUSTOM
        );

        $PAGE->requires->js_call_amd('assignfeedback_aicorrection/configuration', 'init', [[
            'maxCriteria' => \assignfeedback_aicorrection\evaluation_config::MAX_CRITERIA,
            'labels' => [
                'criterion' => get_string('criterion', 'assignfeedback_aicorrection'),
                'criterionid' => get_string('criterionid', 'assignfeedback_aicorrection'),
                'criterionname' => get_string('criterionname', 'assignfeedback_aicorrection'),
                'criteriondescription' => get_string('criteriondescription', 'assignfeedback_aicorrection'),
                'criterionweight' => get_string('criterionweight', 'assignfeedback_aicorrection'),
                'removecriterion' => get_string('removecriterion', 'assignfeedback_aicorrection'),
                'moveup' => get_string('moveup', 'assignfeedback_aicorrection'),
                'movedown' => get_string('movedown', 'assignfeedback_aicorrection'),
                'maxcriteria' => get_string(
                    'error_rubrictoomany',
                    'assignfeedback_aicorrection',
                    \assignfeedback_aicorrection\evaluation_config::MAX_CRITERIA
                ),
                'weighttotal' => get_string('weighttotal', 'assignfeedback_aicorrection'),
                'confirmbaseline' => get_string('confirmbaseline', 'assignfeedback_aicorrection'),
            ],
        ]]);

        if ($assignmentid > 0) {
            $queueurl = new moodle_url(
                '/mod/assign/feedback/aicorrection/queue.php',
                ['id' => $this->assignment->get_course_module()->id]
            );
            $mform->addElement(
                'static',
                'assignfeedback_aicorrection_queue',
                get_string('activitytab_queue', 'assignfeedback_aicorrection'),
                html_writer::link(
                    $queueurl,
                    get_string('openqueuemonitor', 'assignfeedback_aicorrection'),
                    ['class' => 'btn btn-primary']
                ) . html_writer::div(
                    get_string('openqueuemonitor_desc', 'assignfeedback_aicorrection'),
                    'form-text text-muted mt-2'
                )
            );
            $mform->hideIf(
                'assignfeedback_aicorrection_queue',
                'assignfeedback_aicorrection_enabled',
                'notchecked'
            );

            $simulateurl = new moodle_url(
                '/mod/assign/feedback/aicorrection/simulate.php',
                ['id' => $this->assignment->get_course_module()->id]
            );
            $mform->addElement(
                'static',
                'assignfeedback_aicorrection_simulate',
                get_string('simulatecorrection', 'assignfeedback_aicorrection'),
                html_writer::link(
                    $simulateurl,
                    get_string('opensimulator', 'assignfeedback_aicorrection'),
                    ['class' => 'btn btn-outline-primary']
                ) . html_writer::div(
                    get_string('simulatecorrection_desc', 'assignfeedback_aicorrection'),
                    'form-text text-muted mt-2'
                )
            );
            $mform->hideIf(
                'assignfeedback_aicorrection_simulate',
                'assignfeedback_aicorrection_enabled',
                'notchecked'
            );

            $logsurl = new moodle_url(
                '/mod/assign/feedback/aicorrection/logs.php',
                ['id' => $this->assignment->get_course_module()->id]
            );
            $mform->addElement(
                'static',
                'assignfeedback_aicorrection_logs',
                get_string('activitytab_logs', 'assignfeedback_aicorrection'),
                html_writer::link(
                    $logsurl,
                    get_string('openlogs', 'assignfeedback_aicorrection'),
                    ['class' => 'btn btn-outline-secondary']
                ) . html_writer::div(
                    get_string('openlogs_desc', 'assignfeedback_aicorrection'),
                    'form-text text-muted mt-2'
                )
            );
            $mform->hideIf(
                'assignfeedback_aicorrection_logs',
                'assignfeedback_aicorrection_enabled',
                'notchecked'
            );
        }
    }

    /**
     * Persist the per-assignment settings.
     *
     * @param stdClass $data
     * @return bool
     */
    public function save_settings(stdClass $data) {
        global $DB;

        if (isset($data->assignfeedback_aicorrection_mode)) {
            $this->set_config('mode', $data->assignfeedback_aicorrection_mode);
        }

        $retryworkflow = !empty($data->assignfeedback_aicorrection_retryworkflow);
        $this->set_config('retryworkflow', $retryworkflow ? 1 : 0);

        // When selected, make Moodle's native attempt workflow match the two
        // review actions exposed by this plugin. The teacher can opt out and
        // manage these core settings manually.
        if (!empty($data->assignfeedback_aicorrection_enabled)
                && $retryworkflow
                && $this->assignment->has_instance()) {
            $instance = $this->assignment->get_instance();
            $DB->update_record('assign', (object) [
                'id' => $instance->id,
                'maxattempts' => ASSIGN_UNLIMITED_ATTEMPTS,
                'attemptreopenmethod' => ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL,
                'timemodified' => time(),
            ]);
            $instance->maxattempts = ASSIGN_UNLIMITED_ATTEMPTS;
            $instance->attemptreopenmethod = ASSIGN_ATTEMPT_REOPEN_METHOD_MANUAL;
        }

        $config = \assignfeedback_aicorrection\evaluation_config::from_form($data);
        $errors = \assignfeedback_aicorrection\evaluation_config::validate($config);
        if (!empty($errors)) {
            $this->set_error(implode(' ', $errors));
            return false;
        }

        $this->set_config('promptmode', $config['prompt_mode']);
        $this->set_config('additionalinstructions', $config['additional_instructions'] ?? '');
        $this->set_config('institution', $config['institution'] ?? 'vised');
        $this->set_config('itempoints', json_encode($config['item_points'] ?? []));
        $this->set_config('projecttype', $config['project_type'] ?? '');
        $this->set_config('evaluationobjective', $config['evaluation_objective'] ?? '');
        $this->set_config('correctioninstructions', $config['correction_instructions'] ?? '');
        $this->set_config(
            'rubricjson',
            json_encode(
                $config['rubric'] ?? [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )
        );
        return true;
    }

    /**
     * The stored correction for a grade, if any.
     *
     * @param int $gradeid
     * @return stdClass|false
     */
    public function get_correction($gradeid) {
        global $DB;
        return $DB->get_record(
            'assignfeedback_aicorrection',
            ['grade' => $gradeid],
            '*',
            IGNORE_MISSING
        );
    }

    /**
     * Whether there is nothing worth showing for this grade.
     *
     * Returning true keeps an empty row out of the submission summary table.
     *
     * @param stdClass $grade
     * @return bool
     */
    public function is_empty(stdClass $grade) {
        $correction = $this->get_correction($grade->id);
        return empty($correction);
    }

    /**
     * Short form shown in the grading table.
     *
     * @param stdClass $grade
     * @param bool $showviewlink Set to true to add a link to the full view.
     * @return string
     */
    public function view_summary(stdClass $grade, &$showviewlink) {
        $correction = $this->get_correction($grade->id);
        if (empty($correction)) {
            return '';
        }

        $isteacher = has_capability('mod/assign:grade', $this->assignment->get_context());

        // A supervised result is private until a teacher explicitly publishes
        // it. Teachers still get the status and full review surface.
        if (!$isteacher
                && $correction->status === 'completed'
                && $this->publication_mode() === ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED) {
            $showviewlink = false;
            return html_writer::span(
                get_string('status_awaitingreview', 'assignfeedback_aicorrection'),
                'badge bg-warning text-dark'
            );
        }

        $showviewlink = $isteacher || !empty($correction->feedbackhtml);

        if ($correction->status === 'failed') {
            return html_writer::span(
                get_string('status_failed', 'assignfeedback_aicorrection'),
                'badge bg-danger'
            );
        }

        if ($correction->grade100 === null) {
            return html_writer::span(
                get_string(
                    'status_' . $correction->status,
                    'assignfeedback_aicorrection'
                ),
                'badge bg-secondary'
            );
        }

        return get_string(
            'scoreof',
            'assignfeedback_aicorrection',
            (object) ['score' => (int) round($correction->grade100)]
        );
    }

    /**
     * Full feedback view.
     *
     * @param stdClass $grade
     * @return string
     */
    public function view(stdClass $grade) {
        $correction = $this->get_correction($grade->id);
        if (empty($correction)) {
            return get_string('nofeedbackyet', 'assignfeedback_aicorrection');
        }

        $isteacher = has_capability('mod/assign:grade', $this->assignment->get_context());
        if (!$isteacher
                && $correction->status === 'completed'
                && $this->publication_mode() === ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED) {
            return html_writer::div(
                get_string('awaitingreviewstudent', 'assignfeedback_aicorrection'),
                'alert alert-info'
            );
        }

        $counting = \assignfeedback_aicorrection\helper::best_grade100(
            (int) $this->assignment->get_instance()->id,
            (int) $grade->userid
        );

        return $this->render_correction($correction, $counting, $isteacher, (int) $grade->userid);
    }

    /**
     * Add an AI review panel to Moodle's standard grading form.
     *
     * @param stdClass|null $grade
     * @param MoodleQuickForm $mform
     * @param stdClass $data
     * @param int $userid
     * @return bool
     */
    public function get_form_elements_for_user($grade, MoodleQuickForm $mform, stdClass $data, $userid) {
        global $PAGE;

        if (empty($grade)) {
            return false;
        }

        $correction = $this->get_correction($grade->id);
        if (empty($correction)) {
            return false;
        }

        $counting = \assignfeedback_aicorrection\helper::best_grade100(
            (int) $this->assignment->get_instance()->id,
            (int) $userid
        );

        $mform->addElement('header', 'assignfeedback_aicorrection_reviewheader', $this->get_name());
        $mform->setExpanded('assignfeedback_aicorrection_reviewheader', true);
        $mform->addElement(
            'static',
            'assignfeedback_aicorrection_review',
            '',
            $this->render_correction($correction, $counting, true, (int) $userid)
        );

        $hasreviewactions = $correction->status === 'completed'
            && $this->publication_mode() === ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED;
        $canrecorrect = in_array($correction->status, ['completed', 'published', 'failed'], true);

        if ($hasreviewactions) {
            $mform->addElement(
                'advcheckbox',
                'assignfeedback_aicorrection_useaiscore',
                get_string('useaiscore', 'assignfeedback_aicorrection')
            );
            $mform->setDefault('assignfeedback_aicorrection_useaiscore', 1);
            $mform->addElement(
                'hidden',
                'assignfeedback_aicorrection_reviewaction',
                'publish'
            );
            $mform->setType('assignfeedback_aicorrection_reviewaction', PARAM_ALPHA);
            $mform->addElement(
                'static',
                'assignfeedback_aicorrection_reviewactions',
                '',
                html_writer::div(
                    html_writer::tag('button',
                        get_string('publishreviewedbutton', 'assignfeedback_aicorrection'), [
                            'type' => 'button',
                            'class' => 'btn btn-primary',
                            'data-ai-review-action' => 'publish',
                        ])
                    . ' '
                    . html_writer::tag('button',
                        get_string('publishretrybutton', 'assignfeedback_aicorrection'), [
                            'type' => 'button',
                            'class' => 'btn btn-outline-primary',
                            'data-ai-review-action' => 'retry',
                        ]),
                    'd-flex flex-wrap gap-2'
                )
            );

        }

        if ($canrecorrect) {
            $mform->addElement(
                'hidden',
                'assignfeedback_aicorrection_recorrect',
                0
            );
            $mform->setType('assignfeedback_aicorrection_recorrect', PARAM_BOOL);
            $mform->addElement(
                'static',
                'assignfeedback_aicorrection_recorrectaction',
                '',
                html_writer::tag(
                    'button',
                    get_string('requestrecorrectionbutton', 'assignfeedback_aicorrection'),
                    [
                        'type' => 'button',
                        'class' => 'btn btn-outline-secondary',
                        'data-ai-review-action' => 'recorrect',
                    ]
                ) . html_writer::div(
                    get_string('requestrecorrection_desc', 'assignfeedback_aicorrection'),
                    'form-text text-muted mt-2'
                )
            );
        }

        if ($hasreviewactions || $canrecorrect) {
            $PAGE->requires->js_call_amd('assignfeedback_aicorrection/review', 'init', [[
                'publishLabel' => get_string('publishreviewedbutton', 'assignfeedback_aicorrection'),
                'retryLabel' => get_string('publishretrybutton', 'assignfeedback_aicorrection'),
                'recorrectLabel' => get_string('requestrecorrectionbutton', 'assignfeedback_aicorrection'),
                'confirmRecorrection' => get_string('confirmrecorrection', 'assignfeedback_aicorrection'),
            ]]);
        }

        return true;
    }

    /**
     * Whether a teacher requested an AI workflow action.
     *
     * @param stdClass $grade
     * @param stdClass $data
     * @return bool
     */
    public function is_feedback_modified(stdClass $grade, stdClass $data) {
        return in_array(
            $data->assignfeedback_aicorrection_reviewaction ?? '',
            ['publish', 'retry'],
            true
        )
            || !empty($data->assignfeedback_aicorrection_publishreviewed)
            || !empty($data->assignfeedback_aicorrection_recorrect);
    }

    /**
     * Apply teacher review actions from the standard grading form.
     *
     * @param stdClass $grade
     * @param stdClass $data
     * @return bool
     */
    public function save(stdClass $grade, stdClass $data) {
        global $DB, $USER;

        $correction = $this->get_correction($grade->id);
        if (empty($correction)) {
            return true;
        }

        $reviewaction = $data->assignfeedback_aicorrection_reviewaction ?? '';
        if (empty($reviewaction) && !empty($data->assignfeedback_aicorrection_publishreviewed)) {
            $reviewaction = 'publish';
        }

        if (in_array($reviewaction, ['publish', 'retry'], true)
                && $correction->grade100 !== null) {
            if (!empty($data->assignfeedback_aicorrection_useaiscore)) {
                $maxgrade = (float) $this->assignment->get_instance()->grade;
                if ($maxgrade > 0) {
                    // Objects are reference-like in PHP. mod_assign reads this
                    // same formdata object after plugin saves and publishes it.
                    $data->mark = round((float) $correction->grade100 / 100 * $maxgrade, 5);
                }
            }

            $DB->update_record('assignfeedback_aicorrection', (object) [
                'id' => $correction->id,
                'status' => 'published',
                'reviewedby' => (int) $USER->id,
                'reviewedat' => time(),
                'timemodified' => time(),
            ]);

            if ($reviewaction === 'retry') {
                // mod_assign consumes this later in the same save request and
                // creates the next attempt through its native workflow.
                $data->addattempt = 1;
                \assignfeedback_aicorrection\activity_logger::record(
                    'retry_allowed',
                    'The teacher published the feedback and allowed another attempt.',
                    [
                        'assignment' => (int) $grade->assignment,
                        'userid' => (int) $grade->userid,
                        'actorid' => (int) $USER->id,
                        'gradeid' => (int) $grade->id,
                        'attemptnumber' => (int) $grade->attemptnumber,
                        'jobid' => (string) $correction->jobid,
                    ]
                );
            } else {
                // Closing the assessment must also close the submission itself.
                // This is Moodle's native lock, so the student UI hides Edit /
                // Remove submission and direct requests are rejected as well.
                $this->assignment->lock_submission((int) $grade->userid);
                \assignfeedback_aicorrection\activity_logger::record(
                    'review_published',
                    'The teacher published the review and closed the assessment.',
                    [
                        'assignment' => (int) $grade->assignment,
                        'userid' => (int) $grade->userid,
                        'actorid' => (int) $USER->id,
                        'gradeid' => (int) $grade->id,
                        'attemptnumber' => (int) $grade->attemptnumber,
                        'jobid' => (string) $correction->jobid,
                    ]
                );
            }
        }

        if (!empty($data->assignfeedback_aicorrection_recorrect)) {
            $submission = $DB->get_record('assign_submission', [
                'assignment' => $grade->assignment,
                'userid' => $grade->userid,
                'attemptnumber' => $grade->attemptnumber,
            ], '*', IGNORE_MISSING);

            if ($submission) {
                $config = \assignfeedback_aicorrection\evaluation_config::for_assignment(
                    (int) $grade->assignment
                );
                \core\task\manager::queue_adhoc_task(
                    \assignfeedback_aicorrection\task\submit_correction::instance(
                        (int) $submission->id,
                        $config,
                        true
                    ),
                    true
                );
                $DB->update_record('assignfeedback_aicorrection', (object) [
                    'id' => $correction->id,
                    'status' => 'queued',
                    'jobid' => null,
                    'grade100' => null,
                    'feedbackhtml' => null,
                    'itemscores' => null,
                    'errormessage' => null,
                    'reviewedby' => null,
                    'reviewedat' => null,
                    'timemodified' => time(),
                ]);
                \assignfeedback_aicorrection\activity_logger::record(
                    'recorrection_requested',
                    'The teacher queued this attempt for a new AI correction.',
                    [
                        'assignment' => (int) $grade->assignment,
                        'userid' => (int) $grade->userid,
                        'actorid' => (int) $USER->id,
                        'gradeid' => (int) $grade->id,
                        'submissionid' => (int) $submission->id,
                        'attemptnumber' => (int) $grade->attemptnumber,
                    ]
                );
            }
        }

        return true;
    }

    /**
     * Text copied into the gradebook comment.
     *
     * Deliberately plain and short: the gradebook shows this inline, and the
     * full HTML feedback lives in the assignment.
     *
     * @param stdClass $grade
     * @return string
     */
    public function text_for_gradebook(stdClass $grade) {
        $correction = $this->get_correction($grade->id);
        if (empty($correction) || $correction->grade100 === null) {
            return '';
        }

        // The best Score across Attempts, not this Attempt's — this text sits
        // next to the gradebook number, so showing a different figure beside it
        // would read as a discrepancy.
        $counting = \assignfeedback_aicorrection\helper::best_grade100(
            (int) $this->assignment->get_instance()->id,
            (int) $grade->userid
        );

        return get_string(
            'scoreof',
            'assignfeedback_aicorrection',
            (object) ['score' => (int) round($counting ?? (float) $correction->grade100)]
        );
    }

    /**
     * The short gradebook text is plain text.
     *
     * @param stdClass $grade
     * @return int
     */
    public function format_for_gradebook(stdClass $grade) {
        return FORMAT_PLAIN;
    }

    /**
     * Remove all data when the assignment is deleted.
     *
     * @return bool
     */
    public function delete_instance() {
        global $DB;
        $assignmentid = (int) $this->assignment->get_instance()->id;
        $DB->delete_records(
            'assignfeedback_aicorrection',
            ['assignment' => $assignmentid]
        );
        $DB->delete_records('assignfeedback_aicsim', ['assignment' => $assignmentid]);
        $DB->delete_records('assignfeedback_ailog', ['assignment' => $assignmentid]);
        get_file_storage()->delete_area_files(
            $this->assignment->get_context()->id,
            'assignfeedback_aicorrection',
            \assignfeedback_aicorrection\simulation_manager::FILEAREA
        );
        return true;
    }

    /**
     * Effective publication mode for this assignment.
     *
     * @return string
     */
    private function publication_mode(): string {
        return $this->get_config('mode') ?: ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED;
    }

    /**
     * Render the dedicated correction surface shared by both roles.
     *
     * @param stdClass $correction
     * @param float|null $counting
     * @param bool $isteacher
     * @param int $userid owner of the grade being displayed
     * @return string
     */
    private function render_correction(
        stdClass $correction,
        ?float $counting,
        bool $isteacher,
        int $userid = 0
    ): string {
        global $OUTPUT, $USER;

        $supervisedreview = $correction->status === 'completed'
            && $this->publication_mode() === ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED;
        $statuskey = $supervisedreview ? 'status_awaitingreview' : 'status_' . $correction->status;
        $status = get_string_manager()->string_exists($statuskey, 'assignfeedback_aicorrection')
            ? get_string($statuskey, 'assignfeedback_aicorrection')
            : s($correction->status);

        $statusclasses = [
            'failed' => 'danger',
            'published' => 'success',
            'completed' => 'info',
            'queued' => 'secondary',
            'awaitingcorrection' => 'secondary',
            'invalidated' => 'secondary',
        ];

        $items = [];
        if (!empty($correction->itemscores)) {
            $decoded = json_decode($correction->itemscores, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $name = $item['name'] ?? $item['original_item_title']
                        ?? $item['canonical_item'] ?? $item['criterion_id'] ?? $item['item'] ?? '';
                    $score = $item['score_points'] ?? $item['score'] ?? $item['score_100'] ?? null;
                    $maximum = $item['max_points'] ?? $item['max_score'] ?? null;
                    $items[] = [
                        'name' => s((string) $name),
                        'score' => $score === null ? '—' : format_float((float) $score, 2, true),
                        'maximum' => $maximum === null ? '—' : format_float((float) $maximum, 2, true),
                        'feedback' => isset($item['feedback'])
                            ? format_text((string) $item['feedback'], FORMAT_PLAIN)
                            : '',
                        'hasfeedback' => !empty($item['feedback']),
                    ];
                }
            }
        }

        $snapshot = !empty($correction->configsnapshot)
            ? json_decode($correction->configsnapshot, true)
            : [];
        $promptmode = is_array($snapshot) && ($snapshot['prompt_mode'] ?? '') === 'custom'
            ? get_string('promptmode_custom', 'assignfeedback_aicorrection')
            : get_string('promptmode_standard', 'assignfeedback_aicorrection');

        $hasdifferentbest = $counting !== null
            && $correction->grade100 !== null
            && (int) round($counting) !== (int) round((float) $correction->grade100);

        $disclosure = $this->publication_mode() === ASSIGNFEEDBACK_AICORRECTION_MODE_AUTO
            ? 'aidisclosure'
            : 'aidisclosuresupervised';

        $retryworkflow = $this->get_config('retryworkflow');
        $retryenabled = $retryworkflow === false || !empty($retryworkflow);
        $canresubmit = !$isteacher
            && $userid > 0
            && (int) $USER->id === $userid
            && $correction->status === 'published'
            && $retryenabled
            && has_capability('mod/assign:submit', $this->assignment->get_context())
            && $this->assignment->submissions_open($userid);
        $resubmiturl = $canresubmit
            ? new moodle_url('/mod/assign/view.php', [
                'id' => $this->assignment->get_course_module()->id,
                'action' => 'editsubmission',
            ])
            : null;

        return $OUTPUT->render_from_template('assignfeedback_aicorrection/correction', [
            'status' => $status,
            'statusclass' => $statusclasses[$correction->status] ?? 'secondary',
            'ispending' => in_array($correction->status, ['queued', 'awaitingcorrection'], true),
            'pendingmessage' => get_string('pendingmessage', 'assignfeedback_aicorrection'),
            'isawaitingreview' => $supervisedreview,
            'reviewreadymessage' => get_string('reviewreadymessage', 'assignfeedback_aicorrection'),
            'haserror' => $correction->status === 'failed',
            'error' => format_text((string) ($correction->errormessage ?? ''), FORMAT_PLAIN),
            'hasscore' => $correction->grade100 !== null,
            'score' => $correction->grade100 === null
                ? ''
                : format_float((float) $correction->grade100, 1, true),
            'hasdifferentbest' => $hasdifferentbest,
            'countingscore' => $counting === null ? '' : format_float($counting, 1, true),
            'countingscoremessage' => $counting === null ? '' : get_string(
                'countingscore',
                'assignfeedback_aicorrection',
                (object) ['score' => format_float($counting, 1, true)]
            ),
            'hasfeedback' => !empty($correction->feedbackhtml),
            'feedback' => empty($correction->feedbackhtml)
                ? ''
                : format_text($correction->feedbackhtml, FORMAT_HTML, ['noclean' => false]),
            'hasitems' => !empty($items),
            'items' => $items,
            'promptmode' => $promptmode,
            'isteacher' => $isteacher,
            'confighash' => !empty($correction->confighash)
                ? substr((string) $correction->confighash, 0, 12)
                : '',
            'hasconfighash' => !empty($correction->confighash),
            'correctedon' => !empty($correction->timemodified)
                ? userdate($correction->timemodified)
                : '',
            'disclosure' => get_string($disclosure, 'assignfeedback_aicorrection'),
            'canresubmit' => $canresubmit,
            'resubmiturl' => $resubmiturl ? $resubmiturl->out(false) : '',
        ]);
    }
}
