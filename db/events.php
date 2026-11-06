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
 * Event observers for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        // This event is emitted immediately after the submission file is
        // stored, before Moodle tries to send the submission-receipt email.
        // Queueing here keeps AI correction independent from SMTP failures.
        'eventname' => '\\mod_assign\\event\\submission_created',
        'callback'  => '\\assignfeedback_aicorrection\\observer::submission_created',
        'internal'  => false,
    ],
    [
        // A replacement file reuses the same assign_submission row and emits
        // submission_updated rather than submission_created.
        'eventname' => '\\mod_assign\\event\\submission_updated',
        'callback'  => '\\assignfeedback_aicorrection\\observer::submission_updated',
        'internal'  => false,
    ],
    [
        // Fires both on draft saves and on assessable submissions; the
        // observer tells them apart using the stored submission status.
        'eventname' => '\mod_assign\event\assessable_submitted',
        'callback'  => '\assignfeedback_aicorrection\observer::assessable_submitted',
        // Not internal: the observer only queues a task, so it must not run
        // inside the submission transaction.
        'internal'  => false,
    ],
    [
        // Removing a submission does not remove its grade or feedback rows in
        // mod_assign. Invalidate the old AI result so a replacement file is
        // never presented as if it had already been corrected.
        'eventname' => '\\mod_assign\\event\\submission_removed',
        'callback'  => '\\assignfeedback_aicorrection\\observer::submission_removed',
        'internal'  => false,
    ],
    [
        // SCORM 1.2 Paper completion event (e.g. cmi.core.lesson_status = completed).
        'eventname' => '\\mod_scorm\\event\\status_submitted',
        'callback'  => '\\assignfeedback_aicorrection\\scorm_paper_bridge::on_scorm_event',
        'internal'  => false,
    ],
    [
        // SCORM 1.2 Paper score submission event.
        'eventname' => '\\mod_scorm\\event\\scoreraw_submitted',
        'callback'  => '\\assignfeedback_aicorrection\\scorm_paper_bridge::on_scorm_event',
        'internal'  => false,
    ],
];
