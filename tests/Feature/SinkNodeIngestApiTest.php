<?php

namespace Tests\Feature;

use App\Models\AccelerometerSensorData;
use App\Models\AccelerometerWirelessSensor;
use App\Models\Bridge;
use App\Models\BridgeEvaluation;
use App\Models\SinkNode;
use App\Models\User;
use App\Services\Shms\StructuralEvaluationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SinkNodeIngestApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_sink_node_ingest_runs_dsp_and_updates_bridge_nbi_rating(): void
    {
        $user = User::factory()->create(['role' => 'superadmin']);
        Sanctum::actingAs($user);

        $countryId = DB::table('countries')->insertGetId(['iso_code' => 'ID', 'name' => 'Indonesia', 'created_at' => now(), 'updated_at' => now()]);
        $provId    = DB::table('provinces')->insertGetId(['country_id' => $countryId, 'name' => 'DKI Jakarta', 'created_at' => now(), 'updated_at' => now()]);
        $cityId    = DB::table('cities')->insertGetId(['province_id' => $provId, 'name' => 'Jakarta Selatan', 'created_at' => now(), 'updated_at' => now()]);

        $bridge = Bridge::create([
            'city_id'                           => $cityId,
            'name'                              => 'Jembatan Uji DSP',
            'latitude'                          => -6.2262,
            'longitude'                         => 106.8097,
            'rating'                            => 8,
            'maintenance_status'                => 'Good Condition',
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

        $sinkNode = SinkNode::create([
            'bridge_id'  => $bridge->id,
            'ip_address' => '192.168.1.100',
            'status'     => 'active',
        ]);

        $sensor = AccelerometerWirelessSensor::create([
            'bridge_id'        => $bridge->id,
            'sink_node_id'     => $sinkNode->id,
            'hardware_node_id' => 1,
            'name'             => 'Node 1',
            'mac_address'      => 'AA:BB:CC:DD:EE:99',
            'sampling_rate_hz' => 200.0,
        ]);

        // Calculate theoretical f_new and inject a synthetic signal at 96% of f_new (NBI Rating 8)
        $fNew       = app(StructuralEvaluationService::class)->calculateTheoreticalFrequency($bridge)['f_new_hz'];
        $targetFreq = $fNew * 0.96;
        $samples    = [];
        for ($i = 0; $i < 512; $i++) {
            $samples[] = (int) round(1000 + 180 * sin(2.0 * M_PI * $targetFreq * ($i / 200.0)));
        }

        $payload = [
            'sink_node_id' => $sinkNode->id,
            'DateTime'     => '2026-11-26;13:36:05:500',
            'Seq'          => 1234,
            'Nsensor'      => [
                [
                    'ID'           => 1,
                    'DateTime'     => '2026-11-26;13:36:05:123',
                    'AcceleroData' => $samples,
                    'BateryLevel'  => 87,
                ],
            ],
        ];

        $response = $this->postJson('/api/sink-nodes/ingest', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.seq', 1234)
            ->assertJsonPath('data.processed_sensors.0.sensor_id', $sensor->id)
            ->assertJsonPath('data.processed_sensors.0.battery_level', 87)
            ->assertJsonPath('data.processed_sensors.0.truck_activity_detected', true)
            ->assertJsonPath('data.bridge_evaluations.0.nbi_rating', 8);

        $this->assertEquals(87, $sensor->fresh()->battery_level);
        $this->assertCount(512, $sensor->fresh()->latest_waveform['samples']);
        $this->assertEquals(1234, $sinkNode->fresh()->last_seq);
        $this->assertEquals(1, AccelerometerSensorData::count());
        $this->assertEquals(1, BridgeEvaluation::count());
        $this->assertEquals(8, $bridge->fresh()->rating);

        // Verify web dashboard & live telemetry JSON endpoint reflect real waveform, battery & truck event
        $this->actingAs($user)
            ->get("/dashboard/bridges/{$bridge->id}")
            ->assertStatus(200)
            ->assertSee('Heavy Vehicle / Truck Activity Monitor');

        $this->actingAs($user)
            ->getJson("/dashboard/bridges/{$bridge->id}/telemetry")
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('sensorsSummary.0.battery_level', 87)
            ->assertJsonPath('perSensorTimeDomain.0.is_real_waveform', true)
            ->assertJsonCount(512, 'perSensorTimeDomain.0.data')
            ->assertJsonCount(1, 'truckDetection.events');

        // Verify GET /api/bridges/{id}/evaluations and POST /api/bridges/{id}/evaluate
        $this->getJson("/api/bridges/{$bridge->id}/evaluations")
            ->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.bridge.rating', 8)
            ->assertJsonStructure(['data' => ['structural_model' => ['f_new_hz', 'ec_psi', 'imperial'], 'evaluations']]);

        $this->postJson("/api/bridges/{$bridge->id}/evaluate", [
            'measured_frequency_hz'   => $fNew * 0.75,
            'truck_activity_detected' => false,
        ])
            ->assertStatus(201)
            ->assertJsonPath('data.evaluation.nbi_rating', 5);
    }

    public function test_sink_node_ingest_accepts_exact_minimal_hardware_payload_without_sink_node_id(): void
    {
        $user = User::factory()->create(['role' => 'superadmin']);
        Sanctum::actingAs($user);

        $countryId = DB::table('countries')->insertGetId(['iso_code' => 'ID', 'name' => 'Indonesia', 'created_at' => now(), 'updated_at' => now()]);
        $provId    = DB::table('provinces')->insertGetId(['country_id' => $countryId, 'name' => 'Jawa Barat', 'created_at' => now(), 'updated_at' => now()]);
        $cityId    = DB::table('cities')->insertGetId(['province_id' => $provId, 'name' => 'Bandung', 'created_at' => now(), 'updated_at' => now()]);

        $bridge = Bridge::create([
            'city_id'                           => $cityId,
            'name'                              => 'Jembatan Pasupati Uji',
            'latitude'                          => -6.8946,
            'longitude'                         => 107.6076,
            'rating'                            => 8,
            'maintenance_status'                => 'Good Condition',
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

        $sinkNode = SinkNode::create([
            'bridge_id'  => $bridge->id,
            'ip_address' => '10.10.10.50', // Different from request IP
            'status'     => 'active',
        ]);

        $sensor = AccelerometerWirelessSensor::create([
            'bridge_id'        => $bridge->id,
            'sink_node_id'     => $sinkNode->id,
            'hardware_node_id' => 4,
            'name'             => 'Node 4',
            'mac_address'      => 'AA:BB:CC:DD:EE:04',
            'sampling_rate_hz' => 200.0,
        ]);

        $fNew       = app(StructuralEvaluationService::class)->calculateTheoreticalFrequency($bridge)['f_new_hz'];
        $targetFreq = $fNew * 1.02;
        $samples    = [];
        for ($i = 0; $i < 512; $i++) {
            $samples[] = (int) round(200 + 30 * sin(2.0 * M_PI * $targetFreq * ($i / 200.0)));
        }

        // Exact minimal hardware contract (no sink_node_id, no ip_address)
        $response = $this->postJson('/api/sink-nodes/ingest', [
            'DateTime' => '2026-11-26;13:36:05:500',
            'Seq'      => 5678,
            'Nsensor'  => [
                [
                    'ID'           => 4,
                    'DateTime'     => '2026-11-26;13:36:05:123',
                    'AcceleroData' => $samples,
                    'BateryLevel'  => 92,
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.sink_node_id', $sinkNode->id)
            ->assertJsonPath('data.seq', 5678)
            ->assertJsonPath('data.processed_sensors.0.sensor_id', $sensor->id)
            ->assertJsonPath('data.bridge_evaluations.0.nbi_rating', 9);

        $this->assertEquals(5678, $sinkNode->fresh()->last_seq);
        $this->assertEquals(92, $sensor->fresh()->battery_level);
    }
}
