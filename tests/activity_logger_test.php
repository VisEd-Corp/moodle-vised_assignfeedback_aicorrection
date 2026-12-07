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
 * Tests operational logging and retention.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_logger_test extends \advanced_testcase {
    /**
     * Ensure sensitive context is removed before it reaches the database.
     *
     * @return void
     */
    public function test_record_sanitises_secrets_and_urls(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assignment = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        activity_logger::record(
            'service_failed',
            'Request https://example.test/file.pdf?token=secret failed with Bearer must-not-be-stored',
            [
                'assignment' => $assignment->id,
                'jobid' => 'job-123',
                'details' => [
                    'http_status' => 401,
                    'authorization' => 'Bearer must-not-be-stored',
                    'file_url' => 'https://example.test/file.pdf?token=secret',
                    'nested' => ['webhookSecret' => 'must-not-be-stored'],
                ],
            ],
            activity_logger::LEVEL_ERROR
        );

        $stored = $DB->get_record('assignfeedback_aicorrection_log', ['assignment' => $assignment->id]);
        $this->assertNotFalse($stored);
        $details = json_decode($stored->detailsjson, true);
        $this->assertSame(401, $details['http_status']);
        $this->assertSame('[redacted]', $details['authorization']);
        $this->assertSame('[redacted]', $details['file_url']);
        $this->assertSame('[redacted]', $details['nested']['webhookSecret']);
        $this->assertStringNotContainsString('must-not-be-stored', $stored->detailsjson);
        $this->assertStringNotContainsString('must-not-be-stored', $stored->message);
        $this->assertStringNotContainsString('token=secret', $stored->message);
    }

    /**
     * Ensure general events expire before errors according to their separate windows.
     *
     * @return void
     */
    public function test_cleanup_task_applies_separate_retention_windows(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assignment = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        set_config('logretentiondays', 30, helper::COMPONENT);
        set_config('errorlogretentiondays', 90, helper::COMPONENT);

        foreach (
            [
            ['level' => 'info', 'age' => 31 * DAYSECS, 'eventtype' => 'old_info'],
            ['level' => 'error', 'age' => 31 * DAYSECS, 'eventtype' => 'retained_error'],
            ['level' => 'error', 'age' => 91 * DAYSECS, 'eventtype' => 'old_error'],
            ] as $row
        ) {
            $DB->insert_record('assignfeedback_aicorrection_log', (object) [
                'assignment' => $assignment->id,
                'level' => $row['level'],
                'eventtype' => $row['eventtype'],
                'message' => $row['eventtype'],
                'timecreated' => time() - $row['age'],
            ]);
        }

        (new \assignfeedback_aicorrection\task\cleanup_logs())->execute();

        $this->assertFalse($DB->record_exists('assignfeedback_aicorrection_log', ['eventtype' => 'old_info']));
        $this->assertTrue($DB->record_exists('assignfeedback_aicorrection_log', ['eventtype' => 'retained_error']));
        $this->assertFalse($DB->record_exists('assignfeedback_aicorrection_log', ['eventtype' => 'old_error']));
    }
}
