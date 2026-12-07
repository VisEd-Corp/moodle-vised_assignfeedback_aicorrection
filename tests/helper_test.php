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
 * Tests for the Score that counts across Attempts.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

/**
 * Covers `helper::best_grade100`, which implements the VisEd rule that the best
 * Score among a Student's Attempts is the one that counts.
 *
 * @covers \assignfeedback_aicorrection\helper::best_grade100
 */
final class helper_test extends \advanced_testcase {
    /**
     * Ensure the service-facing upload cap remains exactly 10 MiB.
     *
     * @return void
     */
    public function test_pdf_limit_is_ten_mebibytes(): void {

        $this->assertSame(10 * 1024 * 1024, helper::MAX_PDF_BYTES);
    }

    /**
     * Ensure publication modes are available even when locallib.php is not loaded.
     *
     * @return void
     */
    public function test_publication_modes_are_self_contained(): void {

        $this->assertSame('autocorrected', helper::MODE_AUTO);
        $this->assertSame('supervised', helper::MODE_SUPERVISED);
    }

    /** @var \stdClass the assignment under test. */
    private $assign;

    /** @var \stdClass a second assignment, used to prove scoping. */
    private $otherassign;

    /** @var \stdClass the student under test. */
    private $student;

    /** @var \stdClass a second student, used to prove scoping. */
    private $otherstudent;

    /**
     * Two assignments and two students, so scoping failures cannot pass.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();

        $this->assign = $generator->create_module('assign', ['course' => $course->id]);
        $this->otherassign = $generator->create_module('assign', ['course' => $course->id]);
        $this->student = $generator->create_and_enrol($course, 'student');
        $this->otherstudent = $generator->create_and_enrol($course, 'student');
    }

    /**
     * Record one Attempt with a Score, as the webhook would leave it.
     *
     * @param \stdClass $assign
     * @param \stdClass $user
     * @param int $attemptnumber
     * @param float|null $grade100 null models an Attempt with no Score yet
     * @return void
     */
    private function record_attempt(
        \stdClass $assign,
        \stdClass $user,
        int $attemptnumber,
        ?float $grade100
    ): void {
        global $DB;

        $gradeid = $DB->insert_record('assign_grades', (object) [
            'assignment' => $assign->id,
            'userid' => $user->id,
            'attemptnumber' => $attemptnumber,
            'timecreated' => time(),
            'timemodified' => time(),
            'grader' => -1,
            'grade' => -1,
        ]);

        $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $assign->id,
            'grade' => $gradeid,
            'jobid' => 'job-' . $assign->id . '-' . $user->id . '-' . $attemptnumber,
            'status' => $grade100 === null ? 'awaitingcorrection' : 'completed',
            'grade100' => $grade100,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * No Attempt at all is not a Score of zero.
     *
     * @return void
     */
    public function test_no_attempts_has_no_counting_score(): void {
        $this->assertNull(
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }

    /**
     * An Attempt still awaiting correction carries no Score.
     *
     * This is the behaviour SysClass gets for free from `MAX` skipping NULL, and
     * the reason neither implementation filters on status.
     *
     * @return void
     */
    public function test_unscored_attempts_have_no_counting_score(): void {
        $this->record_attempt($this->assign, $this->student, 0, null);
        $this->record_attempt($this->assign, $this->student, 1, null);

        $this->assertNull(
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }

    /**
     * A single Attempt counts as itself.
     *
     * @return void
     */
    public function test_single_attempt_counts_as_itself(): void {
        $this->record_attempt($this->assign, $this->student, 0, 72.5);

        $this->assertEquals(
            72.5,
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }

    /**
     * The best Score wins, not the most recent one.
     *
     * The later, lower Attempt is the case the rule exists for: mod_assign would
     * send 61 to the gradebook on its own.
     *
     * @return void
     */
    public function test_best_score_wins_over_the_latest(): void {
        $this->record_attempt($this->assign, $this->student, 0, 88.0);
        $this->record_attempt($this->assign, $this->student, 1, 61.0);

        $this->assertEquals(
            88.0,
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }

    /**
     * A later, higher Attempt does win.
     *
     * @return void
     */
    public function test_a_better_later_attempt_wins(): void {
        $this->record_attempt($this->assign, $this->student, 0, 40.0);
        $this->record_attempt($this->assign, $this->student, 1, 91.0);

        $this->assertEquals(
            91.0,
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }

    /**
     * An unscored Attempt does not erase a Score already earned.
     *
     * @return void
     */
    public function test_an_unscored_attempt_does_not_lower_the_best(): void {
        $this->record_attempt($this->assign, $this->student, 0, 77.0);
        $this->record_attempt($this->assign, $this->student, 1, null);

        $this->assertEquals(
            77.0,
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }

    /**
     * One Student's Attempts never reach another's Score.
     *
     * @return void
     */
    public function test_scores_are_scoped_to_one_student(): void {
        $this->record_attempt($this->assign, $this->otherstudent, 0, 100.0);
        $this->record_attempt($this->assign, $this->student, 0, 55.0);

        $this->assertEquals(
            55.0,
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }

    /**
     * Another Assignment's Score never counts here.
     *
     * @return void
     */
    public function test_scores_are_scoped_to_one_assignment(): void {
        $this->record_attempt($this->otherassign, $this->student, 0, 100.0);
        $this->record_attempt($this->assign, $this->student, 0, 55.0);

        $this->assertEquals(
            55.0,
            helper::best_grade100((int) $this->assign->id, (int) $this->student->id)
        );
    }
}
