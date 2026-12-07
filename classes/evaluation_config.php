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
 * Assignment-level evaluation configuration.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

defined('MOODLE_INTERNAL') || die();

/**
 * Builds and validates the pedagogical configuration sent to ai-correction.
 *
 * The service remains the authority at its own boundary. Validating here gives
 * teachers useful feedback while they are configuring the assignment instead
 * of a delayed 422 after a student submits work.
 */
final class evaluation_config {
    /** Standard institutional paper prompt. */
    public const MODE_STANDARD = 'standard';

    /** Teacher-defined objective and rubric. */
    public const MODE_CUSTOM = 'custom';

    /** Maximum number of custom rubric criteria. */
    public const MAX_CRITERIA = 20;

    /** Maximum length of project_type field. */
    public const MAX_PROJECT_TYPE = 100;

    /** Maximum length of evaluation_objective field. */
    public const MAX_OBJECTIVE = 5000;

    /** Maximum length of correction_instructions field. */
    public const MAX_INSTRUCTIONS = 20000;

    /** Maximum length of one criterion id. */
    public const MAX_CRITERION_ID = 50;

    /** Maximum length of one criterion name. */
    public const MAX_CRITERION_NAME = 150;

    /** Maximum length of one criterion description. */
    public const MAX_CRITERION_DESCRIPTION = 2000;

    /** Required sum of custom rubric criterion weights in basis points (100%). */
    public const TOTAL_WEIGHT_BPS = 10000;

    /** Maximum UTF-8 byte size for serialized custom rubric JSON. */
    public const MAX_RUBRIC_BYTES = 51200;

    /** Output contract currently emitted by ai-correction. */
    public const OUTPUT_SCHEMA_VERSION = '1';

    /**
     * Canonical standard sections in prompt order.
     *
     * @return array<string, float>
     */
    public static function default_item_points(): array {
        return [
            'Title' => 0,
            'Abstract' => 0,
            'Introduction' => 15,
            'Development and Analysis' => 60,
            'Conclusion' => 20,
            'References' => 5,
        ];
    }

    /**
     * Form-safe names for the standard section fields.
     *
     * @return array<string, string>
     */
    public static function standard_section_fields(): array {
        return [
            'title' => 'Title',
            'abstract' => 'Abstract',
            'introduction' => 'Introduction',
            'development' => 'Development and Analysis',
            'conclusion' => 'Conclusion',
            'references' => 'References',
        ];
    }

    /**
     * Default configuration for a new assignment.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array {
        $institution = trim((string) get_config(helper::COMPONENT, 'defaultinstitution'));

        return [
            'prompt_mode' => self::site_default_mode(),
            'additional_instructions' => null,
            'institution' => $institution !== '' ? $institution : 'vised',
            'item_points' => self::default_item_points(),
            'project_type' => null,
            'evaluation_objective' => null,
            'correction_instructions' => null,
            'rubric' => [],
            'output_schema_version' => self::OUTPUT_SCHEMA_VERSION,
        ];
    }

    /**
     * Effective prompt mode configured as the site default.
     *
     * @return string
     */
    public static function site_default_mode(): string {
        $mode = (string) get_config(helper::COMPONENT, 'defaultpromptmode');
        return $mode === self::MODE_CUSTOM ? self::MODE_CUSTOM : self::MODE_STANDARD;
    }

    /**
     * Read an assignment's configuration from assign_plugin_config.
     *
     * @param int $assignmentid
     * @return array<string, mixed>
     */
    public static function for_assignment(int $assignmentid): array {
        global $DB;

        $config = self::defaults();
        $records = $DB->get_records('assign_plugin_config', [
            'assignment' => $assignmentid,
            'subtype' => 'assignfeedback',
            'plugin' => 'aicorrection',
        ]);

        $values = [];
        foreach ($records as $record) {
            $values[$record->name] = $record->value;
        }

        if (isset($values['promptmode'])) {
            $config['prompt_mode'] = self::normalise_mode($values['promptmode']);
        }

        foreach (
            [
            'additionalinstructions' => 'additional_instructions',
            'institution' => 'institution',
            'projecttype' => 'project_type',
            'evaluationobjective' => 'evaluation_objective',
            'correctioninstructions' => 'correction_instructions',
            ] as $stored => $key
        ) {
            if (array_key_exists($stored, $values)) {
                $config[$key] = self::normalise_nullable_string($values[$stored]);
            }
        }

        if (!empty($values['itempoints'])) {
            $decoded = json_decode($values['itempoints'], true);
            if (is_array($decoded)) {
                $config['item_points'] = self::normalise_item_points($decoded);
            }
        }

        if (!empty($values['rubricjson'])) {
            $config['rubric'] = self::decode_rubric($values['rubricjson']);
        }

        return self::normalise($config);
    }

