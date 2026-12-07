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
 * Sanitised operational logging for AI correction workflows.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Writes a diagnostic timeline without ever interrupting the primary workflow.
 */
final class activity_logger {
    /** Informational log level. */
    public const LEVEL_INFO = 'info';

    /** Warning log level. */
    public const LEVEL_WARNING = 'warning';

    /** Error log level. */
    public const LEVEL_ERROR = 'error';

    /** Maximum JSON context stored for one event. */
    private const MAX_DETAILS_BYTES = 20000;

    /** Keys whose values must never enter the operational log. */
    private const SENSITIVE_KEY_PATTERN =
        '/password|secret|token|authorization|cookie|session|file_?url|webhook_?url|rawbody|prompt/i';

    /**
     * Store one event. Logging failures are deliberately non-fatal.
     *
     * @param string $eventtype stable machine-readable event name
     * @param string $message human-readable summary
     * @param array $context identifiers and optional details
     * @param string $level info, warning or error
     * @return void
     */
    public static function record(
        string $eventtype,
        string $message,
        array $context,
        string $level = self::LEVEL_INFO
    ): void {
        global $DB;

        $assignmentid = (int) ($context['assignment'] ?? 0);
        if ($assignmentid <= 0 || !in_array($level, self::levels(), true)) {
            return;
        }

        try {
            $details = self::sanitise($context['details'] ?? []);
            $detailsjson = empty($details)
                ? null
                : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($detailsjson) && strlen($detailsjson) > self::MAX_DETAILS_BYTES) {
                $detailsjson = json_encode(['notice' => 'Diagnostic context exceeded the storage limit.']);
            }

            $DB->insert_record('assignfeedback_aicorrection_log', (object) [
                'assignment' => $assignmentid,
                'userid' => self::nullable_id($context['userid'] ?? null),
                'actorid' => self::nullable_id($context['actorid'] ?? null),
                'gradeid' => self::nullable_id($context['gradeid'] ?? null),
                'submissionid' => self::nullable_id($context['submissionid'] ?? null),
                'simulationid' => self::nullable_id($context['simulationid'] ?? null),
                'attemptnumber' => isset($context['attemptnumber'])
                    ? (int) $context['attemptnumber']
                    : null,
                'jobid' => empty($context['jobid'])
                    ? null
                    : substr((string) $context['jobid'], 0, 64),
                'level' => $level,
                'eventtype' => substr(clean_param($eventtype, PARAM_ALPHANUMEXT), 0, 64),
                'message' => self::sanitise_message($message),
                'detailsjson' => $detailsjson,
                'timecreated' => time(),
            ]);
        } catch (\Throwable $e) {
            debugging(
                'assignfeedback_aicorrection could not write an operational log: ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }
    }

    /**
     * Supported log severity levels.
     *
     * @return array
     */
    public static function levels(): array {
        return [self::LEVEL_INFO, self::LEVEL_WARNING, self::LEVEL_ERROR];
    }

    /**
     * Recursively remove secrets and bound scalar values.
     *
     * @param mixed $value
     * @param string $key
     * @return mixed
     */
    private static function sanitise($value, string $key = '') {
        if ($key !== '' && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
            return '[redacted]';
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $childkey => $childvalue) {
                $clean[$childkey] = self::sanitise($childvalue, (string) $childkey);
            }
            return $clean;
        }
        if (is_object($value)) {
            return self::sanitise((array) $value, $key);
        }
        if (is_string($value)) {
            return self::truncate($value, 2000);
        }
        return is_scalar($value) || $value === null ? $value : gettype($value);
    }

    /**
     * Normalise an optional positive record identifier to int or null.
     *
     * @param mixed $value
     * @return int|null
     */
    private static function nullable_id($value): ?int {
        $id = (int) $value;
        return $id > 0 ? $id : null;
    }

