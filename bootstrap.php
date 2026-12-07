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
 * Locates Moodle's config.php for the public file and webhook endpoints.
 *
 * Moodle 5.2 keeps config.php above the public webroot. The DOCUMENT_ROOT
 * fallback also keeps local junction/symlink installations working, because
 * PHP resolves __DIR__ to the link target rather than the installed path.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

$configcandidates = [
    dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . 'config.php',
];

if (!empty($_SERVER['DOCUMENT_ROOT'])) {
    $documentroot = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\');
    $configcandidates[] = dirname($documentroot) . DIRECTORY_SEPARATOR . 'config.php';
}

foreach (array_unique($configcandidates) as $configpath) {
    if (is_readable($configpath)) {
        require_once($configpath);
        return;
    }
}

http_response_code(500);
throw new \RuntimeException('assignfeedback_aicorrection: Moodle config.php could not be located');
