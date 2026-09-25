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
 * Ad hoc task that submits one attempt for correction.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection\task;

use assignfeedback_aicorrection\file_token;
use assignfeedback_aicorrection\helper;
use assignfeedback_aicorrection\activity_logger;
use assignfeedback_aicorrection\service_client;
use core\task\adhoc_task;

defined('MOODLE_INTERNAL') || die();

/**
 * Sends a submission to the correction service.
 *
 * Runs out of band because the pipeline takes 30–60 seconds and the result
 * arrives by webhook, not in the response. The student's submission must not
 * wait on either.
 */
class submit_correction extends adhoc_task {

    /** Database value used by mod_assign for an assessable submission. */
    private const STATUS_SUBMITTED = 'submitted';

    /**
     * Build a task for a submission.
     *
     * @param int $submissionid
     * @param array<string, mixed>|null $evaluationconfig configuration snapshot
     * @param bool $recorrection whether the teacher deliberately requested a new result
     * @return self
     */
    public static function instance(
        int $submissionid,
        ?array $evaluationconfig = null,
        bool $recorrection = false
    ): self {
        $task = new self();
        $customdata = [
            'submissionid' => $submissionid,
            'recorrection' => $recorrection,
        ];
        if ($evaluationconfig !== null) {
            $customdata['evaluationconfig'] = $evaluationconfig;
        }
        $task->set_custom_data((object) $customdata);
        return $task;
    }