    /**
     * Truncate text to a safe multibyte maximum length.
     *
     * @param string $value
     * @param int $length
     * @return string
     */
    private static function truncate(string $value, int $length): string {
        return \core_text::substr($value, 0, $length);
    }

    /**
     * Remove bearer credentials and query strings from free-form errors.
     *
     * @param string $message
     * @return string
     */
    private static function sanitise_message(string $message): string {
        $message = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/-]+/i', 'Bearer [redacted]', $message);
        $message = preg_replace_callback(
            '/https?:\/\/[^\s<>]+/i',
            static function (array $match): string {
                $parts = parse_url(rtrim($match[0], '.,;)'));
                if (!is_array($parts) || empty($parts['host'])) {
                    return '[redacted URL]';
                }
                $url = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];
                if (isset($parts['port'])) {
                    $url .= ':' . $parts['port'];
                }
                return $url . ($parts['path'] ?? '');
            },
            $message
        );
        return self::truncate((string) $message, 4000);
    }

    /**
     * Human-readable event label.
     *
     * @param string $event
     * @return string
     */
    public static function event_label(string $event): string {
        $key = 'logevent_' . $event;
        return get_string_manager()->string_exists($key, helper::COMPONENT)
            ? get_string($key, helper::COMPONENT)
            : str_replace('_', ' ', ucfirst($event));
    }

    /**
     * Query operational logs, status summary cards, and heartbeat across one or more assignments.
     * Shared between logs.php and poll.php.
     *
     * @param int[] $assignmentids empty array returns empty dataset
     * @param array $filters keys: level, eventtype, userid, jobid, days, errorsonly, page, perpage, limitnum
     * @param array $assignmentlabels map of assignmentid => display label
     * @return array
     */
    public static function query_dashboard(array $assignmentids, array $filters, array $assignmentlabels = []): array {
        global $DB;

        $assignmentids = array_values(array_unique(array_filter(array_map('intval', $assignmentids))));
        $lastworker = (int) get_config(helper::COMPONENT, 'lastworkerrun');
        $lastreconcile = (int) get_config(helper::COMPONENT, 'lastreconcilerun');
        $heartbeat = get_string('logtaskheartbeat', helper::COMPONENT, (object) [
            'worker' => $lastworker > 0 ? userdate($lastworker) : get_string('never'),
            'reconcile' => $lastreconcile > 0 ? userdate($lastreconcile) : get_string('never'),
        ]);

        if (empty($assignmentids)) {
            return [
                'count' => 0,
                'logs' => [],
                'users' => [],
                'cards' => self::build_status_cards([], 0),
                'heartbeat' => $heartbeat,
                'eventrecords' => [],
                'studentnames' => [],
                'rows' => [],
            ];
        }

        [$asgnsql, $asgnparams] = $DB->get_in_or_equal($assignmentids, SQL_PARAMS_NAMED, 'asgn');
        $where = ["l.assignment {$asgnsql}"];
        $params = $asgnparams;

        $level = (string) ($filters['level'] ?? '');
        $errorsonly = !empty($filters['errorsonly']);
        $eventtype = (string) ($filters['eventtype'] ?? '');
        $userid = (int) ($filters['userid'] ?? 0);
        $jobid = (string) ($filters['jobid'] ?? '');
        $days = (int) ($filters['days'] ?? 7);
        $page = max(0, (int) ($filters['page'] ?? 0));
        $perpage = max(1, (int) ($filters['perpage'] ?? 50));
        $limitnum = array_key_exists('limitnum', $filters) ? (int) $filters['limitnum'] : $perpage;
        $limitfrom = array_key_exists('limitfrom', $filters) ? (int) $filters['limitfrom'] : ($page * $perpage);

        if ($errorsonly || $level === self::LEVEL_ERROR) {
            $where[] = 'l.level = :level';
            $params['level'] = self::LEVEL_ERROR;
        } else if (in_array($level, self::levels(), true)) {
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

        $count = (int) $DB->count_records_sql(
            "SELECT COUNT(1) FROM {assignfeedback_aicorrection_log} l WHERE {$wheresql}",
            $params
        );
        $logs = $DB->get_records_sql(
            "SELECT l.*
               FROM {assignfeedback_aicorrection_log} l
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

        $statuscounts = $DB->get_records_sql(
            "SELECT status, COUNT(1) AS total
               FROM {assignfeedback_aicorrection}
              WHERE assignment {$asgnsql}
           GROUP BY status",
            $asgnparams
        );
        $recentsimulations = (int) $DB->count_records_select(
            'assignfeedback_aicorrection_sim',
            "assignment {$asgnsql} AND timecreated >= :simsince",
            $asgnparams + ['simsince' => time() - DAYSECS]
        );
        $cards = self::build_status_cards($statuscounts, $recentsimulations);

        $eventrecords = $DB->get_records_sql(
            "SELECT eventtype, COUNT(1) AS total
               FROM {assignfeedback_aicorrection_log}
              WHERE assignment {$asgnsql}
           GROUP BY eventtype
           ORDER BY eventtype",
            $asgnparams
        );
        $loggeduserids = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {assignfeedback_aicorrection_log}
              WHERE assignment {$asgnsql}
                AND userid IS NOT NULL",
            $asgnparams
        );
        $studentrecords = empty($loggeduserids)
            ? []
            : $DB->get_records_list('user', 'id', $loggeduserids);
        $studentnames = [];
        foreach ($studentrecords as $student) {
            $studentnames[(int) $student->id] = fullname($student);
        }
        \core_collator::asort($studentnames);

        $rows = [];
        foreach ($logs as $log) {
            $aid = (int) $log->assignment;
            $rows[] = [
                'id' => (int) $log->id,
                'assignmentid' => $aid,
                'assignmentlabel' => $assignmentlabels[$aid] ?? '',
                'time' => userdate($log->timecreated),
                'timecreated' => (int) $log->timecreated,
                'level' => (string) $log->level,
                'levellabel' => get_string('loglevel_' . $log->level, helper::COMPONENT),
                'student' => isset($users[$log->userid]) ? fullname($users[$log->userid]) : '—',
                'attempt' => $log->attemptnumber === null ? '—' : (string) ((int) $log->attemptnumber + 1),
                'eventtype' => (string) $log->eventtype,
                'operation' => self::event_label((string) $log->eventtype),
                'jobid' => (string) ($log->jobid ?? ''),
                'message' => (string) $log->message,
            ];
        }

        return [
            'count' => $count,
            'logs' => $logs,
            'users' => $users,
            'cards' => $cards,
            'heartbeat' => $heartbeat,
            'eventrecords' => $eventrecords,
            'studentnames' => $studentnames,
            'rows' => $rows,
        ];
    }

    /**
     * Build summary metric cards from status counts.
     *
     * @param array $statuscounts
     * @param int $recentsimulations
     * @return array
     */
    private static function build_status_cards(array $statuscounts, int $recentsimulations): array {
        $countstatus = static fn(string $status): int => isset($statuscounts[$status])
            ? (int) $statuscounts[$status]->total
            : 0;
        return [
            ['key' => 'queued', 'label' => get_string('status_queued', helper::COMPONENT), 'value' => $countstatus('queued')],
            ['key' => 'awaitingcorrection', 'label' => get_string('status_awaitingcorrection', helper::COMPONENT), 'value' => $countstatus('awaitingcorrection')],
            ['key' => 'completed', 'label' => get_string('status_awaitingreview', helper::COMPONENT), 'value' => $countstatus('completed')],
            ['key' => 'published', 'label' => get_string('status_published', helper::COMPONENT), 'value' => $countstatus('published')],
            ['key' => 'failed', 'label' => get_string('status_failed', helper::COMPONENT), 'value' => $countstatus('failed')],
            ['key' => 'simulations', 'label' => get_string('recentsimulations', helper::COMPONENT), 'value' => $recentsimulations],
        ];
    }
}
