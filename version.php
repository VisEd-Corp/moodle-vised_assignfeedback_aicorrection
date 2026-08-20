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
 * Version details for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'assignfeedback_aicorrection';
$plugin->version   = 2026082000;

// Moodle 5.2. The 5.x tree moved the webroot into public/ and the CLI scripts
// out of it, so this plugin does not support earlier branches.
$plugin->requires  = 2026042000;

$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '0.1.0';

// Feedback subplugins are ordered in the grading form; the AI result is shown
// before the teacher's own comments so a supervised review reads top-down.
$plugin->dependencies = [
    'mod_assign' => ANY_VERSION,
];
