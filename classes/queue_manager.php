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
 * Queue monitoring, permission scoping, and batch action manager for AI Corrections.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

use assignfeedback_aicorrection\task\submit_correction;

defined('MOODLE_INTERNAL') || die();

/**
 * Provides teacher/course permission scoping, status normalization, and batch operations
 * (Send to AI, Publish Grades, Reset) for the AI Correction Queue Status monitor.
 */
final class queue_manager {

    /**
     * Whether the given user has global site administration / support access.
     *
     * @param int $userid
     * @return bool
     */
    public static function is_global_manager(int $userid): bool {
        if ($userid <= 0) {
            return false;
        }
        return is_siteadmin($userid)
            || has_capability('moodle/site:config', \context_system::instance(), $userid);
    }

    /**
     * Return all assignments accessible to the given user (where the user has mod/assign:grade
     * in the assignment's module context, or all assignments if site admin).
     *
     * Each returned object is keyed by assignment ID and contains:
     * - id (assignment id)
     * - cmid (course module id)
     * - courseid
     * - courseshortname
     * - coursefullname
     * - name (assignment name)
     * - aicorrectionenabled (bool)
     *
     * @param int $userid
     * @param bool $onlyaienabled
     * @return array<int, \stdClass>
     */
    public static function get_accessible_assignments(int $userid, bool $onlyaienabled = false): array {
        global $DB;

        $sql = "SELECT a.id,
                       a.name,
                       a.course AS courseid,
                       c.shortname AS courseshortname,
                       c.fullname AS coursefullname,
                       cm.id AS cmid,
                       COALESCE(apc.value, '0') AS aicorrectionenabled,
                       (SELECT COUNT(1) FROM {assignfeedback_aicorrection} ac WHERE ac.assignment = a.id) AS correctioncount
                  FROM {assign} a
                  JOIN {course} c ON c.id = a.course
                  JOIN {modules} m ON m.name = 'assign'
                  JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = a.id
             LEFT JOIN {assign_plugin_config} apc
                    ON apc.assignment = a.id
                   AND apc.plugin = 'aicorrection'
                   AND apc.subtype = 'assignfeedback'
                   AND apc.name = 'enabled'
              ORDER BY c.shortname ASC, a.name ASC, a.id ASC";

        $records = $DB->get_records_sql($sql);
        $isglobal = self::is_global_manager($userid);
        $accessible = [];

        foreach ($records as $row) {
            if ($onlyaienabled && $row->aicorrectionenabled !== '1' && (int) $row->correctioncount === 0) {
                continue;
            }
            $cmctx = \context_module::instance((int) $row->cmid, IGNORE_MISSING);
            if (!$cmctx) {
                continue;
            }
            if ($isglobal || has_capability('mod/assign:grade', $cmctx, $userid)) {
                $accessible[(int) $row->id] = $row;
            }
        }

        return $accessible;
    }

    /**
     * Check whether the given user is allowed to view/manage AI corrections for a specific assignment.
     *
     * @param int $assignmentid
     * @param int $userid
     * @return bool
     */
    public static function can_access_assignment(int $assignmentid, int $userid): bool {
        if ($assignmentid <= 0 || $userid <= 0) {
            return false;
        }
        if (self::is_global_manager($userid)) {
            return true;
        }
        $cm = get_coursemodule_from_instance('assign', $assignmentid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return false;
        }
        $context = \context_module::instance($cm->id, IGNORE_MISSING);
        return $context && has_capability('mod/assign:grade', $context, $userid);
    }

    /**
     * Map internal database status to the visual queue status category.
     *
     * @param string|null $dbstatus
     * @return string one of: processing, pending_correction, pending_publication, published, failed
     */
    public static function normalize_status(?string $dbstatus): string {
        return match ($dbstatus) {
            'awaitingcorrection' => 'processing',
            'completed' => 'pending_publication',
            'published' => 'published',
            'failed' => 'failed',
            default => 'pending_correction',
        };
    }

    /**
     * Return progress percentage and color variant for a visual status.
     *
     * @param string $visualstatus
     * @return array{percent: int, color: string, labelkey: string}
     */
    public static function status_presentation(string $visualstatus): array {
        return match ($visualstatus) {
            'processing' => [
                'percent' => 50,
                'color' => 'orange',
                'labelkey' => 'queuestatus_processing',
            ],
            'pending_publication' => [
                'percent' => 75,
                'color' => 'orange',
                'labelkey' => 'queuestatus_pendingpublication',
            ],
            'published' => [
                'percent' => 100,
                'color' => 'green',
                'labelkey' => 'queuestatus_published',
            ],
            'failed' => [
                'percent' => 100,
                'color' => 'red',
                'labelkey' => 'queuestatus_failed',
            ],
            default => [
                'percent' => 25,
                'color' => 'blue',
                'labelkey' => 'queuestatus_pendingcorrection',
            ],
        };
    }

