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
 * Privacy provider for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Declares what this plugin stores locally and what it sends to the service.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \mod_assign\privacy\assignfeedback_provider {

    /**
     * Describe the data held and transmitted.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'assignfeedback_aicorrection',
            [
                'grade' => 'privacy:metadata:assignfeedback_aicorrection:grade',
                'grade100' => 'privacy:metadata:assignfeedback_aicorrection:grade100',
                'feedbackhtml' => 'privacy:metadata:assignfeedback_aicorrection:feedbackhtml',
                'itemscores' => 'privacy:metadata:assignfeedback_aicorrection:itemscores',
                'reviewedby' => 'privacy:metadata:assignfeedback_aicorrection:reviewedby',
                'reviewedat' => 'privacy:metadata:assignfeedback_aicorrection:reviewedat',
                'timecreated' => 'privacy:metadata:assignfeedback_aicorrection:timecreated',
                'timemodified' => 'privacy:metadata:assignfeedback_aicorrection:timemodified',
            ],
            'privacy:metadata:assignfeedback_aicorrection'
        );

        $collection->add_database_table(
            'assignfeedback_aicsim',
            [
                'userid' => 'privacy:metadata:assignfeedback_aicsim:userid',
                'feedbackhtml' => 'privacy:metadata:assignfeedback_aicsim:feedbackhtml',
                'itemscores' => 'privacy:metadata:assignfeedback_aicsim:itemscores',
                'timecreated' => 'privacy:metadata:assignfeedback_aicsim:timecreated',
                'timemodified' => 'privacy:metadata:assignfeedback_aicsim:timemodified',
            ],
            'privacy:metadata:assignfeedback_aicsim'
        );

        $collection->add_database_table(
            'assignfeedback_ailog',
            [
                'userid' => 'privacy:metadata:assignfeedback_ailog:userid',
                'actorid' => 'privacy:metadata:assignfeedback_ailog:actorid',
                'message' => 'privacy:metadata:assignfeedback_ailog:message',
                'detailsjson' => 'privacy:metadata:assignfeedback_ailog:detailsjson',
                'timecreated' => 'privacy:metadata:assignfeedback_ailog:timecreated',
            ],
            'privacy:metadata:assignfeedback_ailog'
        );

        $collection->add_subsystem_link(
            'core_files',
            [],
            'privacy:metadata:assignfeedback_aicsim:samplefile'
        );

        // The submission leaves Moodle, so it has to be declared as an external
        // recipient even though the service anonymises PII before the document
        // reaches the language model.
        $collection->add_external_location_link(
            'aicorrectionservice',
            [
                'fileurl' => 'privacy:metadata:aicorrectionservice:fileurl',
                'studentname' => 'privacy:metadata:aicorrectionservice:studentname',
                'studentid' => 'privacy:metadata:aicorrectionservice:studentid',
                'studentemail' => 'privacy:metadata:aicorrectionservice:studentemail',
            ],
            'privacy:metadata:aicorrectionservice'
        );

        return $collection;
    }

    /**
     * Export the correction stored for a grade.
     *
     * @param \assign $assign
     * @param \stdClass $user
     * @param \stdClass $grade
     * @param array $exportdata
     * @param array $subcontext
     * @return void
     */
    public static function export_feedback_user_data(
        \assign $assign,
        \stdClass $user,
        \stdClass $grade,
        array $exportdata,
        array $subcontext
    ) {
        global $DB;

        $correction = $DB->get_record(
            'assignfeedback_aicorrection',
            ['grade' => $grade->id]
        );
        if (empty($correction)) {
            return;
        }

        writer::with_context($assign->get_context())->export_data(
            array_merge($subcontext, [get_string('pluginname', 'assignfeedback_aicorrection')]),
            (object) [
                'grade100' => $correction->grade100,
                'feedbackhtml' => $correction->feedbackhtml,
                'itemscores' => $correction->itemscores,
                'status' => $correction->status,
                'reviewedby' => $correction->reviewedby,
                'reviewedat' => empty($correction->reviewedat)
                    ? null
                    : \core_privacy\local\request\transform::datetime($correction->reviewedat),
                'timecreated' => \core_privacy\local\request\transform::datetime($correction->timecreated),
                'timemodified' => \core_privacy\local\request\transform::datetime($correction->timemodified),
            ]
        );
    }

    /**
     * Delete every correction for an assignment context.
     *
     * @param \assign $assign
     * @return void
     */
    public static function delete_feedback_for_context(\assign $assign) {
        global $DB;
        $assignmentid = (int) $assign->get_instance()->id;
        $DB->delete_records(
            'assignfeedback_aicorrection',
            ['assignment' => $assignmentid]
        );
        $DB->delete_records('assignfeedback_aicsim', ['assignment' => $assignmentid]);
        $DB->delete_records('assignfeedback_ailog', ['assignment' => $assignmentid]);
        get_file_storage()->delete_area_files(
            $assign->get_context()->id,
            'assignfeedback_aicorrection',
            \assignfeedback_aicorrection\simulation_manager::FILEAREA
        );
    }

    /**
     * Delete the correction attached to a single grade.
     *
     * @param \assign $assign
     * @param \stdClass $grade
     * @return void
     */
    public static function delete_feedback_for_grade(\assign $assign, \stdClass $grade) {
        global $DB;
        $DB->delete_records('assignfeedback_aicorrection', ['grade' => $grade->id]);
    }

    /**
     * Delete corrections for a set of grades.
     *
     * @param \assign $assign
     * @param array $userids
     * @return void
     */
    public static function delete_feedback_for_grades(\assign $assign, array $userids) {
        global $DB;

        if (empty($userids)) {
            return;
        }

        [$sql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['assignment'] = $assign->get_instance()->id;

        $DB->delete_records_select(
            'assignfeedback_ailog',
            "assignment = :assignment AND userid $sql",
            $params
        );

        $gradeids = $DB->get_fieldset_select(
            'assign_grades',
            'id',
            "assignment = :assignment AND userid $sql",
            $params
        );

        if (empty($gradeids)) {
            return;
        }

        [$gradesql, $gradeparams] = $DB->get_in_or_equal($gradeids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(
            'assignfeedback_aicorrection',
            "grade $gradesql",
            $gradeparams
        );
    }
}
