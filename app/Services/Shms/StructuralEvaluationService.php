<?php

namespace App\Services\Shms;

use App\Models\Bridge;
use App\Models\BridgeEvaluation;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Structural Evaluation Service (ODOT / NBI Condition Rating 0-9).
 *
 * Converts bridge dimensions & material properties from Metric (DB) to Imperial
 * (in, psi, lb/ft³), computes the theoretical new-condition fundamental frequency f_new
 * using Euler-Bernoulli box-beam stiffness & mass, and derives NBI Condition Rating (0-9)
 * from the frequency ratio f_measured / f_new.
 */
class StructuralEvaluationService
{
    public const METERS_TO_INCHES   = 39.37007874;
    public const MPA_TO_PSI         = 145.0377377;
    public const KN_M3_TO_KG_M3     = 101.9716213;
    public const KG_M3_TO_PCF       = 0.0624279606;
    public const GRAVITY_IN_S2      = 386.08858;
    public const WEARING_SURF_PCF   = 140.0;

    /**
     * Convert bridge Metric properties to Imperial engineering units.
     *
     * Auto-normalizes unit_weight_of_concrete < 100 as kN/m³ → kg/m³
     * for backward compatibility with existing seeder values (23.5–25.5 kN/m³).
     */
    public function convertMetricToImperial(Bridge $bridge): array
    {
        $lengthIn     = (float) ($bridge->box_beam_length ?? 0) * self::METERS_TO_INCHES;
        $inWidthIn    = (float) ($bridge->box_beam_inside_width ?? 0) * self::METERS_TO_INCHES;
        $outWidthIn   = (float) ($bridge->box_beam_outside_width ?? 0) * self::METERS_TO_INCHES;
        $inHeightIn   = (float) ($bridge->box_beam_inside_height ?? 0) * self::METERS_TO_INCHES;
        $outHeightIn  = (float) ($bridge->box_beam_outside_height ?? 0) * self::METERS_TO_INCHES;
        $diaphThickIn = (float) ($bridge->thickness_at_diaphragms ?? 0) * self::METERS_TO_INCHES;
        $endThickIn   = (float) ($bridge->thickness_of_box_beam_end ?? 0) * self::METERS_TO_INCHES;
        $wearThickIn  = (float) ($bridge->thickness_of_wearing_surface ?? 0) * self::METERS_TO_INCHES;

        $fcPsi = (float) ($bridge->compressive_strength_28_days ?? 35.0) * self::MPA_TO_PSI;

        $rawUnitWeight = (float) ($bridge->unit_weight_of_concrete ?? 2400.0);
        $unitWeightKgM3 = $rawUnitWeight < 100.0
            ? $rawUnitWeight * self::KN_M3_TO_KG_M3
            : $rawUnitWeight;
        $unitWeightPcf = $unitWeightKgM3 * self::KG_M3_TO_PCF;

        return [
            'length_in'                      => $lengthIn,
            'inside_width_in'                => $inWidthIn,
            'outside_width_in'               => $outWidthIn,
            'inside_height_in'               => $inHeightIn,
            'outside_height_in'              => $outHeightIn,
            'number_of_box_beams'            => max(1, (int) ($bridge->number_of_box_beams ?? 1)),
            'diaphragms_per_box_beam'        => max(0, (int) ($bridge->number_of_diaphragms_per_box_beam ?? 0)),
            'thickness_at_diaphragms_in'     => $diaphThickIn,
            'thickness_of_box_beam_end_in'   => $endThickIn,
            'thickness_of_wearing_surface_in'=> $wearThickIn,
            'compressive_strength_psi'       => $fcPsi,
            'unit_weight_pcf'                => $unitWeightPcf,
            'unit_weight_kg_m3_normalized'   => $unitWeightKgM3,
        ];
    }

