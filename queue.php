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
 * Unified AI Correction Queue Status monitoring and batch operations screen.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/bootstrap.php');

use assignfeedback_aicorrection\activity_pages;
use assignfeedback_aicorrection\helper;
use assignfeedback_aicorrection\queue_manager;

$requestedcmid = optional_param('id', 0, PARAM_INT);
$assignmentfilter = optional_param('assignmentid', 0, PARAM_INT);
$bulkaction = optional_param('bulkaction', '', PARAM_ALPHAEXT);
$selectedcsv = optional_param('selectedids', '', PARAM_SEQUENCE);
$singleid = optional_param('submissionid', 0, PARAM_INT);

require_login();

$missingnotice = false;
$effectiveassignmentid = 0;
$selectedcmid = 0;
$cm = null;
$course = null;
$assignment = null;

if ($requestedcmid > 0) {
    $cm = get_coursemodule_from_id('assign', $requestedcmid, 0, false, IGNORE_MISSING);
    if (!$cm) {
        $missingnotice = true;
    } else {
        $course = get_course($cm->course);
        $cmctx = context_module::instance($cm->id);
        require_login($course, false, $cm);
        require_capability('mod/assign:grade', $cmctx);
        $assignment = $DB->get_record('assign', ['id' => $cm->instance], '*', IGNORE_MISSING);
        if ($assignment) {
            $effectiveassignmentid = (int) $assignment->id;
            $selectedcmid = (int) $cm->id;
        } else {
            $missingnotice = true;
        }
    }
}

if ($effectiveassignmentid === 0 && $assignmentfilter > 0) {
    if (queue_manager::can_access_assignment($assignmentfilter, (int) $USER->id)) {
        $assignment = $DB->get_record('assign', ['id' => $assignmentfilter], '*', IGNORE_MISSING);
        if ($assignment) {
            $effectiveassignmentid = (int) $assignment->id;
            $resolvedcm = get_coursemodule_from_instance('assign', $effectiveassignmentid, 0, false, IGNORE_MISSING);
            if ($resolvedcm) {
                $selectedcmid = (int) $resolvedcm->id;
            }
        } else {
            $missingnotice = true;
        }
    }
}

if ($effectiveassignmentid === 0) {
    $accessible = queue_manager::get_accessible_assignments((int) $USER->id, false);
    if (empty($accessible) && !queue_manager::is_global_manager((int) $USER->id)) {
        require_capability('moodle/site:config', context_system::instance());
    }
}

$urlparams = $effectiveassignmentid > 0 ? ['assignmentid' => $effectiveassignmentid] : [];
$baseurl = new moodle_url('/mod/assign/feedback/aicorrection/queue.php', $urlparams);

if ($cm && $course && $assignment) {
    $context = context_module::instance($cm->id);
    $PAGE->set_url($baseurl);
    $PAGE->set_context($context);
    $PAGE->set_cm($cm, $course);
    $PAGE->set_heading(format_string($assignment->name));
} else {
    $context = context_system::instance();
    $PAGE->set_url($baseurl);
    $PAGE->set_context($context);
    $PAGE->set_pagelayout(queue_manager::is_global_manager((int) $USER->id) ? 'admin' : 'standard');
    $PAGE->set_heading(get_string('queuestatusheading', helper::COMPONENT));
}
$PAGE->set_title(get_string('queuestatusheading', helper::COMPONENT));
$PAGE->navbar->add(get_string('activitytab_queue', helper::COMPONENT));

