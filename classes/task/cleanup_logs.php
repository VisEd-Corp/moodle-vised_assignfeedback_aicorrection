<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Removes expired operational logs.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection\task;

defined('MOODLE_INTERNAL') || die();

/** Applies the configured retention windows once a day. */
final class cleanup_logs extends \core\task\scheduled_task {

    public function get_name(): string {
        return get_string('task_cleanuplogs', 'assignfeedback_aicorrection');
    }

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
            'assignfeedback_ailog',
            'level <> :error AND timecreated < :cutoff',
            ['error' => 'error', 'cutoff' => $now - ($days * DAYSECS)]
        );
        $DB->delete_records_select(
            'assignfeedback_ailog',
            'level = :error AND timecreated < :cutoff',
            ['error' => 'error', 'cutoff' => $now - ($errordays * DAYSECS)]
        );
    }
}
