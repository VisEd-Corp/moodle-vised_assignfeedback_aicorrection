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
 * Scheduled tasks for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => 'assignfeedback_aicorrection\task\process_correction_queue',

        // Native worker registered with Moodle. Moodle schedules at minute
        // resolution, so the dedicated CLI worker remains available when a
        // strict 30-second polling interval is required.
        'minute' => '*',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
        'disabled' => 0,
    ],
    [
        'classname' => 'assignfeedback_aicorrection\task\reconcile_corrections',

        // Every fifteen minutes. The correction pipeline takes 30-60 seconds,
        // so this is far slower than the work it watches over — which is the
        // point: it should notice a lost delivery, not poll for a normal one.
        // The grace period setting is what actually keeps it off in-flight
        // webhooks; this interval only paces how often a stuck row is retried.
        'minute' => '*/15',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
        'disabled' => 0,
    ],
    [
        'classname' => 'assignfeedback_aicorrection\task\cleanup_logs',
        'minute' => '37',
        'hour' => '2',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
        'disabled' => 0,
    ],
];
