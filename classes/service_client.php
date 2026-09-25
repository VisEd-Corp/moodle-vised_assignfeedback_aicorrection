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
 * HTTP client for the ai-correction service.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Talks to the correction service.
 *
 * Contract reference: docs/INTEGRACAO_LMS.md in the ai-correction repository.
 *
 * ## Why these calls bypass Moodle's curl security helper
 *
 * `curlsecurityblockedhosts` blocks the private ranges by default and
 * `curlsecurityallowedport` permits only 80 and 443, so any deployment where
 * the service sits on an internal address or a non-standard port — Docker,
 * a private subnet, a sidecar — is refused with "The URL is blocked."
 *
 * That protection exists to stop *user-supplied* URLs from reaching internal
 * services. This URL is a site administrator setting, which is a different
 * trust category. Widening the global settings instead would weaken SSRF
 * protection for every other curl caller on the site, including the ones that
 * do handle user input, so the exception is kept scoped to this client.
 */
class service_client {

    /** Thrown-through message prefix, so failures are identifiable in task logs. */
    private const LOG_PREFIX = 'assignfeedback_aicorrection';

    /**
     * Obtain a bearer token.
     *
     * The service issues short-lived tokens with no refresh, so one is fetched
     * per job rather than cached.
     *
     * @return string
     * @throws \moodle_exception when authentication fails
     */
    public function get_token(): string {
        global $CFG;

        // Moodle's curl wrapper lives in filelib.php, which is not autoloaded.
        // A web request often has it already; a CLI task does not.
        require_once($CFG->libdir . '/filelib.php');

        $config = get_config(helper::COMPONENT);

        $curl = new \curl(['ignoresecurity' => true]);
        $response = $curl->post(
            helper::service_url() . '/auth/token',
            [
                'username' => $config->serviceusername,
                'password' => $config->servicepassword,
            ],
            [
                'CURLOPT_TIMEOUT' => 30,
                'CURLOPT_FOLLOWLOCATION' => 0,
            ]
        );

        $info = $curl->get_info();
        $status = (int) ($info['http_code'] ?? 0);

        if ($status !== 200) {
            throw new \moodle_exception(
                'error_servicefailed',
                helper::COMPONENT,
                '',
                "auth/token returned HTTP {$status}"
            );
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded) || empty($decoded['access_token'])) {
            throw new \moodle_exception(
                'error_servicefailed',
                helper::COMPONENT,
                '',
                'auth/token response did not contain access_token'
            );
        }

