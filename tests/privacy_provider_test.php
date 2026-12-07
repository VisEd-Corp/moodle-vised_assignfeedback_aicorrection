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
 * Privacy API unit tests for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

use assignfeedback_aicorrection\privacy\provider;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_assign\privacy\assign_plugin_request_data;

/**
 * Tests Privacy API metadata, export, and deletion.
 *
 * @covers \assignfeedback_aicorrection\privacy\provider
 */
final class privacy_provider_test extends \core_privacy\tests\provider_testcase {
    /**
     * Ensure get_metadata declares every table, core_files link, and external service.
     */
    public function test_get_metadata(): void {
        $collection = new collection('assignfeedback_aicorrection');
        $collection = provider::get_metadata($collection);

        $items = $collection->get_collection();
        $names = array_map(static fn($item) => $item->get_name(), $items);

        $this->assertContains('assignfeedback_aicorrection', $names);
        $this->assertContains('assignfeedback_aicorrection_sim', $names);
        $this->assertContains('assignfeedback_aicorrection_log', $names);
        $this->assertContains('core_files', $names);
        $this->assertContains('aicorrectionservice', $names);
    }

    /**
     * Test context discovery, export, and selective/full deletion across grades, simulations, files, and logs.
     */
    public function test_export_and_delete_all_user_data(): void {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student1 = $this->getDataGenerator()->create_user();
        $student2 = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();

        $assignmodule = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('assign', $assignmodule->id, $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $assign = new \assign($context, $cm, $course);

        $now = time();
        $grade1id = (int) $DB->insert_record('assign_grades', (object) [
            'assignment' => $assignmodule->id,
            'userid' => $student1->id,
            'timecreated' => $now,
            'timemodified' => $now,
            'grader' => $teacher->id,
            'grade' => 91.5,
            'attemptnumber' => 0,
        ]);
        $grade2id = (int) $DB->insert_record('assign_grades', (object) [
            'assignment' => $assignmodule->id,
            'userid' => $student2->id,
            'timecreated' => $now,
            'timemodified' => $now,
            'grader' => $teacher->id,
            'grade' => 77.0,
            'attemptnumber' => 0,
        ]);

        $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $assignmodule->id,
            'grade' => $grade1id,
            'grade100' => 91.5,
            'feedbackhtml' => '<p>Strong argument.</p>',
            'itemscores' => '[]',
            'status' => 'published',
            'reviewedby' => $teacher->id,
            'reviewedat' => $now,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $assignmodule->id,
            'grade' => $grade2id,
            'grade100' => 77.0,
            'feedbackhtml' => '<p>Good summary.</p>',
            'itemscores' => '[]',
            'status' => 'published',
            'reviewedby' => $teacher->id,
            'reviewedat' => $now,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);

        $sim1id = (int) $DB->insert_record('assignfeedback_aicorrection_sim', (object) [
            'assignment' => $assignmodule->id,
            'userid' => $teacher->id,
            'status' => 'completed',
            'grade100' => 88.0,
            'feedbackhtml' => '<p>Simulation feedback.</p>',
            'itemscores' => '[]',
            'configsnapshot' => '{}',
            'confighash' => sha1('sim1'),
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => 'assignfeedback_aicorrection',
            'filearea' => simulation_manager::FILEAREA,
            'itemid' => $sim1id,
            'filepath' => '/',
            'filename' => 'sample.pdf',
        ], '%PDF-1.4 dummy');

        $DB->insert_record('assignfeedback_aicorrection_log', (object) [
            'assignment' => $assignmodule->id,
            'userid' => $student1->id,
            'actorid' => $teacher->id,
            'gradeid' => $grade1id,
            'level' => 'info',
            'eventtype' => 'grade_published',
            'message' => 'Published student 1.',
            'detailsjson' => '{}',
            'timecreated' => $now,
        ]);
        $DB->insert_record('assignfeedback_aicorrection_log', (object) [
            'assignment' => $assignmodule->id,
            'userid' => $student2->id,
            'actorid' => $teacher->id,
            'gradeid' => $grade2id,
            'level' => 'info',
            'eventtype' => 'grade_published',
            'message' => 'Published student 2.',
            'detailsjson' => '{}',
            'timecreated' => $now,
        ]);

        // Context and userlist discovery.
        $ctxlist = new contextlist();
        provider::get_context_for_userid_within_feedback((int) $teacher->id, $ctxlist);
        $this->assertContains((int) $context->id, array_map('intval', $ctxlist->get_contextids()));

        $userlist = new userlist($context, 'assignfeedback_aicorrection');
        provider::get_userids_from_context($userlist);
        $userids = array_map('intval', $userlist->get_userids());
        $this->assertContains((int) $teacher->id, $userids);
        $this->assertContains((int) $student1->id, $userids);
        $this->assertContains((int) $student2->id, $userids);

        // Export student1 grade feedback + logs.
        $grade1 = $DB->get_record('assign_grades', ['id' => $grade1id], '*', MUST_EXIST);
        $exportreq = new assign_plugin_request_data($context, $assign, $grade1, [], $student1);
        provider::export_feedback_user_data($exportreq);

        $writer = writer::with_context($context);
        $pluginlabel = get_string('pluginname', 'assignfeedback_aicorrection');
        $exported = $writer->get_data([$pluginlabel]);
        $this->assertNotEmpty($exported);
        $this->assertEquals(91.5, $exported->grade100);

        // Export teacher simulations + sample file.
        writer::reset();
        $teacherreq = new assign_plugin_request_data($context, $assign, null, [], $teacher);
        provider::export_feedback_user_data($teacherreq);
        $simwriter = writer::with_context($context);
        $simpath = [
            $pluginlabel,
            get_string('privacy:path:simulations', 'assignfeedback_aicorrection'),
            (string) $sim1id,
        ];
        $this->assertNotEmpty($simwriter->get_data($simpath));
        $this->assertNotEmpty($simwriter->get_files($simpath));

        // Delete single grade for student1.
        $delgrade = new assign_plugin_request_data($context, $assign, $grade1, [], $student1);
        provider::delete_feedback_for_grade($delgrade);
        $this->assertFalse($DB->record_exists('assignfeedback_aicorrection', ['grade' => $grade1id]));
        $this->assertTrue($DB->record_exists('assignfeedback_aicorrection', ['grade' => $grade2id]));
        $this->assertFalse($DB->record_exists('assignfeedback_aicorrection_log', ['userid' => $student1->id]));

        // Delete remaining teacher simulation/logs via delete_feedback_for_grades.
        $delgrades = new assign_plugin_request_data($context, $assign);
        $delgrades->set_userids([(int) $teacher->id]);
        $delgrades->populate_submissions_and_grades();
        provider::delete_feedback_for_grades($delgrades);
        $this->assertFalse($DB->record_exists('assignfeedback_aicorrection_sim', ['id' => $sim1id]));
        $this->assertEmpty($fs->get_area_files(
            $context->id,
            'assignfeedback_aicorrection',
            simulation_manager::FILEAREA,
            $sim1id,
            'id',
            false
        ));

        // Delete all remaining records for context.
        provider::delete_feedback_for_context(new assign_plugin_request_data($context, $assign));
        $this->assertEquals(0, $DB->count_records('assignfeedback_aicorrection', ['assignment' => $assignmodule->id]));
        $this->assertEquals(0, $DB->count_records('assignfeedback_aicorrection_log', ['assignment' => $assignmodule->id]));
    }
}
