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
 * Unified VisEd tab bar and teacher-scoped assignment selector for AI Correction pages.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Builds the 5-tab navigation (Queue Status, Assignment Configuration, Simulate Correction,
 * Operational Logs, and Service Settings) matching the other VisEd suite plugins.
 */
final class activity_pages {

    /**
     * Render the unified VisEd tab tree across all AI Correction pages.
     *
     * @param int $cmid course-module id (0 when in global/multi-course view)
     * @param string $active active tab identifier: queue, configuration, simulation, logs, settings
     * @return string
     */
    public static function tabs(int $cmid, string $active): string {
        global $OUTPUT, $USER;

        $params = $cmid > 0 ? ['id' => $cmid] : [];

        $tabs = [
            new \tabobject(
                'queue',
                new \moodle_url('/mod/assign/feedback/aicorrection/queue.php', $params),
                get_string('activitytab_queue', helper::COMPONENT)
            ),
            new \tabobject(
                'configuration',
                new \moodle_url('/mod/assign/feedback/aicorrection/configure.php', $params),
                get_string('activitytab_configuration', helper::COMPONENT)
            ),
            new \tabobject(
                'simulation',
                new \moodle_url('/mod/assign/feedback/aicorrection/simulate.php', $params),
                get_string('activitytab_simulation', helper::COMPONENT)
            ),
            new \tabobject(
                'logs',
                new \moodle_url('/mod/assign/feedback/aicorrection/logs.php', $params),
                get_string('activitytab_logs', helper::COMPONENT)
            ),
        ];

        if (queue_manager::is_global_manager((int) ($USER->id ?? 0))) {
            $tabs[] = new \tabobject(
                'settings',
                new \moodle_url('/mod/assign/feedback/aicorrection/service_settings.php', $params),
                get_string('activitytab_servicesettings', helper::COMPONENT)
            );
        }

        return $OUTPUT->tabtree($tabs, $active);
    }

    /**
     * Resolve the default accessible course-module ID for a teacher/admin when none was passed.
     *
     * @param int $userid
     * @return int cmid or 0 when none available
     */
    public static function default_accessible_cmid(int $userid): int {
        $accessible = queue_manager::get_accessible_assignments($userid, false);
        if (empty($accessible)) {
            return 0;
        }
        // Prefer an AI-enabled assignment first.
        foreach ($accessible as $a) {
            if ((string) $a->aicorrectionenabled === '1') {
                return (int) $a->cmid;
            }
        }
        $first = reset($accessible);
        return (int) $first->cmid;
    }

    /**
     * Render a teacher-scoped Course & Assignment selector bar so teachers/admins can switch
     * between their authorized assignments directly inside any tab.
     *
     * @param int $currentcmid
     * @param string $scriptpath e.g. '/mod/assign/feedback/aicorrection/configure.php'
     * @param bool $allowall whether to include an "All My Courses / Assignments" option (id=0)
     * @return string HTML
     */
    public static function assignment_selector(
        int $currentcmid,
        string $scriptpath,
        bool $allowall = false
    ): string {
        global $USER;

        $accessible = queue_manager::get_accessible_assignments((int) ($USER->id ?? 0), false);
        if (empty($accessible)) {
            return '';
        }

        $actionurl = (new \moodle_url($scriptpath))->out_omit_querystring();
        $optionshtml = '';
        if ($allowall) {
            $sel = $currentcmid === 0 ? ' selected' : '';
            $alllabel = queue_manager::is_global_manager((int) ($USER->id ?? 0))
                ? get_string('allassignments', helper::COMPONENT)
                : get_string('allmyassignments', helper::COMPONENT);
            $optionshtml .= '<option value="0"' . $sel . '>' . s($alllabel) . '</option>';
        }

        foreach ($accessible as $a) {
            $cmid = (int) $a->cmid;
            $sel = $currentcmid === $cmid ? ' selected' : '';
            $badge = ((string) $a->aicorrectionenabled === '1') ? ' [AI]' : '';
            $label = format_string($a->courseshortname) . ' — ' . format_string($a->name) . $badge;
            $optionshtml .= '<option value="' . $cmid . '"' . $sel . '>' . s($label) . '</option>';
        }

        return '<form method="get" action="' . s($actionurl) . '" class="d-flex align-items-center gap-2 mb-3 aic-context-bar">'
            . '<label for="aic-cmid-select" class="fw-semibold text-secondary mb-0 small text-uppercase">'
            . s(get_string('selectcourseassignment', helper::COMPONENT))
            . ':</label>'
            . '<select id="aic-cmid-select" name="id" class="form-select form-select-sm w-auto" onchange="this.form.submit()">'
            . $optionshtml
            . '</select>'
            . '</form>';
    }
}
