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
 * Event observers.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

use assignfeedback_aicorrection\task\submit_correction;
use core\task\manager;

defined('MOODLE_INTERNAL') || die();

/**
 * Reacts to assignment submissions.
 */
class observer {

    /** Database value used by mod_assign for an assessable submission. */
    private const STATUS_SUBMITTED = 'submitted';

    /**
     * Queue a newly-created file submission before Moodle sends notifications.
     *
     * @param \mod_assign\event\submission_created $event
     * @return void
     */
    public static function submission_created(\mod_assign\event\submission_created $event): void {
        self::queue_from_file_event($event);
    }

    /**
     * Queue a replacement file before Moodle sends notifications.
     *
     * @param \mod_assign\event\submission_updated $event
     * @return void
     */
    public static function submission_updated(\mod_assign\event\submission_updated $event): void {
        self::queue_from_file_event($event);
    }

    /**
     * Queue a correction when a submission is finalised.
     *
     * Only queues; the HTTP call happens in an ad hoc task. An event observer
     * runs in the student's request, so anything slow or failure-prone here
     * would show up as a broken submission for them.
     *
     * @param \mod_assign\event\assessable_submitted $event
     * @return void
     */
    public static function assessable_submitted(\mod_assign\event\assessable_submitted $event): void {
        global $DB;

        $submission = $DB->get_record(
            'assign_submission',
            ['id' => $event->objectid],
            '*',
            IGNORE_MISSING
        );
        if (empty($submission)) {
            return;
        }

        // The file event normally queued this already. Keep this event as a
        // fallback for assignments that use the separate "Submit for grading"
        // step, where the file itself is not saved again.
        if (self::is_already_pending($submission)) {
            return;
        }

        // Moodle marks submissions as editable when an assignment does not
        // require the separate "Submit for grading" step. The database status,
        // rather than event->other['submission_editable'], is therefore the
        // reliable distinction between a draft and an assessable submission.
        if ($submission->status !== self::STATUS_SUBMITTED) {
            return;
        }

        // Group submissions have no single owner to attribute the correction to,
        // and the service anonymises one student name per job. Out of scope.
        if (empty($submission->userid)) {
            return;
        }

        if (!self::is_enabled_for_assignment($submission->assignment)) {
            return;
        }

        if (!helper::is_configured()) {
            // Nothing to send to. Logged rather than thrown: a misconfigured
            // service must not break the student's submission.
            debugging(
                'assignfeedback_aicorrection: service not configured, submission not queued',
                DEBUG_DEVELOPER
            );
            return;
        }

        self::queue_submission($submission);
    }

    /**
     * Invalidate AI feedback when Moodle removes a submission.
     *
     * Moodle deliberately keeps the grade when the file is removed. An AI
     * grade belongs to that file, so both the plugin result and its Moodle
     * grade are cleared before a replacement can be submitted.
     *
     * @param \mod_assign\event\submission_removed $event
     * @return void
     */
    public static function submission_removed(\mod_assign\event\submission_removed $event): void {
        global $DB;

        $submission = $DB->get_record(
            'assign_submission',
            ['id' => $event->objectid],
            '*',
            IGNORE_MISSING
        );
        if (empty($submission) || empty($submission->userid)) {
            return;
        }

        $grade = $DB->get_record(
            'assign_grades',
            [
                'assignment' => $submission->assignment,
                'userid' => $submission->userid,
                'attemptnumber' => $submission->attemptnumber,
            ],
            'id',
            IGNORE_MISSING
        );
        if (empty($grade)) {
            return;
        }

        $correction = $DB->get_record(
            'assignfeedback_aicorrection',
            ['grade' => $grade->id],
            'id',
            IGNORE_MISSING
        );
        if (empty($correction)) {
            return;
        }

        $DB->update_record('assignfeedback_aicorrection', (object) [
            'id' => $correction->id,
            'jobid' => null,
            'status' => 'invalidated',
            'grade100' => null,
            'feedbackhtml' => null,
            'itemscores' => null,
            'configsnapshot' => null,
            'confighash' => null,
            'schemaversion' => null,
            'errormessage' => null,
            'reconcileattempts' => 0,
            'reviewedby' => null,
            'reviewedat' => null,
            'timemodified' => time(),
        ]);

        // The score belongs to the removed file. Moodle normally preserves a
        // grade when a submission is deleted, but doing so here would show a
        // stale AI score beside the replacement submission.
        $DB->update_record('assign_grades', (object) [
            'id' => $grade->id,
            'grade' => -1,
            'grader' => -1,
            'workflowstate' => null,
            'timemodified' => time(),
        ]);

        // Keep the course gradebook in sync with assign_grades.
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/lib.php');
        $assignment = $DB->get_record('assign', ['id' => $submission->assignment], '*', IGNORE_MISSING);
        if ($assignment) {
            $cm = get_coursemodule_from_instance('assign', $assignment->id, $assignment->course);
            $assignment->cmidnumber = $cm ? $cm->idnumber : null;
            assign_grade_item_update($assignment, [
                'userid' => (int) $submission->userid,
                'rawgrade' => null,
                'usermodified' => -1,
                'dategraded' => time(),
            ]);
        }

        activity_logger::record(
            'submission_invalidated',
            'The previous AI result and grade were invalidated after the submission was removed.',
            [
                'assignment' => (int) $submission->assignment,
                'userid' => (int) $submission->userid,
                'gradeid' => (int) $grade->id,
                'submissionid' => (int) $submission->id,
                'attemptnumber' => (int) $submission->attemptnumber,
                'actorid' => (int) $event->userid,
            ],
            activity_logger::LEVEL_WARNING
        );
    }

