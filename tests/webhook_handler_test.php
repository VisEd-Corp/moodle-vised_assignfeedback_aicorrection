<?php
// This file is part of Moodle - http://moodle.org/.

/**
 * Tests for storing custom correction results.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

/**
 * @covers \assignfeedback_aicorrection\webhook_handler
 */
final class webhook_handler_test extends \advanced_testcase {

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
