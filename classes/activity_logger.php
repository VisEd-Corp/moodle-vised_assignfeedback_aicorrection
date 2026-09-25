<?php
// This file is part of Moodle - http://moodle.org/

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

    public const LEVEL_INFO = 'info';
    public const LEVEL_WARNING = 'warning';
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
     * @param array<string, mixed> $context identifiers and optional details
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

            $DB->insert_record('assignfeedback_ailog', (object) [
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

    /** @return string[] */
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

    /** @param mixed $value @return int|null */
    private static function nullable_id($value): ?int {
        $id = (int) $value;
        return $id > 0 ? $id : null;
    }

    /** @param string $value @param int $length @return string */
    private static function truncate(string $value, int $length): string {
        return \core_text::substr($value, 0, $length);
    }

    /** Remove bearer credentials and query strings from free-form errors. */
    private static function sanitise_message(string $message): string {
        $message = preg_replace('/Bearer\s+[A-Za-z0-9._~+\/-]+/i', 'Bearer [redacted]', $message);
        $message = preg_replace_callback(
            '/https?:\/\/[^\s<>]+/i',
            static function(array $match): string {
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
}
