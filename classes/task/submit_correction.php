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

    /**
     * Build a task for a submission.
     *
     * @param int $submissionid
     * @return self
     */
    public static function instance(int $submissionid): self {
        $task = new self();
        $task->set_custom_data((object) ['submissionid' => $submissionid]);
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

        $file = helper::get_submission_pdf($submission);
        if (empty($file)) {
            $this->record_failure(
                $submission,
                get_string('error_notpdf', helper::COMPONENT)
            );
            mtrace("Submission {$submissionid} has no PDF, skipping.");
            return;
        }

        // The Attempt is the unit the service is idempotent on. The Moodle
        // submission id is unique per attempt, so it is the natural mapping —
        // and it means a re-queued task cannot produce a second correction.
        $attemptid = (int) $submission->id;
        $assignmentid = (int) $submission->assignment;

        if (helper::allows_multiple_attempts($assignmentid)) {
            // Surfaced rather than absorbed: mod_assign sends only the last
            // attempt to the gradebook, while the VisEd rule is that the best
            // Score among completed Attempts counts. With multiple attempts
            // allowed the Course Grade would follow the most recent correction.
            mtrace(
                "Warning: assignment {$assignmentid} allows multiple attempts. "
                . 'The gradebook will reflect the most recent correction, not the best score.'
            );
        }

        $student = $DB->get_record(
            'user',
            ['id' => $submission->userid],
            'id, firstname, lastname, email',
            IGNORE_MISSING
        );
        if (empty($student)) {
            mtrace("User {$submission->userid} no longer exists, skipping.");
            return;
        }

        $payload = $this->build_payload($submission, $student, $assignmentid, $attemptid);

        $client = new service_client();

        try {
            $response = $client->submit_correction($payload);
        } catch (\moodle_exception $e) {
            $message = $e->debuginfo ?: $e->getMessage();

            $this->record_failure($submission, $message);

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

        $this->record_queued($submission, $jobid, $status);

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
     * @return array
     */
    private function build_payload(
        \stdClass $submission,
        \stdClass $student,
        int $assignmentid,
        int $attemptid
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
            'evaluation_config' => new \stdClass(),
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
     * @return void
     */
    private function record_queued(\stdClass $submission, string $jobid, string $status): void {
        $this->upsert($submission, [
            'jobid' => $jobid,
            'status' => 'awaitingcorrection',
            'errormessage' => null,
        ]);
    }

    /**
     * Record a failure against the submission.
     *
     * @param \stdClass $submission
     * @param string $message
     * @return void
     */
    private function record_failure(\stdClass $submission, string $message): void {
        $this->upsert($submission, [
            'status' => 'failed',
            'errormessage' => $message,
        ]);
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
