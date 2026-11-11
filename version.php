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
$plugin->version   = 2026111102;

// Moodle 5.2. The 5.x tree moved the webroot into public/ and the CLI scripts
// out of it, so this plugin does not support earlier branches.
$plugin->requires  = 2026042000;
$plugin->supported = [502, 503];

$plugin->maturity  = MATURITY_STABLE;
$plugin->release   = '1.0.0';

// No `dependencies` entry: a feedback subplugin of mod_assign depends on it by
// definition, and declaring it again only invites a redundant check.
//
// `requires` is the 5.2 branching date, which is what Moodle compares against.
// Verified: Moodle 5.2.1 reports $version = 2026042001.00, so this installs.
