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
 * Operational log viewer supporting both global (all AI assignments) and per-assignment modes.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/bootstrap.php');
require_once($CFG->libdir . '/tablelib.php');
require_once($CFG->libdir . '/csvlib.class.php');

use assignfeedback_aicorrection\activity_logger;
use assignfeedback_aicorrection\activity_pages;
use assignfeedback_aicorrection\helper;
use assignfeedback_aicorrection\queue_manager;

require_login();
$sysctx = context_system::instance();
$PAGE->set_context($sysctx);

$requestedcmid = optional_param('id', 0, PARAM_INT);
$level = optional_param('level', '', PARAM_ALPHA);
$eventtype = optional_param('eventtype', '', PARAM_ALPHANUMEXT);
$userid = optional_param('userid', 0, PARAM_INT);
$jobid = (string) preg_replace('/[^A-Za-z0-9_-]/', '', optional_param('jobid', '', PARAM_RAW_TRIMMED));
$days = optional_param('days', 7, PARAM_INT);
$errorsonly = optional_param('errorsonly', 0, PARAM_BOOL);
$logid = optional_param('logid', 0, PARAM_INT);
$export = optional_param('export', '', PARAM_ALPHA);
$page = max(0, optional_param('page', 0, PARAM_INT));
$perpage = 50;

if (!in_array($level, array_merge([''], activity_logger::levels()), true)) {
    $level = '';
}
if (!in_array($days, [0, 1, 7, 30, 90], true)) {
    $days = 7;
}
if (!in_array($export, ['', 'json', 'csv'], true)) {
    $export = '';
}

$missingnotice = false;
$cmid = 0;
$cm = null;
$course = null;
$assignment = null;
$assignmentids = [];
$assignmentlabels = [];

if ($requestedcmid > 0) {
    $cm = get_coursemodule_from_id('assign', $requestedcmid, 0, false, IGNORE_MISSING);
    if (!$cm) {
        $missingnotice = true;
    } else {
        $course = get_course($cm->course);
        $context = context_module::instance($cm->id);
        require_login($course, false, $cm);
        require_capability('mod/assign:grade', $context);
        $assignment = $DB->get_record('assign', ['id' => $cm->instance], '*', IGNORE_MISSING);
        if ($assignment) {
            $cmid = (int) $cm->id;
            $assignmentids = [(int) $assignment->id];
            $assignmentlabels[(int) $assignment->id] = format_string($course->shortname) . ' · ' . format_string($assignment->name);
        } else {
            $missingnotice = true;
        }
    }
}

if ($cmid === 0) {
    $accessible = queue_manager::get_accessible_assignments((int) $USER->id, true);
    if (empty($accessible)) {
        $accessible = queue_manager::get_accessible_assignments((int) $USER->id, false);
    }
    if (empty($accessible) && !queue_manager::is_global_manager((int) $USER->id)) {
        require_capability('moodle/site:config', context_system::instance());
    }
    foreach ($accessible as $a) {
        $assignmentids[] = (int) $a->id;
        $assignmentlabels[(int) $a->id] = format_string($a->courseshortname, true, ['context' => $sysctx])
            . ' · '
            . format_string($a->name, true, ['context' => $sysctx]);
    }
}

$baseparams = [
    'id' => $cmid,
    'level' => $level,
    'eventtype' => $eventtype,
    'userid' => $userid,
    'jobid' => $jobid,
    'days' => $days,
    'errorsonly' => $errorsonly,
];
$baseparams = array_filter($baseparams, static fn($value) => $value !== '' && $value !== 0);
$baseurl = new moodle_url('/mod/assign/feedback/aicorrection/logs.php', $baseparams);

if ($cm && $course && $assignment) {
    $PAGE->set_url($baseurl);
    $PAGE->set_context(context_module::instance($cm->id));
    $PAGE->set_cm($cm, $course);
    $PAGE->set_heading(format_string($assignment->name));
} else {
    $PAGE->set_url($baseurl);
    $PAGE->set_context(context_system::instance());
    $PAGE->set_pagelayout(queue_manager::is_global_manager((int) $USER->id) ? 'admin' : 'standard');
    $PAGE->set_heading(get_string('logsheading', helper::COMPONENT));
}
$PAGE->set_title(get_string('activitytab_logs', helper::COMPONENT));
$PAGE->navbar->add(get_string('activitytab_logs', helper::COMPONENT));

