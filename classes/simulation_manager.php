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
 * Teacher-only correction simulations.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Stores and dispatches simulations without touching assignment attempts.
 */
final class simulation_manager {
    /** Component file area containing teacher-provided sample PDFs. */
    public const FILEAREA = 'simulation';

    /**
     * Save a sample PDF and enqueue its simulation.
     *
     * @param int $assignmentid
     * @param int $userid
     * @param int $contextid
     * @param int $draftitemid
     * @return \stdClass
     */
    public static function create(
        int $assignmentid,
        int $userid,
        int $contextid,
        int $draftitemid
    ): \stdClass {
        global $CFG, $DB;

        require_once($CFG->libdir . '/filelib.php');

        $config = evaluation_config::for_assignment($assignmentid);
        $errors = evaluation_config::validate($config);
        if (!empty($errors)) {
            throw new \moodle_exception(
                'error_invalidsimulationconfig',
                helper::COMPONENT,
                '',
                implode(' ', $errors)
            );
        }

        $snapshot = (string) json_encode(
            evaluation_config::to_payload($config),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $now = time();
        $simulationid = $DB->insert_record('assignfeedback_aicorrection_sim', (object) [
            'assignment' => $assignmentid,
            'userid' => $userid,
            'status' => 'queued',
            'configsnapshot' => $snapshot,
            'confighash' => evaluation_config::snapshot_hash($config),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        activity_logger::record(
            'simulation_requested',
            'The teacher requested a correction simulation.',
            [
                'assignment' => $assignmentid,
                'actorid' => $userid,
                'simulationid' => $simulationid,
                'details' => ['configuration_hash' => evaluation_config::snapshot_hash($config)],
            ]
        );

        file_save_draft_area_files(
            $draftitemid,
            $contextid,
            helper::COMPONENT,
            self::FILEAREA,
            $simulationid,
            [
                'subdirs' => 0,
                'maxfiles' => 1,
                'maxbytes' => helper::MAX_PDF_BYTES,
                'accepted_types' => ['.pdf'],
            ]
        );

        $file = self::get_file($simulationid, $contextid);
        if (!$file) {
            self::fail($simulationid, get_string('error_simulationpdfrequired', helper::COMPONENT));
            return $DB->get_record('assignfeedback_aicorrection_sim', ['id' => $simulationid], '*', MUST_EXIST);
        }

        $assignment = $DB->get_record('assign', ['id' => $assignmentid], 'id, course', MUST_EXIST);
        $payload = [
            'simulation_id' => $simulationid,
            'assignment_id' => $assignmentid,
            'file_url' => simulation_file_token::download_url($simulationid),
            'webhook_url' => $CFG->wwwroot
                . '/mod/assign/feedback/aicorrection/simulation_webhook.php',
            'evaluation_config' => evaluation_config::to_payload($config),
            'course_id' => (int) $assignment->course,
            'metadata' => [
                'source' => 'moodle',
                'requested_by' => $userid,
            ],
        ];

        try {
            $response = (new service_client())->submit_simulation($payload);
            $current = $DB->get_record(
                'assignfeedback_aicorrection_sim',
                ['id' => $simulationid],
                '*',
                MUST_EXIST
            );
            $update = (object) [
                'id' => $simulationid,
                'jobid' => (string) $response['job_id'],
                'timemodified' => time(),
            ];
            if ($current->status === 'queued') {
                $update->status = 'awaitingcorrection';
            }
            $DB->update_record('assignfeedback_aicorrection_sim', $update);
        } catch (\Throwable $e) {
            $message = $e instanceof \moodle_exception && !empty($e->debuginfo)
                ? $e->debuginfo
                : $e->getMessage();
            self::fail($simulationid, $message);
        }

        return $DB->get_record('assignfeedback_aicorrection_sim', ['id' => $simulationid], '*', MUST_EXIST);
    }

    /**
     * Apply an authenticated simulation callback.
     *
     * @param array $payload
     * @return string updated, ignored or notfound
     */
    public static function handle_webhook(array $payload): string {
        global $DB;

        if (($payload['job_type'] ?? '') !== 'simulation') {
            return 'ignored';
        }

        $simulationid = (int) ($payload['simulation_id'] ?? 0);
        if ($simulationid <= 0) {
            return 'ignored';
        }

        $simulation = $DB->get_record(
            'assignfeedback_aicorrection_sim',
            ['id' => $simulationid],
            '*',
            IGNORE_MISSING
        );
        if (!$simulation) {
            return 'notfound';
        }

        $jobid = (string) ($payload['job_id'] ?? '');
        if (
            $jobid === ''
                || (!empty($simulation->jobid) && $jobid !== $simulation->jobid)
                || (int) ($payload['assignment_id'] ?? 0) !== (int) $simulation->assignment
        ) {
            return 'notfound';
        }

        $status = (string) ($payload['status'] ?? '');
        if (!in_array($status, ['completed', 'failed'], true)) {
            return 'ignored';
        }

        $grade100 = $payload['grade_100'] ?? null;
        if ($grade100 === null && isset($payload['score']) && is_numeric($payload['score'])) {
            $grade100 = (float) $payload['score'] * 10;
        }

        $DB->update_record('assignfeedback_aicorrection_sim', (object) [
            'id' => $simulationid,
            'jobid' => $jobid,
            'status' => $status,
            'grade100' => $grade100 === null ? null : (float) $grade100,
            'feedbackhtml' => isset($payload['analysis']) ? (string) $payload['analysis'] : null,
            'itemscores' => isset($payload['criteria_results'])
                ? json_encode($payload['criteria_results'])
                : null,
            'serviceconfighash' => (string) ($payload['config_hash'] ?? ''),
            'runtimefingerprint' => (string) ($payload['runtime_fingerprint'] ?? ''),
            'approvalhash' => (string) ($payload['approval_hash'] ?? ''),
            'errormessage' => isset($payload['error_message'])
                ? (string) $payload['error_message']
                : null,
            'processingtime' => isset($payload['processing_time_seconds'])
                ? (float) $payload['processing_time_seconds']
                : null,
            'timemodified' => time(),
        ]);

        activity_logger::record(
            $status === 'completed' ? 'simulation_completed' : 'simulation_failed',
            $status === 'completed'
                ? 'The correction simulation completed successfully.'
                : (string) ($payload['error_message'] ?? 'The correction simulation failed.'),
            [
                'assignment' => (int) $simulation->assignment,
                'actorid' => (int) $simulation->userid,
                'simulationid' => $simulationid,
                'jobid' => $jobid,
                'details' => [
                    'grade_100' => $grade100,
                    'processing_time_seconds' => $payload['processing_time_seconds'] ?? null,
                    'configuration_hash' => (string) ($payload['config_hash'] ?? ''),
                ],
            ],
            $status === 'completed' ? activity_logger::LEVEL_INFO : activity_logger::LEVEL_ERROR
        );

        return 'updated';
    }

    /**
     * Retrieve the sample PDF.
     *
     * @param int $simulationid
     * @param int $contextid
     * @return \stored_file|null
     */
    public static function get_file(int $simulationid, int $contextid): ?\stored_file {
        $files = get_file_storage()->get_area_files(
            $contextid,
            helper::COMPONENT,
            self::FILEAREA,
            $simulationid,
            'itemid, filepath, filename',
            false
        );
        foreach ($files as $file) {
            if (strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) === 'pdf') {
                return $file;
            }
        }
        return null;
    }

    /**
     * Mark a simulation as failed.
     *
     * @param int $simulationid
     * @param string $message
     * @return void
     */
    private static function fail(int $simulationid, string $message): void {
        global $DB;

        $DB->update_record('assignfeedback_aicorrection_sim', (object) [
            'id' => $simulationid,
            'status' => 'failed',
            'errormessage' => $message,
            'timemodified' => time(),
        ]);
        $simulation = $DB->get_record('assignfeedback_aicorrection_sim', ['id' => $simulationid]);
        if ($simulation) {
            activity_logger::record(
                'simulation_failed',
                $message,
                [
                    'assignment' => (int) $simulation->assignment,
                    'actorid' => (int) $simulation->userid,
                    'simulationid' => $simulationid,
                    'jobid' => (string) $simulation->jobid,
                ],
                activity_logger::LEVEL_ERROR
            );
        }
    }
}
