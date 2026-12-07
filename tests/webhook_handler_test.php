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
 * Tests for storing custom correction results.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

use assignfeedback_aicorrection\task\submit_correction;
use core\task\manager;

/**
 * Tests webhook verification and callback handling.
 *
 * @covers \assignfeedback_aicorrection\webhook_handler
 */
final class webhook_handler_test extends \advanced_testcase {
    /**
     * A temporary provider failure is retried instead of becoming terminal.
     */
    public function test_transient_provider_failure_schedules_retry(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assignrecord = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('assign', $assignrecord->id);
        $assign = new \assign(\context_module::instance($cm->id), $cm, $course);
        $submission = $assign->get_user_submission($student->id, true);
        $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        $DB->update_record('assign_submission', $submission);

        $gradeid = $DB->insert_record('assign_grades', (object) [
            'assignment' => $assignrecord->id,
            'userid' => $student->id,
            'attemptnumber' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
            'grader' => -1,
            'grade' => -1,
        ]);
        $config = evaluation_config::defaults();
        $correctionid = $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $assignrecord->id,
            'grade' => $gradeid,
            'jobid' => 'temporary-failure',
            'status' => 'awaitingcorrection',
            'promptmode' => 'standard',
            'configsnapshot' => json_encode(evaluation_config::to_payload($config)),
            'reconcileattempts' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $result = webhook_handler::handle([
            'job_id' => 'temporary-failure',
            'job_type' => 'correction',
            'status' => 'failed',
            'error_message' => 'Gemini 503 UNAVAILABLE: high demand',
        ]);

        $stored = $DB->get_record('assignfeedback_aicorrection', ['id' => $correctionid], '*', MUST_EXIST);
        $tasks = manager::get_adhoc_tasks(submit_correction::class);
        $this->assertSame('updated', $result);
        $this->assertSame('queued', $stored->status);
        $this->assertSame(1, (int) $stored->reconcileattempts);
        $this->assertNull($stored->jobid);
        $this->assertCount(1, $tasks);
        $this->assertGreaterThan(time(), reset($tasks)->get_next_run_time());
    }

    /**
     * Custom criteria_results are retained for the Moodle review interface.
     *
     * @return void
     */
    public function test_custom_criteria_results_are_stored(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $gradeid = $DB->insert_record('assign_grades', (object) [
            'assignment' => $assign->id,
            'userid' => $student->id,
            'attemptnumber' => 0,
            'timecreated' => time(),
            'timemodified' => time(),
            'grader' => -1,
            'grade' => -1,
        ]);
        $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $assign->id,
            'grade' => $gradeid,
            'jobid' => 'custom-job',
            'status' => 'awaitingcorrection',
            'promptmode' => 'custom',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $result = webhook_handler::handle([
            'job_id' => 'custom-job',
            'job_type' => 'correction',
            'status' => 'completed',
            'grade_100' => 82,
            'analysis_data' => [
                'analysis' => '<p>Bom trabalho.</p>',
                'criteria_results' => [[
                    'criterion_id' => 'analysis',
                    'score' => 8.2,
                    'max_score' => 10,
                    'feedback' => 'Análise consistente.',
                ]],
            ],
        ]);

        $stored = $DB->get_record('assignfeedback_aicorrection', ['jobid' => 'custom-job']);
        $items = json_decode($stored->itemscores, true);

        $this->assertSame('updated', $result);
        $this->assertSame('completed', $stored->status);
        $this->assertSame('analysis', $items[0]['criterion_id']);
    }
}
