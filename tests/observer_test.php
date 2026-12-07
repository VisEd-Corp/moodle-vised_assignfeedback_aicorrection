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
 * Tests for assignment submission lifecycle observers.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

use assignfeedback_aicorrection\task\submit_correction;
use core\task\manager;

/**
 * Verifies that saving, removing and replacing submissions cannot leave stale
 * AI feedback attached to a different file.
 *
 * @covers \assignfeedback_aicorrection\observer
 */
final class observer_test extends \advanced_testcase {
    /** @var \assign */
    private $assign;

    /** @var \stdClass */
    private $assignrecord;

    /** @var \stdClass */
    private $student;

    /** @var \stdClass */
    private $submission;

    /**
     * Create one enabled assignment with a submitted attempt.
     */
    protected function setUp(): void {
        global $CFG, $DB;

        parent::setUp();
        $this->resetAfterTest();

        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->assignrecord = $generator->create_module('assign', [
            'course' => $course->id,
            'submissiondrafts' => 0,
        ]);
        $this->student = $generator->create_and_enrol($course, 'student');

        $cm = get_coursemodule_from_instance('assign', $this->assignrecord->id);
        $context = \context_module::instance($cm->id);
        $this->assign = new \assign($context, $cm, $course);

        $pluginconfig = (object) [
            'assignment' => $this->assignrecord->id,
            'plugin' => 'aicorrection',
            'subtype' => 'assignfeedback',
            'name' => 'enabled',
            'value' => '1',
        ];
        $existingconfig = $DB->get_record('assign_plugin_config', [
            'assignment' => $pluginconfig->assignment,
            'plugin' => $pluginconfig->plugin,
            'subtype' => $pluginconfig->subtype,
            'name' => $pluginconfig->name,
        ]);
        if ($existingconfig) {
            $pluginconfig->id = $existingconfig->id;
            $DB->update_record('assign_plugin_config', $pluginconfig);
        } else {
            $DB->insert_record('assign_plugin_config', $pluginconfig);
        }

        set_config('serviceurl', 'https://correction.example.test', helper::COMPONENT);
        set_config('serviceusername', 'moodle', helper::COMPONENT);
        set_config('servicepassword', 'secret', helper::COMPONENT);

        $this->submission = $this->assign->get_user_submission($this->student->id, true);
        $this->submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        $this->submission->timemodified = time();
        $DB->update_record('assign_submission', $this->submission);

        $this->setUser($this->student);
    }