$dashboard = activity_logger::query_dashboard($assignmentids, [
    'level' => $level,
    'eventtype' => $eventtype,
    'userid' => $userid,
    'jobid' => $jobid,
    'days' => $days,
    'errorsonly' => $errorsonly,
    'page' => $page,
    'perpage' => $perpage,
    'limitfrom' => $export === '' ? ($page * $perpage) : 0,
    'limitnum' => $export === '' ? $perpage : 10000,
], $assignmentlabels);

$count = $dashboard['count'];
$logs = $dashboard['logs'];
$users = $dashboard['users'];

if ($export !== '') {
    require_sesskey();
    $isadmin = has_capability('moodle/site:config', context_system::instance());
    $rows = [];
    foreach ($logs as $log) {
        $rows[] = [
            'time' => userdate($log->timecreated, '%Y-%m-%d %H:%M:%S'),
            'assignment' => $assignmentlabels[(int) $log->assignment] ?? '',
            'level' => $log->level,
            'student' => isset($users[$log->userid]) ? fullname($users[$log->userid]) : '',
            'attempt' => $log->attemptnumber === null ? null : (int) $log->attemptnumber + 1,
            'event' => $log->eventtype,
            'job_id' => $log->jobid,
            'message' => $log->message,
            'details' => $isadmin ? json_decode((string) $log->detailsjson, true) : null,
        ];
    }

    if ($export === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="ai-correction-logs.json"');
        echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($export === 'csv') {
        $csv = new csv_export_writer();
        $csv->set_filename('ai-correction-logs');
        $csv->add_data([
            get_string('csvcol_time', helper::COMPONENT),
            get_string('queuecol_assignment', helper::COMPONENT),
            get_string('loglevel', helper::COMPONENT),
            get_string('logstudent', helper::COMPONENT),
            get_string('logattempt', helper::COMPONENT),
            get_string('csvcol_event', helper::COMPONENT),
            get_string('jobid', helper::COMPONENT),
            get_string('logmessage', helper::COMPONENT),
        ]);
        $csvsafe = static function($value) {
            if (is_string($value) && preg_match('/^[=+\-@]/', $value)) {
                return "'" . $value;
            }
            return $value;
        };
        foreach ($rows as $row) {
            $csv->add_data(array_map($csvsafe, array_slice(array_values($row), 0, 8)));
        }
        $csv->download_file();
        exit;
    }
}

$pollurl = (new moodle_url('/mod/assign/feedback/aicorrection/poll.php', $baseparams + ['mode' => 'logs', 'page' => $page]))->out(false);

echo $OUTPUT->header();
echo activity_pages::tabs($cmid, 'logs');
if ($missingnotice) {
    echo $OUTPUT->notification(get_string('missingassignment', helper::COMPONENT), 'warning', false);
}
echo activity_pages::assignment_selector($cmid, '/mod/assign/feedback/aicorrection/logs.php', true, true);

echo html_writer::start_div('d-flex flex-wrap align-items-center gap-2 mb-2');
echo $OUTPUT->heading(get_string('logsheading', helper::COMPONENT), 2, 'mb-0');
echo html_writer::span(
    '<span class="assignfeedback-aicorrection-live-dot" aria-hidden="true"></span><span>' . s(get_string('autorefreshactive', helper::COMPONENT)) . '</span>',
    'assignfeedback-aicorrection-live-badge'
);
echo html_writer::end_div();
echo html_writer::tag('p', get_string('logsintro', helper::COMPONENT), ['class' => 'text-muted']);

echo html_writer::start_div('row g-3 mb-4');
foreach ($dashboard['cards'] as $card) {
    echo html_writer::div(
        html_writer::div(
            html_writer::div(
                html_writer::tag('div', (string) $card['value'], [
                    'class' => 'fs-3 fw-bold',
                    'data-assignfeedback-aicorrection-card-value' => $card['key'],
                ]) . html_writer::tag('div', $card['label'], ['class' => 'small text-muted']),
                'card-body py-3'
            ),
            'card h-100'
        ),
        'col-6 col-md'
    );
}
echo html_writer::end_div();

echo html_writer::div(
    $OUTPUT->notification($dashboard['heartbeat'], 'info', false),
    '',
    ['id' => 'assignfeedback-aicorrection-logs-heartbeat']
);

echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $baseurl->out_omit_querystring(),
    'class' => 'card card-body mb-3',
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $cmid]);
echo html_writer::start_div('row g-2 align-items-end');
$select = static function(string $name, string $label, array $options, $selected): string {
    return html_writer::div(
        html_writer::label($label, 'id_' . $name, false, ['class' => 'form-label'])
            . html_writer::select($options, $name, $selected, false, ['id' => 'id_' . $name, 'class' => 'form-select']),
        'col-md-2'
    );
};
echo $select('level', get_string('loglevel', helper::COMPONENT), [
    '' => get_string('all'),
    'info' => get_string('loglevel_info', helper::COMPONENT),
    'warning' => get_string('loglevel_warning', helper::COMPONENT),
    'error' => get_string('loglevel_error', helper::COMPONENT),
], $level);
$eventoptions = ['' => get_string('all')];
foreach ($dashboard['eventrecords'] as $record) {
    $eventoptions[$record->eventtype] = activity_logger::event_label($record->eventtype);
}
echo $select('eventtype', get_string('logoperation', helper::COMPONENT), $eventoptions, $eventtype);
$studentoptions = [0 => get_string('all')] + $dashboard['studentnames'];
echo $select('userid', get_string('logstudent', helper::COMPONENT), $studentoptions, $userid);
echo $select('days', get_string('logperiod', helper::COMPONENT), [
    0 => get_string('logperiod_all', helper::COMPONENT),
    1 => get_string('numdays', '', 1),
    7 => get_string('numdays', '', 7),
    30 => get_string('numdays', '', 30),
    90 => get_string('numdays', '', 90),
], $days);
echo html_writer::div(
    html_writer::label(get_string('jobid', helper::COMPONENT), 'id_jobid', false, ['class' => 'form-label'])
        . html_writer::empty_tag('input', [
            'id' => 'id_jobid', 'name' => 'jobid', 'value' => $jobid,
            'class' => 'form-control', 'maxlength' => 64,
        ]),
    'col-md-2'
);
echo html_writer::div(
    html_writer::div(
        html_writer::checkbox(
            'errorsonly',
            1,
            $errorsonly,
            get_string('logerrorsonly', helper::COMPONENT),
            ['class' => 'form-check-input me-2']
        ),
        'form-check pt-2'
    ),
    'col-md-2'
);
echo html_writer::div(
    html_writer::empty_tag('input', [
        'type' => 'submit', 'class' => 'btn btn-primary',
        'value' => get_string('filter'),
    ]) . ' ' . html_writer::link(
        new moodle_url('/mod/assign/feedback/aicorrection/logs.php', $cmid > 0 ? ['id' => $cmid] : []),
        get_string('reset'),
        ['class' => 'btn btn-outline-secondary']
    ),
    'col-md-2'
);
echo html_writer::end_div();
echo html_writer::end_tag('form');

