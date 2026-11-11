<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Navigation shared by the assignment-level plugin pages.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/** Builds Config, Simulation and Logs tabs for one assignment. */
final class activity_pages {

    /**
     * Render the activity-level tabs.
     *
     * @param int $cmid course-module id
     * @param string $active active tab identifier
     * @return string
     */
    public static function tabs(int $cmid, string $active): string {
        global $OUTPUT;

        $tabs = [
            new \tabobject(
                'queue',
                new \moodle_url('/mod/assign/feedback/aicorrection/queue.php', ['id' => $cmid]),
                get_string('activitytab_queue', helper::COMPONENT)
            ),
            new \tabobject(
                'configuration',
                new \moodle_url('/course/modedit.php', ['update' => $cmid, 'return' => 1]),
                get_string('activitytab_configuration', helper::COMPONENT)
            ),
            new \tabobject(
                'simulation',
                new \moodle_url('/mod/assign/feedback/aicorrection/simulate.php', ['id' => $cmid]),
                get_string('activitytab_simulation', helper::COMPONENT)
            ),
            new \tabobject(
                'logs',
                new \moodle_url('/mod/assign/feedback/aicorrection/logs.php', ['id' => $cmid]),
                get_string('activitytab_logs', helper::COMPONENT)
            ),
        ];

        return $OUTPUT->tabtree($tabs, $active);
    }
}
