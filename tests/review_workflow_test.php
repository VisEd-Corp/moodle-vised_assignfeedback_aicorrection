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

namespace assignfeedback_aicorrection;

/**
 * Tests teacher review actions against Moodle's submission lifecycle.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class review_workflow_test extends \advanced_testcase {

    /** @var \assign */
    private $assign;

    /** @var \assign_feedback_plugin */
    private $plugin;

    /** @var \stdClass */
    private $student;

    /** @var \stdClass */
    private $grade;

    /**
     * Create one supervised correction awaiting teacher review.
     */
    protected function setUp(): void {
        global $CFG, $DB;

        parent::setUp();
        $this->resetAfterTest();

        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $teacher = $generator->create_and_enrol($course, 'teacher');
        $this->student = $generator->create_and_enrol($course, 'student');
        $assignrecord = $generator->create_module('assign', [
            'course' => $course->id,
            'submissiondrafts' => 0,
        ]);

        $cm = get_coursemodule_from_instance('assign', $assignrecord->id);
        $context = \context_module::instance($cm->id);
        $this->assign = new \assign($context, $cm, $course);

        foreach (['enabled' => '1', 'mode' => ASSIGNFEEDBACK_AICORRECTION_MODE_SUPERVISED] as $name => $value) {
            $DB->insert_record('assign_plugin_config', (object) [
                'assignment' => $assignrecord->id,
                'plugin' => 'aicorrection',
                'subtype' => 'assignfeedback',
                'name' => $name,
                'value' => $value,
            ]);
        }

        $submission = $this->assign->get_user_submission($this->student->id, true);
        $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        $submission->timemodified = time();
        $DB->update_record('assign_submission', $submission);

        $this->grade = $this->assign->get_user_grade($this->student->id, true);
        $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $assignrecord->id,
            'grade' => $this->grade->id,
            'jobid' => 'review-workflow-job',
            'status' => 'completed',
            'grade100' => 88,
            'feedbackhtml' => '<p>Ready for review</p>',
            'itemscores' => '[]',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $this->plugin = $this->assign->get_feedback_plugin_by_type('aicorrection');
        $this->setUser($teacher);
    }

    /**
     * Publishing the final review closes the student's submission.
     */
    public function test_publish_locks_submission(): void {
        global $DB;

        $data = (object) [
            'assignfeedback_aicorrection_reviewaction' => 'publish',
            'assignfeedback_aicorrection_useaiscore' => 1,
        ];

        $this->assertTrue($this->plugin->save($this->grade, $data));

        $flags = $this->assign->get_user_flags($this->student->id, false);
        $this->assertNotFalse($flags);
        $this->assertSame(1, (int) $flags->locked);
        $this->assertFalse($this->assign->submissions_open($this->student->id));
        $this->assertSame('published', $DB->get_field(
            'assignfeedback_aicorrection',
            'status',
            ['grade' => $this->grade->id]
        ));

        $this->setUser($this->student);
        $html = $this->plugin->view($this->grade);
        $this->assertStringNotContainsString(
            get_string('resubmissionbutton', 'assignfeedback_aicorrection'),
            $html
        );
    }

    /**
     * Publishing feedback for another attempt keeps the workflow open.
     */
    public function test_retry_keeps_submission_unlocked(): void {
        $data = (object) [
            'assignfeedback_aicorrection_reviewaction' => 'retry',
            'assignfeedback_aicorrection_useaiscore' => 1,
        ];

        $this->assertTrue($this->plugin->save($this->grade, $data));

        $flags = $this->assign->get_user_flags($this->student->id, false);
        $this->assertTrue($flags === false || empty($flags->locked));
        $this->assertSame(1, $data->addattempt);
        $this->assertTrue($this->assign->submissions_open($this->student->id));

        $this->setUser($this->student);
        $html = $this->plugin->view($this->grade);
        $this->assertStringContainsString(
            get_string('resubmissionbutton', 'assignfeedback_aicorrection'),
            $html
        );
    }

    /**
     * A teacher can explicitly enqueue the same attempt for a new correction.
     */
    public function test_teacher_recorrection_button_action_queues_task(): void {
        global $DB;

        $data = (object) ['assignfeedback_aicorrection_recorrect' => 1];
        $this->assertTrue($this->plugin->save($this->grade, $data));

        $tasks = \core\task\manager::get_adhoc_tasks(
            \assignfeedback_aicorrection\task\submit_correction::class
        );
        $this->assertCount(1, $tasks);
        $this->assertTrue((bool) reset($tasks)->get_custom_data()->recorrection);
        $this->assertSame('queued', $DB->get_field(
            'assignfeedback_aicorrection',
            'status',
            ['grade' => $this->grade->id]
        ));
    }
}
