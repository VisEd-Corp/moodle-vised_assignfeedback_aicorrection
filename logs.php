<?php
// This file is part of Moodle - http://moodle.org/

/**
 * Assignment-level operational log viewer.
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

require_login();
$cmid = optional_param('id', 0, PARAM_INT);
if ($cmid <= 0) {
    $cmid = activity_pages::default_accessible_cmid((int) $USER->id);
}
if ($cmid <= 0) {
    $PAGE->set_context(context_system::instance());
    $PAGE->set_url(new moodle_url('/mod/assign/feedback/aicorrection/logs.php'));
    $PAGE->set_pagelayout('standard');
    $PAGE->set_title(get_string('activitytab_logs', helper::COMPONENT));
    $PAGE->set_heading(get_string('pluginname', helper::COMPONENT));
    echo $OUTPUT->header();
    echo activity_pages::tabs(0, 'logs');
    echo $OUTPUT->notification(get_string('noaccessibleassignments', helper::COMPONENT), 'warning', false);
    echo $OUTPUT->footer();
    exit;
}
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

$cm = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$context = context_module::instance($cm->id);
$assignment = $DB->get_record('assign', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
require_capability('mod/assign:grade', $context);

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

$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_cm($cm, $course);
$PAGE->set_title(get_string('activitytab_logs', helper::COMPONENT));
$PAGE->set_heading(format_string($assignment->name));
$PAGE->navbar->add(get_string('activitytab_logs', helper::COMPONENT));

$where = ['l.assignment = :assignment'];
$params = ['assignment' => $assignment->id];
if ($errorsonly || $level === activity_logger::LEVEL_ERROR) {
    $where[] = 'l.level = :level';
    $params['level'] = activity_logger::LEVEL_ERROR;
} elseif (in_array($level, activity_logger::levels(), true)) {
    $where[] = 'l.level = :level';
    $params['level'] = $level;
}
if ($eventtype !== '') {
    $where[] = 'l.eventtype = :eventtype';
    $params['eventtype'] = $eventtype;
}
if ($userid > 0) {
    $where[] = 'l.userid = :userid';
    $params['userid'] = $userid;
}
if ($jobid !== '') {
    $where[] = $DB->sql_like('l.jobid', ':jobid', false);
    $params['jobid'] = '%' . $DB->sql_like_escape($jobid) . '%';
}
if (in_array($days, [1, 7, 30, 90], true)) {
    $where[] = 'l.timecreated >= :since';
    $params['since'] = time() - ($days * DAYSECS);
}
$wheresql = implode(' AND ', $where);

$count = $DB->count_records_sql(
    "SELECT COUNT(1) FROM {assignfeedback_ailog} l WHERE {$wheresql}",
    $params
);
$limitfrom = $export === '' ? max(0, $page) * $perpage : 0;
$limitnum = $export === '' ? $perpage : 10000;
$logs = $DB->get_records_sql(
    "SELECT l.*
       FROM {assignfeedback_ailog} l
      WHERE {$wheresql}
   ORDER BY l.timecreated DESC, l.id DESC",
    $params,
    $limitfrom,
    $limitnum
);

$userids = array_values(array_unique(array_filter(array_map(
    static fn($log) => (int) $log->userid,
    $logs
))));
$users = empty($userids) ? [] : $DB->get_records_list('user', 'id', $userids);

$event_label = static function(string $event): string {
    $key = 'logevent_' . $event;
    return get_string_manager()->string_exists($key, helper::COMPONENT)
        ? get_string($key, helper::COMPONENT)
        : str_replace('_', ' ', ucfirst($event));
};

if ($export !== '') {
    require_sesskey();
    $isadmin = has_capability('moodle/site:config', context_system::instance());
    $rows = [];
    foreach ($logs as $log) {
        $rows[] = [
            'time' => userdate($log->timecreated, '%Y-%m-%d %H:%M:%S'),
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
        $csv->add_data(['Time', 'Level', 'Student', 'Attempt', 'Event', 'Job ID', 'Message']);
        $csvsafe = static function($value) {
            if (is_string($value) && preg_match('/^[=+\-@]/', $value)) {
                return "'" . $value;
            }
            return $value;
        };
        foreach ($rows as $row) {
            $csv->add_data(array_map($csvsafe, array_slice(array_values($row), 0, 7)));
        }
        $csv->download_file();
        exit;
    }
}

echo $OUTPUT->header();
echo activity_pages::tabs($cmid, 'logs');
echo activity_pages::assignment_selector($cmid, '/mod/assign/feedback/aicorrection/logs.php', false);
echo $OUTPUT->heading(get_string('logsheading', helper::COMPONENT));
echo html_writer::tag('p', get_string('logsintro', helper::COMPONENT), ['class' => 'text-muted']);

$statuscounts = $DB->get_records_sql(
    'SELECT status, COUNT(1) AS total
       FROM {assignfeedback_aicorrection}
      WHERE assignment = :assignment
   GROUP BY status',
    ['assignment' => $assignment->id]
);
$recentsimulations = $DB->count_records_select(
    'assignfeedback_aicsim',
    'assignment = :assignment AND timecreated >= :since',
    ['assignment' => $assignment->id, 'since' => time() - DAYSECS]
);
$countstatus = static fn(string $status): int => isset($statuscounts[$status])
    ? (int) $statuscounts[$status]->total
    : 0;
$cards = [
    ['label' => get_string('status_queued', helper::COMPONENT), 'value' => $countstatus('queued')],
    ['label' => get_string('status_awaitingcorrection', helper::COMPONENT), 'value' => $countstatus('awaitingcorrection')],
    ['label' => get_string('status_awaitingreview', helper::COMPONENT), 'value' => $countstatus('completed')],
    ['label' => get_string('status_published', helper::COMPONENT), 'value' => $countstatus('published')],
    ['label' => get_string('status_failed', helper::COMPONENT), 'value' => $countstatus('failed')],
    ['label' => get_string('recentsimulations', helper::COMPONENT), 'value' => $recentsimulations],
];
echo html_writer::start_div('row g-3 mb-4');
foreach ($cards as $card) {
    echo html_writer::div(
        html_writer::div(
            html_writer::div(
                html_writer::tag('div', (string) $card['value'], ['class' => 'fs-3 fw-bold'])
                    . html_writer::tag('div', $card['label'], ['class' => 'small text-muted']),
                'card-body py-3'
            ),
            'card h-100'
        ),
        'col-6 col-md'
    );
}
echo html_writer::end_div();

$lastworker = (int) get_config(helper::COMPONENT, 'lastworkerrun');
$lastreconcile = (int) get_config(helper::COMPONENT, 'lastreconcilerun');
echo $OUTPUT->notification(get_string('logtaskheartbeat', helper::COMPONENT, (object) [
    'worker' => $lastworker > 0 ? userdate($lastworker) : get_string('never'),
    'reconcile' => $lastreconcile > 0 ? userdate($lastreconcile) : get_string('never'),
]), 'info', false);

$eventrecords = $DB->get_records_sql(
    'SELECT eventtype, COUNT(1) AS total
       FROM {assignfeedback_ailog}
      WHERE assignment = :assignment
   GROUP BY eventtype
   ORDER BY eventtype',
    ['assignment' => $assignment->id]
);
$loggeduserids = $DB->get_fieldset_sql(
    'SELECT DISTINCT userid
       FROM {assignfeedback_ailog}
      WHERE assignment = :assignment
        AND userid IS NOT NULL',
    ['assignment' => $assignment->id]
);
$studentrecords = empty($loggeduserids)
    ? []
    : $DB->get_records_list('user', 'id', $loggeduserids);
$studentnames = [];
foreach ($studentrecords as $student) {
    $studentnames[$student->id] = fullname($student);
}
\core_collator::asort($studentnames);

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
foreach ($eventrecords as $record) {
    $eventoptions[$record->eventtype] = $event_label($record->eventtype);
}
echo $select('eventtype', get_string('logoperation', helper::COMPONENT), $eventoptions, $eventtype);
$studentoptions = [0 => get_string('all')] + $studentnames;
echo $select('userid', get_string('logstudent', helper::COMPONENT), $studentoptions, $userid);
echo $select('days', get_string('logperiod', helper::COMPONENT), [
    0 => get_string('logperiod_all', helper::COMPONENT),
    1 => get_string('numdays', '', 1),
    7 => get_string('numdays', '', 7),
    30 => get_string('numdays', '', 30),
    90 => get_string('numdays', '', 90),
], $days);
echo html_writer::div(
    html_writer::label('Job ID', 'id_jobid', false, ['class' => 'form-label'])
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
        new moodle_url('/mod/assign/feedback/aicorrection/logs.php', ['id' => $cmid]),
        get_string('reset'),
        ['class' => 'btn btn-outline-secondary']
    ),
    'col-md-2'
);
echo html_writer::end_div();
echo html_writer::end_tag('form');

$exportparams = $baseparams + ['sesskey' => sesskey()];
$jsonurl = new moodle_url(
    '/mod/assign/feedback/aicorrection/logs.php',
    $exportparams + ['export' => 'json']
);
$csvurl = new moodle_url(
    '/mod/assign/feedback/aicorrection/logs.php',
    $exportparams + ['export' => 'csv']
);
echo html_writer::div(
    html_writer::link($jsonurl, get_string('exportjson', helper::COMPONENT), ['class' => 'btn btn-outline-secondary btn-sm'])
        . ' '
        . html_writer::link($csvurl, get_string('exportcsv', helper::COMPONENT), ['class' => 'btn btn-outline-secondary btn-sm']),
    'mb-3'
);

$table = new flexible_table('assignfeedback-aicorrection-logs-' . $assignment->id);
$table->define_columns(['time', 'level', 'student', 'attempt', 'operation', 'jobid', 'message', 'actions']);
$table->define_headers([
    get_string('date'), get_string('loglevel', helper::COMPONENT),
    get_string('logstudent', helper::COMPONENT), get_string('logattempt', helper::COMPONENT),
    get_string('logoperation', helper::COMPONENT), 'Job ID',
    get_string('logmessage', helper::COMPONENT), get_string('actions'),
]);
$table->define_baseurl($baseurl);
$table->set_attribute('class', 'generaltable table-striped');
$table->pageable(true);
$table->pagesize($perpage, $count);
$table->setup();
foreach ($logs as $log) {
    $studentname = isset($users[$log->userid]) ? fullname($users[$log->userid]) : '—';
    $levelclass = ['info' => 'info', 'warning' => 'warning text-dark', 'error' => 'danger'][$log->level] ?? 'secondary';
    $detailsurl = new moodle_url(
        '/mod/assign/feedback/aicorrection/logs.php',
        $baseparams + ['logid' => $log->id, 'page' => $page]
    );
    $table->add_data([
        userdate($log->timecreated),
        html_writer::span(get_string('loglevel_' . $log->level, helper::COMPONENT), 'badge bg-' . $levelclass),
        s($studentname),
        $log->attemptnumber === null ? '—' : (int) $log->attemptnumber + 1,
        s($event_label($log->eventtype)),
        empty($log->jobid) ? '—' : html_writer::tag('code', s($log->jobid)),
        s($log->message),
        html_writer::link($detailsurl, get_string('viewdetails', helper::COMPONENT)),
    ]);
}
$table->finish_output();

if ($logid > 0) {
    $selected = $DB->get_record('assignfeedback_ailog', [
        'id' => $logid,
        'assignment' => $assignment->id,
    ], '*', MUST_EXIST);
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

if ($countstatus('queued') + $countstatus('awaitingcorrection') > 0) {
    $PAGE->requires->js_init_code(
        'window.setTimeout(function() { window.location.reload(); }, 10000);'
    );
}

echo $OUTPUT->footer();