    /**
     * Human-readable name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('pluginname', helper::COMPONENT);
    }

    /**
     * Submit the correction.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $data = $this->get_custom_data();
        $submissionid = (int) ($data->submissionid ?? 0);

        if (empty($submissionid)) {
            mtrace('No submission id in task data, nothing to do.');
            return;
        }

        $submission = $DB->get_record(
            'assign_submission',
            ['id' => $submissionid],
            '*',
            IGNORE_MISSING
        );
        if (empty($submission)) {
            // The submission was deleted between queueing and running. Not an
            // error worth retrying.
            mtrace("Submission {$submissionid} no longer exists, skipping.");
            return;
        }

        // A queued task can outlive the file it was created for. Moodle keeps
        // the submission row and changes its status when the submission is
        // removed, so checking existence alone is not enough.
        if ($submission->status !== self::STATUS_SUBMITTED) {
            mtrace("Submission {$submissionid} is no longer submitted, skipping.");
            return;
        }

        activity_logger::record(
            'worker_started',
            'The worker started processing the queued submission.',
            [
                'assignment' => (int) $submission->assignment,
                'userid' => (int) $submission->userid,
                'submissionid' => (int) $submission->id,
                'attemptnumber' => (int) $submission->attemptnumber,
                'details' => ['recorrection' => !empty($data->recorrection)],
            ]
        );

        $file = helper::get_submission_pdf($submission);
        if (empty($file)) {
            $this->record_failure(
                $submission,
                get_string('error_notpdf', helper::COMPONENT)
            );
            mtrace("Submission {$submissionid} has no PDF, skipping.");
            return;
        }

        if ($file->get_filesize() > helper::MAX_PDF_BYTES) {
            $this->record_failure(
                $submission,
                get_string(
                    'error_filetoolarge',
                    helper::COMPONENT,
                    display_size(helper::MAX_PDF_BYTES)
                )
            );
            mtrace("Submission {$submissionid} exceeds the 10 MB PDF limit, skipping.");
            return;
        }

        // The Attempt is the unit the service is idempotent on. The Moodle
        // submission id is unique per attempt, so it is the natural mapping —
        // and it means a re-queued task cannot produce a second correction.
        $attemptid = (int) $submission->id;
        $assignmentid = (int) $submission->assignment;

        $studentfields = array_merge(['id', 'email'], \core_user\fields::get_name_fields());
        $student = $DB->get_record(
            'user',
            ['id' => $submission->userid],
            implode(',', $studentfields),
            IGNORE_MISSING
        );
        if (empty($student)) {
            mtrace("User {$submission->userid} no longer exists, skipping.");
            return;
        }

        $evaluationconfig = null;
        if (isset($data->evaluationconfig)) {
            // Moodle decodes nested custom data as stdClass objects. A JSON
            // round trip gives the configuration class the associative arrays
            // it deliberately accepts at the integration boundary.
            $evaluationconfig = json_decode(json_encode($data->evaluationconfig), true);
        }
        if (!is_array($evaluationconfig)) {
            $evaluationconfig = \assignfeedback_aicorrection\evaluation_config::for_assignment(
                $assignmentid
            );
        }
        $evaluationconfig = \assignfeedback_aicorrection\evaluation_config::normalise(
            $evaluationconfig
        );

        $payload = $this->build_payload(
            $submission,
            $student,
            $assignmentid,
            $attemptid,
            $evaluationconfig,
            !empty($data->recorrection)
        );

        $client = new service_client();

        try {
            $response = $client->submit_correction($payload);
        } catch (\moodle_exception $e) {
            $message = $e->debuginfo ?: $e->getMessage();

            $this->record_failure($submission, $message, $evaluationconfig);

            if (service_client::is_permanent_failure($message)) {
                // Rethrowing would have Moodle retry a request that cannot
                // succeed. Recorded as failed and consumed.
                mtrace("Permanent failure for submission {$submissionid}: {$message}");
                return;
            }

            // Transient: let the task framework back off and retry.
            throw $e;
        }

        $jobid = (string) ($response['job_id'] ?? '');
        $status = (string) ($response['status'] ?? '');

        $this->record_queued($submission, $jobid, $status, $evaluationconfig);

        activity_logger::record(
            'service_accepted',
            $status === 'duplicate'
                ? 'The service returned the existing idempotent correction job.'
                : 'The correction service accepted the submission.',
            [
                'assignment' => (int) $submission->assignment,
                'userid' => (int) $submission->userid,
                'submissionid' => (int) $submission->id,
                'attemptnumber' => (int) $submission->attemptnumber,
                'jobid' => $jobid,
                'details' => ['service_status' => $status],
            ]
        );

        mtrace(
            "Submission {$submissionid} sent as job {$jobid}"
            . ($status === 'duplicate' ? ' (already existed, no new correction queued)' : '')
        );
    }

    /**
     * Assemble the request body.
     *
     * @param \stdClass $submission
     * @param \stdClass $student
     * @param int $assignmentid
     * @param int $attemptid
     * @param array<string, mixed> $evaluationconfig
     * @param bool $recorrection
     * @return array
     */
    private function build_payload(
        \stdClass $submission,
        \stdClass $student,
        int $assignmentid,
        int $attemptid,
        array $evaluationconfig,
        bool $recorrection
    ): array {
        global $CFG, $DB;

        $assignment = $DB->get_record(
            'assign',
            ['id' => $assignmentid],
            'id, name, intro, course',
            IGNORE_MISSING
        );

        $payload = [
            // Canonical VisEd identifiers. The service also accepts the legacy
            // execution_id/test_id, but sending both risks a 422 if they ever
            // disagree, so only the canonical names go out.
            'attempt_id' => $attemptid,
            'assignment_id' => $assignmentid,

            // The service corrects only Paper assignments and rejects anything
            // else with 422. Declaring it makes the rejection explicit rather
            // than leaving the service to guess.
            'assignment_kind' => 'paper',

            'student_info' => [
                'name' => fullname($student),
                'id' => (string) $student->id,
            ],
            'file_url' => file_token::download_url($attemptid),
            'webhook_url' => $CFG->wwwroot
                . '/mod/assign/feedback/aicorrection/webhook.php',
            'job_type' => 'correction',
            'evaluation_config' => \assignfeedback_aicorrection\evaluation_config::to_payload(
                $evaluationconfig
            ),
            'recorrection' => $recorrection,
        ];

        if (!empty($student->email)) {
            $payload['student_info']['email'] = $student->email;
        }

        if (!empty($assignment)) {
            $payload['test_title'] = $assignment->name;
            $payload['course_id'] = (int) $assignment->course;

            if (!empty($assignment->intro)) {
                // Plain text: the service embeds this in a prompt, where markup
                // is noise at best.
                $payload['test_description'] = content_to_text($assignment->intro, FORMAT_HTML);
            }
        }

        return $payload;
    }