    /**
     * Fetch assessable submissions and their AI correction records scoped strictly
     * to the courses/assignments the user is authorized to grade.
     *
     * @param int $assignmentid 0 for all accessible assignments of $userid
     * @param int $userid 0 defaults to current $USER->id
     * @return array<int, \stdClass> keyed by submission id
     */
    public static function fetch_queue_items(int $assignmentid = 0, int $userid = 0): array {
        global $DB, $USER;

        if ($userid <= 0) {
            $userid = (int) ($USER->id ?? 0);
        }

        $where = ["s.status = 'submitted'", 's.userid > 0'];
        $params = [];

        if ($assignmentid > 0) {
            if ($userid > 0 && !self::can_access_assignment($assignmentid, $userid)) {
                return [];
            }
            $where[] = 's.assignment = :assignmentid';
            $params['assignmentid'] = $assignmentid;
        } else {
            $accessible = self::get_accessible_assignments($userid, true);
            if (empty($accessible)) {
                return [];
            }
            [$insql, $inparams] = $DB->get_in_or_equal(array_keys($accessible), SQL_PARAMS_NAMED, 'asgn');
            $where[] = "s.assignment {$insql}";
            $params += $inparams;
        }

        $wheresql = implode(' AND ', $where);

        $sql = "SELECT s.id AS submissionid,
                       s.assignment AS assignmentid,
                       s.userid,
                       s.attemptnumber,
                       s.timemodified AS submissiontime,
                       s.timecreated AS submissioncreated,
                       a.name AS assignmentname,
                       a.course AS courseid,
                       a.grade AS maxgrade,
                       crs.shortname AS courseshortname,
                       crs.fullname AS coursefullname,
                       u.firstname,
                       u.lastname,
                       u.firstnamephonetic,
                       u.lastnamephonetic,
                       u.middlename,
                       u.alternatename,
                       u.email,
                       g.id AS gradeid,
                       g.grade AS assignedgrade,
                       c.id AS correctionid,
                       c.jobid,
                       c.status AS rawstatus,
                       c.grade100,
                       c.feedbackhtml,
                       c.itemscores,
                       c.errormessage,
                       c.confighash,
                       c.reconcileattempts,
                       c.reviewedby,
                       c.reviewedat,
                       c.timemodified AS correctionmodified
                  FROM {assign_submission} s
                  JOIN {assign} a ON a.id = s.assignment
                  JOIN {course} crs ON crs.id = a.course
                  JOIN {user} u ON u.id = s.userid AND u.deleted = 0
             LEFT JOIN {assign_grades} g
                    ON g.assignment = s.assignment
                   AND g.userid = s.userid
                   AND g.attemptnumber = s.attemptnumber
             LEFT JOIN {assignfeedback_aicorrection} c
                    ON c.grade = g.id
                 WHERE {$wheresql}
              ORDER BY s.timemodified DESC, s.id DESC";

        $records = $DB->get_records_sql($sql, $params);
        $items = [];

        foreach ($records as $row) {
            $visualstatus = self::normalize_status($row->rawstatus ?? null);
            $pres = self::status_presentation($visualstatus);
            $score = $row->grade100 !== null ? (int) round((float) $row->grade100) : 0;
            $submissionts = (int) ($row->submissiontime ?: $row->submissioncreated);

            $row->studentname = fullname($row);
            $row->trynumber = (int) $row->attemptnumber + 1;
            $row->submissiontimestamp = $submissionts;
            $row->submissionformatted = gmdate('Y-m-d H:i:s', $submissionts);
            $row->visualstatus = $visualstatus;
            $row->progresspercent = $pres['percent'];
            $row->progresscolor = $pres['color'];
            $row->statuslabel = get_string($pres['labelkey'], helper::COMPONENT);
            $row->scoreint = $score;

            $sincetimestamp = (int) ($row->correctionmodified ?: $submissionts);
            $elapsed = max(0, time() - $sincetimestamp);
            $row->elapsedseconds = $elapsed;
            if (in_array($visualstatus, ['pending_correction', 'processing'], true)) {
                $row->elapsedlabel = self::format_elapsed($elapsed);
            } else {
                $row->elapsedlabel = '';
            }

            $items[(int) $row->submissionid] = $row;
        }

        return $items;
    }

