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
 * Bridge that adapts SCORM 1.2 Paper packages (such as APOL-201-EN-Practice-Paper-scorm12)
 * and online-text submissions into PDF submissions for the VisEd AI Correction pipeline,
 * and synchronizes returned AI grades/feedback back to mod_scorm and the Moodle gradebook.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Extracts structured student paper responses from SCORM 1.2 CMI tracking data
 * (`cmi.suspend_data` JSON and `cmi.interactions.N.student_response`), generates
 * a formatted multi-page PDF submission for `assignfeedback_aicorrection`, and
 * writes AI scores back to SCORM tracking and Gradebook.
 */
final class scorm_paper_bridge {
    /**
     * Event observer callback for \mod_scorm\event\status_submitted and \mod_scorm\event\scoreraw_submitted.
     *
     * @param \core\event\base $event
     * @return void
     */
    public static function on_scorm_event(\core\event\base $event): void {
        if (!helper::is_configured()) {
            return;
        }
        $userid = (int) ($event->relateduserid ?: $event->userid);
        $cmid = (int) $event->contextinstanceid;
        if ($userid <= 0 || $cmid <= 0) {
            return;
        }
        $cm = get_coursemodule_from_id('scorm', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }
        self::sync_scorm_user_attempts((int) $cm->instance, $userid);
    }

    /**
     * Scan all SCORM activities for completed/submitted SCORM 1.2 Paper attempts that have not yet
     * been queued for AI Correction, convert them to PDF submissions, and enqueue them.
     *
     * @param int $limit Maximum attempts to enqueue in one run.
     * @return int Number of newly queued SCORM paper submissions.
     */
    public static function enqueue_completed_scorm_papers(int $limit = 20): int {
        global $DB;

        if (!helper::is_configured() || !$DB->get_manager()->table_exists('scorm')) {
            return 0;
        }

        $queued = 0;
        $dbman = $DB->get_manager();

        if ($dbman->table_exists('scorm_attempt') && $dbman->table_exists('scorm_scoes_value') && $dbman->table_exists('scorm_element')) {
            $sql = "SELECT sa.scormid, sa.userid
                      FROM {scorm_attempt} sa
                      JOIN {scorm_scoes_value} sv ON sv.attemptid = sa.id
                      JOIN {scorm_element} se ON se.id = sv.elementid
                     WHERE se.element IN ('cmi.suspend_data', 'cmi.core.lesson_status', 'cmi.core.lesson_location')
                  GROUP BY sa.scormid, sa.userid
                  ORDER BY MAX(sa.id) DESC";
            $pairs = $DB->get_recordset_sql($sql, [], 0, $limit * 3);
            foreach ($pairs as $pair) {
                if ($queued >= $limit) {
                    break;
                }
                $queued += self::sync_scorm_user_attempts((int) $pair->scormid, (int) $pair->userid);
            }
            $pairs->close();
        } else if ($dbman->table_exists('scorm_scoes_track')) {
            $sql = "SELECT st.scormid, st.userid
                      FROM {scorm_scoes_track} st
                     WHERE st.element IN ('cmi.suspend_data', 'cmi.core.lesson_status', 'cmi.core.lesson_location')
                  GROUP BY st.scormid, st.userid
                  ORDER BY MAX(st.id) DESC";
            $pairs = $DB->get_recordset_sql($sql, [], 0, $limit * 3);
            foreach ($pairs as $pair) {
                if ($queued >= $limit) {
                    break;
                }
                $queued += self::sync_scorm_user_attempts((int) $pair->scormid, (int) $pair->userid);
            }
            $pairs->close();
        }

        return $queued;
    }

