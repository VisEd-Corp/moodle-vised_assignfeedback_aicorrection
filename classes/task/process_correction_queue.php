<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Native scheduled worker for queued AI corrections.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Drains only this plugin's ad hoc submission queue.
 *
 * Moodle's global cron already processes ad hoc tasks. This scheduled task is
 * deliberately scoped to the plugin so an installation gets an explicit,
 * visible worker in the Scheduled tasks screen without requiring a separate
 * operating-system daemon. Task locks make it safe when Moodle's general ad
 * hoc processor reaches the same queue concurrently.
 */
final class process_correction_queue extends \core\task\scheduled_task {

    /** Maximum jobs handled by one scheduled run. */
    private const BATCH_SIZE = 20;

    /**
     * Name displayed in Site administration.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_processqueue', 'assignfeedback_aicorrection');
    }

    /**
     * Process due correction submissions.
     *
     * @return void
     */
    public function execute(): void {
        set_config('lastworkerrun', time(), 'assignfeedback_aicorrection');
        $count = 0;
        $classname = submit_correction::class;

        while ($count < self::BATCH_SIZE
                && ($task = \core\task\manager::get_next_adhoc_task(time(), true, $classname))) {
            \core\cron::run_inner_adhoc_task($task);
            unset($task);
            $count++;
        }

        mtrace("Processed {$count} queued AI correction task(s).");
    }
}
