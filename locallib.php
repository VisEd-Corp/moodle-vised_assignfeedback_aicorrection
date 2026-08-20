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
        $default = $this->get_config('mode') ?: ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED;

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
    }

    /**
     * Persist the per-assignment settings.
     *
     * @param stdClass $data
     * @return bool
     */
    public function save_settings(stdClass $data) {
        if (isset($data->assignfeedback_aicorrection_mode)) {
            $this->set_config('mode', $data->assignfeedback_aicorrection_mode);
        }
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

        // Only offer the full view once there is feedback to read.
        $showviewlink = !empty($correction->feedbackhtml);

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

        if ($correction->status === 'failed') {
            return html_writer::div(
                format_text($correction->errormessage ?? '', FORMAT_PLAIN),
                'alert alert-danger'
            );
        }

        $out = '';

        if ($correction->grade100 !== null) {
            $out .= html_writer::tag(
                'p',
                html_writer::tag('strong', get_string('score', 'assignfeedback_aicorrection') . ': ') .
                get_string(
                    'scoreof',
                    'assignfeedback_aicorrection',
                    (object) ['score' => (int) round($correction->grade100)]
                )
            );
        }

        // The gradebook carries the best Score among this Student's Attempts,
        // which need not be this one. Without saying so, the number above reads
        // as the Assignment's contribution to the Course Grade when it is not.
        $counting = \assignfeedback_aicorrection\helper::best_grade100(
            (int) $this->assignment->get_instance()->id,
            (int) $grade->userid
        );
        if ($counting !== null
                && $correction->grade100 !== null
                && (int) round($counting) !== (int) round((float) $correction->grade100)) {
            $out .= html_writer::div(
                get_string(
                    'countingscore',
                    'assignfeedback_aicorrection',
                    (object) ['score' => (int) round($counting)]
                ),
                'alert alert-info'
            );
        }

        if (!empty($correction->feedbackhtml)) {
            // The service returns HTML it composed itself; clean it rather than
            // trusting it, since it originates outside Moodle.
            $out .= html_writer::div(
                format_text($correction->feedbackhtml, FORMAT_HTML, ['noclean' => false]),
                'assignfeedback_aicorrection_feedback'
            );
        }

        // Disclosure is not optional: the student is entitled to know the
        // assessment was machine-produced, and whether a human reviewed it.
        $mode = $this->get_config('mode') ?: ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED;
        $disclosure = $mode === ASSIGNFEEDBACK_AICORRECTION_MODE_AUTO
            ? 'aidisclosure'
            : 'aidisclosuresupervised';
        $out .= html_writer::div(
            get_string($disclosure, 'assignfeedback_aicorrection'),
            'text-muted small mt-2'
        );

        return $out;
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
     * Remove all data when the assignment is deleted.
     *
     * @return bool
     */
    public function delete_instance() {
        global $DB;
        $DB->delete_records(
            'assignfeedback_aicorrection',
            ['assignment' => $this->assignment->get_instance()->id]
        );
        return true;
    }
}