    /**
     * No-draft assignments emit an editable event even for submitted work.
     */
    public function test_editable_submitted_event_is_queued(): void {
        $this->assert_queueing_preconditions();

        $event = \mod_assign\event\assessable_submitted::create_from_submission(
            $this->assign,
            $this->submission,
            true
        );

        observer::assessable_submitted($event);

        $tasks = manager::get_adhoc_tasks(submit_correction::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertFalse((bool) $task->get_custom_data()->recorrection);
    }

    /**
     * Saving the file queues correction before Moodle sends email receipts.
     */
    public function test_file_event_queues_and_records_pending_state(): void {
        global $DB;

        $event = \assignsubmission_file\event\submission_updated::create([
            'context' => $this->assign->get_context(),
            'courseid' => $this->assignrecord->course,
            'objectid' => 1,
            'relateduserid' => $this->student->id,
            'other' => [
                'submissionid' => $this->submission->id,
                'submissionattempt' => $this->submission->attemptnumber,
                'submissionstatus' => ASSIGN_SUBMISSION_STATUS_SUBMITTED,
                'filesubmissioncount' => 1,
                'groupid' => 0,
                'groupname' => null,
            ],
        ]);
        $event->set_assign($this->assign);

        observer::submission_updated($event);

        $tasks = manager::get_adhoc_tasks(submit_correction::class);
        $this->assertCount(1, $tasks);
        $grade = $DB->get_record('assign_grades', [
            'assignment' => $this->assignrecord->id,
            'userid' => $this->student->id,
            'attemptnumber' => $this->submission->attemptnumber,
        ], '*', MUST_EXIST);
        $correction = $DB->get_record(
            'assignfeedback_aicorrection',
            ['grade' => $grade->id],
            '*',
            MUST_EXIST
        );
        $this->assertSame('queued', $correction->status);
        $this->assertNull($correction->grade100);
        $this->assertNotEmpty($correction->configsnapshot);
    }

    /**
     * Removing a submission clears the plugin-owned result.
     */
    public function test_submission_removed_invalidates_old_correction(): void {
        global $DB;

        $correctionid = $this->create_correction('published');
        $this->submission->status = ASSIGN_SUBMISSION_STATUS_NEW;
        $DB->update_record('assign_submission', $this->submission);

        $event = \mod_assign\event\submission_removed::create_from_submission(
            $this->assign,
            $this->submission
        );
        observer::submission_removed($event);

        $stored = $DB->get_record('assignfeedback_aicorrection', ['id' => $correctionid], '*', MUST_EXIST);
        $this->assertSame('invalidated', $stored->status);
        $this->assertNull($stored->jobid);
        $this->assertNull($stored->grade100);
        $this->assertNull($stored->feedbackhtml);
        $this->assertNull($stored->itemscores);
        $this->assertNull($stored->reviewedby);
        $this->assertNull($stored->reviewedat);
        $gradeid = $DB->get_field('assignfeedback_aicorrection', 'grade', ['id' => $correctionid]);
        $this->assertEquals(-1, $DB->get_field('assign_grades', 'grade', ['id' => $gradeid]));
    }

    /**
     * A replacement file reuses Moodle's submission id and must bypass service
     * idempotency explicitly.
     */
    public function test_replacement_submission_is_forced_recorrection(): void {
        $this->create_correction('invalidated');
        $this->assert_queueing_preconditions();

        $event = \mod_assign\event\assessable_submitted::create_from_submission(
            $this->assign,
            $this->submission,
            true
        );
        observer::assessable_submitted($event);

        $tasks = manager::get_adhoc_tasks(submit_correction::class);
        $this->assertCount(1, $tasks);
        $task = reset($tasks);
        $this->assertTrue((bool) $task->get_custom_data()->recorrection);
    }

    /**
     * An already queued task must not turn a removed submission into a failure.
     */
    public function test_task_skips_submission_removed_before_execution(): void {
        global $DB;

        $correctionid = $this->create_correction('invalidated');
        $this->submission->status = ASSIGN_SUBMISSION_STATUS_NEW;
        $DB->update_record('assign_submission', $this->submission);

        $this->expectOutputString(
            "Submission {$this->submission->id} is no longer submitted, skipping.\n"
        );
        submit_correction::instance((int) $this->submission->id)->execute();

        $this->assertSame(
            'invalidated',
            $DB->get_field('assignfeedback_aicorrection', 'status', ['id' => $correctionid])
        );
    }

    /**
     * Add an existing grade and AI result for the fixture attempt.
     *
     * @param string $status
     * @return int correction id
     */
    private function create_correction(string $status): int {
        global $DB;

        $gradeid = $DB->insert_record('assign_grades', (object) [
            'assignment' => $this->assignrecord->id,
            'userid' => $this->student->id,
            'attemptnumber' => $this->submission->attemptnumber,
            'timecreated' => time(),
            'timemodified' => time(),
            'grader' => -1,
            'grade' => 90,
        ]);

        return (int) $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $this->assignrecord->id,
            'grade' => $gradeid,
            'jobid' => $status === 'invalidated' ? null : 'old-job',
            'status' => $status,
            'grade100' => $status === 'invalidated' ? null : 90,
            'feedbackhtml' => $status === 'invalidated' ? null : '<p>Old result</p>',
            'itemscores' => $status === 'invalidated' ? null : '[]',
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Assert the configuration gates used by the observer fixture.
     */
    private function assert_queueing_preconditions(): void {
        global $DB;

        $this->assertSame(
            ASSIGN_SUBMISSION_STATUS_SUBMITTED,
            $DB->get_field('assign_submission', 'status', ['id' => $this->submission->id])
        );
        $this->assertSame('1', $DB->get_field('assign_plugin_config', 'value', [
            'assignment' => $this->assignrecord->id,
            'plugin' => 'aicorrection',
            'subtype' => 'assignfeedback',
            'name' => 'enabled',
        ]));
        $this->assertTrue(helper::is_configured());
    }
}