    /**
     * Serialize queue items for queue.php rendering and poll.php JSON responses.
     *
     * @param array<int, \stdClass> $items
     * @return array<int, array<string, mixed>>
     */
    public static function serialize_items(array $items): array {
        $rows = [];
        $cmcache = [];
        foreach ($items as $item) {
            $aid = (int) $item->assignmentid;
            if (!array_key_exists($aid, $cmcache)) {
                $cmcache[$aid] = get_coursemodule_from_instance('assign', $aid, 0, false, IGNORE_MISSING);
            }
            $rowcm = $cmcache[$aid];
            $graderurl = $rowcm
                ? (new \moodle_url('/mod/assign/view.php', [
                    'id' => $rowcm->id,
                    'action' => 'grader',
                    'userid' => $item->userid,
                ]))->out(false)
                : '';
            $logsurl = $rowcm
                ? (new \moodle_url('/mod/assign/feedback/aicorrection/logs.php', [
                    'id' => $rowcm->id,
                    'userid' => $item->userid,
                ]))->out(false)
                : '';
            $feedbackhtml = empty($item->feedbackhtml)
                ? ''
                : format_text((string) $item->feedbackhtml, FORMAT_HTML, ['noclean' => false]);
            $rows[] = [
                'submissionid' => (int) $item->submissionid,
                'assignmentid' => $aid,
                'userid' => (int) $item->userid,
                'studentname' => (string) $item->studentname,
                'assignmentname' => format_string($item->assignmentname),
                'courseshortname' => format_string($item->courseshortname),
                'trynumber' => (int) $item->trynumber,
                'submissiontime' => (string) $item->submissionformatted,
                'visualstatus' => (string) $item->visualstatus,
                'statuslabel' => (string) $item->statuslabel,
                'progresspercent' => (int) $item->progresspercent,
                'progresscolor' => (string) $item->progresscolor,
                'elapsedseconds' => (int) ($item->elapsedseconds ?? 0),
                'elapsedlabel' => (string) ($item->elapsedlabel ?? ''),
                'score' => (int) $item->scoreint,
                'jobid' => (string) ($item->jobid ?? ''),
                'errormessage' => (string) ($item->errormessage ?? ''),
                'feedbackhtml' => $feedbackhtml,
                'graderurl' => $graderurl,
                'logsurl' => $logsurl,
            ];
        }
        return $rows;
    }

    /**
     * Format elapsed seconds concisely for queue status badges.
     *
     * @param int $seconds
     * @return string
     */
    public static function format_elapsed(int $seconds): string {
        if ($seconds < 60) {
            return $seconds . 's';
        }
        $mins = (int) floor($seconds / 60);
        if ($mins < 60) {
            $rem = $seconds % 60;
            return $rem > 0 ? "{$mins}m {$rem}s" : "{$mins}m";
        }
        $hours = (int) floor($mins / 60);
        $remmins = $mins % 60;
        return $remmins > 0 ? "{$hours}h {$remmins}m" : "{$hours}h";
    }

    /**
     * Ensure an assign_grades row and an assignfeedback_aicorrection row exist for a submission.
     *
     * @param \stdClass $submission
     * @return array{grade: \stdClass, correction: \stdClass}
     */
    public static function ensure_grade_and_correction(\stdClass $submission): array {
        global $DB;

        $grade = $DB->get_record('assign_grades', [
            'assignment' => $submission->assignment,
            'userid' => $submission->userid,
            'attemptnumber' => $submission->attemptnumber,
        ], '*', IGNORE_MISSING);

        $now = time();
        if (!$grade) {
            $grade = (object) [
                'assignment' => (int) $submission->assignment,
                'userid' => (int) $submission->userid,
                'timecreated' => $now,
                'timemodified' => $now,
                'grader' => -1,
                'grade' => -1,
                'attemptnumber' => (int) $submission->attemptnumber,
            ];
            $grade->id = $DB->insert_record('assign_grades', $grade);
        }

        $correction = $DB->get_record('assignfeedback_aicorrection', [
            'grade' => $grade->id,
        ], '*', IGNORE_MISSING);

        if (!$correction) {
            $config = evaluation_config::for_assignment((int) $submission->assignment);
            $correction = (object) [
                'assignment' => (int) $submission->assignment,
                'grade' => (int) $grade->id,
                'jobid' => null,
                'status' => 'queued',
                'grade100' => null,
                'feedbackhtml' => null,
                'itemscores' => null,
                'promptmode' => $config['prompt_mode'] ?? 'standard',
                'configsnapshot' => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'confighash' => evaluation_config::snapshot_hash($config),
                'errormessage' => null,
                'reconcileattempts' => 0,
                'timecreated' => $now,
                'timemodified' => $now,
            ];
            $correction->id = $DB->insert_record('assignfeedback_aicorrection', $correction);
        }

        return ['grade' => $grade, 'correction' => $correction];
    }

