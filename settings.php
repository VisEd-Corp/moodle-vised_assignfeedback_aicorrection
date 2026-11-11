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
 * Site-level settings for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$settings->add(new admin_setting_configcheckbox(
    'assignfeedback_aicorrection/default',
    new lang_string('default', 'assignfeedback_aicorrection'),
    new lang_string('default_help', 'assignfeedback_aicorrection'),
    0
));

$settings->add(new admin_setting_configselect(
    'assignfeedback_aicorrection/defaultpublicationmode',
    new lang_string('defaultpublicationmode', 'assignfeedback_aicorrection'),
    new lang_string('defaultpublicationmode_desc', 'assignfeedback_aicorrection'),
    'supervised',
    [
        'supervised' => new lang_string('mode_supervised', 'assignfeedback_aicorrection'),
        'autocorrected' => new lang_string('mode_autocorrected', 'assignfeedback_aicorrection'),
    ]
));

$settings->add(new admin_setting_configselect(
    'assignfeedback_aicorrection/defaultpromptmode',
    new lang_string('defaultpromptmode', 'assignfeedback_aicorrection'),
    new lang_string('defaultpromptmode_desc', 'assignfeedback_aicorrection'),
    'standard',
    [
        'standard' => new lang_string('promptmode_standard', 'assignfeedback_aicorrection'),
        'custom' => new lang_string('promptmode_custom', 'assignfeedback_aicorrection'),
    ]
));

$settings->add(new admin_setting_configtext(
    'assignfeedback_aicorrection/defaultinstitution',
    new lang_string('defaultinstitution', 'assignfeedback_aicorrection'),
    new lang_string('defaultinstitution_desc', 'assignfeedback_aicorrection'),
    'vised',
    PARAM_TEXT
));

// Kept configurable rather than derived, because the service moves: it runs on
// a workstation during development and on a server later, and in Docker it is
// reached by container hostname rather than localhost.
$settings->add(new admin_setting_configtext(
    'assignfeedback_aicorrection/serviceurl',
    new lang_string('serviceurl', 'assignfeedback_aicorrection'),
    new lang_string('serviceurl_desc', 'assignfeedback_aicorrection'),
    '',
    PARAM_URL
));

$settings->add(new admin_setting_configtext(
    'assignfeedback_aicorrection/serviceusername',
    new lang_string('serviceusername', 'assignfeedback_aicorrection'),
    new lang_string('serviceusername_desc', 'assignfeedback_aicorrection'),
    'lms_service',
    PARAM_TEXT
));

$settings->add(new admin_setting_configpasswordunmask(
    'assignfeedback_aicorrection/servicepassword',
    new lang_string('servicepassword', 'assignfeedback_aicorrection'),
    new lang_string('servicepassword_desc', 'assignfeedback_aicorrection'),
    ''
));

$settings->add(new admin_setting_configpasswordunmask(
    'assignfeedback_aicorrection/webhooksecret',
    new lang_string('webhooksecret', 'assignfeedback_aicorrection'),
    new lang_string('webhooksecret_desc', 'assignfeedback_aicorrection'),
    ''
));

// Must match the service's WEBHOOK_SIGNATURE_TOLERANCE_SECONDS. Both sides
// agreeing on one number is what makes the replay window meaningful.
$settings->add(new admin_setting_configduration(
    'assignfeedback_aicorrection/webhooktolerance',
    new lang_string('webhooktolerance', 'assignfeedback_aicorrection'),
    new lang_string('webhooktolerance_desc', 'assignfeedback_aicorrection'),
    300
));

// ── Reconciliation ───────────────────────────────────────────────────────────
// A correction reaches its grade over a webhook. These bound what happens when
// that delivery is lost: how long to wait before chasing it, how many times to
// ask, and when to stop calling it pending and call it failed.

$settings->add(new admin_setting_configduration(
    'assignfeedback_aicorrection/reconcilegrace',
    new lang_string('reconcilegrace', 'assignfeedback_aicorrection'),
    new lang_string('reconcilegrace_desc', 'assignfeedback_aicorrection'),
    15 * MINSECS
));

$settings->add(new admin_setting_configtext(
    'assignfeedback_aicorrection/reconcilemaxattempts',
    new lang_string('reconcilemaxattempts', 'assignfeedback_aicorrection'),
    new lang_string('reconcilemaxattempts_desc', 'assignfeedback_aicorrection'),
    8,
    PARAM_INT
));

$settings->add(new admin_setting_configduration(
    'assignfeedback_aicorrection/reconcilemaxage',
    new lang_string('reconcilemaxage', 'assignfeedback_aicorrection'),
    new lang_string('reconcilemaxage_desc', 'assignfeedback_aicorrection'),
    DAYSECS
));

// Operational logs are intentionally bounded. Errors remain longer because
// they are the records most likely to be needed in a delayed support request.
$settings->add(new admin_setting_heading(
    'assignfeedback_aicorrection/logsettings',
    new lang_string('logsettings', 'assignfeedback_aicorrection'),
    new lang_string('logsettings_desc', 'assignfeedback_aicorrection')
));

$settings->add(new admin_setting_configtext(
    'assignfeedback_aicorrection/logretentiondays',
    new lang_string('logretentiondays', 'assignfeedback_aicorrection'),
    new lang_string('logretentiondays_desc', 'assignfeedback_aicorrection'),
    30,
    PARAM_INT
));

$settings->add(new admin_setting_configtext(
    'assignfeedback_aicorrection/errorlogretentiondays',
    new lang_string('errorlogretentiondays', 'assignfeedback_aicorrection'),
    new lang_string('errorlogretentiondays_desc', 'assignfeedback_aicorrection'),
    90,
    PARAM_INT
));

$settings->add(new admin_setting_heading(
    'assignfeedback_aicorrection/queuemonitorheading',
    new lang_string('queuestatusheading', 'assignfeedback_aicorrection'),
    new lang_string('openqueuemonitor_settings_desc', 'assignfeedback_aicorrection')
));
