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
 * Tests the isolated correction simulation workflow.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class simulation_test extends \advanced_testcase {
    /** @var \stdClass */
    private $assignment;

    /** @var \stdClass */
    private $teacher;

    /** @var int */
    private $simulationid;

    /**
     * Create an assignment and one pending simulation.
     *
     * @return void
     */
    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $this->assignment = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
        ]);

        $config = evaluation_config::defaults();
        $this->simulationid = $DB->insert_record('assignfeedback_aicorrection_sim', (object) [
            'assignment' => $this->assignment->id,
            'userid' => $this->teacher->id,
            'jobid' => 'simulation-job-1',
            'status' => 'awaitingcorrection',
            'configsnapshot' => json_encode(evaluation_config::to_payload($config)),
            'confighash' => evaluation_config::snapshot_hash($config),
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Verify a simulation callback stores preview data without creating a grade.
     *
     * @return void
     */
    public function test_completed_simulation_never_creates_student_grade(): void {
        global $DB;

        $before = $DB->count_records('assign_grades');
        $result = simulation_manager::handle_webhook([
            'schema_version' => '2.0',
            'job_id' => 'simulation-job-1',
            'job_type' => 'simulation',
            'simulation_id' => $this->simulationid,
            'assignment_id' => $this->assignment->id,
            'status' => 'completed',
            'grade_100' => 84,
            'analysis' => '<p>Simulation feedback</p>',
            'criteria_results' => [
                ['criterion_id' => 'clarity', 'score' => 8.4, 'max_score' => 10],
            ],
            'config_hash' => 'service-config-hash',
            'runtime_fingerprint' => 'runtime-hash',
            'approval_hash' => 'approval-hash',
            'processing_time_seconds' => 12.5,
        ]);

        $this->assertSame('updated', $result);
        $this->assertSame($before, $DB->count_records('assign_grades'));

        $stored = $DB->get_record('assignfeedback_aicorrection_sim', ['id' => $this->simulationid]);
        $this->assertSame('completed', $stored->status);
        $this->assertEquals(84.0, $stored->grade100);
        $this->assertSame('<p>Simulation feedback</p>', $stored->feedbackhtml);
        $this->assertSame('runtime-hash', $stored->runtimefingerprint);
    }

    /**
     * Verify a callback cannot cross assignment or job boundaries.
     *
     * @return void
     */
    public function test_simulation_callback_rejects_mismatched_job(): void {
        global $DB;

        $result = simulation_manager::handle_webhook([
            'job_id' => 'some-other-job',
            'job_type' => 'simulation',
            'simulation_id' => $this->simulationid,
            'assignment_id' => $this->assignment->id,
            'status' => 'completed',
            'grade_100' => 100,
        ]);

        $this->assertSame('notfound', $result);
        $this->assertSame('awaitingcorrection', $DB->get_field(
            'assignfeedback_aicorrection_sim',
            'status',
            ['id' => $this->simulationid]
        ));
    }

    /**
     * Verify a callback without a service job identifier is never accepted.
     *
     * @return void
     */
    public function test_simulation_callback_rejects_empty_job(): void {
        global $DB;

        $result = simulation_manager::handle_webhook([
            'job_type' => 'simulation',
            'simulation_id' => $this->simulationid,
            'assignment_id' => $this->assignment->id,
            'status' => 'completed',
            'grade_100' => 100,
        ]);

        $this->assertSame('notfound', $result);
        $this->assertSame('awaitingcorrection', $DB->get_field(
            'assignfeedback_aicorrection_sim',
            'status',
            ['id' => $this->simulationid]
        ));
    }

    /**
     * Verify simulation download tokens are scoped and tamper evident.
     *
     * @return void
     */
    public function test_simulation_file_token_round_trip(): void {
        $token = simulation_file_token::issue($this->simulationid);
        $this->assertSame($this->simulationid, simulation_file_token::verify($token));
        $this->assertNull(simulation_file_token::verify($token . 'tampered'));
    }

    /**
     * Verify the native scheduled worker is visible with its own translated name.
     *
     * @return void
     */
    public function test_native_worker_has_name(): void {
        $task = new \assignfeedback_aicorrection\task\process_correction_queue();
        $this->assertSame(
            get_string('task_processqueue', 'assignfeedback_aicorrection'),
            $task->get_name()
        );
    }
}
