<?php

namespace Tests\Unit;

use App\Models\Bridge;
use App\Services\Shms\StructuralEvaluationService;
use Tests\TestCase;

class StructuralEvaluationServiceTest extends TestCase
{
    private StructuralEvaluationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new StructuralEvaluationService();
    }

    public function test_it_converts_metric_to_imperial_and_auto_normalizes_kn_m3(): void
    {
        $bridgeWithKnM3 = new Bridge([
            'box_beam_length'              => 40.0,
            'compressive_strength_28_days' => 35.0,
            'unit_weight_of_concrete'      => 24.0, // kN/m³ (< 100)
        ]);

        $bridgeWithKgM3 = new Bridge([
            'box_beam_length'              => 40.0,
            'compressive_strength_28_days' => 35.0,
            'unit_weight_of_concrete'      => 2447.32, // kg/m³
        ]);

        $impKn = $this->service->convertMetricToImperial($bridgeWithKnM3);
        $impKg = $this->service->convertMetricToImperial($bridgeWithKgM3);

        $this->assertEqualsWithDelta(1574.803, $impKn['length_in'], 0.1);
        $this->assertEqualsWithDelta(5076.32, $impKn['compressive_strength_psi'], 0.5);
        $this->assertEqualsWithDelta($impKg['unit_weight_pcf'], $impKn['unit_weight_pcf'], 0.1);
    }

    public function test_it_computes_f_new_and_maps_nbi_condition_rating_0_to_9(): void
    {
        $bridge = new Bridge([
            'name'                              => 'Test Box Beam Bridge',
            'support_type'                      => 'Box Girder',
            'box_beam_length'                   => 40.0,
            'box_beam_inside_width'             => 1.2,
            'box_beam_outside_width'            => 1.5,
            'box_beam_inside_height'            => 0.9,
            'box_beam_outside_height'           => 1.1,
            'number_of_box_beams'               => 6,
            'number_of_diaphragms_per_box_beam' => 4,
            'thickness_at_diaphragms'           => 0.2,
            'thickness_of_box_beam_end'         => 0.25,
            'thickness_of_wearing_surface'      => 0.08,
            'compressive_strength_28_days'      => 35.0,
            'unit_weight_of_concrete'           => 2400.0,
        ]);

        $calc = $this->service->calculateTheoreticalFrequency($bridge);

        $this->assertGreaterThan(0.8, $calc['f_new_hz']);
        $this->assertLessThan(10.0, $calc['f_new_hz']);

        $this->assertSame(9, $this->service->mapRatioToNbiRating(0.99)[0]);
        $this->assertSame(8, $this->service->mapRatioToNbiRating(0.95)[0]);
        $this->assertSame(7, $this->service->mapRatioToNbiRating(0.90)[0]);
        $this->assertSame(5, $this->service->mapRatioToNbiRating(0.75)[0]);
        $this->assertSame(3, $this->service->mapRatioToNbiRating(0.55)[0]);
        $this->assertSame(0, $this->service->mapRatioToNbiRating(0.10)[0]);
    }
}
