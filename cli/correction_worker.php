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
 * Dedicated queue worker for AI correction submissions.
 *
 * This is a deployment fallback for sites that do not keep Moodle's global
 * cron alive. It intentionally processes only this plugin's submission task;
 * the normal Moodle cron is still required for every other scheduled task.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
$configfile = dirname(__DIR__, 6) . '/config.php';
if (!is_readable($configfile)) {
    // A development checkout may be linked into Moodle. In that case PHP
    // resolves __DIR__ to the checkout, so use the Moodle root as the working
    // directory (the same convention as Moodle's own CLI commands).
    $configfile = getcwd() . '/config.php';
}
if (!is_readable($configfile)) {
    fwrite(STDERR, "Moodle config.php was not found. Run this command from the Moodle root.\n");
    exit(1);
}

require($configfile);
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params([
    'help' => false,
    'interval' => 30,
    'once' => false,
], [
    'h' => 'help',
    'i' => 'interval',
]);

if ($unrecognised) {
    cli_error('Unknown option(s): ' . implode(', ', $unrecognised));
}

$help = <<<HELP
AI correction queue worker.

Polls only assignfeedback_aicorrection submission tasks. This worker is a
fallback for environments without a continuously running Moodle cron; it does
not replace the global cron required by Moodle's other components.

Options:
  -h, --help          Print this help.
  -i, --interval=N    Seconds between queue checks (3-3600, default: 30).
      --once          Process the current queue once and exit.

Example:
  php public/mod/assign/feedback/aicorrection/cli/correction_worker.php --interval=30

HELP;

if ($options['help']) {
    echo $help;
    exit(0);
}

$interval = filter_var($options['interval'], FILTER_VALIDATE_INT);
if ($interval === false || $interval < 3 || $interval > 3600) {
    cli_error('The interval must be an integer between 3 and 3600 seconds.');
}

if (CLI_MAINTENANCE) {
    cli_error('CLI maintenance mode is active; task execution is suspended.');
}

if (moodle_needs_upgrading()) {
    cli_error('A Moodle upgrade is pending; task execution is suspended.');
}

if (!get_config('core', 'cron_enabled')) {
    cli_error('Moodle cron is disabled in site configuration.');
}

core_php_time_limit::raise();
raise_memory_limit(MEMORY_EXTRA);
\core\cron::setup_user();
\core\local\cli\shutdown::script_supports_graceful_exit();

$lockfactory = \core\lock\lock_config::get_lock_factory('assignfeedback_aicorrection');
$workerlock = $lockfactory->get_lock('correction_worker', 0);
if (!$workerlock) {
    mtrace('Another AI correction worker is already running.');
    exit(0);
}

$classname = \assignfeedback_aicorrection\task\submit_correction::class;
$once = !empty($options['once']);

try {
    mtrace("AI correction worker started; polling every {$interval} seconds.");

    do {
        $cyclestarted = time();
        $taskcount = 0;
        while ($task = \core\task\manager::get_next_adhoc_task(time(), true, $classname)) {
            \core\cron::run_inner_adhoc_task($task);
            $taskcount++;
            unset($task);
        }

        if ($taskcount > 0) {
            mtrace("Processed {$taskcount} AI correction task(s).");
        }

        if ($once || \core\local\cli\shutdown::should_gracefully_exit()) {
            break;
        }

        $sleeptime = max(1, $interval - (time() - $cyclestarted));
        sleep($sleeptime);
    } while (true);
} finally {
    $workerlock->release();
}

mtrace('AI correction worker stopped.');
