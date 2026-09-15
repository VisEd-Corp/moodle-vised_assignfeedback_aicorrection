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
 * Event observers.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

use assignfeedback_aicorrection\task\submit_correction;
use core\task\manager;

defined('MOODLE_INTERNAL') || die();

/**
 * Reacts to assignment submissions.
 */
class observer {

    /**
     * Queue a correction when a submission is finalised.
     *
     * Only queues; the HTTP call happens in an ad hoc task. An event observer
     * runs in the student's request, so anything slow or failure-prone here
     * would show up as a broken submission for them.
     *
     * @param \mod_assign\event\assessable_submitted $event
     * @return void
     */
    public static function assessable_submitted(\mod_assign\event\assessable_submitted $event): void {
        global $DB;

        // The same event fires when a draft is saved. `submission_editable`
        // false means the student can no longer change it — that is the
        // definitive submission, and the only point where correcting is valid.
        if (!empty($event->other['submission_editable'])) {
            return;
        }

        $submission = $DB->get_record(
            'assign_submission',
            ['id' => $event->objectid],
            '*',
            IGNORE_MISSING
        );
        if (empty($submission)) {
            return;
        }

        // Group submissions have no single owner to attribute the correction to,
        // and the service anonymises one student name per job. Out of scope.
        if (empty($submission->userid)) {
            return;
        }

        if (!self::is_enabled_for_assignment($submission->assignment)) {
            return;
        }

        if (!helper::is_configured()) {
            // Nothing to send to. Logged rather than thrown: a misconfigured
            // service must not break the student's submission.
            debugging(
                'assignfeedback_aicorrection: service not configured, submission not queued',
                DEBUG_DEVELOPER
            );
            return;
        }

        // Freeze the pedagogical configuration at submission time. A teacher
        // can edit the assignment before cron runs; that must not silently
        // change what this already-submitted Attempt is evaluated against.
        $evaluationconfig = evaluation_config::for_assignment((int) $submission->assignment);

        manager::queue_adhoc_task(
            submit_correction::instance($submission->id, $evaluationconfig),
            // Deduplicate: if a task for this submission is already queued,
            // do not add a second one.
            true
        );
    }

    /**
     * Whether this feedback plugin is enabled on the given assignment.
     *
     * @param int $assignmentid
     * @return bool
     */
    private static function is_enabled_for_assignment(int $assignmentid): bool {
        global $DB;

        $enabled = $DB->get_field(
            'assign_plugin_config',
            'value',
            [
                'assignment' => $assignmentid,
                'plugin' => 'aicorrection',
                'subtype' => 'assignfeedback',
                'name' => 'enabled',
            ],
            IGNORE_MISSING
        );

        return !empty($enabled);
    }
}
