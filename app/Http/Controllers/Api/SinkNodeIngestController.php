<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccelerometerSensorData;
use App\Models\AccelerometerWirelessSensor;
use App\Models\Bridge;
use App\Models\CameraData;
use App\Models\SinkNode;
use App\Services\Dsp\SignalProcessorService;
use App\Services\Shms\StructuralEvaluationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class SinkNodeIngestController extends Controller
{
    public function __construct(
        private readonly SignalProcessorService $dsp,
        private readonly StructuralEvaluationService $evaluator,
    ) {}

    /**
     * POST /api/sink-nodes/ingest
     *
     * Accepts IoT Sink Node packet:
     * {
     *   "DateTime": "2026-11-26;13:36:05:500",
     *   "Seq": 1234,
     *   "Nsensor": [
     *     {
     *       "ID": 1,
     *       "DateTime": "2026-11-26;13:36:05:123",
     *       "AcceleroData": [12, -8, 3165, ...],
     *       "BateryLevel": 87
     *     }
     *   ]
     * }
     */
    public function ingest(Request $request)
    {
        $validated = $request->validate([
            'sink_node_id'           => 'nullable|integer|exists:sink_nodes,id',
            'ip_address'             => 'nullable|ip',
            'DateTime'               => 'required|string',
            'Seq'                    => 'required|integer|min:0',
            'Nsensor'                => 'required|array|min:1',
            'Nsensor.*.ID'           => 'required|integer|min:1',
            'Nsensor.*.DateTime'     => 'nullable|string',
            'Nsensor.*.AcceleroData' => 'required|array|min:16',
            'Nsensor.*.AcceleroData.*' => 'numeric',
            'Nsensor.*.BateryLevel'  => 'nullable|integer|min:0|max:100',
            'Nsensor.*.BatteryLevel' => 'nullable|integer|min:0|max:100',
        ]);

        $packetTime = $this->parseHardwareDateTime($validated['DateTime']);
        $sinkNode   = $this->resolveSinkNode($request, $validated['sink_node_id'] ?? null, $validated['ip_address'] ?? null);

        $processedSensors = [];
        $unmatchedSensors = [];
        $bridgeBuckets    = [];

        DB::transaction(function () use (
            $validated,
            $packetTime,
            &$sinkNode,
            &$processedSensors,
            &$unmatchedSensors,
            &$bridgeBuckets
        ) {
            foreach ($validated['Nsensor'] as $sensorPayload) {
                $hardwareId = (int) $sensorPayload['ID'];
                $sensor     = $this->resolveSensor($sinkNode, $hardwareId);

                if (!$sensor) {
                    $unmatchedSensors[] = $hardwareId;
                    continue;
                }

                // Backfill sinkNode from sensor (or 1:1 bridge->sinkNode) if packet omitted sink_node_id/ip
                if (!$sinkNode) {
                    $sinkNode = $sensor->sinkNode ?? SinkNode::where('bridge_id', $sensor->bridge_id)->first();
                }

                $recordedAt = !empty($sensorPayload['DateTime'])
                    ? $this->parseHardwareDateTime($sensorPayload['DateTime'])
                    : $packetTime;

                $batteryLevel = $sensorPayload['BateryLevel']
                    ?? $sensorPayload['BatteryLevel']
                    ?? $sensor->battery_level;

                $dspResult = $this->dsp->process(
                    $sensorPayload['AcceleroData'],
                    $sensor->sampling_rate_hz
                );

                // Check Camera CV truck detection near this timestamp on same sink node
                $cameraTruckDetected = $this->hasNearbyCameraTruckDetection(
                    $sinkNode?->id ?? $sensor->sink_node_id,
                    $recordedAt
                );

                $truckDetected = $dspResult['truck_vibration_detected'] || $cameraTruckDetected;

                AccelerometerSensorData::updateOrCreate(
                    [
                        'accelerometer_wireless_sensor_id' => $sensor->id,
                        'recorded_at'                      => $recordedAt->format('Y-m-d H:i:s.u'),
                    ],
                    [
                        'frequency_hz'             => $dspResult['dominant_frequency_hz'],
                        'amplitude'                => $dspResult['peak_amplitude'],
                        'rms_amplitude'            => $dspResult['rms_amplitude'],
                        'peak_to_peak'             => $dspResult['peak_to_peak'],
                        'truck_vibration_detected' => $truckDetected,
                    ]
                );

                $sensor->update([
                    'battery_level'    => $batteryLevel,
                    'last_recorded_at' => $recordedAt,
                    'latest_waveform'  => [
                        'fs'          => $dspResult['sampling_rate_hz'],
                        'recorded_at' => $recordedAt->toIso8601String(),
                        'samples'     => $dspResult['filtered_samples'],
                    ],
                ]);

                // Exclude large 512-sample array from API response payload
                $dspSummary = $dspResult;
                unset($dspSummary['filtered_samples']);

                $processedSensors[] = [
                    'sensor_id'                => $sensor->id,
                    'hardware_node_id'         => $sensor->hardware_node_id,
                    'sensor_name'              => $sensor->name,
                    'bridge_id'                => $sensor->bridge_id,
                    'recorded_at'              => $recordedAt->toIso8601String(),
                    'battery_level'            => $batteryLevel,
                    'dsp'                      => $dspSummary,
                    'camera_truck_detected'    => $cameraTruckDetected,
                    'truck_activity_detected'  => $truckDetected,
                ];

                $bridgeBuckets[$sensor->bridge_id][] = [
                    'frequency_hz'   => $dspResult['dominant_frequency_hz'],
                    'peak_amplitude' => $dspResult['peak_amplitude'],
                    'rms_amplitude'  => $dspResult['rms_amplitude'],
                    'truck_detected' => $truckDetected,
                    'recorded_at'    => $recordedAt,
                ];
            }

            if ($sinkNode) {
                $sinkNode->update([
                    'last_seq'     => $validated['Seq'],
                    'last_seen_at' => $packetTime,
                    'status'       => 'active',
                ]);
            }
        });

        // Continuous ODOT / NBI Evaluation per affected bridge
        $evaluations = [];
        foreach ($bridgeBuckets as $bridgeId => $readings) {
            $bridge = Bridge::find($bridgeId);
            if (!$bridge || !$bridge->box_beam_length || !$bridge->box_beam_outside_width || !$bridge->box_beam_outside_height) {
                continue;
            }

            $validFreqs  = collect($readings)->pluck('frequency_hz')->filter(fn ($f) => $f > 0);
            $avgFreq     = $validFreqs->isNotEmpty() ? $validFreqs->avg() : 0.0;
            $maxPeak     = collect($readings)->max('peak_amplitude');
            $avgRms      = collect($readings)->avg('rms_amplitude');
            $anyTruck    = collect($readings)->contains('truck_detected', true);
            $latestTime  = collect($readings)->max('recorded_at') ?? $packetTime;

            $eval = $this->evaluator->evaluate(
                bridge: $bridge,
                measuredFrequencyHz: (float) $avgFreq,
                peakAmplitude: (float) $maxPeak,
                rmsAmplitude: (float) $avgRms,
                truckActivityDetected: $anyTruck,
                sinkNodeId: $sinkNode?->id,
                evaluatedAt: $latestTime instanceof Carbon ? $latestTime : Carbon::parse($latestTime)
            );

            $evaluations[] = $eval;
        }

        $statusCode = count($processedSensors) > 0 ? 201 : 422;

        return response()->json([
            'status'  => count($processedSensors) > 0 ? 'success' : 'error',
            'message' => count($processedSensors) > 0
                ? 'Sink node payload processed & evaluated.'
                : 'No matching accelerometer sensors found for the provided Nsensor IDs.',
            'data' => [
                'seq'               => $validated['Seq'],
                'packet_datetime'   => $packetTime->toIso8601String(),
                'sink_node_id'      => $sinkNode?->id,
                'processed_sensors' => $processedSensors,
                'unmatched_ids'     => $unmatchedSensors,
                'bridge_evaluations'=> $evaluations,
            ],
        ], $statusCode);
    }

    /**
     * Parse hardware timestamp "YYYY-MM-DD;HH:MM:SS:mmm" (with fallback to standard formats).
     */
    private function parseHardwareDateTime(string $raw): Carbon
    {
        $trimmed = trim($raw);

        foreach (['Y-m-d;H:i:s:v', 'Y-m-d;H:i:s:u', 'Y-m-d;H:i:s'] as $fmt) {
            try {
                return Carbon::createFromFormat($fmt, $trimmed);
            } catch (Throwable) {
                // try next format
            }
        }

        return Carbon::parse($trimmed);
    }

    private function resolveSinkNode(Request $request, ?int $sinkNodeId, ?string $ipAddress): ?SinkNode
    {
        if ($sinkNodeId) {
            return SinkNode::find($sinkNodeId);
        }

        if ($ipAddress) {
            return SinkNode::where('ip_address', $ipAddress)->first();
        }

        if ($request->ip()) {
            return SinkNode::where('ip_address', $request->ip())->first();
        }

        return null;
    }

    private function resolveSensor(?SinkNode $sinkNode, int $hardwareId): ?AccelerometerWirelessSensor
    {
        if ($sinkNode) {
            $sensor = AccelerometerWirelessSensor::where('sink_node_id', $sinkNode->id)
                ->where('hardware_node_id', $hardwareId)
                ->first();

            if ($sensor) {
                return $sensor;
            }
        }

        $byHardware = AccelerometerWirelessSensor::where('hardware_node_id', $hardwareId)->first();
        if ($byHardware) {
            return $byHardware;
        }

        return AccelerometerWirelessSensor::find($hardwareId);
    }

    private function hasNearbyCameraTruckDetection(?int $sinkNodeId, Carbon $recordedAt): bool
    {
        if (!$sinkNodeId) {
            return false;
        }

        $window = (int) config('shms.truck_detection.camera_window_seconds', 30);

        return CameraData::whereHas('camera', fn ($q) => $q->where('sink_node_id', $sinkNodeId))
            ->where('truck_detected', true)
            ->whereBetween('recorded_at', [
                $recordedAt->copy()->subSeconds($window),
                $recordedAt->copy()->addSeconds($window),
            ])
            ->exists();
    }
}
