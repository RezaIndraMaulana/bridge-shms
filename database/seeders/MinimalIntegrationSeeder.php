<?php

namespace Database\Seeders;

use App\Models\AccelerometerSensorData;
use App\Models\AccelerometerWirelessSensor;
use App\Models\Bridge;
use App\Models\BridgeEvaluation;
use App\Models\SinkNode;
use App\Services\Shms\StructuralEvaluationService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Seeder minimal khusus untuk testing integrasi bersama perangkat Sink Node.
 *
 * - Membiarkan master data existing (bridges, sink_nodes, accelerometer_wireless_sensors),
 *   users, dan personal_access_tokens (Sanctum) tetap UTUH.
 * - Jika tabel master masih kosong (fresh DB), membuat 1 master data dasar.
 * - Membersihkan HANYA accelerometer_sensor_data dan bridge_evaluations,
 *   lalu mengisi tepat 1 baris reading per sensor + 1 baris evaluasi per jembatan
 *   beserta sinkronisasi latest_waveform pada tiap sensor.
 *
 * Jalankan manual:
 *   php artisan db:seed --class=MinimalIntegrationSeeder --force
 */
class MinimalIntegrationSeeder extends Seeder
{
    public function run(): void
    {
        $evaluator = app(StructuralEvaluationService::class);
        $now       = now();

        DB::transaction(function () use ($evaluator, $now) {
            // 1. Jika master data masih kosong (fresh DB), siapkan 1 master data dasar.
            //    Jika sudah ada data, biarkan seluruh master data & mapping-nya UTUH.
            if (Bridge::count() === 0) {
                $this->seedMinimalMasterData();
            } else {
                // Jangan sentuh bridge yang sudah ada; cukup pastikan jika sink_nodes kosong sama sekali
                // pada DB setengah terisi, buat 1 sink node untuk jembatan pertama.
                if (SinkNode::count() === 0) {
                    $firstBridge = Bridge::orderBy('id')->first();
                    SinkNode::create([
                        'bridge_id'  => $firstBridge->id,
                        'ip_address' => '192.168.1.100',
                        'status'     => 'active',
                    ]);
                }

                if (AccelerometerWirelessSensor::count() === 0) {
                    $firstBridge   = Bridge::orderBy('id')->first();
                    $firstSinkNode = SinkNode::where('bridge_id', $firstBridge->id)->first();

                    AccelerometerWirelessSensor::create([
                        'bridge_id'        => $firstBridge->id,
                        'sink_node_id'     => $firstSinkNode?->id,
                        'hardware_node_id' => 1,
                        'name'             => 'Sensor Accelerometer A1',
                        'brand_model'      => 'ADXL345',
                        'mac_address'      => 'FF:EE:DD:CC:BB:01',
                        'type'             => 'wireless',
                        'battery_level'    => 90,
                        'sampling_rate_hz' => (float) config('shms.dsp.sampling_rate_hz', 200.0),
                    ]);
                }
            }

            // 2. Bersihkan HANYA tabel transaksi/perhitungan (tidak menyentuh users,
            //    personal_access_tokens, bridges, sink_nodes, maupun accelerometer_wireless_sensors).
            $deletedSensorData  = AccelerometerSensorData::query()->delete();
            $deletedEvaluations = BridgeEvaluation::query()->delete();

            $this->command?->info("✓ Cleared {$deletedSensorData} row(s) from accelerometer_sensor_data.");
            $this->command?->info("✓ Cleared {$deletedEvaluations} row(s) from bridge_evaluations.");

            // 3. Isi tepat 1 baris reading dummy terbaru per sensor + sinkronisasi latest_waveform
            $bridges      = Bridge::with(['sinkNodes', 'sensors' => fn ($q) => $q->orderBy('id')])->orderBy('id')->get();
            $totalSensors = 0;
            $totalEvals   = 0;

            foreach ($bridges as $bridge) {
                $fNew = $this->resolveTheoreticalFrequency($evaluator, $bridge);
                // Baseline sehat ~95% dari f_new (NBI rating ~8 - Very Good Condition)
                $baseFreq = round(max(0.5, $fNew * 0.95), 4);

                $bridgeFreqs = [];
                $bridgePeaks = [];
                $bridgeRms   = [];

                foreach ($bridge->sensors as $idx => $sensor) {
                    // Variasi sangat kecil antar sensor pada jembatan yang sama agar grafik tetap wajar
                    $freqHz    = round($baseFreq + ($idx * 0.01), 4);
                    $fs        = (float) ($sensor->sampling_rate_hz ?? config('shms.dsp.sampling_rate_hz', 200.0));
                    $peakAmp   = 18.0; // Di bawah threshold truk agar status awal STANDBY / NORMAL
                    $samples   = $this->generateSineWaveform($freqHz, $peakAmp, $fs, (int) config('shms.dsp.fft_size', 512));
                    $rmsAmp    = round($peakAmp / sqrt(2.0), 4);
                    $peakToPk  = round($peakAmp * 2.0, 4);

                    AccelerometerSensorData::create([
                        'accelerometer_wireless_sensor_id' => $sensor->id,
                        'recorded_at'                      => $now,
                        'frequency_hz'                     => $freqHz,
                        'amplitude'                        => $peakAmp,
                        'rms_amplitude'                    => $rmsAmp,
                        'peak_to_peak'                     => $peakToPk,
                        'truck_vibration_detected'         => false,
                    ]);

                    // Update HANYA kolom cache waveform & last_recorded_at;
                    // sink_node_id & hardware_node_id dibiarkan UTUH.
                    $sensor->update([
                        'last_recorded_at' => $now,
                        'latest_waveform'  => [
                            'fs'          => $fs,
                            'recorded_at' => $now->toIso8601String(),
                            'samples'     => $samples,
                        ],
                    ]);

                    $bridgeFreqs[] = $freqHz;
                    $bridgePeaks[] = $peakAmp;
                    $bridgeRms[]   = $rmsAmp;
                    $totalSensors++;
                }

                // 4. Buat tepat 1 baris evaluasi per jembatan yang sinkron dengan 1 data sensor di atas
                $avgFreq = count($bridgeFreqs) > 0
                    ? round(array_sum($bridgeFreqs) / count($bridgeFreqs), 4)
                    : $baseFreq;
                $maxPeak = count($bridgePeaks) > 0 ? max($bridgePeaks) : 18.0;
                $avgRms  = count($bridgeRms) > 0
                    ? round(array_sum($bridgeRms) / count($bridgeRms), 4)
                    : round(18.0 / sqrt(2.0), 4);

                $sinkNodeId = $bridge->sinkNodes->first()?->id;

                if ($this->hasValidDimensions($bridge)) {
                    $evaluator->evaluate(
                        bridge: $bridge,
                        measuredFrequencyHz: $avgFreq,
                        peakAmplitude: $maxPeak,
                        rmsAmplitude: $avgRms,
                        truckActivityDetected: false,
                        sinkNodeId: $sinkNodeId,
                        evaluatedAt: $now
                    );
                } else {
                    $ratio = $fNew > 0 ? round($avgFreq / $fNew, 4) : 0.95;
                    [$nbiRating, $maintenanceStatus] = $evaluator->mapRatioToNbiRating($ratio);

                    $bridge->update([
                        'rating'                       => $nbiRating,
                        'maintenance_status'           => $maintenanceStatus,
                        'theoretical_frequency_hz'     => $fNew,
                        'latest_measured_frequency_hz' => $avgFreq,
                        'last_evaluated_at'            => $now,
                    ]);

                    BridgeEvaluation::create([
                        'bridge_id'                => $bridge->id,
                        'sink_node_id'             => $sinkNodeId,
                        'measured_frequency_hz'    => $avgFreq,
                        'theoretical_frequency_hz' => $fNew,
                        'frequency_ratio'          => $ratio,
                        'peak_amplitude'           => $maxPeak,
                        'rms_amplitude'            => $avgRms,
                        'nbi_rating'               => $nbiRating,
                        'maintenance_status'       => $maintenanceStatus,
                        'truck_activity_detected'  => false,
                        'evaluated_at'             => $now,
                    ]);
                }

                $totalEvals++;
            }

            $this->command?->info("✓ Seeded {$totalSensors} minimal reading(s) (1 per sensor) + synced latest_waveform.");
            $this->command?->info("✓ Seeded {$totalEvals} minimal evaluation(s) (1 per bridge).");
            $this->command?->info('✓ Master data (bridges, sink_nodes, sensors, users, Sanctum tokens) untouched.');
        });
    }

