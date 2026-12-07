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
 * Removes expired operational logs.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Applies the configured retention windows once a day.
 */
final class cleanup_logs extends \core\task\scheduled_task {
    /**
     * Return translated task display name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_cleanuplogs', 'assignfeedback_aicorrection');
    }

    /**
     * Purge expired info/warning and error operational logs.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $days = (int) get_config('assignfeedback_aicorrection', 'logretentiondays');
        $errordays = (int) get_config('assignfeedback_aicorrection', 'errorlogretentiondays');
        if ($days <= 0) {
            $days = 30;
        }
        if ($errordays <= 0) {
            $errordays = 90;
        }
        $errordays = max($days, $errordays);

        $now = time();
        $DB->delete_records_select(
            'assignfeedback_aicorrection_log',
            'level <> :error AND timecreated < :cutoff',
            ['error' => 'error', 'cutoff' => $now - ($days * DAYSECS)]
        );
        $DB->delete_records_select(
            'assignfeedback_aicorrection_log',
            'level = :error AND timecreated < :cutoff',
            ['error' => 'error', 'cutoff' => $now - ($errordays * DAYSECS)]
        );
    }
}