    /**
     * Queue one or more submissions for AI correction ("Send to AI").
     *
     * @param int[] $submissionids
     * @param int $actorid
     * @return int number of submissions queued
     */
    public static function send_to_ai(array $submissionids, int $actorid): int {
        global $DB;

        $count = 0;
        $dispatched = [];
        foreach ($submissionids as $subid) {
            $subid = (int) $subid;
            if ($subid <= 0) {
                continue;
            }
            $submission = $DB->get_record('assign_submission', ['id' => $subid], '*', IGNORE_MISSING);
            if (!$submission || $submission->status !== 'submitted') {
                continue;
            }
            if (!self::can_access_assignment((int) $submission->assignment, $actorid)) {
                continue;
            }

            $pair = self::ensure_grade_and_correction($submission);
            $correction = $pair['correction'];
            $config = evaluation_config::for_assignment((int) $submission->assignment);

            $DB->update_record('assignfeedback_aicorrection', (object) [
                'id' => $correction->id,
                'status' => 'queued',
                'errormessage' => null,
                'timemodified' => time(),
            ]);

            \core\task\manager::queue_adhoc_task(
                submit_correction::instance((int) $submission->id, $config, true),
                true
            );

            activity_logger::record(
                'recorrection_requested',
                'Sent submission to AI from the Queue Monitor.',
                [
                    'assignment' => (int) $submission->assignment,
                    'userid' => (int) $submission->userid,
                    'actorid' => $actorid,
                    'gradeid' => (int) $pair['grade']->id,
                    'submissionid' => (int) $submission->id,
                    'attemptnumber' => (int) $submission->attemptnumber,
                ]
            );
            $dispatched[] = (int) $submission->id;
            $count++;
        }

        if ($count > 0 && $count <= 3) {
            foreach ($dispatched as $sid) {
                self::dispatch_submission_now($sid);
            }
        }

        return $count;
    }

    /**
     * Immediately dispatch a queued submission to the AI service using a non-blocking
     * per-submission lock so it cannot race with Moodle cron or another worker.
     * Any failure leaves the queued ad-hoc task in place as a safe fallback.
     *
     * @param int $submissionid
     * @return void
     */
    public static function dispatch_submission_now(int $submissionid): void {
        global $DB;

        if ($submissionid <= 0 || !helper::is_configured()) {
            return;
        }

        $lockfactory = \core\lock\lock_config::get_lock_factory('assignfeedback_aicorrection');
        $lock = $lockfactory->get_lock('dispatch_' . $submissionid, 0);
        if (!$lock) {
            return;
        }

        try {
            $submission = $DB->get_record('assign_submission', ['id' => $submissionid], '*', IGNORE_MISSING);
            if (!$submission || $submission->status !== 'submitted') {
                return;
            }

            $grade = $DB->get_record('assign_grades', [
                'assignment' => $submission->assignment,
                'userid' => $submission->userid,
                'attemptnumber' => $submission->attemptnumber,
            ], '*', IGNORE_MISSING);
            if ($grade) {
                $correction = $DB->get_record('assignfeedback_aicorrection', ['grade' => $grade->id], '*', IGNORE_MISSING);
                if ($correction && !in_array($correction->status, ['queued', ''], true)) {
                    return;
                }
            }

            $config = evaluation_config::for_assignment((int) $submission->assignment);
            $recorrection = $grade ? $DB->record_exists('assignfeedback_aicorrection', ['grade' => $grade->id]) : false;
            $task = submit_correction::instance((int) $submission->id, $config, $recorrection);
            $task->execute();
        } catch (\Throwable $e) {
            debugging('assignfeedback_aicorrection fast dispatch deferred to cron: ' . $e->getMessage(), DEBUG_DEVELOPER);
        } finally {
            $lock->release();
        }
    }

