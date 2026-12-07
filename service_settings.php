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

require_once(__DIR__ . '/bootstrap.php');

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
?>
<div class="assignfeedback-aicorrection-queue-card p-4">
    <h3 class="h5 mb-3"><?php echo s(get_string('activitytab_servicesettings', helper::COMPONENT)); ?></h3>

    <form method="post" action="<?php echo $baseurl->out(false); ?>">
        <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">

        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="form-check form-switch pt-2">
                    <input class="form-check-input" type="checkbox" id="cfg_default" name="default" value="1" <?php echo !empty($cfg->default) ? 'checked' : ''; ?>>
                    <label class="form-check-label fw-semibold" for="cfg_default">
                        <?php echo s(get_string('default', helper::COMPONENT)); ?>
                    </label>
                </div>
                <div class="form-text text-muted"><?php echo s(get_string('default_help', helper::COMPONENT)); ?></div>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_pubmode"><?php echo s(get_string('defaultpublicationmode', helper::COMPONENT)); ?></label>
                <select id="cfg_pubmode" name="defaultpublicationmode" class="form-select">
                    <option value="supervised" <?php echo ($cfg->defaultpublicationmode ?? 'supervised') === 'supervised' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('mode_supervised', helper::COMPONENT)); ?>
                    </option>
                    <option value="autocorrected" <?php echo ($cfg->defaultpublicationmode ?? '') === 'autocorrected' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('mode_autocorrected', helper::COMPONENT)); ?>
                    </option>
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_promptmode"><?php echo s(get_string('defaultpromptmode', helper::COMPONENT)); ?></label>
                <select id="cfg_promptmode" name="defaultpromptmode" class="form-select">
                    <option value="standard" <?php echo ($cfg->defaultpromptmode ?? 'standard') === 'standard' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('promptmode_standard', helper::COMPONENT)); ?>
                    </option>
                    <option value="custom" <?php echo ($cfg->defaultpromptmode ?? '') === 'custom' ? 'selected' : ''; ?>>
                        <?php echo s(get_string('promptmode_custom', helper::COMPONENT)); ?>
                    </option>
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_inst"><?php echo s(get_string('defaultinstitution', helper::COMPONENT)); ?></label>
                <input type="text" id="cfg_inst" name="defaultinstitution" class="form-control"
                       value="<?php echo s((string) ($cfg->defaultinstitution ?? 'vised')); ?>">
            </div>
        </div>

        <hr class="my-4">
        <h4 class="h6 fw-bold mb-3"><?php echo s(get_string('servicesection_connection', helper::COMPONENT)); ?></h4>

        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <label class="form-label fw-semibold" for="cfg_serviceurl"><?php echo s(get_string('serviceurl', helper::COMPONENT)); ?></label>
                <input type="url" id="cfg_serviceurl" name="serviceurl" class="form-control"
                       placeholder="http://127.0.0.1:8000"
                       value="<?php echo s((string) ($cfg->serviceurl ?? '')); ?>">
                <div class="form-text text-muted"><?php echo s(get_string('serviceurl_desc', helper::COMPONENT)); ?></div>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_serviceusername"><?php echo s(get_string('serviceusername', helper::COMPONENT)); ?></label>
                <input type="text" id="cfg_serviceusername" name="serviceusername" class="form-control"
                       value="<?php echo s((string) ($cfg->serviceusername ?? 'lms_service')); ?>">
            </div>

            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_servicepassword"><?php echo s(get_string('servicepassword', helper::COMPONENT)); ?></label>
                <input type="password" id="cfg_servicepassword" name="servicepassword" class="form-control"
                       placeholder="<?php echo !empty($cfg->servicepassword) ? s(get_string('servicepassword_configured', helper::COMPONENT)) : ''; ?>" autocomplete="new-password">
            </div>

            <div class="col-md-6">
                <label class="form-label fw-semibold" for="cfg_webhooksecret"><?php echo s(get_string('webhooksecret', helper::COMPONENT)); ?></label>
                <input type="password" id="cfg_webhooksecret" name="webhooksecret" class="form-control"
                       placeholder="<?php echo !empty($cfg->webhooksecret) ? s(get_string('servicepassword_configured', helper::COMPONENT)) : ''; ?>" autocomplete="new-password">
                <div class="form-text text-muted"><?php echo s(get_string('webhooksecret_desc', helper::COMPONENT)); ?></div>
            </div>

            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_webhooktolerance"><?php echo s(get_string('webhooktolerance', helper::COMPONENT)); ?></label>
                <input type="number" id="cfg_webhooktolerance" name="webhooktolerance" class="form-control"
                       value="<?php echo (int) ($cfg->webhooktolerance ?? 300); ?>">
            </div>
        </div>

        <hr class="my-4">
        <h4 class="h6 fw-bold mb-3"><?php echo s(get_string('logsettings_reconciliation', helper::COMPONENT)); ?></h4>

        <div class="row g-3 mb-4">
            <div class="col-md-2">
                <label class="form-label fw-semibold" for="cfg_reconcilegrace"><?php echo s(get_string('reconcilegrace', helper::COMPONENT) . ' ' . get_string('seconds_short', helper::COMPONENT)); ?></label>
                <input type="number" id="cfg_reconcilegrace" name="reconcilegrace" class="form-control"
                       value="<?php echo (int) ($cfg->reconcilegrace ?? 900); ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label fw-semibold" for="cfg_reconcilemaxattempts"><?php echo s(get_string('reconcilemaxattempts', helper::COMPONENT)); ?></label>
                <input type="number" id="cfg_reconcilemaxattempts" name="reconcilemaxattempts" class="form-control"
                       value="<?php echo (int) ($cfg->reconcilemaxattempts ?? 8); ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label fw-semibold" for="cfg_reconcilemaxage"><?php echo s(get_string('reconcilemaxage', helper::COMPONENT) . ' ' . get_string('seconds_short', helper::COMPONENT)); ?></label>
                <input type="number" id="cfg_reconcilemaxage" name="reconcilemaxage" class="form-control"
                       value="<?php echo (int) ($cfg->reconcilemaxage ?? DAYSECS); ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_logretentiondays"><?php echo s(get_string('logretentiondays', helper::COMPONENT)); ?></label>
                <input type="number" id="cfg_logretentiondays" name="logretentiondays" class="form-control"
                       value="<?php echo (int) ($cfg->logretentiondays ?? 30); ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label fw-semibold" for="cfg_errorlogretentiondays"><?php echo s(get_string('errorlogretentiondays', helper::COMPONENT)); ?></label>
                <input type="number" id="cfg_errorlogretentiondays" name="errorlogretentiondays" class="form-control"
                       value="<?php echo (int) ($cfg->errorlogretentiondays ?? 90); ?>">
            </div>
        </div>

        <div class="mt-4 pt-2 border-top">
            <button type="submit" class="btn btn-primary"><?php echo s(get_string('savechanges')); ?></button>
        </div>
    </form>
</div>
<?php
echo $OUTPUT->footer();