    /**
     * Inspect a user's attempts on a specific SCORM instance; if any attempt is a submitted SCORM Paper,
     * synchronize it to a companion/linked mod_assign submission and queue it for AI Correction.
     *
     * @param int $scormid
     * @param int $userid
     * @return int Number of newly queued submissions.
     */
    public static function sync_scorm_user_attempts(int $scormid, int $userid): int {
        global $DB;

        $scorm = $DB->get_record('scorm', ['id' => $scormid], '*', IGNORE_MISSING);
        if (!$scorm || $userid <= 0) {
            return 0;
        }

        $attempts = self::read_user_scorm_attempts($scormid, $userid);
        if (empty($attempts)) {
            return 0;
        }

        $queued = 0;
        foreach ($attempts as $attemptnum => $cmi) {
            $paper = self::extract_paper_data($cmi);
            if ($paper === null) {
                continue;
            }

            $assignment = self::resolve_or_create_target_assignment($scorm);
            if (!$assignment) {
                continue;
            }

            $assignattempt = max(0, (int) $attemptnum - 1);
            $now = time();

            $submission = $DB->get_record('assign_submission', [
                'assignment' => $assignment->id,
                'userid' => $userid,
                'attemptnumber' => $assignattempt,
                'groupid' => 0,
            ], '*', IGNORE_MISSING);

            if (!$submission) {
                $DB->set_field('assign_submission', 'latest', 0, [
                    'assignment' => $assignment->id,
                    'userid' => $userid,
                    'groupid' => 0,
                ]);
                $submission = (object) [
                    'assignment' => (int) $assignment->id,
                    'userid' => $userid,
                    'timecreated' => $now,
                    'timemodified' => $now,
                    ' status' => 'submitted',
                    'status' => 'submitted',
                    'groupid' => 0,
                    'attemptnumber' => $assignattempt,
                    'latest' => 1,
                ];
                unset($submission->{' status'});
                $submission->id = (int) $DB->insert_record('assign_submission', $submission);
            } else if ($submission->status !== 'submitted') {
                $submission->status = 'submitted';
                $submission->timemodified = $now;
                $DB->update_record('assign_submission', $submission);
            }

            // Check if this exact SCORM paper content has already been written and queued.
            $cm = get_coursemodule_from_instance('assign', $assignment->id, 0, false, IGNORE_MISSING);
            if (!$cm) {
                continue;
            }
            $context = \context_module::instance($cm->id);
            $fs = get_file_storage();
            $contenthash = substr(sha1(json_encode($paper)), 0, 12);
            $filename = "scorm_paper_s{$scormid}_a{$attemptnum}_{$contenthash}.pdf";

            $existingfiles = $fs->get_area_files(
                $context->id,
                'assignsubmission_file',
                'submission_files',
                $submission->id,
                'id ASC',
                false
            );
            $alreadycurrent = false;
            foreach ($existingfiles as $ef) {
                if ($ef->get_filename() === $filename) {
                    $alreadycurrent = true;
                    break;
                }
            }

            if ($alreadycurrent) {
                // Check if assignfeedback_aicorrection row already exists and is not stuck.
                $grade = $DB->get_record('assign_grades', [
                    'assignment' => $assignment->id,
                    'userid' => $userid,
                    'attemptnumber' => $assignattempt,
                ], 'id', IGNORE_MISSING);
                if ($grade) {
                    $corr = $DB->get_record('assignfeedback_aicorrection', ['grade' => $grade->id], '*', IGNORE_MISSING);
                    if ($corr && (!empty($corr->jobid) || in_array($corr->status, ['completed', 'published'], true))) {
                        continue;
                    }
                }
            }

            // Build formatted PDF from SCORM 1.2 Paper responses and store in assignsubmission_file.
            $user = $DB->get_record('user', ['id' => $userid], '*', IGNORE_MISSING);
            $pdfbytes = self::build_paper_pdf($scorm, $user, $paper);

            $fs->delete_area_files($context->id, 'assignsubmission_file', 'submission_files', $submission->id);
            $fs->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'assignsubmission_file',
                'filearea' => 'submission_files',
                'itemid' => (int) $submission->id,
                'filepath' => '/',
                'filename' => $filename,
            ], $pdfbytes);

            if ($DB->get_manager()->table_exists('assignsubmission_file')) {
                $af = $DB->get_record('assignsubmission_file', ['submission' => $submission->id], '*', IGNORE_MISSING);
                if ($af) {
                    $DB->set_field('assignsubmission_file', 'numfiles', 1, ['id' => $af->id]);
                } else {
                    $DB->insert_record('assignsubmission_file', (object) [
                        'assignment' => (int) $assignment->id,
                        'submission' => (int) $submission->id,
                        'numfiles' => 1,
                    ]);
                }
            }

