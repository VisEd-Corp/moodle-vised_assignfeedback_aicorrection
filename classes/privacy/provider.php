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

use assignfeedback_aicorrection\simulation_manager;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_assign\privacy\assign_plugin_request_data;
use mod_assign\privacy\useridlist;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/assign/locallib.php');

/**
 * Declares what this plugin stores locally and what it sends to the service.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \mod_assign\privacy\assignfeedback_provider,
    \mod_assign\privacy\assignfeedback_user_provider {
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
            'assignfeedback_aicorrection_sim',
            [
                'userid' => 'privacy:metadata:assignfeedback_aicorrection_sim:userid',
                'feedbackhtml' => 'privacy:metadata:assignfeedback_aicorrection_sim:feedbackhtml',
                'itemscores' => 'privacy:metadata:assignfeedback_aicorrection_sim:itemscores',
                'timecreated' => 'privacy:metadata:assignfeedback_aicorrection_sim:timecreated',
                'timemodified' => 'privacy:metadata:assignfeedback_aicorrection_sim:timemodified',
            ],
            'privacy:metadata:assignfeedback_aicorrection_sim'
        );

        $collection->add_database_table(
            'assignfeedback_aicorrection_log',
            [
                'userid' => 'privacy:metadata:assignfeedback_aicorrection_log:userid',
                'actorid' => 'privacy:metadata:assignfeedback_aicorrection_log:actorid',
                'message' => 'privacy:metadata:assignfeedback_aicorrection_log:message',
                'detailsjson' => 'privacy:metadata:assignfeedback_aicorrection_log:detailsjson',
                'timecreated' => 'privacy:metadata:assignfeedback_aicorrection_log:timecreated',
            ],
            'privacy:metadata:assignfeedback_aicorrection_log'
        );

        $collection->add_subsystem_link(
            'core_files',
            [],
            'privacy:metadata:assignfeedback_aicorrection_sim:samplefile'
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
     * Collect assignment module contexts where this user appears in simulations or logs
     * even without an assign_grades row.
     *
     * @param int $userid
     * @param contextlist $contextlist
     * @return void
     */
    public static function get_context_for_userid_within_feedback(int $userid, contextlist $contextlist) {
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
                  JOIN {assignfeedback_aicorrection_sim} sim ON sim.assignment = cm.instance
                 WHERE sim.userid = :userid";
        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $userid,
        ]);

        $logsql = "SELECT ctx.id
                     FROM {context} ctx
                     JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                     JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
                     JOIN {assignfeedback_aicorrection_log} l ON l.assignment = cm.instance
                    WHERE l.userid = :userid OR l.actorid = :actorid";
        $contextlist->add_from_sql($logsql, [
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $userid,
            'actorid' => $userid,
        ]);
    }

    /**
     * Collect student user IDs reviewed or acted upon by the given teacher ID.
     *
     * @param useridlist $useridlist
     * @return void
     */
    public static function get_student_user_ids(useridlist $useridlist) {
        $teacherid = (int) $useridlist->get_teacherid();
        $assignid = (int) $useridlist->get_assignid();

        $sql = "SELECT DISTINCT g.userid
                  FROM {assign_grades} g
                  JOIN {assignfeedback_aicorrection} c ON c.grade = g.id
                 WHERE c.assignment = :assignment
                   AND c.reviewedby = :teacherid";
        $useridlist->add_from_sql($sql, [
            'assignment' => $assignid,
            'teacherid' => $teacherid,
        ]);

        $logsql = "SELECT DISTINCT l.userid
                     FROM {assignfeedback_aicorrection_log} l
                    WHERE l.assignment = :assignment
                      AND l.actorid = :teacherid
                      AND l.userid IS NOT NULL
                      AND l.userid > 0";
        $useridlist->add_from_sql($logsql, [
            'assignment' => $assignid,
            'teacherid' => $teacherid,
        ]);
    }

    /**
     * Collect user IDs stored in simulations and operational logs within the assignment context.
     *
     * @param userlist $userlist
     * @return void
     */
    public static function get_userids_from_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }

        $params = [
            'cmid' => $context->instanceid,
        ];

        $simsql = "SELECT sim.userid
                     FROM {assignfeedback_aicorrection_sim} sim
                     JOIN {course_modules} cm ON cm.instance = sim.assignment AND cm.id = :cmid
                     JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'";
        $userlist->add_from_sql('userid', $simsql, $params);

        $logusersql = "SELECT l.userid
                         FROM {assignfeedback_aicorrection_log} l
                         JOIN {course_modules} cm ON cm.instance = l.assignment AND cm.id = :cmid
                         JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
                        WHERE l.userid IS NOT NULL";
        $userlist->add_from_sql('userid', $logusersql, $params);

        $logactorsql = "SELECT l.actorid
                          FROM {assignfeedback_aicorrection_log} l
                          JOIN {course_modules} cm ON cm.instance = l.assignment AND cm.id = :cmid
                          JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
                         WHERE l.actorid IS NOT NULL";
        $userlist->add_from_sql('actorid', $logactorsql, $params);
    }

    /**
     * Export the correction, simulations, sample files, and logs stored for a user/grade.
     *
     * @param assign_plugin_request_data $exportdata
     * @return void
     */
    public static function export_feedback_user_data(assign_plugin_request_data $exportdata) {
        global $DB;

        $context = $exportdata->get_context();
        $assignid = (int) $exportdata->get_assignid();
        $grade = $exportdata->get_pluginobject();
        $subcontext = $exportdata->get_subcontext();
        $pluginpath = array_merge($subcontext, [get_string('pluginname', 'assignfeedback_aicorrection')]);
        $writer = writer::with_context($context);

        if ($grade && !empty($grade->id)) {
            $correction = $DB->get_record(
                'assignfeedback_aicorrection',
                ['grade' => $grade->id],
                '*',
                IGNORE_MISSING
            );
            if ($correction) {
                $writer->export_data(
                    $pluginpath,
                    (object) [
                        'grade100' => $correction->grade100,
                        'feedbackhtml' => $correction->feedbackhtml,
                        'itemscores' => $correction->itemscores,
                        'status' => $correction->status,
                        'reviewedby' => $correction->reviewedby,
                        'reviewedat' => empty($correction->reviewedat)
                            ? null
                            : transform::datetime($correction->reviewedat),
                        'timecreated' => transform::datetime($correction->timecreated),
                        'timemodified' => transform::datetime($correction->timemodified),
                    ]
                );
            }
        }

        $targetuser = $exportdata->get_user();
        $userid = $targetuser ? (int) $targetuser->id : ($grade && !empty($grade->userid) ? (int) $grade->userid : 0);
        if ($userid <= 0) {
            return;
        }

        $simulations = $DB->get_records(
            'assignfeedback_aicorrection_sim',
            ['assignment' => $assignid, 'userid' => $userid],
            'id ASC'
        );
        foreach ($simulations as $sim) {
            $simpath = array_merge(
                $pluginpath,
                [get_string('privacy:path:simulations', 'assignfeedback_aicorrection'), (string) $sim->id]
            );
            $writer->export_data(
                $simpath,
                (object) [
                    'status' => $sim->status,
                    'grade100' => $sim->grade100,
                    'feedbackhtml' => $sim->feedbackhtml,
                    'itemscores' => $sim->itemscores,
                    'errormessage' => $sim->errormessage,
                    'confighash' => $sim->confighash,
                    'timecreated' => transform::datetime($sim->timecreated),
                    'timemodified' => transform::datetime($sim->timemodified),
                ]
            );
            $writer->export_area_files(
                $simpath,
                'assignfeedback_aicorrection',
                simulation_manager::FILEAREA,
                (int) $sim->id
            );
        }

        $logs = $DB->get_records_select(
            'assignfeedback_aicorrection_log',
            'assignment = :assignment AND (userid = :userid OR actorid = :actorid)',
            ['assignment' => $assignid, 'userid' => $userid, 'actorid' => $userid],
            'timecreated ASC, id ASC'
        );
        if (!empty($logs)) {
            $exportedlogs = [];
            foreach ($logs as $log) {
                $exportedlogs[] = (object) [
                    'level' => $log->level,
                    'eventtype' => $log->eventtype,
                    'userid' => $log->userid,
                    'actorid' => $log->actorid,
                    'gradeid' => $log->gradeid,
                    'submissionid' => $log->submissionid,
                    'attemptnumber' => $log->attemptnumber,
                    'jobid' => $log->jobid,
                    'message' => $log->message,
                    'timecreated' => transform::datetime($log->timecreated),
                ];
            }
            $writer->export_data(
                array_merge($pluginpath, [get_string('privacy:path:logs', 'assignfeedback_aicorrection')]),
                (object) ['events' => $exportedlogs]
            );
        }
    }

    /**
     * Delete all plugin data and simulation files for an assignment context.
     *
     * @param assign_plugin_request_data $requestdata
     * @return void
     */
    public static function delete_feedback_for_context(assign_plugin_request_data $requestdata) {
        global $DB;

        $assignmentid = (int) $requestdata->get_assignid();
        $DB->delete_records('assignfeedback_aicorrection', ['assignment' => $assignmentid]);
        $DB->delete_records('assignfeedback_aicorrection_sim', ['assignment' => $assignmentid]);
        $DB->delete_records('assignfeedback_aicorrection_log', ['assignment' => $assignmentid]);
        get_file_storage()->delete_area_files(
            $requestdata->get_context()->id,
            'assignfeedback_aicorrection',
            simulation_manager::FILEAREA
        );
    }

    /**
     * Delete the correction and logs attached to a single grade, plus user simulations/logs if supplied.
     *
     * @param assign_plugin_request_data $requestdata
     * @return void
     */
    public static function delete_feedback_for_grade(assign_plugin_request_data $requestdata) {
        global $DB;

        $grade = $requestdata->get_pluginobject();
        if ($grade && !empty($grade->id)) {
            $DB->delete_records('assignfeedback_aicorrection', ['grade' => (int) $grade->id]);
            $DB->delete_records('assignfeedback_aicorrection_log', ['gradeid' => (int) $grade->id]);
        }

        $userids = [];
        if ($requestdata->get_user() && !empty($requestdata->get_user()->id)) {
            $userids[] = (int) $requestdata->get_user()->id;
        } else if ($grade && !empty($grade->userid)) {
            $userids[] = (int) $grade->userid;
        }

        if (!empty($userids)) {
            self::delete_user_simulations_and_logs(
                (int) $requestdata->get_assignid(),
                (int) $requestdata->get_context()->id,
                $userids
            );
        }
    }

    /**
     * Delete corrections, simulations, sample files, and logs for a set of grades/users.
     *
     * @param assign_plugin_request_data $deletedata
     * @return void
     */
    public static function delete_feedback_for_grades(assign_plugin_request_data $deletedata) {
        global $DB;

        $gradeids = array_values(array_filter(array_map('intval', $deletedata->get_gradeids() ?? [])));
        if (!empty($gradeids)) {
            [$gradesql, $gradeparams] = $DB->get_in_or_equal($gradeids, SQL_PARAMS_NAMED, 'grd');
            $DB->delete_records_select(
                'assignfeedback_aicorrection',
                "grade {$gradesql}",
                $gradeparams
            );
            $DB->delete_records_select(
                'assignfeedback_aicorrection_log',
                "gradeid {$gradesql}",
                $gradeparams
            );
        }

        $userids = array_values(array_filter(array_map('intval', $deletedata->get_userids() ?? [])));
        if (!empty($userids)) {
            self::delete_user_simulations_and_logs(
                (int) $deletedata->get_assignid(),
                (int) $deletedata->get_context()->id,
                $userids
            );
        }
    }

    /**
     * Remove simulation records, sample PDF files, and operational logs for specific users in an assignment.
     *
     * @param int $assignmentid
     * @param int $contextid
     * @param int[] $userids
     * @return void
     */
    private static function delete_user_simulations_and_logs(
        int $assignmentid,
        int $contextid,
        array $userids
    ): void {
        global $DB;

        if (empty($userids)) {
            return;
        }

        [$simusersql, $simparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'simu');
        $simparams['assignment'] = $assignmentid;
        $simids = $DB->get_fieldset_select(
            'assignfeedback_aicorrection_sim',
            'id',
            "assignment = :assignment AND userid {$simusersql}",
            $simparams
        );
        if (!empty($simids)) {
            $fs = get_file_storage();
            foreach ($simids as $simid) {
                $fs->delete_area_files(
                    $contextid,
                    'assignfeedback_aicorrection',
                    simulation_manager::FILEAREA,
                    (int) $simid
                );
            }
            $DB->delete_records_select(
                'assignfeedback_aicorrection_sim',
                "assignment = :assignment AND userid {$simusersql}",
                $simparams
            );
        }

        [$logusersql, $loguserparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'logu');
        [$logactorsql, $logactorparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'loga');
        $logparams = ['assignment' => $assignmentid] + $loguserparams + $logactorparams;
        $DB->delete_records_select(
            'assignfeedback_aicorrection_log',
            "assignment = :assignment AND (userid {$logusersql} OR actorid {$logactorsql})",
            $logparams
        );
    }
}
