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
 * Dedicated Service Settings tab for AI Correction (Site Admins).
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/bootstrap.php');
// phpcs:enable moodle.Files.MoodleInternal.MoodleInternalGlobalState

use assignfeedback_aicorrection\activity_pages;
use assignfeedback_aicorrection\helper;

require_login();
$sysctx = context_system::instance();
require_capability('moodle/site:config', $sysctx);

$cmid = optional_param('id', 0, PARAM_INT);
$baseurl = new moodle_url('/mod/assign/feedback/aicorrection/service_settings.php', $cmid > 0 ? ['id' => $cmid] : []);

$PAGE->set_url($baseurl);
$PAGE->set_context($sysctx);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('activitytab_servicesettings', helper::COMPONENT));
$PAGE->set_heading(get_string('pluginname', helper::COMPONENT));
$PAGE->navbar->add(get_string('activitytab_servicesettings', helper::COMPONENT));

if (data_submitted() && confirm_sesskey()) {
    set_config('default', optional_param('default', 0, PARAM_BOOL) ? 1 : 0, helper::COMPONENT);
    $pubmode = optional_param('defaultpublicationmode', 'supervised', PARAM_ALPHA);
    set_config('defaultpublicationmode', in_array($pubmode, ['supervised', 'autocorrected'], true) ? $pubmode : 'supervised', helper::COMPONENT);
    $promptmode = optional_param('defaultpromptmode', 'standard', PARAM_ALPHA);
    set_config('defaultpromptmode', in_array($promptmode, ['standard', 'custom'], true) ? $promptmode : 'standard', helper::COMPONENT);
    set_config('defaultinstitution', trim(optional_param('defaultinstitution', 'vised', PARAM_TEXT)), helper::COMPONENT);
    set_config('serviceurl', rtrim(trim(optional_param('serviceurl', '', PARAM_URL)), '/'), helper::COMPONENT);
    set_config('serviceusername', trim(optional_param('serviceusername', 'lms_service', PARAM_TEXT)), helper::COMPONENT);

    $servicepass = optional_param('servicepassword', '', PARAM_RAW);
    if ($servicepass !== '') {
        set_config('servicepassword', $servicepass, helper::COMPONENT);
    }
    $webhooksecret = optional_param('webhooksecret', '', PARAM_RAW);
    if ($webhooksecret !== '') {
        set_config('webhooksecret', $webhooksecret, helper::COMPONENT);
    }

    set_config('webhooktolerance', max(30, optional_param('webhooktolerance', 300, PARAM_INT)), helper::COMPONENT);
    set_config('reconcilegrace', max(60, optional_param('reconcilegrace', 900, PARAM_INT)), helper::COMPONENT);
    set_config('reconcilemaxattempts', max(1, optional_param('reconcilemaxattempts', 8, PARAM_INT)), helper::COMPONENT);
    set_config('reconcilemaxage', max(300, optional_param('reconcilemaxage', DAYSECS, PARAM_INT)), helper::COMPONENT);
    set_config('logretentiondays', max(1, optional_param('logretentiondays', 30, PARAM_INT)), helper::COMPONENT);
    set_config('errorlogretentiondays', max(1, optional_param('errorlogretentiondays', 90, PARAM_INT)), helper::COMPONENT);

    redirect(
        $baseurl,
        get_string('changessaved'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$cfg = get_config(helper::COMPONENT);

echo $OUTPUT->header();
echo activity_pages::tabs($cmid, 'settings');

$defaultchecked = !empty($cfg->default) ? ' checked' : '';
$pubsupervised = ($cfg->defaultpublicationmode ?? 'supervised') === 'supervised' ? ' selected' : '';
$pubauto = ($cfg->defaultpublicationmode ?? '') === 'autocorrected' ? ' selected' : '';
$promptstd = ($cfg->defaultpromptmode ?? 'standard') === 'standard' ? ' selected' : '';
$promptcst = ($cfg->defaultpromptmode ?? '') === 'custom' ? ' selected' : '';
$pwplaceholder = !empty($cfg->servicepassword)
    ? s(get_string('servicepassword_configured', helper::COMPONENT))
    : '';
$whplaceholder = !empty($cfg->webhooksecret)
    ? s(get_string('servicepassword_configured', helper::COMPONENT))
    : '';

echo '<div class="assignfeedback-aicorrection-queue-card p-4">';
echo '<h3 class="h5 mb-3">' . s(get_string('activitytab_servicesettings', helper::COMPONENT)) . '</h3>';
echo '<form method="post" action="' . $baseurl->out(false) . '">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';

echo '<div class="row g-3 mb-4">';
echo '<div class="col-md-3"><div class="form-check form-switch pt-2">';
echo '<input class="form-check-input" type="checkbox" id="cfg_default" name="default" value="1"' . $defaultchecked . '>';
echo '<label class="form-check-label fw-semibold" for="cfg_default">'
    . s(get_string('default', helper::COMPONENT)) . '</label>';
echo '</div><div class="form-text text-muted">' . s(get_string('default_help', helper::COMPONENT)) . '</div></div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_pubmode">'
    . s(get_string('defaultpublicationmode', helper::COMPONENT)) . '</label>';
echo '<select id="cfg_pubmode" name="defaultpublicationmode" class="form-select">';
echo '<option value="supervised"' . $pubsupervised . '>'
    . s(get_string('mode_supervised', helper::COMPONENT)) . '</option>';
echo '<option value="autocorrected"' . $pubauto . '>'
    . s(get_string('mode_autocorrected', helper::COMPONENT)) . '</option>';
echo '</select></div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_promptmode">'
    . s(get_string('defaultpromptmode', helper::COMPONENT)) . '</label>';
echo '<select id="cfg_promptmode" name="defaultpromptmode" class="form-select">';
echo '<option value="standard"' . $promptstd . '>'
    . s(get_string('promptmode_standard', helper::COMPONENT)) . '</option>';
echo '<option value="custom"' . $promptcst . '>'
    . s(get_string('promptmode_custom', helper::COMPONENT)) . '</option>';
echo '</select></div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_inst">'
    . s(get_string('defaultinstitution', helper::COMPONENT)) . '</label>';
echo '<input type="text" id="cfg_inst" name="defaultinstitution" class="form-control" value="'
    . s((string) ($cfg->defaultinstitution ?? 'vised')) . '">';
echo '</div></div>';

echo '<hr class="my-4"><h4 class="h6 fw-bold mb-3">'
    . s(get_string('servicesection_connection', helper::COMPONENT)) . '</h4>';
echo '<div class="row g-3 mb-4">';
echo '<div class="col-md-6">';
echo '<label class="form-label fw-semibold" for="cfg_serviceurl">'
    . s(get_string('serviceurl', helper::COMPONENT)) . '</label>';
echo '<input type="url" id="cfg_serviceurl" name="serviceurl" class="form-control" '
    . 'placeholder="http://127.0.0.1:8000" value="' . s((string) ($cfg->serviceurl ?? '')) . '">';
echo '<div class="form-text text-muted">' . s(get_string('serviceurl_desc', helper::COMPONENT)) . '</div></div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_serviceusername">'
    . s(get_string('serviceusername', helper::COMPONENT)) . '</label>';
echo '<input type="text" id="cfg_serviceusername" name="serviceusername" class="form-control" value="'
    . s((string) ($cfg->serviceusername ?? 'lms_service')) . '">';
echo '</div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_servicepassword">'
    . s(get_string('servicepassword', helper::COMPONENT)) . '</label>';
echo '<input type="password" id="cfg_servicepassword" name="servicepassword" class="form-control" '
    . 'placeholder="' . $pwplaceholder . '" autocomplete="new-password">';
echo '</div>';

echo '<div class="col-md-6">';
echo '<label class="form-label fw-semibold" for="cfg_webhooksecret">'
    . s(get_string('webhooksecret', helper::COMPONENT)) . '</label>';
echo '<input type="password" id="cfg_webhooksecret" name="webhooksecret" class="form-control" '
    . 'placeholder="' . $whplaceholder . '" autocomplete="new-password">';
echo '<div class="form-text text-muted">' . s(get_string('webhooksecret_desc', helper::COMPONENT)) . '</div></div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_webhooktolerance">'
    . s(get_string('webhooktolerance', helper::COMPONENT)) . '</label>';
echo '<input type="number" id="cfg_webhooktolerance" name="webhooktolerance" class="form-control" value="'
    . (int) ($cfg->webhooktolerance ?? 300) . '">';
echo '</div></div>';

echo '<hr class="my-4"><h4 class="h6 fw-bold mb-3">'
    . s(get_string('logsettings_reconciliation', helper::COMPONENT)) . '</h4>';
echo '<div class="row g-3 mb-4">';
echo '<div class="col-md-2">';
echo '<label class="form-label fw-semibold" for="cfg_reconcilegrace">'
    . s(get_string('reconcilegrace', helper::COMPONENT) . ' ' . get_string('seconds_short', helper::COMPONENT))
    . '</label>';
echo '<input type="number" id="cfg_reconcilegrace" name="reconcilegrace" class="form-control" value="'
    . (int) ($cfg->reconcilegrace ?? 900) . '">';
echo '</div>';

echo '<div class="col-md-2">';
echo '<label class="form-label fw-semibold" for="cfg_reconcilemaxattempts">'
    . s(get_string('reconcilemaxattempts', helper::COMPONENT)) . '</label>';
echo '<input type="number" id="cfg_reconcilemaxattempts" name="reconcilemaxattempts" class="form-control" value="'
    . (int) ($cfg->reconcilemaxattempts ?? 8) . '">';
echo '</div>';

echo '<div class="col-md-2">';
echo '<label class="form-label fw-semibold" for="cfg_reconcilemaxage">'
    . s(get_string('reconcilemaxage', helper::COMPONENT) . ' ' . get_string('seconds_short', helper::COMPONENT))
    . '</label>';
echo '<input type="number" id="cfg_reconcilemaxage" name="reconcilemaxage" class="form-control" value="'
    . (int) ($cfg->reconcilemaxage ?? DAYSECS) . '">';
echo '</div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_logretentiondays">'
    . s(get_string('logretentiondays', helper::COMPONENT)) . '</label>';
echo '<input type="number" id="cfg_logretentiondays" name="logretentiondays" class="form-control" value="'
    . (int) ($cfg->logretentiondays ?? 30) . '">';
echo '</div>';

echo '<div class="col-md-3">';
echo '<label class="form-label fw-semibold" for="cfg_errorlogretentiondays">'
    . s(get_string('errorlogretentiondays', helper::COMPONENT)) . '</label>';
echo '<input type="number" id="cfg_errorlogretentiondays" name="errorlogretentiondays" class="form-control" value="'
    . (int) ($cfg->errorlogretentiondays ?? 90) . '">';
echo '</div></div>';

echo '<div class="mt-4 pt-2 border-top">';
echo '<button type="submit" class="btn btn-primary">' . s(get_string('savechanges')) . '</button>';
echo '</div></form></div>';

echo $OUTPUT->footer();