            observer::queue_scorm_or_direct_submission($submission);
            $queued++;
        }

        return $queued;
    }

    /**
     * Read all CMI key-value pairs per attempt for a user on a SCORM activity,
     * supporting both Moodle 4.3+/5.x ({scorm_attempt} + {scorm_scoes_value} + {scorm_element})
     * and legacy ({scorm_scoes_track}) schemas.
     *
     * @param int $scormid
     * @param int $userid
     * @return array<int, array<string, string>> Indexed by attempt number.
     */
    public static function read_user_scorm_attempts(int $scormid, int $userid): array {
        global $DB;

        $dbman = $DB->get_manager();
        $attempts = [];

        if ($dbman->table_exists('scorm_attempt') && $dbman->table_exists('scorm_scoes_value') && $dbman->table_exists('scorm_element')) {
            $sql = "SELECT sv.id, sa.attempt, se.element, sv.value
                      FROM {scorm_attempt} sa
                      JOIN {scorm_scoes_value} sv ON sv.attemptid = sa.id
                      JOIN {scorm_element} se ON se.id = sv.elementid
                     WHERE sa.scormid = :scormid AND sa.userid = :userid
                  ORDER BY sa.attempt ASC, sv.id ASC";
            $rows = $DB->get_records_sql($sql, ['scormid' => $scormid, 'userid' => $userid]);
            foreach ($rows as $r) {
                $att = (int) $r->attempt;
                $attempts[$att][(string) $r->element] = (string) $r->value;
            }
        } else if ($dbman->table_exists('scorm_scoes_track')) {
            $rows = $DB->get_records('scorm_scoes_track', [
                'scormid' => $scormid,
                'userid' => $userid,
            ], 'attempt ASC, id ASC');
            foreach ($rows as $r) {
                $att = (int) $r->attempt;
                $attempts[$att][(string) $r->element] = (string) $r->value;
            }
        }

        return $attempts;
    }

    /**
     * Extract structured Paper fields from SCORM 1.2 CMI elements if the attempt has been submitted.
     *
     * @param array $cmi
     * @return array|null Null if not a submitted SCORM Paper attempt.
     */
    public static function extract_paper_data(array $cmi): ?array {
        $status = strtolower(trim((string) ($cmi['cmi.core.lesson_status'] ?? $cmi['cmi.completion_status'] ?? '')));
        $location = strtolower(trim((string) ($cmi['cmi.core.lesson_location'] ?? $cmi['cmi.location'] ?? '')));
        $suspendraw = trim((string) ($cmi['cmi.suspend_data'] ?? ''));

        $suspend = null;
        if ($suspendraw !== '' && str_starts_with($suspendraw, '{')) {
            $decoded = json_decode($suspendraw, true);
            if (is_array($decoded)) {
                $suspend = $decoded;
            }
        }

        // Gather cmi.interactions_N or cmi.interactions.N responses.
        $interactions = [];
        foreach ($cmi as $k => $v) {
            if (preg_match('/^cmi\.interactions[._](\d+)\.(id|student_response|learner_response)$/', $k, $m)) {
                $idx = (int) $m[1];
                $field = $m[2] === 'learner_response' ? 'student_response' : $m[2];
                $interactions[$idx][$field] = $v;
            }
        }
        $byid = [];
        foreach ($interactions as $item) {
            $iid = strtolower(trim((string) ($item['id'] ?? '')));
            $resp = trim((string) ($item['student_response'] ?? ''));
            if ($iid !== '' && $resp !== '') {
                $byid[$iid] = $resp;
            }
        }

        $claim1 = trim((string) ($suspend['claim1'] ?? $byid['claim-1'] ?? $byid['claim1'] ?? ''));
        $claim2 = trim((string) ($suspend['claim2'] ?? $byid['claim-2'] ?? $byid['claim2'] ?? ''));
        $claim3 = trim((string) ($suspend['claim3'] ?? $byid['claim-3'] ?? $byid['claim3'] ?? ''));
        $synthesis = trim((string) ($suspend['synthesis'] ?? $byid['synthesis'] ?? ''));
        $references = trim((string) ($suspend['references'] ?? $byid['references'] ?? ''));
        $studentname = trim((string) ($suspend['studentName'] ?? $byid['student-name'] ?? ''));
        $studentid = trim((string) ($suspend['studentId'] ?? $byid['student-id'] ?? ''));
        $wordcount = trim((string) ($byid['word-count'] ?? ''));

        $haspaperfields = ($claim1 !== '' || $claim2 !== '' || $claim3 !== '' || $synthesis !== '');
        if (!$haspaperfields) {
            return null;
        }

        $issubmitted = !empty($suspend['submitted'])
            || str_contains($location, 'submitted')
            || in_array($status, ['completed', 'passed'], true);

        if (!$issubmitted) {
            return null;
        }

        if ($wordcount === '') {
            $combined = trim("{$claim1} {$claim2} {$claim3} {$synthesis} {$references}");
            $words = preg_split('/\s+/u', $combined, -1, PREG_SPLIT_NO_EMPTY);
            $wordcount = (string) (is_array($words) ? count($words) : 0);
        }

        return [
            'studentName' => $studentname,
            'studentId' => $studentid,
            'claim1' => $claim1,
            'claim2' => $claim2,
            'claim3' => $claim3,
            'synthesis' => $synthesis,
            'references' => $references,
            'wordCount' => $wordcount,
        ];
    }

    /**
     * Find or create the AI-Correction-enabled mod_assign instance in the course associated with a SCORM Paper.
     *
     * @param \stdClass $scorm
     * @return \stdClass|null The {assign} record.
     */
    public static function resolve_or_create_target_assignment(\stdClass $scorm): ?\stdClass {
        global $DB;

        $courseid = (int) $scorm->course;
        $linkedidnum = 'vised-scorm-paper-assign-' . $scorm->id;

        // 1. Check for a dedicated companion assignment linked by idnumber.
        $cm = $DB->get_record('course_modules', [
            'course' => $courseid,
            'idnumber' => $linkedidnum,
            'deletioninprogress' => 0,
        ], '*', IGNORE_MULTIPLE);
        if ($cm) {
            $assign = $DB->get_record('assign', ['id' => $cm->instance], '*', IGNORE_MISSING);
            if ($assign) {
                self::ensure_aicorrection_enabled($assign, $scorm);
                return $assign;
            }
        }

        // 2. Check if there is an existing AI-Correction-enabled Paper assignment in the course with a matching title.
        $normscorm = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) $scorm->name));
        $assigns = $DB->get_records('assign', ['course' => $courseid], 'id ASC');
        $fallbackassign = null;
        foreach ($assigns as $cand) {
            $normcand = strtolower((string) preg_replace('/[^a-z0-9]+/i', '', (string) $cand->name));
            if ($normcand !== '' && ($normcand === $normscorm || str_contains($normcand, 'readingconnection') || str_contains($normcand, 'paper'))) {
                if ($normcand === $normscorm) {
                    self::ensure_aicorrection_enabled($cand, $scorm);
                    return $cand;
                }
                if ($fallbackassign === null) {
                    $fallbackassign = $cand;
                }
            }
        }
        if ($fallbackassign) {
            self::ensure_aicorrection_enabled($fallbackassign, $scorm);
            return $fallbackassign;
        }

        // 3. Create a companion mod_assign in the course so assignfeedback_aicorrection can process the SCORM Paper.
        $assignmodid = (int) $DB->get_field('modules', 'id', ['name' => 'assign'], IGNORE_MISSING);
        if ($assignmodid <= 0) {
            return null;
        }
        $now = time();
        $section = $DB->get_record('course_sections', ['course' => $courseid, 'section' => 1], '*', IGNORE_MISSING)
            ?: $DB->get_record('course_sections', ['course' => $courseid, 'section' => 0], '*', IGNORE_MISSING);
        $sectionid = $section ? (int) $section->id : 0;

        $assign = (object) [
            'course' => $courseid,
            'name' => (string) $scorm->name,
            'intro' => !empty($scorm->intro) ? (string) $scorm->intro : '<p>SCORM 1.2 Paper AI Correction Bridge</p>',
            'introformat' => FORMAT_HTML,
            'alwaysshowdescription' => 1,
            'nosubmissions' => 0,
            'submissiondrafts' => 0,
            'sendnotifications' => 0,
            'sendlatenotifications' => 0,
            'duedate' => 0,
            'allowsubmissionsfromdate' => 0,
            'grade' => 100,
            'timemodified' => $now,
            'requiresubmissionstatement' => 0,
            'completionsubmit' => 1,
            'cutoffdate' => 0,
            'gradingduedate' => 0,
            'teamsubmission' => 0,
            'requireallteammemberssubmit' => 0,
            'teamsubmissiongroupingid' => 0,
            'blindmarking' => 0,
            'hidegrader' => 0,
            'revealidentities' => 0,
            'attemptreopenmethod' => 'untilpass',
            'maxattempts' => -1,
            'markingworkflow' => 0,
            'markingallocation' => 0,
            'markercount' => 1,
            'optionalmarkercount' => 0,
            'markinganonymous' => 0,
            'sendstudentnotifications' => 1,
            'preventsubmissionnotingroup' => 0,
            'activity' => '',
            'activityformat' => FORMAT_HTML,
            'timelimit' => 0,
            'submissionattachments' => 0,
            'gradepenalty' => 0,
        ];
        $assign->id = (int) $DB->insert_record('assign', $assign);

        $cmid = (int) $DB->insert_record('course_modules', (object) [
            'course' => $courseid,
            'module' => $assignmodid,
            'instance' => $assign->id,
            'section' => $sectionid,
            'idnumber' => $linkedidnum,
            'added' => $now,
            'score' => 0,
            'indent' => 0,
            'visible' => 0,
            'visibleold' => 0,
            'visibleoncoursepage' => 0,
            'groupmode' => 0,
            'groupingid' => 0,
            'completion' => 0,
            'completionview' => 0,
            'showdescription' => 0,
            'deletioninprogress' => 0,
        ]);
        \context_module::instance($cmid);

        self::ensure_aicorrection_enabled($assign, $scorm);
        return $assign;
    }

    /**
     * Ensure assignfeedback_aicorrection is enabled (in autocorrected mode by default for SCORM papers) on the target assignment.
     *
     * @param \stdClass $assign
     * @param \stdClass $scorm
     * @return void
     */
    private static function ensure_aicorrection_enabled(\stdClass $assign, \stdClass $scorm): void {
        global $DB;

        $instructions = trim(strip_tags((string) $scorm->intro)) ?: (string) $scorm->name;
        $defaults = [
            ['assignsubmission', 'file', 'enabled', '1'],
            ['assignfeedback', 'aicorrection', 'enabled', '1'],
            ['assignfeedback', 'aicorrection', 'mode', helper::MODE_AUTO],
            ['assignfeedback', 'aicorrection', 'prompt_mode', 'assignment_plus_Custom'],
            ['assignfeedback', 'aicorrection', 'instructions', $instructions],
        ];
        foreach ($defaults as [$subtype, $plugin, $name, $val]) {
            $rec = $DB->get_record('assign_plugin_config', [
                'assignment' => $assign->id,
                'subtype' => $subtype,
                'plugin' => $plugin,
                'name' => $name,
            ], '*', IGNORE_MULTIPLE);
            if (!$rec) {
                $DB->insert_record('assign_plugin_config', (object) [
                    'assignment' => (int) $assign->id,
                    'subtype' => $subtype,
                    'plugin' => $plugin,
                    'name' => $name,
                    'value' => $val,
                ]);
            } else if ($name === 'enabled' && (string) $rec->value !== '1') {
                $DB->set_field('assign_plugin_config', 'value', '1', ['id' => $rec->id]);
            }
        }

        // Remember mapping between assignment and scorm in config_plugins so webhook can sync grades back to mod_scorm.
        set_config('scorm_map_assign_' . $assign->id, (string) $scorm->id, helper::COMPONENT);
    }

    /**
     * Synchronize the AI Correction score (`grade_100`) and feedback back to any linked SCORM 1.2 Paper activity
     * and Moodle gradebook item.
     *
     * @param \stdClass $correction
     * @param float $grade100
     * @param string $feedbackhtml
     * @return void
     */
    public static function sync_grade_to_scorm(\stdClass $correction, float $grade100, string $feedbackhtml = ''): void {
        global $DB, $CFG;

        $assignid = (int) $correction->assignment;
        $scormid = (int) get_config(helper::COMPONENT, 'scorm_map_assign_' . $assignid);

        if ($scormid <= 0) {
            $cm = $DB->get_record('course_modules', ['instance' => $assignid, 'deletioninprogress' => 0], 'id, course, idnumber', IGNORE_MULTIPLE);
            if ($cm && preg_match('/^vised-scorm-paper-assign-(\d+)$/', (string) $cm->idnumber, $m)) {
                $scormid = (int) $m[1];
            }
        }
        if ($scormid <= 0) {
            return;
        }

        $scorm = $DB->get_record('scorm', ['id' => $scormid], '*', IGNORE_MISSING);
        $graderecord = $DB->get_record('assign_grades', ['id' => $correction->grade], '*', IGNORE_MISSING);
        if (!$scorm || !$graderecord) {
            return;
        }

        $userid = (int) $graderecord->userid;
        $score = round(max(0.0, min(100.0, $grade100)), 2);

        // 1. Update SCORM tracking score (cmi.core.score.raw) on the latest attempt.
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('scorm_attempt') && $dbman->table_exists('scorm_scoes_value') && $dbman->table_exists('scorm_element')) {
            $attempts = $DB->get_records('scorm_attempt', ['scormid' => $scormid, 'userid' => $userid], 'attempt DESC', '*', 0, 1);
            $latest = $attempts ? reset($attempts) : null;
            if ($latest) {
                $scoes = $DB->get_records('scorm_scoes', ['scorm' => $scormid], 'id ASC');
                $scoid = 0;
                foreach ($scoes as $sco) {
                    if (!empty($sco->launch)) {
                        $scoid = (int) $sco->id;
                        break;
                    }
                    $scoid = (int) $sco->id;
                }
                if ($scoid > 0) {
                    self::upsert_scorm_value((int) $latest->id, $scoid, 'cmi.core.score.raw', (string) $score);
                    self::upsert_scorm_value((int) $latest->id, $scoid, 'cmi.core.score.min', '0');
                    self::upsert_scorm_value((int) $latest->id, $scoid, 'cmi.core.score.max', '100');
                }
            }
        }

        // 2. Push the AI grade and feedback to Moodle's Gradebook for the mod_scorm activity.
        require_once($CFG->libdir . '/gradelib.php');
        $gradeitem = [
            'userid' => $userid,
            'rawgrade' => $score,
            'feedback' => $feedbackhtml,
            'feedbackformat' => FORMAT_HTML,
            'dategraded' => time(),
        ];
        grade_update('mod/scorm', (int) $scorm->course, 'mod', 'scorm', (int) $scorm->id, 0, $gradeitem);
    }

    /**
     * Upsert a single CMI element value in Moodle 4.3+/5.x {scorm_scoes_value}.
     *
     * @param int $attemptid
     * @param int $scoid
     * @param string $elementname
     * @param string $value
     * @return void
     */
    private static function upsert_scorm_value(int $attemptid, int $scoid, string $elementname, string $value): void {
        global $DB;

        $el = $DB->get_record('scorm_element', ['element' => $elementname], '*', IGNORE_MISSING);
        if (!$el) {
            $elid = (int) $DB->insert_record('scorm_element', (object) ['element' => $elementname]);
        } else {
            $elid = (int) $el->id;
        }

        $existing = $DB->get_record('scorm_scoes_value', [
            'attemptid' => $attemptid,
            'scoid' => $scoid,
            'elementid' => $elid,
        ], '*', IGNORE_MULTIPLE);
        if ($existing) {
            $existing->value = $value;
            $existing->timemodified = time();
            $DB->update_record('scorm_scoes_value', $existing);
        } else {
            $DB->insert_record('scorm_scoes_value', (object) [
                'scoid' => $scoid,
                'attemptid' => $attemptid,
                'elementid' => $elid,
                'value' => $value,
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Build a multi-page valid %PDF-1.4 document from a student's SCORM 1.2 Paper responses.
     *
     * @param \stdClass $scorm
     * @param \stdClass|false|null $user
     * @param array $paper
     * @return string Raw PDF bytes.
     */
    public static function build_paper_pdf(\stdClass $scorm, $user, array $paper): string {
        $studentname = trim((string) ($paper['studentName'] ?? ''));
        if ($studentname === '' && $user) {
            $studentname = fullname($user);
        }
        $studentid = trim((string) ($paper['studentId'] ?? ($user ? (string) $user->id : '')));
        $wordcount = (string) ($paper['wordCount'] ?? '');

        $sections = [
            'Paper Activity' => (string) $scorm->name,
            'Student' => $studentname . ($studentid !== '' ? " (ID: {$studentid})" : '') . ($wordcount !== '' ? " | Words: {$wordcount}" : ''),
            '1. First Claim Analysis (Claim 1)' => (string) ($paper['claim1'] ?? ''),
            '2. Second Claim Analysis (Claim 2)' => (string) ($paper['claim2'] ?? ''),
            '3. Third Claim Analysis (Claim 3)' => (string) ($paper['claim3'] ?? ''),
            '4. Personal Synthesis & Theological Reflection' => (string) ($paper['synthesis'] ?? ''),
            '5. References & Bibliography' => (string) ($paper['references'] ?? ''),
        ];

        return self::render_sections_to_pdf((string) $scorm->name, $sections);
    }

    /**
     * Build a valid %PDF-1.4 document from an online-text submission (`assignsubmission_onlinetext`).
     *
     * @param \stdClass $submission
     * @param string $htmltext
     * @return string Raw PDF bytes.
     */
    public static function build_onlinetext_pdf(\stdClass $submission, string $htmltext): string {
        global $DB;

        $assign = $DB->get_record('assign', ['id' => $submission->assignment], 'id, name', IGNORE_MISSING);
        $user = $DB->get_record('user', ['id' => $submission->userid], '*', IGNORE_MISSING);
        $title = $assign ? (string) $assign->name : ('Assignment #' . $submission->assignment);
        $plain = trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />', '</li>'], "\n", $htmltext)), ENT_QUOTES, 'UTF-8'));

        $sections = [
            'Assignment' => $title,
            'Student' => $user ? fullname($user) . ' (ID: ' . $user->id . ')' : ('User ID ' . $submission->userid),
            'Student Paper Submission' => $plain,
        ];

        return self::render_sections_to_pdf($title, $sections);
    }

    /**
     * Render structured text sections into a multi-page %PDF-1.4 document with valid xref table.
     *
     * @param string $docheading
     * @param array $sections
     * @return string
     */
    public static function render_sections_to_pdf(string $docheading, array $sections): string {
        $esc = static function (string $s): string {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
            if ($ascii === false || $ascii === '') {
                $ascii = preg_replace('/[^\x20-\x7E]/', '', $s);
            }
            $ascii = preg_replace('/[^\x20-\x7E]/', ' ', $ascii);
            return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
        };

        $alllines = [];
        $alllines[] = ['F2', 14, 'LUCENT UNIVERSITY - ACADEMIC PAPER SUBMISSION'];
        $alllines[] = ['F2', 12, substr($docheading, 0, 80)];
        $alllines[] = ['F1', 10, str_repeat('-', 78)];

        foreach ($sections as $heading => $body) {
            if (trim($body) === '') {
                continue;
            }
            $alllines[] = ['F2', 11, $heading];
            $paragraphs = preg_split('/\R+/', trim($body)) ?: [trim($body)];
            foreach ($paragraphs as $para) {
                $wrapped = explode("\n", wordwrap(trim($para), 82, "\n", true));
                foreach ($wrapped as $wline) {
                    $alllines[] = ['F1', 10, $wline];
                }
            }
            $alllines[] = ['F1', 10, ''];
        }

        // Paginate into pages of 42 lines each.
        $chunks = array_chunk($alllines, 42);
        if (empty($chunks)) {
            $chunks = [[['F1', 10, 'Empty submission']]];
        }

        $objs = [];
        $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        // Object 2 is /Pages, filled after pages are created.
        $objs[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";
        $objs[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>";

        $nextobj = 5;
        $pagekids = [];

        foreach ($chunks as $pidx => $pagelines) {
            $pageobj = $nextobj++;
            $contentobj = $nextobj++;
            $pagekids[] = "{$pageobj} 0 R";

            $y = 740;
            $stream = "BT\n";
            foreach ($pagelines as [$font, $size, $txt]) {
                $fref = $font === 'F2' ? 'F2' : 'F1';
                $stream .= "/{$fref} {$size} Tf\n1 0 0 1 54 {$y} Tm\n(" . $esc($txt) . ") Tj\n";
                $y -= ($font === 'F2' ? 18 : 15);
            }
            $stream .= "ET\n";

            $objs[$pageobj] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentobj} 0 R >>";
            $objs[$contentobj] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }

        $objs[2] = "<< /Type /Pages /Kids [" . implode(' ', $pagekids) . "] /Count " . count($pagekids) . " >>";
        ksort($objs);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objs as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $xrefpos = strlen($pdf);
        $count = count($objs) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefpos}\n%%EOF\n";

        return $pdf;
    }
}