    /**
     * Process the submission-plugin event emitted as soon as a file is saved.
     *
     * The event carries the intended status because the assign_submission row
     * is updated only after submission plugins finish saving.
     *
     * @param \core\event\base $event
     * @return void
     */
    private static function queue_from_file_event(\core\event\base $event): void {
        global $DB;

        $other = $event->other;
        if (($other['submissionstatus'] ?? '') !== self::STATUS_SUBMITTED) {
            return;
        }

        $submissionid = (int) ($other['submissionid'] ?? 0);
        if (empty($submissionid)) {
            return;
        }

        $submission = $DB->get_record('assign_submission', ['id' => $submissionid], '*', IGNORE_MISSING);
        if (empty($submission) || empty($submission->userid)) {
            return;
        }

        if (self::is_already_pending($submission)) {
            return;
        }

        self::queue_submission($submission);
    }

    /**
     * Queue one submission and expose its pending state immediately.
     *
     * @param \stdClass $submission
     * @return void
     */
    private static function queue_submission(\stdClass $submission): void {
        if (!self::is_enabled_for_assignment((int) $submission->assignment)) {
            return;
        }

        if (!helper::is_configured()) {
            debugging(
                'assignfeedback_aicorrection: service not configured, submission not queued',
                DEBUG_DEVELOPER
            );
            return;
        }

        // Freeze the pedagogical configuration at submission time. A teacher
        // can edit the assignment before cron runs; that must not silently
        // change what this already-submitted Attempt is evaluated against.
        $evaluationconfig = evaluation_config::for_assignment((int) $submission->assignment);
        $recorrection = self::requires_recorrection($submission);

        self::record_pending($submission, $evaluationconfig);

        manager::queue_adhoc_task(
            submit_correction::instance((int) $submission->id, $evaluationconfig, $recorrection),
            true
        );

        activity_logger::record(
            'submission_queued',
            'The submission was added to the Moodle AI correction queue.',
            [
                'assignment' => (int) $submission->assignment,
                'userid' => (int) $submission->userid,
                'submissionid' => (int) $submission->id,
                'attemptnumber' => (int) $submission->attemptnumber,
                'details' => ['recorrection' => $recorrection],
            ]
        );

        $subid = (int) $submission->id;
        \core\shutdown_manager::register_function(static function(int $id): void {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            queue_manager::dispatch_submission_now($id);
        }, [$subid]);
    }

    /**
     * Whether this attempt is already queued or waiting for the service.
     *
     * @param \stdClass $submission
     * @return bool
     */
    private static function is_already_pending(\stdClass $submission): bool {
        global $DB;

        $sql = "SELECT c.status
                  FROM {assignfeedback_aicorrection} c
                  JOIN {assign_grades} g ON g.id = c.grade
                 WHERE g.assignment = :assignment
                   AND g.userid = :userid
                   AND g.attemptnumber = :attemptnumber";
        $status = $DB->get_field_sql($sql, [
            'assignment' => $submission->assignment,
            'userid' => $submission->userid,
            'attemptnumber' => $submission->attemptnumber,
        ]);

        return in_array($status, ['queued', 'awaitingcorrection'], true);
    }

