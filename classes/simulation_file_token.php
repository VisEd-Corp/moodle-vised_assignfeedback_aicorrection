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
 * Signed file token used by correction simulations.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Grants short-lived access to exactly one simulation PDF.
 */
final class simulation_file_token {
    /** Token lifetime allows the remote queue to start after a short delay. */
    private const TTL = 1800;

    /**
     * Issue a token.
     *
     * @param int $simulationid
     * @return string
     */
    public static function issue(int $simulationid): string {
        $payload = self::encode(json_encode([
            'simulationid' => $simulationid,
            'exp' => time() + self::TTL,
        ]));

        return $payload . '.' . self::encode(
            hash_hmac('sha256', 'simulation.' . $payload, helper::file_token_secret(), true)
        );
    }

    /**
     * Verify a token.
     *
     * @param string $token
     * @return int|null
     */
    public static function verify(string $token): ?int {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$payload, $signature] = $parts;
        $provided = self::decode($signature);
        $expected = hash_hmac(
            'sha256',
            'simulation.' . $payload,
            helper::file_token_secret(),
            true
        );
        if ($provided === null || !hash_equals($expected, $provided)) {
            return null;
        }

        $decoded = self::decode($payload);
        $data = $decoded === null ? null : json_decode($decoded, true);
        if (
            !is_array($data)
                || empty($data['simulationid'])
                || empty($data['exp'])
                || (int) $data['exp'] < time()
        ) {
            return null;
        }

        return (int) $data['simulationid'];
    }

    /**
     * Public PDF URL sent to the correction service.
     *
     * @param int $simulationid
     * @return string
     */
    public static function download_url(int $simulationid): string {
        global $CFG;

        return $CFG->wwwroot
            . '/mod/assign/feedback/aicorrection/simulation_file.php/sample.pdf?token='
            . rawurlencode(self::issue($simulationid));
    }

    /**
     * Encode binary/raw payload into URL-safe base64.
     *
     * @param string $value
     * @return string
     */
    private static function encode(string $value): string {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Decode URL-safe base64 payload.
     *
     * @param string $value
     * @return string|null
     */
    private static function decode(string $value): ?string {
        $padding = strlen($value) % 4;
        if ($padding !== 0) {
            $value .= str_repeat('=', 4 - $padding);
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