    /**
     * Turn assignment form data into a configuration array.
     *
     * @param \stdClass $data
     * @return array<string, mixed>
     */
    public static function from_form(\stdClass $data): array {
        $points = [];
        foreach (self::standard_section_fields() as $field => $canonical) {
            $property = 'assignfeedback_aicorrection_points_' . $field;
            $points[$canonical] = property_exists($data, $property)
                ? $data->{$property}
                : self::default_item_points()[$canonical];
        }

        return self::normalise([
            'prompt_mode' => $data->assignfeedback_aicorrection_promptmode ?? self::MODE_STANDARD,
            'additional_instructions' => $data->assignfeedback_aicorrection_additionalinstructions ?? null,
            'institution' => $data->assignfeedback_aicorrection_institution ?? 'vised',
            'item_points' => $points,
            'project_type' => $data->assignfeedback_aicorrection_projecttype ?? null,
            'evaluation_objective' => $data->assignfeedback_aicorrection_evaluationobjective ?? null,
            'correction_instructions' => $data->assignfeedback_aicorrection_correctioninstructions ?? null,
            'rubric' => self::decode_rubric($data->assignfeedback_aicorrection_rubricjson ?? '[]'),
            'output_schema_version' => self::OUTPUT_SCHEMA_VERSION,
        ]);
    }

    /**
     * Normalize a configuration without mixing fields from the two modes.
     *
     * @param array $config
     * @return array
     */
    public static function normalise(array $config): array {
        $mode = self::normalise_mode($config['prompt_mode'] ?? null);
        $normalised = [
            'prompt_mode' => $mode,
            'project_type' => self::normalise_nullable_string($config['project_type'] ?? null),
            'evaluation_objective' => self::normalise_nullable_string($config['evaluation_objective'] ?? null),
            'output_schema_version' => self::OUTPUT_SCHEMA_VERSION,
        ];

        if ($mode === self::MODE_CUSTOM) {
            $normalised['correction_instructions'] = self::normalise_nullable_string(
                $config['correction_instructions'] ?? null
            );
            $normalised['rubric'] = self::normalise_rubric($config['rubric'] ?? []);
        } else {
            $normalised['additional_instructions'] = self::normalise_nullable_string(
                $config['additional_instructions'] ?? null
            );
            $institution = self::normalise_nullable_string($config['institution'] ?? null);
            $normalised['institution'] = $institution ?? 'vised';
            $normalised['item_points'] = self::normalise_item_points($config['item_points'] ?? []);
        }

        return $normalised;
    }

    /**
     * Payload shape consumed by ai-correction.
     *
     * @param array $config
     * @return array
     */
    public static function to_payload(array $config): array {
        $payload = self::normalise($config);

        // Null text values carry no meaning and keeping them out makes payloads
        // easier to inspect while preserving the service's legacy defaults.
        foreach ($payload as $key => $value) {
            if ($value === null) {
                unset($payload[$key]);
            }
        }

        return $payload;
    }

    /**
     * Validate the service contract and return translated, user-facing errors.
     *
     * @param array $config
     * @return array
     */
    public static function validate(array $config): array {
        $config = self::normalise($config);
        $errors = [];

        if ($config['prompt_mode'] === self::MODE_STANDARD) {
            if (self::length($config['additional_instructions'] ?? '') > self::MAX_INSTRUCTIONS) {
                $errors[] = get_string('error_additionalinstructionslong', helper::COMPONENT);
            }
            if (($config['institution'] ?? '') === '') {
                $errors[] = get_string('error_institutionrequired', helper::COMPONENT);
            }

            $total = array_sum($config['item_points'] ?? []);
            if (abs($total - 100.0) > 0.00001) {
                $errors[] = get_string('error_standardpointstotal', helper::COMPONENT, $total);
            }
            return $errors;
        }

        if (($config['project_type'] ?? '') === '') {
            $errors[] = get_string('error_projecttyperequired', helper::COMPONENT);
        } else if (self::length($config['project_type']) > self::MAX_PROJECT_TYPE) {
            $errors[] = get_string('error_projecttypelong', helper::COMPONENT);
        }

        if (($config['evaluation_objective'] ?? '') === '') {
            $errors[] = get_string('error_objectiverequired', helper::COMPONENT);
        } else if (self::length($config['evaluation_objective']) > self::MAX_OBJECTIVE) {
            $errors[] = get_string('error_objectivelong', helper::COMPONENT);
        }

        if (self::length($config['correction_instructions'] ?? '') > self::MAX_INSTRUCTIONS) {
            $errors[] = get_string('error_correctioninstructionslong', helper::COMPONENT);
        }

        $rubric = $config['rubric'] ?? [];
        if (empty($rubric)) {
            $errors[] = get_string('error_rubricrequired', helper::COMPONENT);
            return $errors;
        }
        if (count($rubric) > self::MAX_CRITERIA) {
            $errors[] = get_string('error_rubrictoomany', helper::COMPONENT, self::MAX_CRITERIA);
        }

        $seen = [];
        $total = 0;
        foreach ($rubric as $index => $criterion) {
            $number = $index + 1;
            $id = (string) ($criterion['id'] ?? '');
            $name = (string) ($criterion['name'] ?? '');
            $description = (string) ($criterion['description'] ?? '');
            $weight = (int) ($criterion['weight_bps'] ?? 0);

            if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,49}$/', $id)) {
                $errors[] = get_string('error_criterionid', helper::COMPONENT, $number);
            } else if (isset($seen[$id])) {
                $errors[] = get_string('error_criterionduplicate', helper::COMPONENT, $id);
            }
            $seen[$id] = true;