    /**
     * Buat master data dasar hanya jika tabel bridges masih benar-benar kosong (fresh DB).
     */
    private function seedMinimalMasterData(): void
    {
        $countryId = DB::table('countries')->where('iso_code', 'ID')->value('id')
            ?? DB::table('countries')->insertGetId([
                'iso_code'   => 'ID',
                'name'       => 'Indonesia',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $provinceId = DB::table('provinces')->where('country_id', $countryId)->value('id')
            ?? DB::table('provinces')->insertGetId([
                'country_id' => $countryId,
                'name'       => 'DKI Jakarta',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $cityId = DB::table('cities')->where('province_id', $provinceId)->value('id')
            ?? DB::table('cities')->insertGetId([
                'province_id' => $provinceId,
                'name'        => 'Jakarta Selatan',
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

        $companyId = DB::table('companies')->value('id')
            ?? DB::table('companies')->insertGetId([
                'name'          => 'PT Infrastruktur Jembatan Nusantara',
                'address'       => 'Jl. Gatot Subroto No. 45, Jakarta Selatan',
                'city_id'       => $cityId,
                'contact_email' => 'info@ijn.co.id',
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);

        $bridge = Bridge::create([
            'city_id'                           => $cityId,
            'company_id'                        => $companyId,
            'name'                              => 'Jembatan Semanggi',
            'latitude'                          => -6.22620000,
            'longitude'                         => 106.80970000,
            'rating'                            => 8,
            'maintenance_status'                => 'Very Good Condition',
            'support_type'                      => 'Box Girder',
            'box_beam_length'                   => 40.00,
            'box_beam_inside_width'             => 1.20,
            'box_beam_outside_width'            => 1.50,
            'box_beam_inside_height'            => 0.90,
            'box_beam_outside_height'           => 1.10,
            'number_of_box_beams'               => 6,
            'number_of_diaphragms_per_box_beam' => 4,
            'thickness_at_diaphragms'           => 0.20,
            'thickness_of_box_beam_end'         => 0.25,
            'thickness_of_wearing_surface'      => 0.08,
            'compressive_strength_28_days'      => 35.00,
            'unit_weight_of_concrete'           => 2400.00,
        ]);

        $sinkNode = SinkNode::create([
            'bridge_id'  => $bridge->id,
            'ip_address' => '192.168.1.100',
            'status'     => 'active',
        ]);

        AccelerometerWirelessSensor::create([
            'bridge_id'        => $bridge->id,
            'sink_node_id'     => $sinkNode->id,
            'hardware_node_id' => 1,
            'name'             => 'Sensor Accelerometer A1',
            'brand_model'      => 'ADXL345',
            'mac_address'      => 'FF:EE:DD:CC:BB:01',
            'type'             => 'wireless',
            'battery_level'    => 90,
            'sampling_rate_hz' => (float) config('shms.dsp.sampling_rate_hz', 200.0),
        ]);

        $this->command?->info('✓ Fresh DB detected: created 1 default bridge, 1 sink node, and 1 sensor.');
    }

    private function hasValidDimensions(Bridge $bridge): bool
    {
        return (float) ($bridge->box_beam_length ?? 0) > 0
            && (float) ($bridge->box_beam_outside_width ?? 0) > 0
            && (float) ($bridge->box_beam_outside_height ?? 0) > 0;
    }

    private function resolveTheoreticalFrequency(StructuralEvaluationService $evaluator, Bridge $bridge): float
    {
        if ($this->hasValidDimensions($bridge)) {
            try {
                return $evaluator->calculateTheoreticalFrequency($bridge)['f_new_hz'];
            } catch (Throwable) {
                // fallback below
            }
        }

        return (float) ($bridge->theoretical_frequency_hz ?? 2.5);
    }

    /**
     * Generate gelombang sinus 512-titik bersih sebagai baseline awal latest_waveform.
     *
     * @return array<int, float>
     */
    private function generateSineWaveform(float $freqHz, float $amplitude, float $fs, int $count = 512): array
    {
        $samples = [];
        for ($i = 0; $i < $count; $i++) {
            $t         = $i / $fs;
            $samples[] = round($amplitude * sin(2.0 * M_PI * $freqHz * $t), 4);
        }

        return $samples;
    }
}