    /**
     * Reset one or more submissions back to queued state and re-dispatch to AI ("Reset").
     *
     * @param int[] $submissionids
     * @param int $actorid
     * @return int number of submissions reset
     */
    public static function reset_corrections(array $submissionids, int $actorid): int {
        global $DB;

        $count = 0;
        $dispatched = [];
        foreach ($submissionids as $subid) {
            $subid = (int) $subid;
            if ($subid <= 0) {
                continue;
            }
            $submission = $DB->get_record('assign_submission', ['id' => $subid], '*', IGNORE_MISSING);
            if (!$submission) {
                continue;
            }
            if (!self::can_access_assignment((int) $submission->assignment, $actorid)) {
                continue;
            }

            $pair = self::ensure_grade_and_correction($submission);
            $correction = $pair['correction'];
            $config = evaluation_config::for_assignment((int) $submission->assignment);

            $DB->update_record('assignfeedback_aicorrection', (object) [
                'id' => $correction->id,
                'status' => 'queued',
                'jobid' => null,
                'grade100' => null,
                'feedbackhtml' => null,
                'itemscores' => null,
                'errormessage' => null,
                'reconcileattempts' => 0,
                'reviewedby' => null,
                'reviewedat' => null,
                'timemodified' => time(),
            ]);

            if ($submission->status === 'submitted') {
                \core\task\manager::queue_adhoc_task(
                    submit_correction::instance((int) $submission->id, $config, true),
                    true
                );
                $dispatched[] = (int) $submission->id;
            }

            activity_logger::record(
                'recorrection_requested',
                'Reset correction status from the Queue Monitor.',
                [
                    'assignment' => (int) $submission->assignment,
                    'userid' => (int) $submission->userid,
                    'actorid' => $actorid,
                    'gradeid' => (int) $pair['grade']->id,
                    'submissionid' => (int) $submission->id,
                    'attemptnumber' => (int) $submission->attemptnumber,
                ]
            );
            $count++;
        }

        if (count($dispatched) > 0 && count($dispatched) <= 3) {
            foreach ($dispatched as $sid) {
                self::dispatch_submission_now($sid);
            }
        }

        return $count;
    }

    /**
     * Publish AI grades for one or more completed corrections ("Publish Grades").
     *
     * @param int[] $submissionids
     * @param int $actorid
     * @return int number of grades published
     */
    public static function publish_grades(array $submissionids, int $actorid): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $count = 0;
        $now = time();

        foreach ($submissionids as $subid) {
            $subid = (int) $subid;
            if ($subid <= 0) {
                continue;
            }
            $submission = $DB->get_record('assign_submission', ['id' => $subid], '*', IGNORE_MISSING);
            if (!$submission) {
                continue;
            }
            if (!self::can_access_assignment((int) $submission->assignment, $actorid)) {
                continue;
            }

            $grade = $DB->get_record('assign_grades', [
                'assignment' => $submission->assignment,
                'userid' => $submission->userid,
                'attemptnumber' => $submission->attemptnumber,
            ], '*', IGNORE_MISSING);
            if (!$grade) {
                continue;
            }

            $correction = $DB->get_record('assignfeedback_aicorrection', [
                'grade' => $grade->id,
            ], '*', IGNORE_MISSING);
            if (!$correction || $correction->grade100 === null) {
                continue;
            }

            $cm = get_coursemodule_from_instance('assign', $submission->assignment, 0, false, IGNORE_MISSING);
            if ($cm) {
                $course = $DB->get_record('course', ['id' => $cm->course], '*', IGNORE_MISSING);
                if ($course) {
                    $context = \context_module::instance($cm->id);
                    $assign = new \assign($context, $cm, $course);
                    $maxgrade = (float) $assign->get_instance()->grade;
                    if ($maxgrade > 0) {
                        $counting = helper::best_grade100((int) $submission->assignment, (int) $submission->userid);
                        if ($counting === null) {
                            $counting = (float) $correction->grade100;
                        }
                        $grade->grade = round($counting / 100 * $maxgrade, 5);
                        $grade->grader = $actorid;
                        $grade->timemodified = $now;
                        $assign->update_grade($grade);
                    }
                }
            }

            $DB->update_record('assignfeedback_aicorrection', (object) [
                'id' => $correction->id,
                'status' => 'published',
                'reviewedby' => $actorid,
                'reviewedat' => $now,
                'timemodified' => $now,
            ]);

            scorm_paper_bridge::sync_grade_to_scorm(
                $correction,
                (float) $correction->grade100,
                (string) ($correction->feedbackhtml ?? '')
            );

            activity_logger::record(
                'review_published',
                'Published AI grade from the Queue Monitor.',
                [
                    'assignment' => (int) $submission->assignment,
                    'userid' => (int) $submission->userid,
                    'actorid' => $actorid,
                    'gradeid' => (int) $grade->id,
                    'submissionid' => (int) $submission->id,
                    'attemptnumber' => (int) $submission->attemptnumber,
                    'jobid' => (string) ($correction->jobid ?? ''),
                ]
            );
            $count++;
        }

        return $count;
    }
}