$exportparams = $baseparams + ['sesskey' => sesskey()];
$jsonurl = new moodle_url('/mod/assign/feedback/aicorrection/logs.php', $exportparams + ['export' => 'json']);
$csvurl = new moodle_url('/mod/assign/feedback/aicorrection/logs.php', $exportparams + ['export' => 'csv']);
echo html_writer::div(
    html_writer::link($jsonurl, get_string('exportjson', helper::COMPONENT), ['class' => 'btn btn-outline-secondary btn-sm'])
        . ' '
        . html_writer::link($csvurl, get_string('exportcsv', helper::COMPONENT), ['class' => 'btn btn-outline-secondary btn-sm']),
    'mb-3'
);

$isglobal = ($cmid === 0);
?>
<div class="table-responsive" id="assignfeedback-aicorrection-logs-app"
     data-poll-url="<?php echo s($pollurl); ?>"
     data-is-global="<?php echo $isglobal ? '1' : '0'; ?>"
     data-details-baseurl="<?php echo s($baseurl->out(false)); ?>"
     data-page="<?php echo (int) $page; ?>"
     data-empty-label="<?php echo s(get_string('nologitems', helper::COMPONENT)); ?>"
     data-view-label="<?php echo s(get_string('viewdetails', helper::COMPONENT)); ?>">
    <table class="generaltable table-striped" id="assignfeedback-aicorrection-logs-table">
        <thead>
            <tr>
                <th><?php echo s(get_string('date')); ?></th>
                <?php if ($isglobal): ?>
                    <th><?php echo s(get_string('queuecol_assignment', helper::COMPONENT)); ?></th>
                <?php endif; ?>
                <th><?php echo s(get_string('loglevel', helper::COMPONENT)); ?></th>
                <th><?php echo s(get_string('logstudent', helper::COMPONENT)); ?></th>
                <th><?php echo s(get_string('logattempt', helper::COMPONENT)); ?></th>
                <th><?php echo s(get_string('logoperation', helper::COMPONENT)); ?></th>
                <th><?php echo s(get_string('jobid', helper::COMPONENT)); ?></th>
                <th><?php echo s(get_string('logmessage', helper::COMPONENT)); ?></th>
                <th><?php echo s(get_string('actions')); ?></th>
            </tr>
        </thead>
        <tbody id="assignfeedback-aicorrection-logs-tbody">
            <?php if (empty($dashboard['rows'])): ?>
                <tr>
                    <td colspan="<?php echo $isglobal ? 9 : 8; ?>" class="assignfeedback-aicorrection-empty-cell">
                        <?php echo s(get_string('nologitems', helper::COMPONENT)); ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($dashboard['rows'] as $row):
                    $levelclass = ['info' => 'info', 'warning' => 'warning text-dark', 'error' => 'danger'][$row['level']] ?? 'secondary';
                    $detailsurl = new moodle_url(
                        '/mod/assign/feedback/aicorrection/logs.php',
                        $baseparams + ['logid' => $row['id'], 'page' => $page]
                    );
                ?>
                <tr>
                    <td><?php echo s($row['time']); ?></td>
                    <?php if ($isglobal): ?>
                        <td><?php echo s($row['assignmentlabel']); ?></td>
                    <?php endif; ?>
                    <td><span class="badge bg-<?php echo s($levelclass); ?>"><?php echo s($row['levellabel']); ?></span></td>
                    <td><?php echo s($row['student']); ?></td>
                    <td><?php echo s($row['attempt']); ?></td>
                    <td><?php echo s($row['operation']); ?></td>
                    <td><?php echo $row['jobid'] === '' ? '—' : '<code>' . s($row['jobid']) . '</code>'; ?></td>
                    <td><?php echo s($row['message']); ?></td>
                    <td><a href="<?php echo $detailsurl->out(false); ?>"><?php echo s(get_string('viewdetails', helper::COMPONENT)); ?></a></td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>
