<?php

namespace App\Http\Controllers;

use App\Models\AccelerometerSensorData;
use App\Models\Bridge;
use App\Models\CameraData;
use App\Services\Shms\StructuralEvaluationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class DashboardController extends Controller
{
    public function index()
    {
        $user  = auth()->user();
        $query = Bridge::with(['city', 'sensors']);

        if ($user->isCompany()) {
            $query->where('company_id', $user->company_id);
        } elseif ($user->isPic() && $user->bridge_id) {
            $query->where('id', $user->bridge_id);
        }

        $bridges = $query->get();

        return view('dashboard', compact('bridges'));
    }

    public function show(Bridge $bridge)
    {
        $this->authorizeBridge($bridge);

        $data = $this->buildBridgeTelemetry($bridge);

        return view('bridge-detail', $data);
    }

    /**
     * Live telemetry JSON endpoint polled by bridge-detail view.
     */
    public function telemetry(Bridge $bridge): JsonResponse
    {
        $this->authorizeBridge($bridge);

        $data = $this->buildBridgeTelemetry($bridge);

        return response()->json([
            'status'               => 'success',
            'server_time'          => now()->toIso8601String(),
            'bridge'               => [
                'id'                           => $bridge->id,
                'rating'                       => $bridge->rating ?? 0,
                'maintenance_status'           => $bridge->maintenance_status ?? '—',
                'theoretical_frequency_hz'     => $data['theoreticalFrequencyHz'],
                'latest_measured_frequency_hz' => $bridge->latest_measured_frequency_hz,
                'last_evaluated_at'            => $bridge->last_evaluated_at?->format('M j, Y H:i:s'),
            ],
            'sinkNode'             => $data['sinkNodeSummary'],
            'sensorsSummary'       => $data['sensorsSummary'],
            'truckDetection'       => $data['truckDetection'],
            'historyRating'        => $data['historyRating'],
            'frequencyChartData'   => $data['frequencyChartData'],
            'modeShapeData'        => $data['modeShapeData'],
            'freqTableData'        => array_slice($data['freqTableData'], 0, 20),
            'ampTableData'         => array_slice($data['ampTableData'], 0, 20),
            'perSensorTimeDomain'  => $data['perSensorTimeDomain'],
            'sensorHistoryRows'    => $data['sensorHistoryRows'],
        ]);
    }

    private function authorizeBridge(Bridge $bridge): void
    {
        $user = auth()->user();

        if ($user->isCompany() && $bridge->company_id !== $user->company_id) {
            abort(403, 'Unauthorized. This bridge does not belong to your company.');
        }

        if ($user->isPic() && $user->bridge_id && $bridge->id !== $user->bridge_id) {
            abort(403, 'Unauthorized. You are not assigned to this bridge.');
        }
    }

    private function buildBridgeTelemetry(Bridge $bridge): array
    {
        $bridge->load(['city', 'sinkNodes.cameras', 'sensors']);
        $sensors   = $bridge->sensors->sortBy('id')->values();
        $sensorIds = $sensors->pluck('id');

        // Load latest 150 readings per bridge for history & tables
        $sensorHistory = $sensorIds->isNotEmpty()
            ? AccelerometerSensorData::whereIn('accelerometer_wireless_sensor_id', $sensorIds)
                ->with('sensor')
                ->orderByDesc('recorded_at')
                ->limit(150)
                ->get()
            : collect();

        // Frequency chart data (last 120 readings ordered asc)
        $frequencyChartData = $sensorHistory
            ->sortBy('recorded_at')
            ->values()
            ->map(fn ($d) => [
                'time'      => $d->recorded_at->format('d/m/Y, H:i:s'),
                'frequency' => round((float) $d->frequency_hz, 4),
            ]);

        // Attach recent readings per sensor (from sensorHistory + latest fallback)
        $groupedBySensor = $sensorHistory->groupBy('accelerometer_wireless_sensor_id');
        foreach ($sensors as $sensor) {
            $sensor->setRelation('sensorData', $groupedBySensor->get($sensor->id, collect()));
        }

        // Mode shape: latest or average amplitude over sensor index
        $modeShapeData = $sensors->map(function ($sensor, $idx) {
            $avg = $sensor->sensorData->avg('amplitude') ?? 0;

            return ['x' => $idx, 'y' => round((float) $avg, 4)];
        })->values();

        $freqTableData = $this->buildTableData($sensors, 'frequency_hz');
        $ampTableData  = $this->buildTableData($sensors, 'amplitude');

        // Rating history — real BridgeEvaluation logs, fallback to sensor snapshots without rand()
        $evaluations = $bridge->evaluations()
            ->orderByDesc('evaluated_at')
            ->limit(15)
            ->get();

        if ($evaluations->isNotEmpty()) {
            $historyRating = $evaluations->map(fn ($e) => [
                'avg_frequency' => round((float) $e->measured_frequency_hz, 5),
                'rating'        => (int) $e->nbi_rating,
                'time'          => $e->evaluated_at->format('Y-m-d H:i:s'),
                'truck'         => (bool) $e->truck_activity_detected,
            ])->values();
        } else {
            $historyRating = $sensorHistory
                ->groupBy(fn ($d) => $d->recorded_at->format('Y-m-d H:i:s'))
                ->take(15)
                ->map(fn ($group, $time) => [
                    'avg_frequency' => round((float) $group->avg('frequency_hz'), 5),
                    'rating'        => (int) ($bridge->rating ?? 0),
                    'time'          => $time,
                    'truck'         => $group->contains('truck_vibration_detected', true),
                ])->values();
        }

        // Theoretical f_new (for display comparison)
        $theoreticalFrequencyHz = $bridge->theoretical_frequency_hz;
        if ($theoreticalFrequencyHz === null && $bridge->box_beam_length && $bridge->box_beam_outside_width && $bridge->box_beam_outside_height) {
            try {
                $theoreticalFrequencyHz = app(StructuralEvaluationService::class)
                    ->calculateTheoreticalFrequency($bridge)['f_new_hz'];
            } catch (\Throwable) {
                $theoreticalFrequencyHz = null;
            }
        }

        // Sink node summary
        $primarySinkNode = $bridge->sinkNodes->first();
        $sinkNodeSummary = $primarySinkNode ? [
            'id'           => $primarySinkNode->id,
            'ip_address'   => $primarySinkNode->ip_address,
            'status'       => $primarySinkNode->status,
            'last_seq'     => $primarySinkNode->last_seq,
            'last_seen_at' => $primarySinkNode->last_seen_at?->format('d/m/Y, H:i:s'),
        ] : null;

        // Sensors summary for live Sensor List table
        $sensorsSummary = $sensors->map(function ($sensor, $i) {
            $latest = $sensor->sensorData->sortByDesc('recorded_at')->first();

            return [
                'no'               => $i + 1,
                'id'               => $sensor->id,
                'code'             => 'sensor' . ($i + 1),
                'hardware_node_id' => $sensor->hardware_node_id,
                'name'             => $sensor->name ?? $sensor->brand_model ?? '—',
                'type'             => $sensor->type ?? '—',
                'mac_address'      => $sensor->mac_address,
                'battery_level'    => $sensor->battery_level,
                'last_triggered'   => $latest?->recorded_at?->format('d/m/Y, H:i:s'),
            ];
        })->values();

        // Truck detection live state + event log
        $truckDetection = $this->buildTruckDetection($bridge, $sensors, $sensorIds);

        // Per-sensor waveform (Real 512-pt from latest_waveform OR synthetic fallback)
        $perSensorTimeDomain = $this->buildPerSensorWaveforms($sensors);

        // Formatted rows for Sensor Histories table
        $sensorCodeMap = [];
        foreach ($sensors as $idx => $s) {
            $sensorCodeMap[$s->id] = 'sensor' . ($idx + 1);
        }

        $sensorHistoryRows = $sensorHistory->take(80)->values()->map(function ($d, $i) use ($sensorCodeMap) {
            $code = $sensorCodeMap[$d->accelerometer_wireless_sensor_id] ?? ($d->sensor->name ?? '—');

            return [
                'no'             => $i + 1,
                'code'           => $code,
                'frequency_hz'   => number_format((float) $d->frequency_hz, 5),
                'amplitude'      => number_format((float) $d->amplitude, 4),
                'rms_amplitude'  => $d->rms_amplitude !== null ? number_format((float) $d->rms_amplitude, 4) : '—',
                'truck_detected' => (bool) $d->truck_vibration_detected,
                'recorded_at'    => $d->recorded_at->format('d/m/Y, H:i:s'),
            ];
        });

        return compact(
            'bridge',
            'sensors',
            'sensorHistory',
            'frequencyChartData',
            'modeShapeData',
            'freqTableData',
            'ampTableData',
            'historyRating',
            'perSensorTimeDomain',
            'theoreticalFrequencyHz',
            'sinkNodeSummary',
            'sensorsSummary',
            'truckDetection',
            'sensorHistoryRows'
        );
    }

    private function buildTruckDetection(Bridge $bridge, Collection $sensors, Collection $sensorIds): array
    {
        $windowSeconds = (int) config('shms.truck_detection.camera_window_seconds', 30);
        $cutoff        = now()->subSeconds($windowSeconds);

        // Camera IDs attached to this bridge's sink nodes
        $cameraIds = $bridge->sinkNodes->flatMap(fn ($sn) => $sn->cameras->pluck('id'))->values();

        $latestCameraTruck = $cameraIds->isNotEmpty()
            ? CameraData::whereIn('camera_id', $cameraIds)
                ->where('truck_detected', true)
                ->orderByDesc('recorded_at')
                ->first()
            : null;

        $latestCameraAny = $cameraIds->isNotEmpty()
            ? CameraData::whereIn('camera_id', $cameraIds)
                ->orderByDesc('recorded_at')
                ->first()
            : null;

        $latestVibTruck = $sensorIds->isNotEmpty()
            ? AccelerometerSensorData::whereIn('accelerometer_wireless_sensor_id', $sensorIds)
                ->where('truck_vibration_detected', true)
                ->with('sensor')
                ->orderByDesc('recorded_at')
                ->first()
            : null;

        $latestEval = $bridge->evaluations()->orderByDesc('evaluated_at')->first();

        // Determine if truck indicator is currently ON:
        // Active if latest evaluation has truck_activity_detected OR recent truck event within window
        $recentVibActive    = $latestVibTruck && $latestVibTruck->recorded_at->greaterThanOrEqualTo($cutoff);
        $recentCameraActive = $latestCameraTruck && $latestCameraTruck->recorded_at->greaterThanOrEqualTo($cutoff);
        $latestCamFlag      = $latestCameraAny && (bool) $latestCameraAny->truck_detected && $latestCameraAny->recorded_at->greaterThanOrEqualTo($cutoff);
        $latestEvalFlag     = $latestEval && (bool) $latestEval->truck_activity_detected && $latestEval->evaluated_at->greaterThanOrEqualTo($cutoff);

        $isActive = $recentVibActive || $recentCameraActive || $latestCamFlag || $latestEvalFlag;

        // Build recent truck events log (merge vibration truck spikes & camera truck captures)
        $events = collect();

        if ($sensorIds->isNotEmpty()) {
            $vibEvents = AccelerometerSensorData::whereIn('accelerometer_wireless_sensor_id', $sensorIds)
                ->where('truck_vibration_detected', true)
                ->with('sensor')
                ->orderByDesc('recorded_at')
                ->limit(8)
                ->get()
                ->map(fn ($e) => [
                    'source'       => 'Vibration DSP',
                    'sensor'       => $e->sensor?->name ?? ('Sensor #' . $e->accelerometer_wireless_sensor_id),
                    'frequency_hz' => round((float) $e->frequency_hz, 4),
                    'amplitude'    => round((float) $e->amplitude, 4),
                    'rms'          => $e->rms_amplitude !== null ? round((float) $e->rms_amplitude, 4) : null,
                    'image_url'    => null,
                    'time'         => $e->recorded_at->format('d/m/Y, H:i:s'),
                    'timestamp'    => $e->recorded_at->timestamp,
                ]);
            $events = $events->concat($vibEvents);
        }

        if ($cameraIds->isNotEmpty()) {
            $camEvents = CameraData::whereIn('camera_id', $cameraIds)
                ->where('truck_detected', true)
                ->orderByDesc('recorded_at')
                ->limit(8)
                ->get()
                ->map(fn ($c) => [
                    'source'       => 'Camera CV',
                    'sensor'       => 'Camera #' . $c->camera_id,
                    'frequency_hz' => null,
                    'amplitude'    => null,
                    'rms'          => null,
                    'image_url'    => $c->image_url,
                    'time'         => Carbon::parse($c->recorded_at)->format('d/m/Y, H:i:s'),
                    'timestamp'    => Carbon::parse($c->recorded_at)->timestamp,
                ]);
            $events = $events->concat($camEvents);
        }

        $sortedEvents = $events->sortByDesc('timestamp')->take(10)->values();
        $latestEvent  = $sortedEvents->first();

        return [
            'is_active'      => $isActive,
            'window_seconds' => $windowSeconds,
            'latest_event'   => $latestEvent,
            'events'         => $sortedEvents,
        ];
    }

    private function buildPerSensorWaveforms(Collection $sensors): Collection
    {
        return $sensors->map(function ($sensor, $idx) {
            $label = 'Sensor ' . ($idx + 1) . ($sensor->name ? ' – ' . $sensor->name : '');
            $code  = 'sensor' . ($idx + 1);
            $name  = $sensor->name ?? ('Sensor ' . ($idx + 1));

            // 1. Prefer real 512-point waveform stored from Sink Node ingest
            $realWaveform = $sensor->latest_waveform;
            if (is_array($realWaveform) && !empty($realWaveform['samples']) && is_array($realWaveform['samples'])) {
                $samples    = $realWaveform['samples'];
                $fs         = (float) ($realWaveform['fs'] ?? $sensor->sampling_rate_hz ?? 200.0);
                $dt         = $fs > 0 ? (1000.0 / $fs) : 5.0;
                $waveform   = [];

                foreach ($samples as $i => $acc) {
                    $waveform[] = [
                        't_ms' => (float) round($i * $dt, 2),
                        'acc'  => (float) $acc,
                    ];
                }

                $latestReading = $sensor->sensorData->sortByDesc('recorded_at')->first();

                return [
                    'id'               => $sensor->id,
                    'label'            => $label,
                    'code'             => $code,
                    'name'             => $name,
                    'avg_freq'         => round((float) ($latestReading?->frequency_hz ?? 0), 4),
                    'fs'               => round($fs, 4),
                    'is_real_waveform' => true,
                    'recorded_at'      => $realWaveform['recorded_at'] ?? $sensor->last_recorded_at?->toIso8601String(),
                    'data'             => $waveform,
                ];
            }

            // 2. Fallback synthetic waveform for pre-seeded / historical sensors without raw packet yet
            $data    = $sensor->sensorData->sortBy('recorded_at')->values();
            $avgFreq = (float) ($data->avg('frequency_hz') ?? 2.45);
            $avgAmp  = (float) ($data->avg('amplitude') ?? 0.003);

            $N     = 512;
            $fs    = (float) ($sensor->sampling_rate_hz ?? 200.0);
            $dt    = 1000.0 / $fs;
            $scale = max($avgAmp * 6000, 8.0);

            $storedAmps = $data->pluck('amplitude')->toArray();
            $nStored    = count($storedAmps);

            $waveform = [];
            srand($sensor->id * 7);
            for ($i = 0; $i < $N; $i++) {
                $t          = $i / $fs;
                $localScale = $nStored > 0
                    ? ($storedAmps[$i % $nStored] / max($avgAmp, 1e-9))
                    : 1.0;
                $localScale = max(0.4, min($localScale, 2.5));

                $noise = 0;
                for ($h = 0; $h < 6; $h++) {
                    $noise += ((mt_rand() / mt_getrandmax()) - 0.5);
                }
                $noise /= 6;

                $acc = $scale * $localScale * (
                      1.00 * sin(2 * M_PI * $avgFreq * $t)
                    + 0.35 * sin(2 * M_PI * $avgFreq * 2.0 * $t + 0.52)
                    + 0.18 * sin(2 * M_PI * $avgFreq * 3.0 * $t + 1.05)
                    + 0.10 * sin(2 * M_PI * $avgFreq * 4.0 * $t + 1.57)
                    + 0.06 * sin(2 * M_PI * $avgFreq * 5.0 * $t + 2.09)
                    + 0.50 * $noise
                );

                $waveform[] = [
                    't_ms' => (float) round($i * $dt, 2),
                    'acc'  => (float) round($acc, 3),
                ];
            }

            return [
                'id'               => $sensor->id,
                'label'            => $label,
                'code'             => $code,
                'name'             => $name,
                'avg_freq'         => round($avgFreq, 4),
                'fs'               => round($fs, 4),
                'is_real_waveform' => false,
                'recorded_at'      => $sensor->last_recorded_at?->toIso8601String(),
                'data'             => $waveform,
            ];
        })->values();
    }

    /**
     * Build a table where rows are timestamps and columns are sensors.
     */
    private function buildTableData($sensors, string $field): array
    {
        $byTime = [];
        foreach ($sensors as $sensor) {
            foreach ($sensor->sensorData as $d) {
                $key                    = $d->recorded_at->format('Y-m-d H:i:s');
                $byTime[$key][$sensor->id] = $d->$field;
            }
        }

        krsort($byTime);

        $rows = [];
        foreach ($byTime as $time => $vals) {
            $row = ['time' => $time, 'values' => []];
            foreach ($sensors as $sensor) {
                $row['values'][] = $vals[$sensor->id] ?? '-';
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
