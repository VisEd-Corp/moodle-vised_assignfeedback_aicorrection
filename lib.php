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
 * Navigation callbacks for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Add AI Correction tabs directly to the assignment and course secondary navigation.
 *
 * @param settings_navigation $settingsnav
 * @param context $context
 * @return void
 */
function assignfeedback_aicorrection_extend_settings_navigation(
    settings_navigation $settingsnav,
    context $context
): void {
    if ($context instanceof context_module && $context->contextlevel === CONTEXT_MODULE) {
        $cm = get_coursemodule_from_id('assign', $context->instanceid, 0, false, IGNORE_MISSING);
        if (!$cm || !has_capability('mod/assign:grade', $context)) {
            return;
        }
        $modulesettings = $settingsnav->find('modulesettings', navigation_node::TYPE_SETTING);
        if (!$modulesettings) {
            return;
        }
        $modulesettings->add(
            get_string('pluginname', 'assignfeedback_aicorrection'),
            new moodle_url('/mod/assign/feedback/aicorrection/queue.php', ['assignmentid' => (int) $cm->instance]),
            navigation_node::TYPE_SETTING,
            null,
            'assignfeedback_aicorrection_console',
            new pix_icon('i/CheckPermissions', '')
        );
    }
}

/**
 * Add AI Correction console to course navigation for teachers of that course.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 * @return void
 */
function assignfeedback_aicorrection_extend_navigation_course(
    navigation_node $navigation,
    stdClass $course,
    context_course $context
): void {
    if (!has_capability('mod/assign:grade', $context) && !has_capability('moodle/course:manageactivities', $context)) {
        return;
    }
    $navigation->add(
        get_string('pluginname', 'assignfeedback_aicorrection'),
        new moodle_url('/mod/assign/feedback/aicorrection/queue.php'),
        navigation_node::TYPE_SETTING,
        null,
        'assignfeedback_aicorrection_course_console',
        new pix_icon('i/grades', '')
    );
}