<?php
echo $OUTPUT->paging_bar($count, $page, $perpage, $baseurl);

if ($logid > 0) {
    $selected = $DB->get_record('assignfeedback_ailog', ['id' => $logid], '*', IGNORE_MISSING);
    if ($selected && (in_array((int) $selected->assignment, $assignmentids, true) || queue_manager::can_access_assignment((int) $selected->assignment, (int) $USER->id))) {
        echo $OUTPUT->heading(get_string('logdetails', helper::COMPONENT), 3);
        echo $OUTPUT->notification(s($selected->message), $selected->level === 'error' ? 'error' : 'info', false);
        echo html_writer::tag('p', get_string('logdetailids', helper::COMPONENT, (object) [
            'submission' => $selected->submissionid ?: '—',
            'job' => $selected->jobid ?: '—',
        ]));
        if (has_capability('moodle/site:config', context_system::instance()) && !empty($selected->detailsjson)) {
            $pretty = json_encode(
                json_decode($selected->detailsjson, true),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            echo html_writer::tag('pre', s((string) $pretty), ['class' => 'border rounded bg-light p-3 overflow-auto']);
        }
    }
}
?>
<script>
(function() {
    const app = document.getElementById('assignfeedback-aicorrection-logs-app');
    if (!app) {
        return;
    }
    const pollUrl = app.getAttribute('data-poll-url') || '';
    const isGlobal = app.getAttribute('data-is-global') === '1';
    const detailsBase = app.getAttribute('data-details-baseurl') || '';
    const page = app.getAttribute('data-page') || '0';
    const emptyLabel = app.getAttribute('data-empty-label') || '';
    const viewLabel = app.getAttribute('data-view-label') || 'View details';
    const tbody = document.getElementById('assignfeedback-aicorrection-logs-tbody');
    const hbWrap = document.getElementById('assignfeedback-aicorrection-logs-heartbeat');

    function levelBadgeClass(level) {
        if (level === 'info') return 'badge bg-info';
        if (level === 'warning') return 'badge bg-warning text-dark';
        if (level === 'error') return 'badge bg-danger';
        return 'badge bg-secondary';
    }

    function refreshLogs() {
        if (!pollUrl || document.visibilityState === 'hidden') {
            return;
        }
        window.fetch(pollUrl, {credentials: 'same-origin'})
            .then(r => (r.ok ? r.json() : null))
            .then(data => {
                if (!data || !Array.isArray(data.rows)) {
                    return;
                }
                if (Array.isArray(data.cards)) {
                    data.cards.forEach(c => {
                        const el = document.querySelector('[data-assignfeedback-aicorrection-card-value="' + c.key + '"]');
                        if (el) {
                            el.textContent = String(c.value);
                        }
                    });
                }
                if (hbWrap && data.heartbeat) {
                    const alertEl = hbWrap.querySelector('.alert');
                    if (alertEl) {
                        alertEl.textContent = data.heartbeat;
                    }
                }
                tbody.innerHTML = '';
                if (data.rows.length === 0) {
                    const tr = document.createElement('tr');
                    const td = document.createElement('td');
                    td.colSpan = isGlobal ? 9 : 8;
                    td.className = 'assignfeedback-aicorrection-empty-cell';
                    td.textContent = emptyLabel;
                    tr.appendChild(td);
                    tbody.appendChild(tr);
                    return;
                }
                data.rows.forEach(row => {
                    const tr = document.createElement('tr');
                    const addCell = text => {
                        const td = document.createElement('td');
                        td.textContent = text;
                        tr.appendChild(td);
                    };
                    addCell(row.time || '');
                    if (isGlobal) {
                        addCell(row.assignmentlabel || '');
                    }
                    const tdLvl = document.createElement('td');
                    const badge = document.createElement('span');
                    badge.className = levelBadgeClass(row.level);
                    badge.textContent = row.levellabel || row.level || '';
                    tdLvl.appendChild(badge);
                    tr.appendChild(tdLvl);
                    addCell(row.student || '—');
                    addCell(row.attempt || '—');
                    addCell(row.operation || '');
                    const tdJob = document.createElement('td');
                    if (row.jobid) {
                        const code = document.createElement('code');
                        code.textContent = row.jobid;
                        tdJob.appendChild(code);
                    } else {
                        tdJob.textContent = '—';
                    }
                    tr.appendChild(tdJob);
                    addCell(row.message || '');
                    const tdAct = document.createElement('td');
                    const link = document.createElement('a');
                    const sep = detailsBase.includes('?') ? '&' : '?';
                    link.href = detailsBase + sep + 'logid=' + encodeURIComponent(String(row.id)) + '&page=' + encodeURIComponent(page);
                    link.textContent = viewLabel;
                    tdAct.appendChild(link);
                    tr.appendChild(tdAct);
                    tbody.appendChild(tr);
                });
            })
            .catch(() => {});
    }

    if (pollUrl) {
        window.setInterval(refreshLogs, 8000);
    }
})();
</script>
<?php
echo $OUTPUT->footer();
