<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccelerometerSensorData;
use App\Models\Bridge;
use App\Services\Shms\StructuralEvaluationService;
use Illuminate\Http\Request;

class BridgeEvaluationController extends Controller
{
    public function __construct(
        private readonly StructuralEvaluationService $evaluator,
    ) {}

    /**
     * GET /api/bridges/{id}/evaluations
     * Returns Imperial conversion details, theoretical f_new, and evaluation history.
     */
    public function index(Request $request, int $id)
    {
        $bridge = Bridge::findOrFail($id);

        $theoretical = null;
        if ($bridge->box_beam_length && $bridge->box_beam_outside_width && $bridge->box_beam_outside_height) {
            $theoretical = $this->evaluator->calculateTheoreticalFrequency($bridge);
        }

        $perPage = min(100, max(1, $request->integer('per_page', 30)));
        $history = $bridge->evaluations()
            ->orderByDesc('evaluated_at')
            ->paginate($perPage);

        return response()->json([
            'status'  => 'success',
            'message' => 'Bridge structural evaluations retrieved.',
            'data'    => [
                'bridge' => [
                    'id'                           => $bridge->id,
                    'name'                         => $bridge->name,
                    'rating'                       => $bridge->rating,
                    'maintenance_status'           => $bridge->maintenance_status,
                    'theoretical_frequency_hz'     => $bridge->theoretical_frequency_hz ?? ($theoretical['f_new_hz'] ?? null),
                    'latest_measured_frequency_hz' => $bridge->latest_measured_frequency_hz,
                    'last_evaluated_at'            => $bridge->last_evaluated_at,
                ],
                'structural_model' => $theoretical,
                'evaluations'      => $history,
            ],
        ]);
    }

    /**
     * POST /api/bridges/{id}/evaluate
     * Manually trigger ODOT / NBI evaluation from provided frequency or latest sensor readings.
     */
    public function store(Request $request, int $id)
    {
        $bridge = Bridge::with('sensors')->findOrFail($id);

        $validated = $request->validate([
            'measured_frequency_hz'   => 'nullable|numeric|min:0.01|max:500',
            'peak_amplitude'          => 'nullable|numeric|min:0',
            'rms_amplitude'           => 'nullable|numeric|min:0',
            'truck_activity_detected' => 'nullable|boolean',
        ]);

        $measuredFreq  = $validated['measured_frequency_hz'] ?? null;
        $peakAmp       = $validated['peak_amplitude'] ?? null;
        $rmsAmp        = $validated['rms_amplitude'] ?? null;
        $truckDetected = (bool) ($validated['truck_activity_detected'] ?? false);

        if ($measuredFreq === null) {
            $sensorIds = $bridge->sensors->pluck('id');
            if ($sensorIds->isEmpty()) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'Provide measured_frequency_hz or attach sensors with readings to this bridge.',
                    'data'    => null,
                ], 422);
            }

            $recent = AccelerometerSensorData::whereIn('accelerometer_wireless_sensor_id', $sensorIds)
                ->orderByDesc('recorded_at')
                ->limit($sensorIds->count())
                ->get();

            if ($recent->isEmpty()) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'No sensor data available to evaluate this bridge.',
                    'data'    => null,
                ], 422);
            }

            $measuredFreq  = (float) $recent->avg('frequency_hz');
            $peakAmp       = $peakAmp ?? (float) $recent->max('amplitude');
            $rmsAmp        = $rmsAmp ?? (float) ($recent->avg('rms_amplitude') ?? $recent->avg('amplitude'));
            $truckDetected = $truckDetected || $recent->contains('truck_vibration_detected', true);
        }

        $evaluation = $this->evaluator->evaluate(
            bridge: $bridge,
            measuredFrequencyHz: (float) $measuredFreq,
            peakAmplitude: $peakAmp,
            rmsAmplitude: $rmsAmp,
            truckActivityDetected: $truckDetected
        );

        return response()->json([
            'status'  => 'success',
            'message' => 'Bridge structural evaluation completed.',
            'data'    => [
                'bridge'     => $bridge->fresh(),
                'evaluation' => $evaluation,
            ],
        ], 201);
    }
}
