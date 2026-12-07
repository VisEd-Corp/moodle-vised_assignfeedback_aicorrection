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
 * Unit tests for queue_manager status mapping, presentation, and batch actions.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Tests for the AI Correction Queue Status manager.
 *
 * @covers \assignfeedback_aicorrection\queue_manager
 */
final class queue_manager_test extends \advanced_testcase {
    public function test_normalize_status_and_presentation(): void {
        $this->assertSame('processing', queue_manager::normalize_status('awaitingcorrection'));
        $this->assertSame('pending_publication', queue_manager::normalize_status('completed'));
        $this->assertSame('published', queue_manager::normalize_status('published'));
        $this->assertSame('failed', queue_manager::normalize_status('failed'));
        $this->assertSame('pending_correction', queue_manager::normalize_status('queued'));
        $this->assertSame('pending_correction', queue_manager::normalize_status(null));

        $proc = queue_manager::status_presentation('processing');
        $this->assertSame(50, $proc['percent']);
        $this->assertSame('orange', $proc['color']);

        $pub = queue_manager::status_presentation('published');
        $this->assertSame(100, $pub['percent']);
        $this->assertSame('green', $pub['color']);
    }

    public function test_batch_actions_send_reset_and_publish(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'grade' => 100]);

        $subid = $DB->insert_record('assign_submission', (object) [
            'assignment' => $assign->id,
            'userid' => $student->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'status' => 'submitted',
            'groupid' => 0,
            'attemptnumber' => 0,
            'latest' => 1,
        ]);

        // 1. Send to AI
        $sent = queue_manager::send_to_ai([$subid], (int) $teacher->id);
        $this->assertSame(1, $sent);

        $items = queue_manager::fetch_queue_items((int) $assign->id);
        $this->assertArrayHasKey($subid, $items);
        $this->assertSame('queued', $items[$subid]->rawstatus);
        $this->assertSame('pending_correction', $items[$subid]->visualstatus);

        // 2. Simulate completed correction waiting for publication
        $DB->set_field('assignfeedback_aicorrection', 'status', 'completed', ['id' => $items[$subid]->correctionid]);
        $DB->set_field('assignfeedback_aicorrection', 'grade100', 87.0, ['id' => $items[$subid]->correctionid]);

        $published = queue_manager::publish_grades([$subid], (int) $teacher->id);
        $this->assertSame(1, $published);

        $updated = queue_manager::fetch_queue_items((int) $assign->id);
        $this->assertSame('published', $updated[$subid]->visualstatus);
        $this->assertSame(87, $updated[$subid]->scoreint);

        // 3. Reset correction
        $reset = queue_manager::reset_corrections([$subid], (int) $teacher->id);
        $this->assertSame(1, $reset);

        $afterreset = queue_manager::fetch_queue_items((int) $assign->id, (int) $teacher->id);
        $this->assertSame('pending_correction', $afterreset[$subid]->visualstatus);
        $this->assertSame(0, $afterreset[$subid]->scoreint);
    }

    public function test_teacher_course_scoping(): void {
        global $DB;
        $this->resetAfterTest();

        $coursea = $this->getDataGenerator()->create_course();
        $courseb = $this->getDataGenerator()->create_course();

        $teachera = $this->getDataGenerator()->create_and_enrol($coursea, 'editingteacher');
        $teacherb = $this->getDataGenerator()->create_and_enrol($courseb, 'editingteacher');
        $studenta = $this->getDataGenerator()->create_and_enrol($coursea, 'student');
        $studentb = $this->getDataGenerator()->create_and_enrol($courseb, 'student');

        $assigna = $this->getDataGenerator()->create_module('assign', ['course' => $coursea->id, 'grade' => 100]);
        $assignb = $this->getDataGenerator()->create_module('assign', ['course' => $courseb->id, 'grade' => 100]);
        foreach ([$assigna->id, $assignb->id] as $aid) {
            $DB->insert_record('assign_plugin_config', (object) [
                'assignment' => $aid,
                'plugin' => 'aicorrection',
                'subtype' => 'assignfeedback',
                'name' => 'enabled',
                'value' => '1',
            ]);
        }

        $suba = $DB->insert_record('assign_submission', (object) [
            'assignment' => $assigna->id,
            'userid' => $studenta->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'status' => 'submitted',
            'groupid' => 0,
            'attemptnumber' => 0,
            'latest' => 1,
        ]);
        $subb = $DB->insert_record('assign_submission', (object) [
            'assignment' => $assignb->id,
            'userid' => $studentb->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'status' => 'submitted',
            'groupid' => 0,
            'attemptnumber' => 0,
            'latest' => 1,
        ]);

        // Teacher A only sees Course A submissions, not Course B.
        $itemsa = queue_manager::fetch_queue_items(0, (int) $teachera->id);
        $this->assertArrayHasKey($suba, $itemsa);
        $this->assertArrayNotHasKey($subb, $itemsa);

        // Teacher B cannot trigger batch actions on Course A submissions.
        $sentbyb = queue_manager::send_to_ai([$suba], (int) $teacherb->id);
        $this->assertSame(0, $sentbyb);
    }
}