    /**
     * Record that the job was accepted.
     *
     * @param \stdClass $submission
     * @param string $jobid
     * @param string $status
     * @param array<string, mixed> $evaluationconfig
     * @return void
     */
    private function record_queued(
        \stdClass $submission,
        string $jobid,
        string $status,
        array $evaluationconfig
    ): void {
        $this->upsert($submission, [
            'jobid' => $jobid,
            'status' => 'awaitingcorrection',
            'errormessage' => null,
            'promptmode' => $evaluationconfig['prompt_mode'],
            'configsnapshot' => json_encode(
                \assignfeedback_aicorrection\evaluation_config::to_payload($evaluationconfig),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'confighash' => \assignfeedback_aicorrection\evaluation_config::snapshot_hash(
                $evaluationconfig
            ),
        ]);
    }

    /**
     * Record a failure against the submission.
     *
     * @param \stdClass $submission
     * @param string $message
     * @param array<string, mixed>|null $evaluationconfig
     * @return void
     */
    private function record_failure(
        \stdClass $submission,
        string $message,
        ?array $evaluationconfig = null
    ): void {
        $fields = [
            'status' => 'failed',
            'errormessage' => $message,
        ];
        if ($evaluationconfig !== null) {
            $fields['promptmode'] = $evaluationconfig['prompt_mode'];
            $fields['configsnapshot'] = json_encode(
                \assignfeedback_aicorrection\evaluation_config::to_payload($evaluationconfig),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $fields['confighash'] = \assignfeedback_aicorrection\evaluation_config::snapshot_hash(
                $evaluationconfig
            );
        }
        $this->upsert($submission, $fields);
        activity_logger::record(
            'service_failed',
            $message,
            [
                'assignment' => (int) $submission->assignment,
                'userid' => (int) $submission->userid,
                'submissionid' => (int) $submission->id,
                'attemptnumber' => (int) $submission->attemptnumber,
            ],
            activity_logger::LEVEL_ERROR
        );
    }

    /**
     * Insert or update the correction row for a submission's grade.
     *
     * @param \stdClass $submission
     * @param array $fields
     * @return void
     */
    private function upsert(\stdClass $submission, array $fields): void {
        global $DB;

        // A grade row has to exist for the feedback plugin to hang off, and at
        // submission time it usually does not yet.
        $gradeid = $this->ensure_grade($submission);
        if (empty($gradeid)) {
            mtrace("Could not resolve a grade for submission {$submission->id}.");
            return;
        }

        $now = time();
        $existing = $DB->get_record(
            'assignfeedback_aicorrection',
            ['grade' => $gradeid],
            '*',
            IGNORE_MISSING
        );

        if ($existing) {
            $record = (object) array_merge(
                ['id' => $existing->id, 'timemodified' => $now],
                $fields
            );
            $DB->update_record('assignfeedback_aicorrection', $record);
            return;
        }

        $record = (object) array_merge(
            [
                'assignment' => $submission->assignment,
                'grade' => $gradeid,
                'timecreated' => $now,
                'timemodified' => $now,
            ],
            $fields
        );
        $DB->insert_record('assignfeedback_aicorrection', $record);
    }

    /**
     * Find or create the grade row this correction belongs to.
     *
     * @param \stdClass $submission
     * @return int|null
     */
    private function ensure_grade(\stdClass $submission): ?int {
        global $DB;

        $existing = $DB->get_record(
            'assign_grades',
            [
                'assignment' => $submission->assignment,
                'userid' => $submission->userid,
                'attemptnumber' => $submission->attemptnumber,
            ],
            'id',
            IGNORE_MISSING
        );

        if ($existing) {
            return (int) $existing->id;
        }

        // Created ungraded (-1). The webhook fills in the score later, and
        // mod_assign treats -1 as "no grade yet" rather than zero.
        $record = (object) [
            'assignment' => $submission->assignment,
            'userid' => $submission->userid,
            'attemptnumber' => $submission->attemptnumber,
            'timecreated' => time(),
            'timemodified' => time(),
            'grader' => -1,
            'grade' => -1,
        ];

        return (int) $DB->insert_record('assign_grades', $record);
    }
}