    /**
     * Create or reset the feedback row so both roles can see the queue state.
     *
     * @param \stdClass $submission
     * @param array<string, mixed> $evaluationconfig
     * @return void
     */
    private static function record_pending(\stdClass $submission, array $evaluationconfig): void {
        global $DB;

        $grade = $DB->get_record('assign_grades', [
            'assignment' => $submission->assignment,
            'userid' => $submission->userid,
            'attemptnumber' => $submission->attemptnumber,
        ], '*', IGNORE_MISSING);

        $now = time();
        if (empty($grade)) {
            $grade = (object) [
                'assignment' => $submission->assignment,
                'userid' => $submission->userid,
                'attemptnumber' => $submission->attemptnumber,
                'timecreated' => $now,
                'timemodified' => $now,
                'grader' => -1,
                'grade' => -1,
            ];
            $grade->id = $DB->insert_record('assign_grades', $grade);
        }

        $snapshot = json_encode(
            evaluation_config::to_payload($evaluationconfig),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $fields = [
            'jobid' => null,
            'status' => 'queued',
            'grade100' => null,
            'feedbackhtml' => null,
            'itemscores' => null,
            'promptmode' => $evaluationconfig['prompt_mode'],
            'configsnapshot' => $snapshot,
            'confighash' => evaluation_config::snapshot_hash($evaluationconfig),
            'schemaversion' => null,
            'errormessage' => null,
            'reconcileattempts' => 0,
            'reviewedby' => null,
            'reviewedat' => null,
            'timemodified' => $now,
        ];

        $correction = $DB->get_record(
            'assignfeedback_aicorrection',
            ['grade' => $grade->id],
            'id',
            IGNORE_MISSING
        );
        if ($correction) {
            $DB->update_record(
                'assignfeedback_aicorrection',
                (object) array_merge(['id' => $correction->id], $fields)
            );
            return;
        }

        $DB->insert_record('assignfeedback_aicorrection', (object) array_merge([
            'assignment' => $submission->assignment,
            'grade' => $grade->id,
            'timecreated' => $now,
        ], $fields));
    }

    /**
     * Whether this submission already has a result that must be replaced.
     *
     * The correction service is idempotent by submission id. Moodle reuses the
     * same submission row when a file is removed and uploaded again, so the
     * replacement must explicitly be sent as a recorrection.
     *
     * @param \stdClass $submission
     * @return bool
     */
    private static function requires_recorrection(\stdClass $submission): bool {
        global $DB;

        $sql = "SELECT c.id
                  FROM {assignfeedback_aicorrection} c
                  JOIN {assign_grades} g ON g.id = c.grade
                 WHERE g.assignment = :assignment
                   AND g.userid = :userid
                   AND g.attemptnumber = :attemptnumber";

        return $DB->record_exists_sql($sql, [
            'assignment' => $submission->assignment,
            'userid' => $submission->userid,
            'attemptnumber' => $submission->attemptnumber,
        ]);
    }

    /**
     * Whether this feedback plugin is enabled on the given assignment.
     *
     * @param int $assignmentid
     * @return bool
     */
    private static function is_enabled_for_assignment(int $assignmentid): bool {
        global $DB;

        $enabled = $DB->get_field(
            'assign_plugin_config',
            'value',
            [
                'assignment' => $assignmentid,
                'plugin' => 'aicorrection',
                'subtype' => 'assignfeedback',
                'name' => 'enabled',
            ],
            IGNORE_MISSING
        );

        return !empty($enabled);
    }

    /**
     * Allow SCORM Paper Bridge to enqueue a synthesized submission directly.
     *
     * @param \stdClass $submission
     * @return void
     */
    public static function queue_scorm_or_direct_submission(\stdClass $submission): void {
        self::queue_submission($submission);
    }

    /**
     * Scan for submitted assignments on AI-correction-enabled activities (and completed SCORM 1.2 Paper packages)
     * that do not yet have a correction record and enqueue them.
     *
     * @param int $limit
     * @return int Number of newly queued submissions.
     */
    public static function enqueue_missing_submissions(int $limit = 20): int {
        global $DB;

        if (!helper::is_configured()) {
            return 0;
        }

        $queued = scorm_paper_bridge::enqueue_completed_scorm_papers($limit);

        $sql = "SELECT s.*
                  FROM {assign_submission} s
                  JOIN {assign_plugin_config} apc
                    ON apc.assignment = s.assignment
                   AND apc.plugin = 'aicorrection'
                   AND apc.subtype = 'assignfeedback'
                   AND apc.name = 'enabled'
                  LEFT JOIN {assign_grades} g
                    ON g.assignment = s.assignment
                   AND g.userid = s.userid
                   AND g.attemptnumber = s.attemptnumber
                  LEFT JOIN {assignfeedback_aicorrection} c
                    ON c.grade = g.id
                 WHERE s.status = :status
                   AND s.userid > 0
                   AND apc.value = '1'
                   AND (c.id IS NULL OR (c.status = 'queued' AND c.jobid IS NULL AND c.timemodified < :stalebefore))
              ORDER BY s.timemodified ASC, s.id ASC";

        $submissions = $DB->get_records_sql($sql, [
            'status' => self::STATUS_SUBMITTED,
            'stalebefore' => time() - 300,
        ], 0, $limit);
        foreach ($submissions as $submission) {
            self::queue_submission($submission);
            $queued++;
        }
        return $queued;
    }
}