            if ($name === '' || self::length($name) > self::MAX_CRITERION_NAME) {
                $errors[] = get_string('error_criterionname', helper::COMPONENT, $number);
            }
            if ($description === '' || self::length($description) > self::MAX_CRITERION_DESCRIPTION) {
                $errors[] = get_string('error_criteriondescription', helper::COMPONENT, $number);
            }
            if ($weight <= 0 || $weight > self::TOTAL_WEIGHT_BPS) {
                $errors[] = get_string('error_criterionweight', helper::COMPONENT, $number);
            }
            $total += $weight;
        }

        if ($total !== self::TOTAL_WEIGHT_BPS) {
            $errors[] = get_string('error_rubricweighttotal', helper::COMPONENT, $total / 100);
        }

        $encoded = json_encode($rubric, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded !== false && strlen($encoded) > self::MAX_RUBRIC_BYTES) {
            $errors[] = get_string('error_rubrictoolarge', helper::COMPONENT);
        }

        return array_values(array_unique($errors));
    }

    /**
     * Stable hash of the exact assignment snapshot sent for an attempt.
     *
     * @param array $config
     * @return string
     */
    public static function snapshot_hash(array $config): string {
        return hash('sha256', self::encode_sorted(self::to_payload($config)));
    }

    /**
     * Decode and structurally normalize a rubric JSON field.
     *
     * @param mixed $value
     * @return array
     */
    public static function decode_rubric($value): array {
        if (is_array($value)) {
            return self::normalise_rubric($value);
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);
        return is_array($decoded) ? self::normalise_rubric($decoded) : [];
    }

    /**
     * Normalise prompt mode to standard or custom.
     *
     * @param mixed $mode
     * @return string
     */
    private static function normalise_mode($mode): string {
        return $mode === self::MODE_CUSTOM ? self::MODE_CUSTOM : self::MODE_STANDARD;
    }

    /**
     * Normalise a nullable string field with NFC normalisation and trimming.
     *
     * @param mixed $value
     * @return string|null
     */
    private static function normalise_nullable_string($value): ?string {
        if (is_array($value) || is_object($value)) {
            return null;
        }

        $text = str_replace(["\r\n", "\r"], "\n", (string) ($value ?? ''));
        if (class_exists('Normalizer')) {
            $normalised = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if ($normalised !== false) {
                $text = $normalised;
            }
        }
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * Normalise standard section point allocations within 0..100 bounds.
     *
     * @param mixed $points
     * @return array
     */
    private static function normalise_item_points($points): array {
        $defaults = self::default_item_points();
        if (!is_array($points)) {
            return $defaults;
        }

        $result = [];
        foreach ($defaults as $name => $default) {
            $value = array_key_exists($name, $points) ? $points[$name] : $default;
            $number = is_numeric($value) ? (float) $value : (float) $default;
            $result[$name] = max(0.0, min(100.0, $number));
        }
        return $result;
    }

    /**
     * Normalise custom rubric criterion definitions.
     *
     * @param mixed $rubric
     * @return array
     */
    private static function normalise_rubric($rubric): array {
        if (!is_array($rubric)) {
            return [];
        }

        $result = [];
        foreach ($rubric as $criterion) {
            if (!is_array($criterion)) {
                continue;
            }
            $result[] = [
                'id' => self::normalise_nullable_string($criterion['id'] ?? '') ?? '',
                'name' => self::normalise_nullable_string($criterion['name'] ?? '') ?? '',
                'description' => self::normalise_nullable_string($criterion['description'] ?? '') ?? '',
                'weight_bps' => is_numeric($criterion['weight_bps'] ?? null)
                    ? (int) $criterion['weight_bps']
                    : 0,
            ];
        }
        return $result;
    }

    /**
     * Recursively sort object keys while preserving list order.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function sort_keys($value) {
        if (!is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map([self::class, 'sort_keys'], $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $child) {
            $value[$key] = self::sort_keys($child);
        }
        return $value;
    }

    /**
     * Encode an array/value canonically with sorted object keys.
     *
     * @param mixed $value
     * @return string
     */
    private static function encode_sorted($value): string {
        return (string) json_encode(
            self::sort_keys($value),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /**
     * Measure UTF-8 string length safely.
     *
     * @param string $value
     * @return int
     */
    private static function length(string $value): int {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}
