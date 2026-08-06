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
 * Signed, expiring tokens for the temporary submission file URL.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Issues and verifies the token that lets the service download one submission.
 *
 * ## Why not webservice/pluginfile.php
 *
 * The usual way to let an external system fetch a Moodle file is a web service
 * token against `webservice/pluginfile.php`. That path is unusable here: the
 * production site sits behind Cloudflare with a rule blocking `/webservice/*`,
 * which returns 403 for any method and any headers. `/pluginfile.php` itself
 * passes, but it authenticates by session, which the service does not have.
 *
 * So the plugin serves the file from its own endpoint, under
 * `mod/assign/feedback/aicorrection/`, outside the blocked prefix.
 *
 * ## Shape
 *
 * The token is stateless — `payload.signature`, both base64url — so it needs no
 * table and no cleanup. It grants access to exactly one submission's file and
 * expires, which a Moodle web service token does not: a leaked WS token is
 * valid for everything that user can read, until revoked.
 */
class file_token {

    /** Default lifetime. Long enough for a retried download, short enough to matter. */
    public const DEFAULT_TTL = 900;

    /**
     * Issue a token granting access to one submission's file.
     *
     * @param int $submissionid
     * @param int $ttl seconds until expiry
     * @return string
     */
    public static function issue(int $submissionid, int $ttl = self::DEFAULT_TTL): string {
        $payload = [
            'sid' => $submissionid,
            'exp' => time() + $ttl,
        ];

        $encoded = self::b64url_encode(json_encode($payload));

        return $encoded . '.' . self::b64url_encode(self::sign($encoded));
    }

    /**
     * Verify a token and return the submission id it grants access to.
     *
     * @param string $token
     * @return int|null submission id, or null when the token is invalid or expired
     */
    public static function verify(string $token): ?int {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $signature] = $parts;

        $expected = self::sign($encoded);
        $provided = self::b64url_decode($signature);

        // Constant-time comparison: a timing-variable compare would leak the
        // signature one byte at a time.
        if ($provided === null || !hash_equals($expected, $provided)) {
            return null;
        }

        $json = self::b64url_decode($encoded);
        if ($json === null) {
            return null;
        }

        $payload = json_decode($json, true);
        if (!is_array($payload) || empty($payload['sid']) || empty($payload['exp'])) {
            return null;
        }

        if ((int) $payload['exp'] < time()) {
            return null;
        }

        return (int) $payload['sid'];
    }

    /**
     * The absolute URL the service should download from.
     *
     * @param int $submissionid
     * @param int $ttl
     * @return string
     */
    public static function download_url(int $submissionid, int $ttl = self::DEFAULT_TTL): string {
        global $CFG;

        // The service validates that the URL path ends in .pdf, so the filename
        // is part of the path and the token travels in the query string.
        return $CFG->wwwroot
            . '/mod/assign/feedback/aicorrection/file.php'
            . '/submission.pdf?token='
            . rawurlencode(self::issue($submissionid, $ttl));
    }

    /**
     * Raw HMAC over the encoded payload.
     *
     * @param string $encoded
     * @return string
     */
    private static function sign(string $encoded): string {
        return hash_hmac('sha256', $encoded, helper::file_token_secret(), true);
    }

    /**
     * URL-safe base64 without padding.
     *
     * @param string $data
     * @return string
     */
    private static function b64url_encode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Decode URL-safe base64, rejecting anything malformed.
     *
     * @param string $data
     * @return string|null
     */
    private static function b64url_decode(string $data): ?string {
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
