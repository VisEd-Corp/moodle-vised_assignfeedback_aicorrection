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
 * Recovers corrections whose webhook never arrived.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection\task;

use assignfeedback_aicorrection\helper;
use assignfeedback_aicorrection\activity_logger;
use assignfeedback_aicorrection\service_client;
use core\task\scheduled_task;

defined('MOODLE_INTERNAL') || die();

/**
 * Asks the service to redeliver results this site never received.
 *
 * A correction reaches its grade over a webhook. When that delivery is lost for
 * good — a timeout, a WAF, a restart mid-flight — the row stays at
 * `awaitingcorrection` with nothing to move it, and the student's work sits
 * ungraded until somebody notices by hand. This task is what notices.
 *
 * ## Why it asks instead of reading
 *
 * The obvious approach is to fetch the result and apply it. That is the wrong
 * one. `GET /api/v1/correction/{job_id}` returns the service's *internal* task
 * dict, where the grade still lives inside `analysis_data` and there is no
 * `schema_version` — the shape the v2 contract exists to keep private. Reading
 * it would mean reimplementing `build_lms_webhook_payload` here, and the copy
 * would drift the first time the service changed.
 *
 * So this task only ever asks the service to send the webhook again. The
 * service formats and signs; `webhook.php` verifies and applies, exactly as it
 * does for a first delivery. One code path, one authority on the payload.
 */
class reconcile_corrections extends scheduled_task {

    /**
     * How many rows one run will touch.
     *
     * Bounded so a backlog after an outage cannot stretch a cron run out or
     * flood the service with a few hundred redelivery requests at once. The
     * remainder is picked up by the next run.
     */
    private const BATCH = 20;

    /**
     * Name shown in the task administration screens.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_reconcile', helper::COMPONENT);
    }

    /**
     * Corrections that look stuck, oldest first.
     *
     * Kept static and free of HTTP so the selection rule can be tested on its
     * own. Eligibility is deliberately narrow:
     *
     * - only `queued` and `awaitingcorrection`; a `completed`, `published` or
     *   `failed` row has already reached a conclusion
     * - a `jobid` must exist, since there is nothing to ask about without one
     * - the grace period must have passed, so this never races a webhook that
     *   is merely in flight
     *
     * @param int $now current timestamp
     * @param int $grace seconds to leave a correction alone before acting
     * @param int $limit maximum rows to return
     * @return array records, keyed by id
     */
    public static function stuck_corrections(int $now, int $grace, int $limit): array {
        global $DB;

        return $DB->get_records_select(
            'assignfeedback_aicorrection',
            "status IN (:queued, :awaiting)
                 AND jobid IS NOT NULL
                 AND " . $DB->sql_isnotempty('assignfeedback_aicorrection', 'jobid', true, false) . "
                 AND timemodified <= :cutoff",
            [
                'queued' => 'queued',
                'awaiting' => 'awaitingcorrection',
                'cutoff' => $now - $grace,
            ],
            'timemodified ASC',
            '*',
            0,
            $limit
        );
    }

    /**
     * Run the reconciliation.
     *
     * @return void
     */
    public function execute(): void {
        set_config('lastreconcilerun', time(), helper::COMPONENT);
        if (!helper::is_configured()) {
            mtrace('Service is not configured; nothing to reconcile.');
            return;
        }

        $now = time();
        $grace = helper::reconcile_grace();
        $maxattempts = helper::reconcile_max_attempts();
        $maxage = helper::reconcile_max_age();

        $rows = self::stuck_corrections($now, $grace, self::BATCH);

        if (empty($rows)) {
            mtrace('No corrections are waiting.');
            return;
        }

        mtrace(count($rows) . ' correction(s) waiting past the grace period.');

        $client = new service_client();

        foreach ($rows as $row) {
            $this->reconcile_one($client, $row, $now, $maxattempts, $maxage);
        }
    }

