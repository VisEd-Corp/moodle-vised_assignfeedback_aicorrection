<?php
// This file is part of Moodle - http://moodle.org/.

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
error_log('assignfeedback_aicorrection: Moodle config.php could not be located');
exit;