    /**
     * Calculate theoretical baseline natural frequency f_new (Hz) for Box-Beam bridge.
     *
     * Uses ACI 318 modulus E_c = 33 * w_c^1.5 * sqrt(f'_c) and Euler-Bernoulli
     * beam natural frequency f_new = (lambda_1^2 / (2 * pi * L^2)) * sqrt((E_c * I) / mu).
     *
     * @return array{
     *   f_new_hz: float,
     *   ec_psi: float,
     *   moment_of_inertia_in4: float,
     *   mass_per_inch: float,
     *   imperial: array<string, float|int>
     * }
     */
    public function calculateTheoreticalFrequency(Bridge $bridge): array
    {
        $imp = $this->convertMetricToImperial($bridge);

        $L      = $imp['length_in'];
        $bo     = $imp['outside_width_in'];
        $ho     = $imp['outside_height_in'];
        $bi     = $imp['inside_width_in'];
        $hi     = $imp['inside_height_in'];
        $nBeams = $imp['number_of_box_beams'];

        if ($L <= 0 || $bo <= 0 || $ho <= 0) {
            throw new InvalidArgumentException("Bridge #{$bridge->id} is missing valid box-beam dimensions for theoretical frequency calculation.");
        }

        // Cross-section area & moment of inertia per box beam (in², in⁴)
        $aBeam = max(($bo * $ho) - ($bi * $hi), 1.0);
        $iBeam = max((($bo * ($ho ** 3)) - ($bi * ($hi ** 3))) / 12.0, 1.0);
        $iTotal = $nBeams * $iBeam;

        // Concrete Modulus of Elasticity (ACI 318 Imperial: psi)
        $wc = max($imp['unit_weight_pcf'], 80.0);
        $fc = max($imp['compressive_strength_psi'], 1000.0);
        $ec = 33.0 * ($wc ** 1.5) * sqrt($fc);

        // Linear weight density (lbf / in)
        $wcPerIn3     = $wc / 1728.0;
        $wearPerIn3   = self::WEARING_SURF_PCF / 1728.0;
        $wBeams       = $nBeams * $aBeam * $wcPerIn3;
        $wWearingSurf = ($nBeams * $bo * $imp['thickness_of_wearing_surface_in']) * $wearPerIn3;

        $voidArea        = $bi * $hi;
        $volDiaphragms   = $nBeams * $imp['diaphragms_per_box_beam'] * $voidArea * $imp['thickness_at_diaphragms_in'];
        $volEndBlocks    = $nBeams * 2.0 * $voidArea * $imp['thickness_of_box_beam_end_in'];
        $wExtraDeadLoad  = (($volDiaphragms + $volEndBlocks) * $wcPerIn3) / $L;

        $wTotal = max($wBeams + $wWearingSurf + $wExtraDeadLoad, 1e-3);
        $mu     = $wTotal / self::GRAVITY_IN_S2; // lbf * s² / in²

        $lambdaSquared = $this->resolveSupportLambdaSquared($bridge->support_type);

        $fNew = ($lambdaSquared / (2.0 * M_PI * ($L ** 2))) * sqrt(($ec * $iTotal) / $mu);

        return [
            'f_new_hz'              => round($fNew, 4),
            'ec_psi'                => round($ec, 2),
            'moment_of_inertia_in4' => round($iTotal, 2),
            'mass_per_inch'         => round($mu, 6),
            'imperial'              => $imp,
        ];
    }

    /**
     * Evaluate bridge structural health continuously against measured FFT frequency,
     * compute NBI Condition Rating (0-9), update bridges table, and record history.
     */
    public function evaluate(
        Bridge $bridge,
        float $measuredFrequencyHz,
        ?float $peakAmplitude = null,
        ?float $rmsAmplitude = null,
        bool $truckActivityDetected = false,
        ?int $sinkNodeId = null,
        ?Carbon $evaluatedAt = null
    ): BridgeEvaluation {
        $timestamp = $evaluatedAt ?? now();

        $theoretical = $this->calculateTheoreticalFrequency($bridge);
        $fNew        = $theoretical['f_new_hz'];
        $ratio       = $fNew > 0 ? ($measuredFrequencyHz / $fNew) : 0.0;

        [$nbiRating, $maintenanceStatus] = $this->mapRatioToNbiRating($ratio);

        $bridge->update([
            'rating'                       => $nbiRating,
            'maintenance_status'           => $maintenanceStatus,
            'theoretical_frequency_hz'     => $fNew,
            'latest_measured_frequency_hz' => round($measuredFrequencyHz, 4),
            'last_evaluated_at'            => $timestamp,
        ]);

        return BridgeEvaluation::create([
            'bridge_id'                => $bridge->id,
            'sink_node_id'             => $sinkNodeId,
            'measured_frequency_hz'    => round($measuredFrequencyHz, 4),
            'theoretical_frequency_hz' => $fNew,
            'frequency_ratio'          => round($ratio, 4),
            'peak_amplitude'           => $peakAmplitude,
            'rms_amplitude'            => $rmsAmplitude,
            'nbi_rating'               => $nbiRating,
            'maintenance_status'       => $maintenanceStatus,
            'truck_activity_detected'  => $truckActivityDetected,
            'evaluated_at'             => $timestamp,
        ]);
    }

    /**
     * Map f_measured / f_new ratio to NBI Condition Rating (0-9) and maintenance status.
     *
     * @return array{0: int, 1: string}
     */
    public function mapRatioToNbiRating(float $ratio): array
    {
        $thresholds = config('shms.nbi.thresholds', []);
        krsort($thresholds);

        foreach ($thresholds as $rating => $rule) {
            if ($ratio >= (float) $rule['min_ratio']) {
                return [(int) $rating, (string) $rule['status']];
            }
        }

        return [0, 'Failed Condition'];
    }

    /**
     * Boundary eigenvalue lambda_1^2 mapped from bridges.support_type.
     */
    private function resolveSupportLambdaSquared(?string $supportType): float
    {
        $normalized = strtolower(trim((string) $supportType));

        return match (true) {
            str_contains($normalized, 'fixed')      => 4.73004 ** 2,
            str_contains($normalized, 'cantilever') => 1.87510 ** 2,
            str_contains($normalized, 'continuous') => (M_PI ** 2) * 1.15,
            str_contains($normalized, 'cable'),
            str_contains($normalized, 'suspension') => (M_PI ** 2) * 1.25,
            default                                 => M_PI ** 2, // Simply Supported / Box Beam / Box Girder / Roller
        };
    }
}
