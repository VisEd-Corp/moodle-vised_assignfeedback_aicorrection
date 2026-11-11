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
 * AI Correction Queue Status monitoring and batch operations screen for Support, Teachers, and Admins.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/bootstrap.php');

use assignfeedback_aicorrection\activity_pages;
use assignfeedback_aicorrection\helper;
use assignfeedback_aicorrection\queue_manager;

$cmid = optional_param('id', 0, PARAM_INT);
$assignmentfilter = optional_param('assignmentid', 0, PARAM_INT);
$bulkaction = optional_param('bulkaction', '', PARAM_ALPHAEXT);
$selectedcsv = optional_param('selectedids', '', PARAM_SEQUENCE);
$singleid = optional_param('submissionid', 0, PARAM_INT);

if ($cmid > 0) {
    $cm = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
    $course = get_course($cm->course);
    $context = context_module::instance($cm->id);
    $assignment = $DB->get_record('assign', ['id' => $cm->instance], '*', MUST_EXIST);
    require_login($course, false, $cm);
    require_capability('mod/assign:grade', $context);
    $effectiveassignmentid = (int) $assignment->id;
} else {
    require_login();
    $context = context_system::instance();
    $accessible = queue_manager::get_accessible_assignments((int) $USER->id, false);
    if (empty($accessible) && !queue_manager::is_global_manager((int) $USER->id)) {
        require_capability('moodle/site:config', $context);
    }
    $cm = null;
    $course = null;
    if ($assignmentfilter > 0 && !queue_manager::can_access_assignment($assignmentfilter, (int) $USER->id)) {
        $assignmentfilter = 0;
    }
    $assignment = $assignmentfilter > 0
        ? $DB->get_record('assign', ['id' => $assignmentfilter], '*', IGNORE_MISSING)
        : null;
    $effectiveassignmentid = $assignment ? (int) $assignment->id : 0;
}

$urlparams = [];
if ($cmid > 0) {
    $urlparams['id'] = $cmid;
} elseif ($effectiveassignmentid > 0) {
    $urlparams['assignmentid'] = $effectiveassignmentid;
}
$baseurl = new moodle_url('/mod/assign/feedback/aicorrection/queue.php', $urlparams);

