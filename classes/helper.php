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
 * Shared helpers.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Configuration and lookup helpers used by the observer, task and webhook.
 */
class helper {

    /** Plugin component name. */
    public const COMPONENT = 'assignfeedback_aicorrection';

    /** Largest PDF accepted by the correction pipeline: 10 MiB. */
    public const MAX_PDF_BYTES = 10 * 1024 * 1024;

    /** Publish the AI result directly to Moodle's gradebook. */
    public const MODE_AUTO = 'autocorrected';

    /** Hold the AI result for a teacher to review. */
    public const MODE_SUPERVISED = 'supervised';

    /**
     * Whether the plugin has the minimum configuration to reach the service.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        $config = get_config(self::COMPONENT);

        return !empty($config->serviceurl)
            && !empty($config->serviceusername)
            && !empty($config->servicepassword);
    }

    /**
     * The service base URL, without a trailing slash.
     *
     * @return string
     */
    public static function service_url(): string {
        return rtrim((string) get_config(self::COMPONENT, 'serviceurl'), '/');
    }

    /**
     * Secret shared with the service, used to verify webhook signatures.
     *
     * @return string
     */
    public static function webhook_secret(): string {
        return (string) get_config(self::COMPONENT, 'webhooksecret');
    }

    /**
     * How old a webhook timestamp may be before it is treated as a replay.
     *
     * @return int seconds
     */
    public static function webhook_tolerance(): int {
        $value = (int) get_config(self::COMPONENT, 'webhooktolerance');
        return $value > 0 ? $value : 300;
    }

    /**
     * Secret used to sign the temporary file URLs handed to the service.
     *
     * Generated on first use. Kept separate from the webhook secret so that
     * rotating one does not invalidate the other, and so a leaked file token
     * cannot be turned into a forged webhook.
     *
     * @return string
     */
    public static function file_token_secret(): string {
        $secret = get_config(self::COMPONENT, 'filetokensecret');

        if (empty($secret)) {
            $secret = bin2hex(random_bytes(32));
            set_config('filetokensecret', $secret, self::COMPONENT);
        }

        return $secret;
    }

    /**
     * Site-wide default publication mode for AI correction.
     *
     * @return string
     */
    public static function default_publication_mode(): string {
        $mode = (string) get_config(self::COMPONENT, 'defaultpublicationmode');
        return $mode === self::MODE_AUTO ? self::MODE_AUTO : self::MODE_SUPERVISED;
    }

    /**
     * Publication mode configured on an assignment.
     *
     * Falls back to the configured site default when no per-assignment override exists.
     *
     * @param int $assignmentid
     * @return string
     */
    public static function assignment_mode(int $assignmentid): string {
        global $DB;

        $mode = $DB->get_field(
            'assign_plugin_config',
            'value',
            [
                'assignment' => $assignmentid,
                'plugin' => 'aicorrection',
                'subtype' => 'assignfeedback',
                'name' => 'mode',
            ],
            IGNORE_MISSING
        );

        return $mode ?: self::default_publication_mode();
    }

    /**
     * How long to leave a correction alone before chasing it.
     *
     * The pipeline takes 30-60 seconds and the webhook arrives after that, so
     * anything shorter than a few minutes would chase deliveries that are
     * simply in flight and ask for redeliveries nobody needed.
     *
     * @return int seconds
     */
    public static function reconcile_grace(): int {
        $value = (int) get_config(self::COMPONENT, 'reconcilegrace');

        return $value > 0 ? $value : 15 * MINSECS;
    }

    /**
     * How many redelivery requests one correction gets before being given up on.
     *
     * @return int
     */
    public static function reconcile_max_attempts(): int {
        $value = (int) get_config(self::COMPONENT, 'reconcilemaxattempts');

        return $value > 0 ? $value : 8;
    }

    /**
     * How long a correction may sit unfinished before being given up on.
     *
     * Distinct from the attempt count: this covers the job the service never
     * finished at all, where there is no delivery to request and so no attempt
     * is ever spent.
     *
     * @return int seconds
     */
    public static function reconcile_max_age(): int {
        $value = (int) get_config(self::COMPONENT, 'reconcilemaxage');

        return $value > 0 ? $value : DAYSECS;
    }

    /**
     * The Score that counts for this Assignment, across a Student's Attempts.
     *
     * The VisEd rule is that the best Score among completed Attempts counts,
     * and this mirrors how VisEd already implements it: the transcript query in
     * SysClass (`Certificate::getStudentTranscriptData`) takes
     * `MAX(mte.user_points)` grouped by `(user_id, test_id)` before Assignment
     * Weight is applied, so the best Score per Assignment is what reaches the
     * Course Grade.
     *
     * Two details are copied rather than reinvented. `MAX` ignores NULL, which
     * is what makes "completed Attempts" fall out without a status filter:
     * `grade100` is NULL until the service returns a Score and stays NULL on
     * failure, exactly as `user_points` does. And no filter on publication —
     * SysClass does not consult `grade_published` here either.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return float|null the best Score, or null when no Attempt has one yet
     */
    public static function best_grade100(int $assignmentid, int $userid): ?float {
        global $DB;

        $best = $DB->get_field_sql(
            "SELECT MAX(c.grade100)
               FROM {assignfeedback_aicorrection} c
               JOIN {assign_grades} g ON g.id = c.grade
              WHERE c.assignment = :assignment
                AND g.userid = :userid",
            ['assignment' => $assignmentid, 'userid' => $userid]
        );

        // `false` is "no rows", `null` is "rows, all unscored". Neither is a Score.
        return ($best === false || $best === null) ? null : (float) $best;
    }

    /**
     * The single PDF file of a submission, if there is exactly one.
     *
     * The service accepts only PDF, enforced at its own boundary, so anything
     * else is rejected here rather than producing a job that fails later.
     *
     * @param \stdClass $submission
     * @return \stored_file|null
     */
    public static function get_submission_pdf(\stdClass $submission): ?\stored_file {
        $cm = get_coursemodule_from_instance('assign', $submission->assignment, 0, false, IGNORE_MISSING);
        if (empty($cm)) {
            return null;
        }

        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();

        $files = $fs->get_area_files(
            $context->id,
            'assignsubmission_file',
            'submission_files',
            $submission->id,
            'itemid, filepath, filename',
            false
        );

        foreach ($files as $file) {
            if (strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) === 'pdf') {
                return $file;
            }
        }

        // Also support assignsubmission_onlinetext by synthesizing a PDF on demand.
        global $DB;
        if ($DB->get_manager()->table_exists('assignsubmission_onlinetext')) {
            $ot = $DB->get_record('assignsubmission_onlinetext', ['submission' => $submission->id], '*', IGNORE_MISSING);
            if ($ot && trim(strip_tags((string) $ot->onlinetext)) !== '') {
                $pdfbytes = scorm_paper_bridge::build_onlinetext_pdf($submission, (string) $ot->onlinetext);
                return $fs->create_file_from_string([
                    'contextid' => $context->id,
                    'component' => 'assignsubmission_file',
                    'filearea' => 'submission_files',
                    'itemid' => (int) $submission->id,
                    'filepath' => '/',
                    'filename' => 'onlinetext_submission_' . (int) $submission->id . '.pdf',
                ], $pdfbytes);
            }
        }

        return null;
    }
}