// Process batch or single row actions (Send to AI, Publish Grades, Reset).
if ($bulkaction !== '' && data_submitted() && confirm_sesskey()) {
    $targetids = [];
    if ($singleid > 0) {
        $targetids[] = $singleid;
    } elseif ($selectedcsv !== '') {
        foreach (explode(',', $selectedcsv) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $targetids[] = $id;
            }
        }
    }
    $targetids = array_values(array_unique($targetids));

    if (!empty($targetids)) {
        if ($bulkaction === 'sendtoai') {
            $processed = queue_manager::send_to_ai($targetids, (int) $USER->id);
            redirect(
                $baseurl,
                get_string('queuesenttoai_notice', helper::COMPONENT, $processed),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } elseif ($bulkaction === 'publish') {
            $processed = queue_manager::publish_grades($targetids, (int) $USER->id);
            redirect(
                $baseurl,
                get_string('queuepublished_notice', helper::COMPONENT, $processed),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        } elseif ($bulkaction === 'reset') {
            $processed = queue_manager::reset_corrections($targetids, (int) $USER->id);
            redirect(
                $baseurl,
                get_string('queuereset_notice', helper::COMPONENT, $processed),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
        }
    }
    redirect($baseurl);
}

$items = queue_manager::fetch_queue_items($effectiveassignmentid, (int) $USER->id);
$serialized = queue_manager::serialize_items($items);

$pendingcorrections = 0;
$pendingpublications = 0;
foreach ($items as $item) {
    if (in_array($item->visualstatus, ['processing', 'pending_correction', 'failed'], true)) {
        $pendingcorrections++;
    } elseif ($item->visualstatus === 'pending_publication') {
        $pendingpublications++;
    }
}

$assignmentoptionshtml = activity_pages::assignment_options_html($effectiveassignmentid, true, true, true);
$pollurl = (new moodle_url('/mod/assign/feedback/aicorrection/poll.php', [
    'mode' => 'queue',
    'assignmentid' => $effectiveassignmentid,
]))->out(false);

echo $OUTPUT->header();
echo activity_pages::tabs($selectedcmid, 'queue');
if ($missingnotice) {
    echo $OUTPUT->notification(get_string('missingassignment', helper::COMPONENT), 'warning', false);
}
?>
<div class="assignfeedback-aicorrection-queue-card" id="assignfeedback-aicorrection-queue-app" data-poll-url="<?php echo s($pollurl); ?>" data-empty-label="<?php echo s(get_string('noqueueitems', helper::COMPONENT)); ?>">
    <!-- Top Header -->
    <div class="assignfeedback-aicorrection-queue-card__header">
        <div class="assignfeedback-aicorrection-queue-card__title-group">
            <span class="assignfeedback-aicorrection-queue-robot-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor">
                    <path d="M12 2a2 2 0 0 1 2 2c0 .74-.4 1.39-1 1.73V7h3a4 4 0 0 1 4 4v6a3 3 0 0 1-3 3H7a3 3 0 0 1-3-3v-6a4 4 0 0 1 4-4h3V5.73c-.6-.34-1-.99-1-1.73a2 2 0 0 1 2-2zM7 9a2 2 0 0 0-2 2v6a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-6a2 2 0 0 0-2-2H7zm2.5 2.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zm5 0a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zM8 16h8v1.5H8V16zM2 12h1.5v4H2v-4zm18.5 0H22v4h-1.5v-4z"/>
                </svg>
            </span>
            <h2 class="assignfeedback-aicorrection-queue-card__title"><?php echo s(get_string('queuestatusheading', helper::COMPONENT)); ?></h2>
            <span class="assignfeedback-aicorrection-live-badge" id="assignfeedback-aicorrection-queue-live-badge">
                <span class="assignfeedback-aicorrection-live-dot" aria-hidden="true"></span>
                <span><?php echo s(get_string('autorefreshactive', helper::COMPONENT)); ?></span>
            </span>
        </div>

        <div class="assignfeedback-aicorrection-queue-card__header-actions">
            <form method="get" action="<?php echo $baseurl->out_omit_querystring(); ?>" class="d-inline-flex align-items-center gap-2 me-2">
                <select name="assignmentid" id="assignfeedback-aicorrection-queue-assignment-select" class="form-select form-select-sm assignfeedback-aicorrection-assignment-switcher" onchange="this.form.submit()">
                    <?php echo $assignmentoptionshtml; ?>
                </select>
            </form>
            <a href="<?php echo $baseurl->out(false); ?>" class="assignfeedback-aicorrection-queue-refresh-btn" title="<?php echo s(get_string('refresh')); ?>" aria-label="<?php echo s(get_string('refresh')); ?>">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="23 4 23 10 17 10"></polyline>
                    <polyline points="1 20 1 14 7 14"></polyline>
                    <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
                </svg>
            </a>
        </div>
    </div>

    <!-- Action Bar & Summary Badges -->
    <div class="assignfeedback-aicorrection-queue-toolbar">
        <form id="assignfeedback-aicorrection-bulk-form" method="post" action="<?php echo $baseurl->out(false); ?>" class="assignfeedback-aicorrection-queue-toolbar__actions">
            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
            <input type="hidden" name="bulkaction" id="assignfeedback-aicorrection-bulk-action-input" value="">
            <input type="hidden" name="selectedids" id="assignfeedback-aicorrection-selected-ids-input" value="">
            <input type="hidden" name="submissionid" id="assignfeedback-aicorrection-single-id-input" value="0">

            <button type="button" class="assignfeedback-aicorrection-pill-btn assignfeedback-aicorrection-pill-btn--indigo" data-assignfeedback-aicorrection-bulk="sendtoai">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true">
                    <path d="M12 2a2 2 0 0 1 2 2c0 .74-.4 1.39-1 1.73V7h3a4 4 0 0 1 4 4v6a3 3 0 0 1-3 3H7a3 3 0 0 1-3-3v-6a4 4 0 0 1 4-4h3V5.73c-.6-.34-1-.99-1-1.73a2 2 0 0 1 2-2zm-2.5 9.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm5 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/>
                </svg>
                <span><?php echo s(get_string('queuesendtoai', helper::COMPONENT)); ?> (<span class="assignfeedback-aicorrection-selected-count">0</span>)</span>
            </button>

            <button type="button" class="assignfeedback-aicorrection-pill-btn assignfeedback-aicorrection-pill-btn--green" data-assignfeedback-aicorrection-bulk="publish">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true">
                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/>
                </svg>
                <span><?php echo s(get_string('queuepublishgrades', helper::COMPONENT)); ?> (<span class="assignfeedback-aicorrection-selected-count">0</span>)</span>
            </button>

            <button type="button" class="assignfeedback-aicorrection-pill-btn assignfeedback-aicorrection-pill-btn--red" data-assignfeedback-aicorrection-bulk="reset">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="1 4 1 10 7 10"></polyline>
                    <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
                </svg>
                <span><?php echo s(get_string('queuereset', helper::COMPONENT)); ?> (<span class="assignfeedback-aicorrection-selected-count">0</span>)</span>
            </button>
        </form>

        <div class="assignfeedback-aicorrection-queue-toolbar__badges">
            <span class="assignfeedback-aicorrection-summary-pill assignfeedback-aicorrection-summary-pill--sky">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polyline points="12 6 12 12 16 14"></polyline>
                </svg>
                <strong id="assignfeedback-aicorrection-pending-corr-count"><?php echo (int) $pendingcorrections; ?></strong>
                <span><?php echo s(get_string('queuependingcorrections', helper::COMPONENT)); ?></span>
            </span>

            <span class="assignfeedback-aicorrection-summary-pill assignfeedback-aicorrection-summary-pill--amber">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true">
                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-6h2v6zm0-8h-2V7h2v2z"/>
                </svg>
                <strong id="assignfeedback-aicorrection-pending-pub-count"><?php echo (int) $pendingpublications; ?></strong>
                <span><?php echo s(get_string('queuependingpublications', helper::COMPONENT)); ?></span>
            </span>
        </div>
    </div>

    <!-- Queue Status Data Table -->
    <div class="assignfeedback-aicorrection-queue-table-wrap">
        <table class="assignfeedback-aicorrection-queue-table" id="assignfeedback-aicorrection-queue-table">
            <thead>
                <tr class="assignfeedback-aicorrection-queue-table__sort-row">
                    <th class="assignfeedback-aicorrection-col-check">
                        <input type="checkbox" id="assignfeedback-aicorrection-select-all" aria-label="<?php echo s(get_string('selectall')); ?>">
                    </th>
                    <th class="assignfeedback-aicorrection-sortable" data-sort-col="userid" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_idstudent', helper::COMPONENT)); ?></span>
                        <span class="assignfeedback-aicorrection-sort-arrows">⇅</span>
                    </th>
                    <th class="assignfeedback-aicorrection-sortable" data-sort-col="student" data-sort-type="text">
                        <span><?php echo s(get_string('queuecol_student', helper::COMPONENT)); ?></span>
                        <span class="assignfeedback-aicorrection-sort-arrows">⇅</span>
                    </th>
                    <th class="assignfeedback-aicorrection-sortable assignfeedback-aicorrection-col-center" data-sort-col="try" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_try', helper::COMPONENT)); ?></span>
                        <span class="assignfeedback-aicorrection-sort-arrows">⇅</span>
                    </th>
                    <th class="assignfeedback-aicorrection-sortable assignfeedback-aicorrection-col-center" data-sort-col="subtime" data-sort-type="text">
                        <span><?php echo s(get_string('queuecol_submissiontime', helper::COMPONENT)); ?></span>
                        <span class="assignfeedback-aicorrection-sort-arrows">⇅</span>
                    </th>
                    <th class="assignfeedback-aicorrection-sortable assignfeedback-aicorrection-col-center" data-sort-col="status" data-sort-type="text">
                        <span><?php echo s(get_string('queuecol_status', helper::COMPONENT)); ?></span>
                        <span class="assignfeedback-aicorrection-sort-arrows">⇅</span>
                    </th>
                    <th class="assignfeedback-aicorrection-sortable assignfeedback-aicorrection-col-center" data-sort-col="progress" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_progress', helper::COMPONENT)); ?></span>
                        <span class="assignfeedback-aicorrection-sort-arrows">⇅</span>
                    </th>
                    <th class="assignfeedback-aicorrection-sortable assignfeedback-aicorrection-col-center" data-sort-col="score" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_score', helper::COMPONENT)); ?></span>
                        <span class="assignfeedback-aicorrection-sort-arrows">⇅</span>
                    </th>
                    <th class="assignfeedback-aicorrection-col-center">
                        <span><?php echo s(get_string('queuecol_actions', helper::COMPONENT)); ?></span>
                    </th>
                </tr>
                <tr class="assignfeedback-aicorrection-queue-table__filter-row">
                    <th></th>
                    <th><input type="text" class="assignfeedback-aicorrection-col-filter" data-filter-col="userid" placeholder=""></th>
                    <th><input type="text" class="assignfeedback-aicorrection-col-filter" data-filter-col="student" placeholder=""></th>
                    <th><input type="text" class="assignfeedback-aicorrection-col-filter assignfeedback-aicorrection-col-filter--narrow" data-filter-col="try" placeholder=""></th>
                    <th><input type="text" class="assignfeedback-aicorrection-col-filter" data-filter-col="subtime" placeholder=""></th>
                    <th>
                        <select class="assignfeedback-aicorrection-col-filter assignfeedback-aicorrection-col-filter--select" data-filter-col="status">
                            <option value=""><?php echo s(get_string('all')); ?></option>
                            <option value="processing"><?php echo s(get_string('queuestatus_processing', helper::COMPONENT)); ?></option>
                            <option value="pending_correction"><?php echo s(get_string('queuestatus_pendingcorrection', helper::COMPONENT)); ?></option>
                            <option value="pending_publication"><?php echo s(get_string('queuestatus_pendingpublication', helper::COMPONENT)); ?></option>
                            <option value="published"><?php echo s(get_string('queuestatus_published', helper::COMPONENT)); ?></option>
                            <option value="failed"><?php echo s(get_string('queuestatus_failed', helper::COMPONENT)); ?></option>
                        </select>
                    </th>
                    <th></th>
                    <th><input type="text" class="assignfeedback-aicorrection-col-filter assignfeedback-aicorrection-col-filter--narrow" data-filter-col="score" placeholder=""></th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="assignfeedback-aicorrection-queue-tbody">
                <?php if (empty($serialized)): ?>
                    <tr id="assignfeedback-aicorrection-empty-row">
                        <td colspan="9" class="assignfeedback-aicorrection-empty-cell"><?php echo s(get_string('noqueueitems', helper::COMPONENT)); ?></td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($serialized as $row): ?>
                    <tr class="assignfeedback-aicorrection-queue-row"
                        data-submission-id="<?php echo (int) $row['submissionid']; ?>"
                        data-userid="<?php echo (int) $row['userid']; ?>"
                        data-student="<?php echo s(strtolower($row['studentname'] . ' ' . $row['courseshortname'] . ' ' . $row['assignmentname'])); ?>"
                        data-try="<?php echo (int) $row['trynumber']; ?>"
                        data-subtime="<?php echo s($row['submissiontime']); ?>"
                        data-status="<?php echo s($row['visualstatus']); ?>"
                        data-progress="<?php echo (int) $row['progresspercent']; ?>"
                        data-score="<?php echo (int) $row['score']; ?>"
                        data-payload="<?php echo s(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>">
                        <td class="assignfeedback-aicorrection-col-check">
                            <input type="checkbox" class="assignfeedback-aicorrection-row-check" value="<?php echo (int) $row['submissionid']; ?>">
                        </td>
                        <td class="assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-id"><?php echo (int) $row['userid']; ?></td>
                        <td class="assignfeedback-aicorrection-col-student">
                            <div class="assignfeedback-aicorrection-student-name"><?php echo s($row['studentname']); ?></div>
                            <div class="assignfeedback-aicorrection-student-meta"><?php echo s($row['courseshortname'] . ' · ' . $row['assignmentname']); ?></div>
                        </td>
                        <td class="assignfeedback-aicorrection-col-center"><?php echo (int) $row['trynumber']; ?></td>
                        <td class="assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-time"><?php echo s($row['submissiontime']); ?></td>
                        <td class="assignfeedback-aicorrection-col-center">
                            <?php if ($row['visualstatus'] === 'processing'): ?>
                                <span class="assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--processing"><?php echo s($row['statuslabel']); ?></span>
                            <?php elseif ($row['visualstatus'] === 'published'): ?>
                                <span class="assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--published"><?php echo s($row['statuslabel']); ?></span>
                            <?php elseif ($row['visualstatus'] === 'pending_publication'): ?>
                                <span class="assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--pendingpub"><?php echo s($row['statuslabel']); ?></span>
                            <?php elseif ($row['visualstatus'] === 'failed'): ?>
                                <span class="assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--failed" title="<?php echo s($row['errormessage']); ?>"><?php echo s($row['statuslabel']); ?></span>
                            <?php else: ?>
                                <span class="assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--pendingcorr"><?php echo s($row['statuslabel']); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($row['elapsedlabel'])): ?>
                                <span class="assignfeedback-aicorrection-elapsed-tag"><?php echo s($row['elapsedlabel']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-progress">
                            <div class="assignfeedback-aicorrection-progress-track" title="<?php echo (int) $row['progresspercent']; ?>%">
                                <div class="assignfeedback-aicorrection-progress-fill assignfeedback-aicorrection-progress-fill--<?php echo s($row['progresscolor']); ?>"
                                     style="width: <?php echo (int) $row['progresspercent']; ?>%;"></div>
                            </div>
                        </td>
                        <td class="assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-score"><?php echo (int) $row['score']; ?></td>
                        <td class="assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-actions">
                            <?php if (in_array($row['visualstatus'], ['processing', 'failed', 'pending_correction'], true)): ?>
                                <button type="button"
                                        class="assignfeedback-aicorrection-action-btn assignfeedback-aicorrection-action-btn--reset"
                                        data-assignfeedback-aicorrection-single-action="reset"
                                        data-submission-id="<?php echo (int) $row['submissionid']; ?>">
                                    <?php echo s(get_string('queuereset', helper::COMPONENT)); ?>
                                </button>
                                <?php if ($row['visualstatus'] === 'failed' && !empty($row['errormessage'])): ?>
                                    <button type="button" class="assignfeedback-aicorrection-action-btn assignfeedback-aicorrection-action-btn--view ms-1" data-assignfeedback-aicorrection-view-row="1">
                                        <?php echo s(get_string('queueview', helper::COMPONENT)); ?>
                                    </button>
                                <?php endif; ?>
                            <?php else: ?>
                                <button type="button" class="assignfeedback-aicorrection-action-btn assignfeedback-aicorrection-action-btn--view" data-assignfeedback-aicorrection-view-row="1">
                                    <?php echo s(get_string('queueview', helper::COMPONENT)); ?>
                                </button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Footer Pagination & Count -->
    <div class="assignfeedback-aicorrection-queue-footer">
        <div class="assignfeedback-aicorrection-queue-footer__info" id="assignfeedback-aicorrection-showing-info">
            <?php echo s(get_string('queueshowinginitial', helper::COMPONENT)); ?>
        </div>
        <div class="assignfeedback-aicorrection-queue-footer__pager" id="assignfeedback-aicorrection-pager"></div>
    </div>
</div>

<!-- View / Diagnostic Modal -->
<div class="assignfeedback-aicorrection-modal-backdrop" id="assignfeedback-aicorrection-view-modal" hidden>
    <div class="assignfeedback-aicorrection-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="assignfeedback-aicorrection-modal-title">
        <div class="assignfeedback-aicorrection-modal-header">
            <h3 id="assignfeedback-aicorrection-modal-title" class="assignfeedback-aicorrection-modal-title"><?php echo s(get_string('queuedetailsheading', helper::COMPONENT)); ?></h3>
            <button type="button" class="assignfeedback-aicorrection-modal-close" id="assignfeedback-aicorrection-modal-close-btn" aria-label="<?php echo s(get_string('closebuttontitle')); ?>">&times;</button>
        </div>
        <div class="assignfeedback-aicorrection-modal-body" id="assignfeedback-aicorrection-modal-body"></div>
        <div class="assignfeedback-aicorrection-modal-footer" id="assignfeedback-aicorrection-modal-footer"></div>
    </div>
</div>

<script>
(function() {
    const app = document.getElementById('assignfeedback-aicorrection-queue-app');
    if (!app) {
        return;
    }

    const tbody = document.getElementById('assignfeedback-aicorrection-queue-tbody');
    let allRows = Array.from(tbody.querySelectorAll('.assignfeedback-aicorrection-queue-row'));
    const selectAll = document.getElementById('assignfeedback-aicorrection-select-all');
    const countSpans = Array.from(app.querySelectorAll('.assignfeedback-aicorrection-selected-count'));
    const filterInputs = Array.from(app.querySelectorAll('.assignfeedback-aicorrection-col-filter'));
    const sortHeaders = Array.from(app.querySelectorAll('.assignfeedback-aicorrection-sortable'));
    const showingInfo = document.getElementById('assignfeedback-aicorrection-showing-info');
    const pager = document.getElementById('assignfeedback-aicorrection-pager');
    const bulkForm = document.getElementById('assignfeedback-aicorrection-bulk-form');
    const bulkActionInput = document.getElementById('assignfeedback-aicorrection-bulk-action-input');
    const selectedIdsInput = document.getElementById('assignfeedback-aicorrection-selected-ids-input');
    const singleIdInput = document.getElementById('assignfeedback-aicorrection-single-id-input');
    const pendingCorrEl = document.getElementById('assignfeedback-aicorrection-pending-corr-count');
    const pendingPubEl = document.getElementById('assignfeedback-aicorrection-pending-pub-count');
    const pollUrl = app.getAttribute('data-poll-url') || '';
    const emptyLabel = app.getAttribute('data-empty-label') || 'No student submissions have been made yet.';

    let currentPage = 1;
    const pageSize = 20;
    let sortCol = '';
    let sortAsc = true;

    const resetLabel = <?php echo json_encode(get_string('queuereset', helper::COMPONENT)); ?>;
    const viewLabel = <?php echo json_encode(get_string('queueview', helper::COMPONENT)); ?>;
    const strShowingTemplate = <?php echo json_encode(get_string('queueshowingtemplate', helper::COMPONENT)); ?>;
    const strSelectAtLeastOne = <?php echo json_encode(get_string('queueselectatleastone', helper::COMPONENT)); ?>;
    const strModalTryScore = <?php echo json_encode(get_string('queuemodaltriescore', helper::COMPONENT)); ?>;
    const strStudentId = <?php echo json_encode(get_string('queuecol_idstudent', helper::COMPONENT)); ?>;
    const strAssignment = <?php echo json_encode(get_string('queuecol_assignment', helper::COMPONENT)); ?>;
    const strSubmissionTime = <?php echo json_encode(get_string('queuecol_submissiontime', helper::COMPONENT)); ?>;
    const strStatus = <?php echo json_encode(get_string('queuecol_status', helper::COMPONENT)); ?>;
    const strJobId = <?php echo json_encode(get_string('jobid', helper::COMPONENT)); ?>;
    const strServiceErrorPrefix = <?php echo json_encode(get_string('queueserviceerrorprefix', helper::COMPONENT)); ?>;
    const strNoDetailedFeedback = <?php echo json_encode(get_string('queuenodetailedfeedback', helper::COMPONENT)); ?>;
    const strPublishGrade = <?php echo json_encode(get_string('queuepublishgradevalue', helper::COMPONENT)); ?>;
    const strResetAndResend = <?php echo json_encode(get_string('queueresetandresend', helper::COMPONENT)); ?>;
    const strOpenGrader = <?php echo json_encode(get_string('queueopengrader', helper::COMPONENT)); ?>;

    function badgeClassFor(vs) {
        if (vs === 'processing') return 'assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--processing';
        if (vs === 'published') return 'assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--published';
        if (vs === 'pending_publication') return 'assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--pendingpub';
        if (vs === 'failed') return 'assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--failed';
        return 'assignfeedback-aicorrection-status-badge assignfeedback-aicorrection-status-badge--pendingcorr';
    }

    function buildRow(item, selectedSet) {
        const tr = document.createElement('tr');
        tr.className = 'assignfeedback-aicorrection-queue-row';
        tr.setAttribute('data-submission-id', String(item.submissionid));
        tr.setAttribute('data-userid', String(item.userid));
        tr.setAttribute('data-student', (item.studentname + ' ' + item.courseshortname + ' ' + item.assignmentname).toLowerCase());
        tr.setAttribute('data-try', String(item.trynumber));
        tr.setAttribute('data-subtime', String(item.submissiontime));
        tr.setAttribute('data-status', String(item.visualstatus));
        tr.setAttribute('data-progress', String(item.progresspercent));
        tr.setAttribute('data-score', String(item.score));
        tr.setAttribute('data-payload', JSON.stringify(item));

        const tdCheck = document.createElement('td');
        tdCheck.className = 'assignfeedback-aicorrection-col-check';
        const cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.className = 'assignfeedback-aicorrection-row-check';
        cb.value = String(item.submissionid);
        cb.checked = selectedSet.has(String(item.submissionid));
        tdCheck.appendChild(cb);
        tr.appendChild(tdCheck);

        const tdId = document.createElement('td');
        tdId.className = 'assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-id';
        tdId.textContent = String(item.userid);
        tr.appendChild(tdId);

        const tdStu = document.createElement('td');
        tdStu.className = 'assignfeedback-aicorrection-col-student';
        const divName = document.createElement('div');
        divName.className = 'assignfeedback-aicorrection-student-name';
        divName.textContent = item.studentname || '';
        const divMeta = document.createElement('div');
        divMeta.className = 'assignfeedback-aicorrection-student-meta';
        divMeta.textContent = (item.courseshortname || '') + ' · ' + (item.assignmentname || '');
        tdStu.appendChild(divName);
        tdStu.appendChild(divMeta);
        tr.appendChild(tdStu);

        const tdTry = document.createElement('td');
        tdTry.className = 'assignfeedback-aicorrection-col-center';
        tdTry.textContent = String(item.trynumber);
        tr.appendChild(tdTry);

        const tdTime = document.createElement('td');
        tdTime.className = 'assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-time';
        tdTime.textContent = item.submissiontime || '';
        tr.appendChild(tdTime);

        const tdStatus = document.createElement('td');
        tdStatus.className = 'assignfeedback-aicorrection-col-center';
        const badge = document.createElement('span');
        badge.className = badgeClassFor(item.visualstatus);
        badge.textContent = item.statuslabel || '';
        if (item.visualstatus === 'failed' && item.errormessage) {
            badge.title = item.errormessage;
        }
        tdStatus.appendChild(badge);
        if (item.elapsedlabel) {
            const elTag = document.createElement('span');
            elTag.className = 'assignfeedback-aicorrection-elapsed-tag';
            elTag.textContent = item.elapsedlabel;
            tdStatus.appendChild(elTag);
        }
        tr.appendChild(tdStatus);

        const tdProg = document.createElement('td');
        tdProg.className = 'assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-progress';
        const track = document.createElement('div');
        track.className = 'assignfeedback-aicorrection-progress-track';
        track.title = String(item.progresspercent) + '%';
        const fill = document.createElement('div');
        fill.className = 'assignfeedback-aicorrection-progress-fill assignfeedback-aicorrection-progress-fill--' + (item.progresscolor || 'blue');
        fill.style.width = String(item.progresspercent) + '%';
        track.appendChild(fill);
        tdProg.appendChild(track);
        tr.appendChild(tdProg);

        const tdScore = document.createElement('td');
        tdScore.className = 'assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-score';
        tdScore.textContent = String(item.score);
        tr.appendChild(tdScore);

        const tdAct = document.createElement('td');
        tdAct.className = 'assignfeedback-aicorrection-col-center assignfeedback-aicorrection-col-actions';
        if (['processing', 'failed', 'pending_correction'].includes(item.visualstatus)) {
            const rst = document.createElement('button');
            rst.type = 'button';
            rst.className = 'assignfeedback-aicorrection-action-btn assignfeedback-aicorrection-action-btn--reset';
            rst.setAttribute('data-assignfeedback-aicorrection-single-action', 'reset');
            rst.setAttribute('data-submission-id', String(item.submissionid));
            rst.textContent = resetLabel;
            tdAct.appendChild(rst);
            if (item.visualstatus === 'failed' && item.errormessage) {
                const vw = document.createElement('button');
                vw.type = 'button';
                vw.className = 'assignfeedback-aicorrection-action-btn assignfeedback-aicorrection-action-btn--view ms-1';
                vw.setAttribute('data-assignfeedback-aicorrection-view-row', '1');
                vw.textContent = viewLabel;
                tdAct.appendChild(vw);
            }
        } else {
            const vw = document.createElement('button');
            vw.type = 'button';
            vw.className = 'assignfeedback-aicorrection-action-btn assignfeedback-aicorrection-action-btn--view';
            vw.setAttribute('data-assignfeedback-aicorrection-view-row', '1');
            vw.textContent = viewLabel;
            tdAct.appendChild(vw);
        }
        tr.appendChild(tdAct);

        return tr;
    }

    function getSelectedIds() {
        return allRows
            .filter(r => {
                const cb = r.querySelector('.assignfeedback-aicorrection-row-check');
                return cb && cb.checked;
            })
            .map(r => r.getAttribute('data-submission-id'));
    }

    function updateSelectionCounts() {
        const ids = getSelectedIds();
        countSpans.forEach(span => {
            span.textContent = String(ids.length);
        });
    }

    function getFilteredRows() {
        const activeFilters = {};
        filterInputs.forEach(inp => {
            const val = (inp.value || '').trim().toLowerCase();
            if (val !== '') {
                activeFilters[inp.getAttribute('data-filter-col')] = val;
            }
        });

        let filtered = allRows.filter(row => {
            for (const [col, val] of Object.entries(activeFilters)) {
                const cellVal = (row.getAttribute('data-' + col) || '').toLowerCase();
                if (col === 'status') {
                    if (cellVal !== val) {
                        return false;
                    }
                } else if (!cellVal.includes(val)) {
                    return false;
                }
            }
            return true;
        });

        if (sortCol !== '') {
            const sortHeader = sortHeaders.find(h => h.getAttribute('data-sort-col') === sortCol);
            const sortType = sortHeader ? sortHeader.getAttribute('data-sort-type') : 'text';
            filtered.sort((a, b) => {
                const va = a.getAttribute('data-' + sortCol) || '';
                const vb = b.getAttribute('data-' + sortCol) || '';
                let cmp = 0;
                if (sortType === 'num') {
                    cmp = (parseFloat(va) || 0) - (parseFloat(vb) || 0);
                } else {
                    cmp = va.localeCompare(vb, undefined, {numeric: true, sensitivity: 'base'});
                }
                return sortAsc ? cmp : -cmp;
            });
        }

        return filtered;
    }

    function ensureEmptyRow(visibleCount) {
        let emptyRow = document.getElementById('assignfeedback-aicorrection-empty-row');
        if (visibleCount === 0) {
            if (!emptyRow) {
                emptyRow = document.createElement('tr');
                emptyRow.id = 'assignfeedback-aicorrection-empty-row';
                const td = document.createElement('td');
                td.colSpan = 9;
                td.className = 'assignfeedback-aicorrection-empty-cell';
                td.textContent = emptyLabel;
                emptyRow.appendChild(td);
                tbody.appendChild(emptyRow);
            }
            emptyRow.style.display = '';
        } else if (emptyRow) {
            emptyRow.style.display = 'none';
        }
    }

    function renderTable() {
        const filtered = getFilteredRows();
        const total = filtered.length;
        const totalPages = Math.max(1, Math.ceil(total / pageSize));
        if (currentPage > totalPages) {
            currentPage = totalPages;
        }

        const startIdx = (currentPage - 1) * pageSize;
        const endIdx = Math.min(total, startIdx + pageSize);

        allRows.forEach(r => {
            r.style.display = 'none';
        });
        filtered.forEach((r, idx) => {
            tbody.appendChild(r);
            if (idx >= startIdx && idx < endIdx) {
                r.style.display = '';
            }
        });
        ensureEmptyRow(total);

        const fromNum = total === 0 ? 0 : startIdx + 1;
        showingInfo.textContent = strShowingTemplate
            .replace('__FROM__', String(fromNum))
            .replace('__TO__', String(endIdx))
            .replace('__TOTAL__', String(total));

        pager.innerHTML = '';
        const prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.className = 'assignfeedback-aicorrection-pager-btn';
        prevBtn.textContent = '‹';
        prevBtn.disabled = currentPage <= 1;
        prevBtn.addEventListener('click', () => {
            if (currentPage > 1) {
                currentPage--;
                renderTable();
            }
        });
        pager.appendChild(prevBtn);

        for (let p = 1; p <= totalPages; p++) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'assignfeedback-aicorrection-pager-btn' + (p === currentPage ? ' assignfeedback-aicorrection-pager-btn--active' : '');
            btn.textContent = String(p);
            btn.addEventListener('click', () => {
                currentPage = p;
                renderTable();
            });
            pager.appendChild(btn);
        }

        const nextBtn = document.createElement('button');
        nextBtn.type = 'button';
        nextBtn.className = 'assignfeedback-aicorrection-pager-btn';
        nextBtn.textContent = '›';
        nextBtn.disabled = currentPage >= totalPages;
        nextBtn.addEventListener('click', () => {
            if (currentPage < totalPages) {
                currentPage++;
                renderTable();
            }
        });
        pager.appendChild(nextBtn);
    }

    if (selectAll) {
        selectAll.addEventListener('change', () => {
            const visibleRows = getFilteredRows();
            visibleRows.forEach(r => {
                const cb = r.querySelector('.assignfeedback-aicorrection-row-check');
                if (cb) {
                    cb.checked = selectAll.checked;
                }
            });
            updateSelectionCounts();
        });
    }

    tbody.addEventListener('change', e => {
        if (e.target && e.target.classList.contains('assignfeedback-aicorrection-row-check')) {
            updateSelectionCounts();
        }
    });

    filterInputs.forEach(inp => {
        inp.addEventListener('input', () => {
            currentPage = 1;
            renderTable();
        });
        inp.addEventListener('change', () => {
            currentPage = 1;
            renderTable();
        });
    });

    sortHeaders.forEach(hdr => {
        hdr.addEventListener('click', () => {
            const col = hdr.getAttribute('data-sort-col');
            if (sortCol === col) {
                sortAsc = !sortAsc;
            } else {
                sortCol = col;
                sortAsc = true;
            }
            renderTable();
        });
    });

    app.querySelectorAll('[data-assignfeedback-aicorrection-bulk]').forEach(btn => {
        btn.addEventListener('click', () => {
            const ids = getSelectedIds();
            if (ids.length === 0) {
                window.alert(strSelectAtLeastOne);
                return;
            }
            bulkActionInput.value = btn.getAttribute('data-assignfeedback-aicorrection-bulk');
            selectedIdsInput.value = ids.join(',');
            singleIdInput.value = '0';
            bulkForm.submit();
        });
    });

    const modal = document.getElementById('assignfeedback-aicorrection-view-modal');
    const modalTitle = document.getElementById('assignfeedback-aicorrection-modal-title');
    const modalBody = document.getElementById('assignfeedback-aicorrection-modal-body');
    const modalFooter = document.getElementById('assignfeedback-aicorrection-modal-footer');
    const modalClose = document.getElementById('assignfeedback-aicorrection-modal-close-btn');

    function closeModal() {
        modal.hidden = true;
    }
    if (modalClose) {
        modalClose.addEventListener('click', closeModal);
    }
    if (modal) {
        modal.addEventListener('click', e => {
            if (e.target === modal) {
                closeModal();
            }
        });
    }

    tbody.addEventListener('click', e => {
        const singleBtn = e.target.closest('[data-assignfeedback-aicorrection-single-action]');
        if (singleBtn) {
            bulkActionInput.value = singleBtn.getAttribute('data-assignfeedback-aicorrection-single-action');
            selectedIdsInput.value = '';
            singleIdInput.value = singleBtn.getAttribute('data-submission-id');
            bulkForm.submit();
            return;
        }

        const viewBtn = e.target.closest('[data-assignfeedback-aicorrection-view-row]');
        if (viewBtn) {
            const row = viewBtn.closest('.assignfeedback-aicorrection-queue-row');
            if (!row) {
                return;
            }
            const payload = JSON.parse(row.getAttribute('data-payload') || '{}');
            modalTitle.textContent = payload.studentname + ' — ' + strModalTryScore
                .replace('__TRY__', String(payload.trynumber))
                .replace('__SCORE__', String(payload.score));

            const metaWrap = document.createElement('div');
            metaWrap.className = 'assignfeedback-aicorrection-modal-meta-grid';
            [
                [strStudentId, String(payload.userid)],
                [strAssignment, (payload.courseshortname || '') + ' — ' + (payload.assignmentname || '')],
                [strSubmissionTime, payload.submissiontime || ''],
                [strStatus, payload.statuslabel || ''],
                ...(payload.jobid ? [[strJobId, payload.jobid]] : []),
            ].forEach(([k, v]) => {
                const d = document.createElement('div');
                const strong = document.createElement('strong');
                strong.textContent = k + ': ';
                d.appendChild(strong);
                d.appendChild(document.createTextNode(v));
                metaWrap.appendChild(d);
            });
            modalBody.innerHTML = '';
            modalBody.appendChild(metaWrap);

            if (payload.errormessage) {
                const errDiv = document.createElement('div');
                errDiv.className = 'alert alert-danger mt-3 mb-2';
                errDiv.textContent = strServiceErrorPrefix + payload.errormessage;
                modalBody.appendChild(errDiv);
            }
            if (payload.feedbackhtml) {
                const fbDiv = document.createElement('div');
                fbDiv.className = 'assignfeedback-aicorrection-modal-feedback mt-3';
                fbDiv.innerHTML = payload.feedbackhtml;
                modalBody.appendChild(fbDiv);
            } else if (!payload.errormessage) {
                const emptyDiv = document.createElement('div');
                emptyDiv.className = 'text-muted mt-3';
                emptyDiv.textContent = strNoDetailedFeedback;
                modalBody.appendChild(emptyDiv);
            }

            modalFooter.innerHTML = '';
            if (payload.visualstatus === 'pending_publication') {
                const pubBtn = document.createElement('button');
                pubBtn.type = 'button';
                pubBtn.className = 'assignfeedback-aicorrection-pill-btn assignfeedback-aicorrection-pill-btn--green';
                pubBtn.textContent = '\u2714 ' + strPublishGrade + ' (' + payload.score + ')';
                pubBtn.addEventListener('click', () => {
                    bulkActionInput.value = 'publish';
                    selectedIdsInput.value = '';
                    singleIdInput.value = String(payload.submissionid);
                    bulkForm.submit();
                });
                modalFooter.appendChild(pubBtn);
            }

            const resetBtn = document.createElement('button');
            resetBtn.type = 'button';
            resetBtn.className = 'assignfeedback-aicorrection-pill-btn assignfeedback-aicorrection-pill-btn--red';
            resetBtn.textContent = '\u21BA ' + strResetAndResend;
            resetBtn.addEventListener('click', () => {
                bulkActionInput.value = 'reset';
                selectedIdsInput.value = '';
                singleIdInput.value = String(payload.submissionid);
                bulkForm.submit();
            });
            modalFooter.appendChild(resetBtn);

            if (payload.graderurl) {
                const graderLink = document.createElement('a');
                graderLink.href = payload.graderurl;
                graderLink.className = 'assignfeedback-aicorrection-pill-btn assignfeedback-aicorrection-pill-btn--indigo text-decoration-none';
                graderLink.textContent = strOpenGrader;
                modalFooter.appendChild(graderLink);
            }

            modal.hidden = false;
        }
    });

    function refreshFromServer() {
        if (!pollUrl || document.visibilityState === 'hidden') {
            return;
        }
        window.fetch(pollUrl, {credentials: 'same-origin'})
            .then(r => (r.ok ? r.json() : null))
            .then(data => {
                if (!data || !Array.isArray(data.items)) {
                    return;
                }
                if (pendingCorrEl) {
                    pendingCorrEl.textContent = String(data.pendingcorrections || 0);
                }
                if (pendingPubEl) {
                    pendingPubEl.textContent = String(data.pendingpublications || 0);
                }
                const selectedSet = new Set(getSelectedIds());
                tbody.innerHTML = '';
                allRows = data.items.map(item => {
                    const tr = buildRow(item, selectedSet);
                    tbody.appendChild(tr);
                    return tr;
                });
                updateSelectionCounts();
                renderTable();
            })
            .catch(() => {});
    }

    renderTable();
    if (pollUrl) {
        window.setInterval(refreshFromServer, 6000);
    }
})();
</script>
<?php
echo $OUTPUT->footer();
