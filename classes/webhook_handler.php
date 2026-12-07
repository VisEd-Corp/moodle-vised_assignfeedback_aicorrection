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
 * Webhook verification and result handling.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Verifies incoming webhooks and records the correction result.
 *
 * Kept out of webhook.php so it can be exercised without an HTTP request.
 */
class webhook_handler {
    /** Signature header prefix used by the service. */
    private const SIGNATURE_PREFIX = 'sha256=';

    /**
     * Verify the HMAC signature of a delivery.
     *
     * Verified over the raw body: re-encoding the decoded JSON would produce
     * different bytes and never match.
     *
     * @param string $rawbody exact bytes received
     * @param string $signature value of X-Webhook-Signature
     * @param string $timestamp value of X-Webhook-Timestamp
     * @return bool
     */
    public static function verify_signature(
        string $rawbody,
        string $signature,
        string $timestamp
    ): bool {
        $secret = helper::webhook_secret();

        // Refuse rather than accept everything when no secret is configured.
        // Verification that silently passes is worse than none, because it
        // looks like protection.
        if ($secret === '') {
            return false;
        }

        if ($timestamp === '' || !ctype_digit($timestamp)) {
            return false;
        }

        // Replay window. The timestamp is inside the signed material, so it
        // cannot be moved forward without breaking the signature — which is
        // what makes this check meaningful rather than decorative.
        if (abs(time() - (int) $timestamp) > helper::webhook_tolerance()) {
            return false;
        }

        $expected = self::SIGNATURE_PREFIX
            . hash_hmac('sha256', $timestamp . '.' . $rawbody, $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * Apply a verified payload.
     *
     * @param array $payload decoded webhook body
     * @return string one of: updated, ignored, notfound
     */
    public static function handle(array $payload): string {
        global $DB;

        $jobid = (string) ($payload['job_id'] ?? '');
        if ($jobid === '') {
            return 'ignored';
        }

        // Pre-analysis carries no grade; it is a pre-submission check and has
        // nothing to record against a grade row.
        if (($payload['job_type'] ?? '') === 'pre-analysis') {
            return 'ignored';
        }

        $correction = $DB->get_record(
            'assignfeedback_aicorrection',
            ['jobid' => $jobid],
            '*',
            IGNORE_MISSING
        );

        if (empty($correction)) {
            // The row is created when the job is submitted, so a job_id we do
            // not know is either from another site sharing the secret, or a
            // delivery for a deleted assignment.
            return 'notfound';
        }

        $status = (string) ($payload['status'] ?? '');

        if ($status === 'failed') {
            $message = (string) ($payload['error_message'] ?? '');
            if (self::schedule_transient_retry($correction, $message)) {
                return 'updated';
            }

            $DB->update_record('assignfeedback_aicorrection', (object) [
                'id' => $correction->id,
                'status' => 'failed',
                'errormessage' => $message,
                'schemaversion' => (string) ($payload['schema_version'] ?? ''),
                'timemodified' => time(),
            ]);
            activity_logger::record(
                'webhook_failed',
                $message === '' ? 'The correction service reported a failure.' : $message,
                self::log_context($correction, $jobid),
                activity_logger::LEVEL_ERROR
            );
            return 'updated';
        }

        if ($status !== 'completed') {
            return 'ignored';
        }

        // grade_100 is the VisEd Score. `analysis_data.score` is the same value
        // on a 0-10 scale and is deprecated; the service announces that in
        // `deprecations`, so only grade_100 is read here.
        $grade100 = $payload['grade_100'] ?? null;
        $analysisdata = $payload['analysis_data'] ?? [];

        $feedback = '';
        if (is_array($analysisdata) && isset($analysisdata['analysis'])) {
            $feedback = (string) $analysisdata['analysis'];
        }

        // Standard mode promotes item_scores to the webhook root. Custom mode
        // currently keeps criteria_results inside analysis_data. Persist both
        // under one local field so the Moodle UI can render either contract.
        $itemscores = $payload['item_scores'] ?? null;
        if (
            $itemscores === null
                && is_array($analysisdata)
                && isset($analysisdata['criteria_results'])
        ) {
            $itemscores = $analysisdata['criteria_results'];
        }

        $DB->update_record('assignfeedback_aicorrection', (object) [
            'id' => $correction->id,
            'status' => 'completed',
            'grade100' => $grade100 === null ? null : (float) $grade100,
            'feedbackhtml' => $feedback,
            'itemscores' => $itemscores === null ? null : json_encode($itemscores),
            'schemaversion' => (string) ($payload['schema_version'] ?? ''),
            'errormessage' => null,
            'reviewedby' => null,
            'reviewedat' => null,
            'timemodified' => time(),
        ]);

        activity_logger::record(
            'webhook_completed',
            'The signed correction result was received and stored.',
            self::log_context($correction, $jobid) + [
                'details' => [
                    'schema_version' => (string) ($payload['schema_version'] ?? ''),
                    'grade_100' => $grade100,
                ],
            ]
        );

        // Publishing is only automatic in Autocorrected mode. In Supervised the
        // result waits for a teacher, which is the default.
        if (
            $grade100 !== null
            && helper::assignment_mode((int) $correction->assignment)
                === helper::MODE_AUTO
        ) {
            self::publish_grade($correction, (float) $grade100);
            activity_logger::record(
                'autocorrection_published',
                'The AI score was automatically published to the gradebook.',
                self::log_context($correction, $jobid)
            );
        }

        if ($grade100 !== null) {
            scorm_paper_bridge::sync_grade_to_scorm($correction, (float) $grade100, $feedback);
        }

        return 'updated';
    }

    /**
     * Retry temporary model/service failures without teacher intervention.
     *
     * @param \stdClass $correction
     * @param string $message
     * @return bool whether a retry was scheduled
     */
    private static function schedule_transient_retry(\stdClass $correction, string $message): bool {
        global $DB;

        $transientmarkers = ['503', 'unavailable', 'high demand', 'timeout', 'temporarily'];
        $normalised = strtolower($message);
        $istransient = false;
        foreach ($transientmarkers as $marker) {
            if (str_contains($normalised, $marker)) {
                $istransient = true;
                break;
            }
        }
        if (!$istransient) {
            return false;
        }

        $maxattempts = (int) get_config(helper::COMPONENT, 'reconcilemaxattempts');
        if ($maxattempts <= 0) {
            $maxattempts = 3;
        }
        $attempt = (int) $correction->reconcileattempts + 1;
        if ($attempt > $maxattempts) {
            return false;
        }

        $grade = $DB->get_record('assign_grades', ['id' => $correction->grade], '*', IGNORE_MISSING);
        if (empty($grade)) {
            return false;
        }
        $submission = $DB->get_record('assign_submission', [
            'assignment' => $grade->assignment,
            'userid' => $grade->userid,
            'attemptnumber' => $grade->attemptnumber,
            'status' => 'submitted',
        ], '*', IGNORE_MISSING);
        if (empty($submission)) {
            return false;
        }

        $config = json_decode((string) ($correction->configsnapshot ?? ''), true);
        if (!is_array($config)) {
            $config = evaluation_config::for_assignment((int) $correction->assignment);
        }
        $config = evaluation_config::normalise($config);

        $task = \assignfeedback_aicorrection\task\submit_correction::instance(
            (int) $submission->id,
            $config,
            true
        );
        // Short exponential backoff: 30s, 60s, 120s (bounded by the configured
        // number of attempts). This absorbs brief provider demand spikes.
        $task->set_next_run_time(time() + min(300, 30 * (2 ** ($attempt - 1))));
        \core\task\manager::queue_adhoc_task($task, true);

        $DB->update_record('assignfeedback_aicorrection', (object) [
            'id' => $correction->id,
            'jobid' => null,
            'status' => 'queued',
            'errormessage' => get_string(
                'transientretryqueued',
                helper::COMPONENT,
                (object) ['attempt' => $attempt, 'max' => $maxattempts]
            ),
            'reconcileattempts' => $attempt,
            'timemodified' => time(),
        ]);

        activity_logger::record(
            'retry_scheduled',
            'A temporary service failure caused an automatic retry to be scheduled.',
            self::log_context($correction, (string) $correction->jobid) + [
                'submissionid' => (int) $submission->id,
                'details' => [
                    'retry_attempt' => $attempt,
                    'maximum_attempts' => $maxattempts,
                    'delay_seconds' => min(300, 30 * (2 ** ($attempt - 1))),
                ],
            ],
            activity_logger::LEVEL_WARNING
        );

        return true;
    }

    /**
     * Resolve identifiers used by operational log entries.
     *
     * @param \stdClass $correction
     * @param string $jobid
     * @return array<string, mixed>
     */
    private static function log_context(\stdClass $correction, string $jobid): array {
        global $DB;

        $context = [
            'assignment' => (int) $correction->assignment,
            'gradeid' => (int) $correction->grade,
            'jobid' => $jobid,
        ];
        $grade = $DB->get_record('assign_grades', ['id' => $correction->grade], '*', IGNORE_MISSING);
        if ($grade) {
            $context['userid'] = (int) $grade->userid;
            $context['attemptnumber'] = (int) $grade->attemptnumber;
            $submission = $DB->get_record('assign_submission', [
                'assignment' => $grade->assignment,
                'userid' => $grade->userid,
                'attemptnumber' => $grade->attemptnumber,
            ], 'id', IGNORE_MISSING);
            if ($submission) {
                $context['submissionid'] = (int) $submission->id;
            }
        }
        return $context;
    }

    /**
     * Write the score to the assignment grade and push it to the gradebook.
     *
     * @param \stdClass $correction
     * @param float $grade100
     * @return void
     */
    private static function publish_grade(\stdClass $correction, float $grade100): void {
        global $DB, $CFG;

        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $graderecord = $DB->get_record(
            'assign_grades',
            ['id' => $correction->grade],
            '*',
            IGNORE_MISSING
        );
        if (empty($graderecord)) {
            return;
        }

        $cm = get_coursemodule_from_instance(
            'assign',
            $correction->assignment,
            0,
            false,
            IGNORE_MISSING
        );
        if (empty($cm)) {
            return;
        }

        $course = $DB->get_record('course', ['id' => $cm->course], '*', IGNORE_MISSING);
        if (empty($course)) {
            return;
        }

        $context = \context_module::instance($cm->id);
        $assign = new \assign($context, $cm, $course);

        // The service always reports 0-100; the assignment's own maximum may
        // differ, so the value is rescaled rather than written through.
        $maxgrade = (float) $assign->get_instance()->grade;
        if ($maxgrade <= 0) {
            // Scale-based or ungraded assignment. Mapping a percentage onto an
            // arbitrary scale would invent a meaning the service did not send.
            return;
        }

        // What counts for the Assignment is the best Score among the Student's
        // Attempts, not this Attempt's own — see `helper::best_grade100`. The
        // row was already updated with this Attempt's Score before publishing,
        // so the maximum includes it.
        //
        // It is written into the *current* Attempt's grade row because that is
        // the row mod_assign feeds the gradebook from — `get_user_grades_for_gradebook`
        // sends the last attempt — so this is where the Course Grade reads it.
        // A lower later Attempt therefore does not pull the grade down, which
        // is the whole point of the rule.
        $counting = helper::best_grade100(
            (int) $correction->assignment,
            (int) $graderecord->userid
        );
        if ($counting === null) {
            // No stored Score to compare against; this delivery is all we have.
            $counting = $grade100;
        }

        $graderecord->grade = round($counting / 100 * $maxgrade, 5);

        // Attributed to no user: this was not a person's judgement, and
        // crediting a teacher would misrepresent who graded.
        $graderecord->grader = -1;

        $assign->update_grade($graderecord);

        $DB->update_record('assignfeedback_aicorrection', (object) [
            'id' => $correction->id,
            'status' => 'published',
            'timemodified' => time(),
        ]);
    }
}