$PAGE->set_url($baseurl);
$PAGE->set_context($context);
if ($cm && $course) {
    $PAGE->set_cm($cm, $course);
    $PAGE->set_heading(format_string($assignment->name));
} else {
    $PAGE->set_pagelayout('admin');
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

$pendingcorrections = 0;
$pendingpublications = 0;
foreach ($items as $item) {
    if (in_array($item->visualstatus, ['processing', 'pending_correction', 'failed'], true)) {
        $pendingcorrections++;
    } elseif ($item->visualstatus === 'pending_publication') {
        $pendingpublications++;
    }
}

// Teacher-scoped assignment filter options when operating in multi-course/global mode.
$assignmentoptions = [];
if ($cmid === 0) {
    foreach (queue_manager::get_accessible_assignments((int) $USER->id, true) as $arow) {
        $assignmentoptions[(int) $arow->id] = format_string($arow->courseshortname . ' — ' . $arow->name);
    }
}

echo $OUTPUT->header();
echo activity_pages::tabs($cmid, 'queue');

?>
<div class="aic-queue-card" id="aic-queue-app">
    <!-- Top Header -->
    <div class="aic-queue-card__header">
        <div class="aic-queue-card__title-group">
            <span class="aic-queue-robot-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="24" height="24" fill="currentColor">
                    <path d="M12 2a2 2 0 0 1 2 2c0 .74-.4 1.39-1 1.73V7h3a4 4 0 0 1 4 4v6a3 3 0 0 1-3 3H7a3 3 0 0 1-3-3v-6a4 4 0 0 1 4-4h3V5.73c-.6-.34-1-.99-1-1.73a2 2 0 0 1 2-2zM7 9a2 2 0 0 0-2 2v6a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-6a2 2 0 0 0-2-2H7zm2.5 2.5a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zm5 0a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3zM8 16h8v1.5H8V16zM2 12h1.5v4H2v-4zm18.5 0H22v4h-1.5v-4z"/>
                </svg>
            </span>
            <h2 class="aic-queue-card__title"><?php echo s(get_string('queuestatusheading', helper::COMPONENT)); ?></h2>
        </div>

        <div class="aic-queue-card__header-actions">
            <?php if ($cmid === 0 && !empty($assignmentoptions)): ?>
                <form method="get" action="<?php echo $baseurl->out_omit_querystring(); ?>" class="d-inline-flex align-items-center gap-2 me-2">
                    <select name="assignmentid" class="form-select form-select-sm aic-assignment-switcher" onchange="this.form.submit()">
                        <option value="0"><?php echo s(get_string('allassignments', helper::COMPONENT)); ?></option>
                        <?php foreach ($assignmentoptions as $aid => $alabel): ?>
                            <option value="<?php echo (int) $aid; ?>" <?php echo $effectiveassignmentid === (int) $aid ? 'selected' : ''; ?>>
                                <?php echo s($alabel); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
            <a href="<?php echo $baseurl->out(false); ?>" class="aic-queue-refresh-btn" title="<?php echo s(get_string('refresh')); ?>" aria-label="<?php echo s(get_string('refresh')); ?>">
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <polyline points="23 4 23 10 17 10"></polyline>
                    <polyline points="1 20 1 14 7 14"></polyline>
                    <path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
                </svg>
            </a>
        </div>
    </div>

    <!-- Action Bar & Summary Badges -->
    <div class="aic-queue-toolbar">
        <form id="aic-bulk-form" method="post" action="<?php echo $baseurl->out(false); ?>" class="aic-queue-toolbar__actions">
            <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
            <input type="hidden" name="bulkaction" id="aic-bulk-action-input" value="">
            <input type="hidden" name="selectedids" id="aic-selected-ids-input" value="">
            <input type="hidden" name="submissionid" id="aic-single-id-input" value="0">

            <button type="button" class="aic-pill-btn aic-pill-btn--indigo" data-aic-bulk="sendtoai">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true">
                    <path d="M12 2a2 2 0 0 1 2 2c0 .74-.4 1.39-1 1.73V7h3a4 4 0 0 1 4 4v6a3 3 0 0 1-3 3H7a3 3 0 0 1-3-3v-6a4 4 0 0 1 4-4h3V5.73c-.6-.34-1-.99-1-1.73a2 2 0 0 1 2-2zm-2.5 9.5a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm5 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/>
                </svg>
                <span><?php echo s(get_string('queuesendtoai', helper::COMPONENT)); ?> (<span class="aic-selected-count">0</span>)</span>
            </button>

            <button type="button" class="aic-pill-btn aic-pill-btn--green" data-aic-bulk="publish">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true">
                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-2 15-5-5 1.41-1.41L10 14.17l7.59-7.59L19 8l-9 9z"/>
                </svg>
                <span><?php echo s(get_string('queuepublishgrades', helper::COMPONENT)); ?> (<span class="aic-selected-count">0</span>)</span>
            </button>

            <button type="button" class="aic-pill-btn aic-pill-btn--red" data-aic-bulk="reset">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="1 4 1 10 7 10"></polyline>
                    <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
                </svg>
                <span><?php echo s(get_string('queuereset', helper::COMPONENT)); ?> (<span class="aic-selected-count">0</span>)</span>
            </button>
        </form>

        <div class="aic-queue-toolbar__badges">
            <span class="aic-summary-pill aic-summary-pill--sky">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"></circle>
                    <polyline points="12 6 12 12 16 14"></polyline>
                </svg>
                <strong><?php echo (int) $pendingcorrections; ?></strong>
                <span><?php echo s(get_string('queuependingcorrections', helper::COMPONENT)); ?></span>
            </span>

            <span class="aic-summary-pill aic-summary-pill--amber">
                <svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true">
                    <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-6h2v6zm0-8h-2V7h2v2z"/>
                </svg>
                <strong><?php echo (int) $pendingpublications; ?></strong>
                <span><?php echo s(get_string('queuependingpublications', helper::COMPONENT)); ?></span>
            </span>
        </div>
    </div>

    <!-- Queue Status Data Table -->
    <div class="aic-queue-table-wrap">
        <table class="aic-queue-table" id="aic-queue-table">
            <thead>
                <tr class="aic-queue-table__sort-row">
                    <th class="aic-col-check">
                        <input type="checkbox" id="aic-select-all" aria-label="<?php echo s(get_string('selectall')); ?>">
                    </th>
                    <th class="aic-sortable" data-sort-col="userid" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_idstudent', helper::COMPONENT)); ?></span>
                        <span class="aic-sort-arrows">⇅</span>
                    </th>
                    <th class="aic-sortable" data-sort-col="student" data-sort-type="text">
                        <span><?php echo s(get_string('queuecol_student', helper::COMPONENT)); ?></span>
                        <span class="aic-sort-arrows">⇅</span>
                    </th>
                    <th class="aic-sortable aic-col-center" data-sort-col="try" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_try', helper::COMPONENT)); ?></span>
                        <span class="aic-sort-arrows">⇅</span>
                    </th>
                    <th class="aic-sortable aic-col-center" data-sort-col="subtime" data-sort-type="text">
                        <span><?php echo s(get_string('queuecol_submissiontime', helper::COMPONENT)); ?></span>
                        <span class="aic-sort-arrows">⇅</span>
                    </th>
                    <th class="aic-sortable aic-col-center" data-sort-col="status" data-sort-type="text">
                        <span><?php echo s(get_string('queuecol_status', helper::COMPONENT)); ?></span>
                        <span class="aic-sort-arrows">⇅</span>
                    </th>
                    <th class="aic-sortable aic-col-center" data-sort-col="progress" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_progress', helper::COMPONENT)); ?></span>
                        <span class="aic-sort-arrows">⇅</span>
                    </th>
                    <th class="aic-sortable aic-col-center" data-sort-col="score" data-sort-type="num">
                        <span><?php echo s(get_string('queuecol_score', helper::COMPONENT)); ?></span>
                        <span class="aic-sort-arrows">⇅</span>
                    </th>
                    <th class="aic-col-center">
                        <span><?php echo s(get_string('queuecol_actions', helper::COMPONENT)); ?></span>
                    </th>
                </tr>
                <tr class="aic-queue-table__filter-row">
                    <th></th>
                    <th>
                        <input type="text" class="aic-col-filter" data-filter-col="userid" placeholder="">
                    </th>
                    <th>
                        <input type="text" class="aic-col-filter" data-filter-col="student" placeholder="">
                    </th>
                    <th>
                        <input type="text" class="aic-col-filter aic-col-filter--narrow" data-filter-col="try" placeholder="">
                    </th>
                    <th>
                        <input type="text" class="aic-col-filter" data-filter-col="subtime" placeholder="">
                    </th>
                    <th>
                        <select class="aic-col-filter aic-col-filter--select" data-filter-col="status">
                            <option value=""><?php echo s(get_string('all')); ?></option>
                            <option value="processing"><?php echo s(get_string('queuestatus_processing', helper::COMPONENT)); ?></option>
                            <option value="pending_correction"><?php echo s(get_string('queuestatus_pendingcorrection', helper::COMPONENT)); ?></option>
                            <option value="pending_publication"><?php echo s(get_string('queuestatus_pendingpublication', helper::COMPONENT)); ?></option>
                            <option value="published"><?php echo s(get_string('queuestatus_published', helper::COMPONENT)); ?></option>
                            <option value="failed"><?php echo s(get_string('queuestatus_failed', helper::COMPONENT)); ?></option>
                        </select>
                    </th>
                    <th></th>
                    <th>
                        <input type="text" class="aic-col-filter aic-col-filter--narrow" data-filter-col="score" placeholder="">
                    </th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="aic-queue-tbody">
                <?php foreach ($items as $item):
                    $rowcm = get_coursemodule_from_instance('assign', $item->assignmentid, 0, false, IGNORE_MISSING);
                    $graderurl = $rowcm
                        ? (new moodle_url('/mod/assign/view.php', [
                            'id' => $rowcm->id,
                            'action' => 'grader',
                            'userid' => $item->userid,
                        ]))->out(false)
                        : '';
                    $logsurl = $rowcm
                        ? (new moodle_url('/mod/assign/feedback/aicorrection/logs.php', [
                            'id' => $rowcm->id,
                            'userid' => $item->userid,
                        ]))->out(false)
                        : '';
                    $modalpayload = [
                        'submissionid' => (int) $item->submissionid,
                        'userid' => (int) $item->userid,
                        'studentname' => $item->studentname,
                        'assignmentname' => format_string($item->assignmentname),
                        'courseshortname' => format_string($item->courseshortname),
                        'trynumber' => (int) $item->trynumber,
                        'submissiontime' => $item->submissionformatted,
                        'visualstatus' => $item->visualstatus,
                        'statuslabel' => $item->statuslabel,
                        'score' => (int) $item->scoreint,
                        'jobid' => (string) ($item->jobid ?? ''),
                        'errormessage' => (string) ($item->errormessage ?? ''),
                        'feedbackhtml' => empty($item->feedbackhtml)
                            ? ''
                            : format_text((string) $item->feedbackhtml, FORMAT_HTML, ['noclean' => false]),
                        'graderurl' => $graderurl,
                        'logsurl' => $logsurl,
                    ];
                ?>
                <tr class="aic-queue-row"
                    data-submission-id="<?php echo (int) $item->submissionid; ?>"
                    data-userid="<?php echo (int) $item->userid; ?>"
                    data-student="<?php echo s(strtolower($item->studentname . ' ' . $item->assignmentname)); ?>"
                    data-try="<?php echo (int) $item->trynumber; ?>"
                    data-subtime="<?php echo s($item->submissionformatted); ?>"
                    data-status="<?php echo s($item->visualstatus); ?>"
                    data-progress="<?php echo (int) $item->progresspercent; ?>"
                    data-score="<?php echo (int) $item->scoreint; ?>"
                    data-payload="<?php echo s(json_encode($modalpayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); ?>">
                    <td class="aic-col-check">
                        <input type="checkbox" class="aic-row-check" value="<?php echo (int) $item->submissionid; ?>">
                    </td>
                    <td class="aic-col-center aic-col-id"><?php echo (int) $item->userid; ?></td>
                    <td class="aic-col-student">
                        <div class="aic-student-name"><?php echo s($item->studentname); ?></div>
                        <?php if ($cmid === 0): ?>
                            <div class="aic-student-meta"><?php echo s($item->courseshortname . ' · ' . format_string($item->assignmentname)); ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="aic-col-center"><?php echo (int) $item->trynumber; ?></td>
                    <td class="aic-col-center aic-col-time"><?php echo s($item->submissionformatted); ?></td>
                    <td class="aic-col-center">
                        <?php if ($item->visualstatus === 'processing'): ?>
                            <span class="aic-status-badge aic-status-badge--processing">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/>
                                </svg>
                                <?php echo s($item->statuslabel); ?>
                            </span>
                        <?php elseif ($item->visualstatus === 'published'): ?>
                            <span class="aic-status-badge aic-status-badge--published">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polyline points="20 6 9 17 4 12"></polyline>
                                </svg>
                                <?php echo s($item->statuslabel); ?>
                            </span>
                        <?php elseif ($item->visualstatus === 'pending_publication'): ?>
                            <span class="aic-status-badge aic-status-badge--pendingpub">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true">
                                    <path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1.003 1.003 0 0 0 0-1.42l-2.34-2.34a1.003 1.003 0 0 0-1.42 0l-1.83 1.83 3.75 3.75 1.84-1.82z"/>
                                </svg>
                                <?php echo s($item->statuslabel); ?>
                            </span>
                        <?php elseif ($item->visualstatus === 'failed'): ?>
                            <span class="aic-status-badge aic-status-badge--failed" title="<?php echo s((string) $item->errormessage); ?>">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor" aria-hidden="true">
                                    <path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/>
                                </svg>
                                <?php echo s($item->statuslabel); ?>
                            </span>
                        <?php else: ?>
                            <span class="aic-status-badge aic-status-badge--pendingcorr">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <polyline points="12 6 12 12 16 14"></polyline>
                                </svg>
                                <?php echo s($item->statuslabel); ?>
                            </span>
                        <?php endif; ?>
                    </td>
                    <td class="aic-col-center aic-col-progress">
                        <div class="aic-progress-track" title="<?php echo (int) $item->progresspercent; ?>%">
                            <div class="aic-progress-fill aic-progress-fill--<?php echo s($item->progresscolor); ?>"
                                 style="width: <?php echo (int) $item->progresspercent; ?>%;"></div>
                        </div>
                    </td>
                    <td class="aic-col-center aic-col-score"><?php echo (int) $item->scoreint; ?></td>
                    <td class="aic-col-center aic-col-actions">
                        <?php if (in_array($item->visualstatus, ['processing', 'failed', 'pending_correction'], true)): ?>
                            <button type="button"
                                    class="aic-action-btn aic-action-btn--reset"
                                    data-aic-single-action="reset"
                                    data-submission-id="<?php echo (int) $item->submissionid; ?>">
                                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <polyline points="1 4 1 10 7 10"></polyline>
                                    <path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"></path>
                                </svg>
                                <?php echo s(get_string('queuereset', helper::COMPONENT)); ?>
                            </button>
                            <?php if ($item->visualstatus === 'failed' && !empty($item->errormessage)): ?>
                                <button type="button"
                                        class="aic-action-btn aic-action-btn--view ms-1"
                                        data-aic-view-row="1">
                                    <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true">
                                        <path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/>
                                    </svg>
                                    <?php echo s(get_string('queueview', helper::COMPONENT)); ?>
                                </button>
                            <?php endif; ?>
                        <?php else: ?>
                            <button type="button"
                                    class="aic-action-btn aic-action-btn--view"
                                    data-aic-view-row="1">
                                <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true">
                                    <path d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z"/>
                                </svg>
                                <?php echo s(get_string('queueview', helper::COMPONENT)); ?>
                            </button>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- Footer Pagination & Count -->
    <div class="aic-queue-footer">
        <div class="aic-queue-footer__info" id="aic-showing-info">
            Showing 0-0 of 0 items
        </div>
        <div class="aic-queue-footer__pager" id="aic-pager"></div>
    </div>
</div>

<!-- View / Diagnostic Modal -->
<div class="aic-modal-backdrop" id="aic-view-modal" hidden>
    <div class="aic-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="aic-modal-title">
        <div class="aic-modal-header">
            <h3 id="aic-modal-title" class="aic-modal-title">AI Correction Details</h3>
            <button type="button" class="aic-modal-close" id="aic-modal-close-btn" aria-label="Close">&times;</button>
        </div>
        <div class="aic-modal-body" id="aic-modal-body"></div>
        <div class="aic-modal-footer" id="aic-modal-footer"></div>
    </div>
</div>

<script>
(function() {
    const app = document.getElementById('aic-queue-app');
    if (!app) {
        return;
    }

    const tbody = document.getElementById('aic-queue-tbody');
    const allRows = Array.from(tbody.querySelectorAll('.aic-queue-row'));
    const selectAll = document.getElementById('aic-select-all');
    const countSpans = Array.from(app.querySelectorAll('.aic-selected-count'));
    const filterInputs = Array.from(app.querySelectorAll('.aic-col-filter'));
    const sortHeaders = Array.from(app.querySelectorAll('.aic-sortable'));
    const showingInfo = document.getElementById('aic-showing-info');
    const pager = document.getElementById('aic-pager');
    const bulkForm = document.getElementById('aic-bulk-form');
    const bulkActionInput = document.getElementById('aic-bulk-action-input');
    const selectedIdsInput = document.getElementById('aic-selected-ids-input');
    const singleIdInput = document.getElementById('aic-single-id-input');

    let currentPage = 1;
    const pageSize = 20;
    let sortCol = '';
    let sortAsc = true;

    function getSelectedIds() {
        return allRows
            .filter(r => {
                const cb = r.querySelector('.aic-row-check');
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

    function renderTable() {
        const filtered = getFilteredRows();
        const total = filtered.length;
        const totalPages = Math.max(1, Math.ceil(total / pageSize));
        if (currentPage > totalPages) {
            currentPage = totalPages;
        }

        const startIdx = (currentPage - 1) * pageSize;
        const endIdx = Math.min(total, startIdx + pageSize);
        const pageSet = new Set(filtered.slice(startIdx, endIdx));

        allRows.forEach(r => {
            r.style.display = 'none';
        });
        filtered.forEach((r, idx) => {
            tbody.appendChild(r);
            if (idx >= startIdx && idx < endIdx) {
                r.style.display = '';
            }
        });

        const fromNum = total === 0 ? 0 : startIdx + 1;
        showingInfo.textContent = 'Showing ' + fromNum + '-' + endIdx + ' of ' + total + ' items';

        pager.innerHTML = '';
        const prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.className = 'aic-pager-btn';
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
            btn.className = 'aic-pager-btn' + (p === currentPage ? ' aic-pager-btn--active' : '');
            btn.textContent = String(p);
            btn.addEventListener('click', () => {
                currentPage = p;
                renderTable();
            });
            pager.appendChild(btn);
        }

        const nextBtn = document.createElement('button');
        nextBtn.type = 'button';
        nextBtn.className = 'aic-pager-btn';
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
                const cb = r.querySelector('.aic-row-check');
                if (cb) {
                    cb.checked = selectAll.checked;
                }
            });
            updateSelectionCounts();
        });
    }

    tbody.addEventListener('change', e => {
        if (e.target && e.target.classList.contains('aic-row-check')) {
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

    // Bulk action buttons
    app.querySelectorAll('[data-aic-bulk]').forEach(btn => {
        btn.addEventListener('click', () => {
            const ids = getSelectedIds();
            if (ids.length === 0) {
                window.alert('Select at least one student submission first.');
                return;
            }
            const action = btn.getAttribute('data-aic-bulk');
            bulkActionInput.value = action;
            selectedIdsInput.value = ids.join(',');
            singleIdInput.value = '0';
            bulkForm.submit();
        });
    });

    // Single row Reset or View button
    const modal = document.getElementById('aic-view-modal');
    const modalTitle = document.getElementById('aic-modal-title');
    const modalBody = document.getElementById('aic-modal-body');
    const modalFooter = document.getElementById('aic-modal-footer');
    const modalClose = document.getElementById('aic-modal-close-btn');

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
        const singleBtn = e.target.closest('[data-aic-single-action]');
        if (singleBtn) {
            const action = singleBtn.getAttribute('data-aic-single-action');
            const subId = singleBtn.getAttribute('data-submission-id');
            bulkActionInput.value = action;
            selectedIdsInput.value = '';
            singleIdInput.value = subId;
            bulkForm.submit();
            return;
        }

        const viewBtn = e.target.closest('[data-aic-view-row]');
        if (viewBtn) {
            const row = viewBtn.closest('.aic-queue-row');
            if (!row) {
                return;
            }
            const payload = JSON.parse(row.getAttribute('data-payload') || '{}');
            modalTitle.textContent = payload.studentname + ' — Try #' + payload.trynumber + ' (Score: ' + payload.score + '/100)';

            let html = '<div class="aic-modal-meta-grid">'
                + '<div><strong>Student ID:</strong> ' + payload.userid + '</div>'
                + '<div><strong>Assignment:</strong> ' + (payload.assignmentname || '') + '</div>'
                + '<div><strong>Submission Time:</strong> ' + (payload.submissiontime || '') + '</div>'
                + '<div><strong>Status:</strong> ' + (payload.statuslabel || '') + '</div>'
                + (payload.jobid ? '<div><strong>Job ID:</strong> <code>' + payload.jobid + '</code></div>' : '')
                + '</div>';

            if (payload.errormessage) {
                html += '<div class="alert alert-danger mt-3 mb-2"><strong>Service Error:</strong> ' + payload.errormessage + '</div>';
            }
            if (payload.feedbackhtml) {
                html += '<div class="aic-modal-feedback mt-3">' + payload.feedbackhtml + '</div>';
            } else if (!payload.errormessage) {
                html += '<div class="text-muted mt-3">No detailed feedback text stored for this attempt.</div>';
            }
            modalBody.innerHTML = html;

            modalFooter.innerHTML = '';
            if (payload.visualstatus === 'pending_publication') {
                const pubBtn = document.createElement('button');
                pubBtn.type = 'button';
                pubBtn.className = 'aic-pill-btn aic-pill-btn--green';
                pubBtn.textContent = '✔ Publish Grade (' + payload.score + ')';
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
            resetBtn.className = 'aic-pill-btn aic-pill-btn--red';
            resetBtn.textContent = '↺ Reset & Resend to AI';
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
                graderLink.className = 'aic-pill-btn aic-pill-btn--indigo text-decoration-none';
                graderLink.textContent = 'Open in Moodle Grader';
                modalFooter.appendChild(graderLink);
            }

            modal.hidden = false;
        }
    });

    renderTable();
})();
</script>
<?php
echo $OUTPUT->footer();