        return (string) $decoded['access_token'];
    }

    /**
     * Submit a correction job.
     *
     * @param array $payload the request body, per the service contract
     * @return array decoded response
     * @throws \moodle_exception on any non-success response
     */
    public function submit_correction(array $payload): array {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        $token = $this->get_token();

        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader([
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ]);

        $response = $curl->post(
            helper::service_url() . '/api/v1/correction',
            json_encode($payload),
            [
                'CURLOPT_TIMEOUT' => 60,
                'CURLOPT_FOLLOWLOCATION' => 0,
            ]
        );

        $info = $curl->get_info();
        $status = (int) ($info['http_code'] ?? 0);
        $decoded = json_decode($response, true);

        // 202 is a fresh job. The service also answers 202 with
        // status "duplicate" when this Attempt was already submitted, which is
        // a success: it means no second correction was queued, and the job_id
        // returned is the one to track.
        if ($status === 202 && is_array($decoded)) {
            return $decoded;
        }

        // 422 means the request itself is wrong — wrong assignment kind, a
        // non-PDF URL, conflicting identifiers. Retrying an identical request
        // would fail identically, so it is reported as permanent.
        if ($status === 422) {
            throw new \moodle_exception(
                'error_servicefailed',
                helper::COMPONENT,
                '',
                'validation rejected: ' . self::summarise_error($decoded, $response)
            );
        }

        throw new \moodle_exception(
            'error_servicefailed',
            helper::COMPONENT,
            '',
            "POST /api/v1/correction returned HTTP {$status}: "
                . self::summarise_error($decoded, $response)
        );
    }

    /**
     * Submit a teacher-only correction simulation.
     *
     * @param array $payload request body defined by SimulationRequest
     * @return array decoded job response
     * @throws \moodle_exception on any non-success response
     */
    public function submit_simulation(array $payload): array {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        $token = $this->get_token();
        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader([
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ]);

        $response = $curl->post(
            helper::service_url() . '/api/v1/correction/simulate',
            json_encode($payload),
            [
                'CURLOPT_TIMEOUT' => 60,
                'CURLOPT_FOLLOWLOCATION' => 0,
            ]
        );

        $info = $curl->get_info();
        $status = (int) ($info['http_code'] ?? 0);
        $decoded = json_decode($response, true);

        if ($status === 202 && is_array($decoded) && !empty($decoded['job_id'])) {
            return $decoded;
        }

        if ($status === 422) {
            throw new \moodle_exception(
                'error_servicefailed',
                helper::COMPONENT,
                '',
                'simulation validation rejected: ' . self::summarise_error($decoded, $response)
            );
        }

        throw new \moodle_exception(
            'error_servicefailed',
            helper::COMPONENT,
            '',
            "POST /api/v1/correction/simulate returned HTTP {$status}: "
                . self::summarise_error($decoded, $response)
        );
    }

    /**
     * Whether the service has finished with a job.
     *
     * `GET /api/v1/correction/{job_id}` answers with the Celery state, not the
     * webhook vocabulary: `PENDING`, `STARTED`, `RETRY`, `SUCCESS`, `FAILURE`.
     * Only `ready` is read here, because that is the single thing the caller
     * needs to decide whether asking for a redelivery is worth anything.
     *
     * The `result` field of that response is deliberately ignored. It carries
     * the service's *internal* task dict, where the grade still lives inside
     * `analysis_data` and no `schema_version` is set. Reading it would mean
     * reimplementing the promotion the service does in
     * `build_lms_webhook_payload`, and binding this plugin to an internal shape
     * that the v2 contract exists to hide.
     *
     * @param string $jobid
     * @return bool true when the job has finished, either way
     * @throws \moodle_exception when the service cannot be asked
     */
    public function job_is_ready(string $jobid): bool {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        $token = $this->get_token();

        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader(['Authorization: Bearer ' . $token]);

        $response = $curl->get(
            helper::service_url() . '/api/v1/correction/' . rawurlencode($jobid),
            [],
            [
                'CURLOPT_TIMEOUT' => 30,
                'CURLOPT_FOLLOWLOCATION' => 0,
            ]
        );

        $info = $curl->get_info();
        $status = (int) ($info['http_code'] ?? 0);

        if ($status !== 200) {
            throw new \moodle_exception(
                'error_servicefailed',
                helper::COMPONENT,
                '',
                "GET /api/v1/correction/{$jobid} returned HTTP {$status}"
            );
        }

        $decoded = json_decode($response, true);

        if (!is_array($decoded)) {
            throw new \moodle_exception(
                'error_servicefailed',
                helper::COMPONENT,
                '',
                "GET /api/v1/correction/{$jobid} did not return an object"
            );
        }

        return !empty($decoded['ready']);
    }

    /**
     * Ask the service to deliver a finished job's webhook again.
     *
     * This is what recovers a lost callback, and it is deliberately the whole
     * mechanism: the service reformats through `build_lms_webhook_payload` and
     * re-signs with a current timestamp, so the delivery arrives at
     * `webhook.php` indistinguishable from the first one and takes the same
     * verified path. Nothing about the payload is reconstructed here.
     *
     * `force=true` is required because the service only allows a plain retry
     * when it recorded the webhook as failed. A delivery lost in transit — a
     * timeout, a WAF, a restart — can leave it recorded as sent.
     *
     * @param string $jobid
     * @return void
     * @throws \moodle_exception when the service refuses
     */
    public function request_webhook_redelivery(string $jobid): void {
        global $CFG;

        require_once($CFG->libdir . '/filelib.php');

        $token = $this->get_token();

        $curl = new \curl(['ignoresecurity' => true]);
        $curl->setHeader(['Authorization: Bearer ' . $token]);

        $curl->post(
            helper::service_url() . '/api/v1/correction/' . rawurlencode($jobid)
                . '/retry-webhook?force=true',
            '',
            [
                'CURLOPT_TIMEOUT' => 30,
                'CURLOPT_FOLLOWLOCATION' => 0,
            ]
        );

        $info = $curl->get_info();
        $status = (int) ($info['http_code'] ?? 0);

        if ($status < 200 || $status >= 300) {
            throw new \moodle_exception(
                'error_servicefailed',
                helper::COMPONENT,
                '',
                "POST retry-webhook for {$jobid} returned HTTP {$status}"
            );
        }
    }

    public static function is_permanent_failure(string $message): bool {
        return str_contains($message, 'validation rejected')
            || str_contains($message, 'HTTP 401')
            || str_contains($message, 'HTTP 403');
    }

    /**
     * Condense a service error into one log-friendly line.
     *
     * @param mixed $decoded
     * @param string $raw
     * @return string
     */
    private static function summarise_error($decoded, string $raw): string {
        if (is_array($decoded) && isset($decoded['detail'])) {
            return is_string($decoded['detail'])
                ? $decoded['detail']
                : json_encode($decoded['detail']);
        }

        return \core_text::substr(trim((string) $raw), 0, 500);
    }
}
