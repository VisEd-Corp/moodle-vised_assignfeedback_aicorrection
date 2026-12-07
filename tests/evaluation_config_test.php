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
 * Tests for assignment-level prompt configuration.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection;

/**
 * Tests evaluation configuration normalisation and validation.
 *
 * @covers \assignfeedback_aicorrection\evaluation_config
 */
final class evaluation_config_test extends \advanced_testcase {
    /**
     * The legacy/default path remains standard and fully explicit.
     *
     * @return void
     */
    public function test_standard_defaults_match_service_contract(): void {
        $this->resetAfterTest();
        set_config('defaultpromptmode', 'standard', helper::COMPONENT);
        set_config('defaultinstitution', 'VisEd University', helper::COMPONENT);

        $payload = evaluation_config::to_payload(evaluation_config::defaults());

        $this->assertSame('standard', $payload['prompt_mode']);
        $this->assertSame('VisEd University', $payload['institution']);
        $this->assertSame(100.0, array_sum($payload['item_points']));
        $this->assertArrayNotHasKey('rubric', $payload);
    }

    /**
     * A valid custom rubric survives normalization without losing order.
     *
     * @return void
     */
    public function test_custom_configuration_matches_service_contract(): void {
        $config = evaluation_config::normalise([
            'prompt_mode' => 'custom',
            'project_type' => 'lesson_plan',
            'evaluation_objective' => 'Avaliar a viabilidade do plano.',
            'correction_instructions' => 'Forneça feedback acionável.',
            'additional_instructions' => 'Must not leak from standard mode.',
            'rubric' => [
                [
                    'id' => 'objectives',
                    'name' => 'Objetivos',
                    'description' => 'Clareza e adequação dos objetivos.',
                    'weight_bps' => '6000',
                ],
                [
                    'id' => 'assessment',
                    'name' => 'Avaliação',
                    'description' => 'Coerência da estratégia de avaliação.',
                    'weight_bps' => 4000,
                ],
            ],
        ]);

        $this->assertSame([], evaluation_config::validate($config));
        $this->assertSame(['objectives', 'assessment'], array_column($config['rubric'], 'id'));
        $this->assertArrayNotHasKey('additional_instructions', $config);
        $this->assertSame(10000, array_sum(array_column($config['rubric'], 'weight_bps')));
    }

    /**
     * Invalid rubrics are stopped before a student's asynchronous task runs.
     *
     * @return void
     */
    public function test_custom_configuration_requires_complete_weighted_rubric(): void {
        $config = [
            'prompt_mode' => 'custom',
            'project_type' => '',
            'evaluation_objective' => '',
            'rubric' => [[
                'id' => 'Repeated ID',
                'name' => '',
                'description' => '',
                'weight_bps' => 2500,
            ]],
        ];

        $errors = evaluation_config::validate($config);

        $this->assertNotEmpty($errors);
        $this->assertGreaterThanOrEqual(5, count($errors));
    }

    /**
     * Standard points are a grading distribution, not arbitrary decoration.
     *
     * @return void
     */
    public function test_standard_points_must_total_one_hundred(): void {
        $config = evaluation_config::defaults();
        $config['item_points']['Conclusion'] = 19;

        $this->assertNotEmpty(evaluation_config::validate($config));
    }

    /**
     * Snapshot hashes are independent of associative key insertion order.
     *
     * @return void
     */
    public function test_snapshot_hash_is_stable_across_key_order(): void {
        $first = [
            'prompt_mode' => 'standard',
            'institution' => 'AGTU',
            'additional_instructions' => 'Observe a argumentação.',
            'item_points' => evaluation_config::default_item_points(),
        ];
        $second = [
            'item_points' => array_reverse(evaluation_config::default_item_points(), true),
            'additional_instructions' => 'Observe a argumentação.',
            'institution' => 'AGTU',
            'prompt_mode' => 'standard',
        ];

        $this->assertSame(
            evaluation_config::snapshot_hash($first),
            evaluation_config::snapshot_hash($second)
        );
    }

    /**
     * Per-assignment values override site defaults and decode the rubric.
     *
     * @return void
     */
    public function test_reads_assignment_configuration_from_native_plugin_config(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);

        $base = [
            'assignment' => $assign->id,
            'subtype' => 'assignfeedback',
            'plugin' => 'aicorrection',
        ];
        foreach (
            [
            'promptmode' => 'custom',
            'projecttype' => 'case_study',
            'evaluationobjective' => 'Avaliar o estudo de caso.',
            'rubricjson' => json_encode([[
                'id' => 'analysis',
                'name' => 'Análise',
                'description' => 'Profundidade da análise.',
                'weight_bps' => 10000,
            ]]),
            ] as $name => $value
        ) {
            $DB->insert_record('assign_plugin_config', (object) ($base + [
                'name' => $name,
                'value' => $value,
            ]));
        }

        $config = evaluation_config::for_assignment((int) $assign->id);

        $this->assertSame('custom', $config['prompt_mode']);
        $this->assertSame('case_study', $config['project_type']);
        $this->assertSame('analysis', $config['rubric'][0]['id']);
    }
}