    /**
     * Decide and act on a single stuck correction.
     *
     * @param service_client $client
     * @param \stdClass $row
     * @param int $now
     * @param int $maxattempts
     * @param int $maxage
     * @return void
     */
    private function reconcile_one(
        service_client $client,
        \stdClass $row,
        int $now,
        int $maxattempts,
        int $maxage
    ): void {
        $age = $now - (int) $row->timemodified;

        // Asked for as many times as allowed and the result still never
        // landed. Something is wrong that retrying cannot fix — most often the
        // service cannot reach this site at all.
        if ((int) $row->reconcileattempts >= $maxattempts) {
            $this->give_up(
                $row,
                get_string(
                    'error_reconcileexhausted',
                    helper::COMPONENT,
                    (object) ['attempts' => (int) $row->reconcileattempts]
                )
            );
            mtrace("Job {$row->jobid}: giving up after {$row->reconcileattempts} request(s).");
            return;
        }

        try {
            $ready = $client->job_is_ready((string) $row->jobid);
        } catch (\moodle_exception $e) {
            // The service could not be asked. Not this row's fault, and not
            // worth spending an attempt on — leave it for the next run.
            mtrace("Job {$row->jobid}: could not query the service: " . $e->getMessage());
            return;
        }

        if (!$ready) {
            // Still processing is normal for a while. Still processing a day
            // later is not: the job is lost on the service side, and no
            // redelivery will ever be possible.
            if ($age >= $maxage) {
                $this->give_up(
                    $row,
                    get_string(
                        'error_reconcilestale',
                        helper::COMPONENT,
                        (object) ['hours' => (int) round($age / HOURSECS)]
                    )
                );
                mtrace("Job {$row->jobid}: not finished after {$age}s, giving up.");
            } else {
                mtrace("Job {$row->jobid}: still processing.");
            }
            return;
        }

        try {
            $client->request_webhook_redelivery((string) $row->jobid);
        } catch (\moodle_exception $e) {
            mtrace("Job {$row->jobid}: redelivery refused: " . $e->getMessage());
            return;
        }

        // Counted, not timestamped: `timemodified` is what the grace period is
        // measured from, and moving it here would push the row out of its own
        // eligibility window and reset the age guard above.
        $this->count_attempt($row);

        activity_logger::record(
            'redelivery_requested',
            'The recovery task asked the service to redeliver the signed webhook.',
            $this->log_context($row) + [
                'details' => ['request_number' => (int) $row->reconcileattempts + 1],
            ],
            activity_logger::LEVEL_WARNING
        );

        mtrace("Job {$row->jobid}: redelivery requested.");
    }

    /**
     * Record one redelivery request against a correction.
     *
     * @param \stdClass $row
     * @return void
     */
    private function count_attempt(\stdClass $row): void {
        global $DB;

        $DB->set_field(
            'assignfeedback_aicorrection',
            'reconcileattempts',
            (int) $row->reconcileattempts + 1,
            ['id' => $row->id]
        );
    }

    /**
     * Stop trying, and say so where a human will see it.
     *
     * Marking the row failed is not final: `webhook_handler::handle()` matches
     * on `jobid` and does not consult the current status, so a delivery that
     * arrives later still lands. What this buys is visibility — an
     * indefinitely pending correction looks like nothing happening, while a
     * failed one carries a reason.
     *
     * @param \stdClass $row
     * @param string $message
     * @return void
     */
    private function give_up(\stdClass $row, string $message): void {
        global $DB;

        $DB->update_record('assignfeedback_aicorrection', (object) [
            'id' => $row->id,
            'status' => 'failed',
            'errormessage' => $message,
            'timemodified' => time(),
        ]);
        activity_logger::record(
            'recovery_failed',
            $message,
            $this->log_context($row),
            activity_logger::LEVEL_ERROR
        );
    }

    /**
     * Resolve the student and attempt behind a correction row.
     *
     * @param \stdClass $row
     * @return array<string, mixed>
     */
    private function log_context(\stdClass $row): array {
        global $DB;

        $context = [
            'assignment' => (int) $row->assignment,
            'gradeid' => (int) $row->grade,
            'jobid' => (string) $row->jobid,
        ];
        $grade = $DB->get_record('assign_grades', ['id' => $row->grade], '*', IGNORE_MISSING);
        if ($grade) {
            $context['userid'] = (int) $grade->userid;
            $context['attemptnumber'] = (int) $grade->attemptnumber;
        }
        return $context;
    }
}
