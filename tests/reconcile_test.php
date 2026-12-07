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
 * Tests for which corrections the reconcile task picks up.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

use assignfeedback_aicorrection\task\reconcile_corrections;

/**
 * Covers the selection rule, which is where this task can do real damage.
 *
 * Picking up too much means asking the service to redeliver results that were
 * never lost; picking up too little means the stuck correction this task exists
 * for stays stuck.
 *
 * @covers \assignfeedback_aicorrection\task\reconcile_corrections::stuck_corrections
 */
final class reconcile_test extends \advanced_testcase {
    /** @var int a fixed "now", so the tests do not depend on wall-clock timing. */
    private const NOW = 1800000000;

    /** @var int grace period used throughout: fifteen minutes. */
    private const GRACE = 900;

    /** @var \stdClass the assignment under test. */
    private $assign;

    /**
     * Set up a clean test assignment fixture.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $this->assign = $generator->create_module('assign', ['course' => $course->id]);
    }

    /**
     * Insert one correction row.
     *
     * @param string $status
     * @param string|null $jobid
     * @param int $ageseconds how long ago the row was last modified
     * @param int $attempts value for reconcileattempts
     * @return int the row id
     */
    private function make_row(
        string $status,
        ?string $jobid,
        int $ageseconds,
        int $attempts = 0
    ): int {
        global $DB;

        $generator = $this->getDataGenerator();
        $user = $generator->create_user();

        $gradeid = $DB->insert_record('assign_grades', (object) [
            'assignment' => $this->assign->id,
            'userid' => $user->id,
            'attemptnumber' => 0,
            'timecreated' => self::NOW,
            'timemodified' => self::NOW,
            'grader' => -1,
            'grade' => -1,
        ]);

        return (int) $DB->insert_record('assignfeedback_aicorrection', (object) [
            'assignment' => $this->assign->id,
            'grade' => $gradeid,
            'jobid' => $jobid,
            'status' => $status,
            'reconcileattempts' => $attempts,
            'timecreated' => self::NOW - $ageseconds,
            'timemodified' => self::NOW - $ageseconds,
        ]);
    }

    /**
     * Ids returned by the selection, for comparison.
     *
     * @param int $limit
     * @return int[]
     */
    private function selected(int $limit = 20): array {
        $rows = reconcile_corrections::stuck_corrections(self::NOW, self::GRACE, $limit);

        return array_map('intval', array_keys($rows));
    }

    /**
     * A correction still inside the grace period is left alone.
     *
     * This is the case that matters most: its webhook is probably in flight.
     *
     * @return void
     */
    public function test_a_recent_correction_is_not_chased(): void {
        $this->make_row('awaitingcorrection', 'job-recent', 60);

        $this->assertSame([], $this->selected());
    }

    /**
     * Past the grace period, an awaiting correction is picked up.
     *
     * @return void
     */
    public function test_an_old_awaiting_correction_is_picked_up(): void {
        $id = $this->make_row('awaitingcorrection', 'job-old', 3600);

        $this->assertSame([$id], $this->selected());
    }

    /**
     * A queued correction counts as stuck too.
     *
     * @return void
     */
    public function test_a_queued_correction_is_picked_up(): void {
        $id = $this->make_row('queued', 'job-queued', 3600);

        $this->assertSame([$id], $this->selected());
    }

    /**
     * Statuses that already reached a conclusion are never touched.
     *
     * Re-requesting a published correction would ask the service to redeliver a
     * result this site already acted on.
     *
     * @return void
     */
    public function test_finished_corrections_are_left_alone(): void {
        $this->make_row('completed', 'job-completed', 3600);
        $this->make_row('published', 'job-published', 3600);
        $this->make_row('failed', 'job-failed', 3600);

        $this->assertSame([], $this->selected());
    }

    /**
     * Without a job id there is nothing to ask the service about.
     *
     * Both spellings of absent are covered: the submission never got a reply,
     * or it got one with no id in it.
     *
     * @return void
     */
    public function test_rows_without_a_job_id_are_skipped(): void {
        $this->make_row('awaitingcorrection', null, 3600);
        $this->make_row('awaitingcorrection', '', 3600);

        $this->assertSame([], $this->selected());
    }

    /**
     * The oldest stuck correction is handled first.
     *
     * With a batch limit, order decides who waits another run — and the one
     * waiting longest should not be the one deferred.
     *
     * @return void
     */
    public function test_the_oldest_comes_first(): void {
        $newer = $this->make_row('awaitingcorrection', 'job-newer', 1800);
        $older = $this->make_row('awaitingcorrection', 'job-older', 7200);

        $this->assertSame([$older, $newer], $this->selected());
    }

    /**
     * The batch limit is respected.
     *
     * @return void
     */
    public function test_the_batch_limit_caps_the_selection(): void {
        $this->make_row('awaitingcorrection', 'job-a', 7200);
        $this->make_row('awaitingcorrection', 'job-b', 3600);
        $this->make_row('awaitingcorrection', 'job-c', 1800);

        $this->assertCount(2, $this->selected(2));
    }

    /**
     * Rows that already used up their attempts are still selected.
     *
     * The attempt count is not part of the query on purpose: the task has to
     * see an exhausted row in order to mark it failed. Filtering it out here
     * would leave it pending forever, which is the condition this task exists
     * to end.
     *
     * @return void
     */
    public function test_exhausted_rows_are_still_selected_so_they_can_be_closed(): void {
        $id = $this->make_row('awaitingcorrection', 'job-exhausted', 3600, 99);

        $this->assertSame([$id], $this->selected());
    }
}
