<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Complete existing schema for IoT Sink Node payload ingestion,
     * DSP vibration metrics, battery monitoring, and NBI 0-9 evaluation history.
     */
    public function up(): void
    {
        Schema::table('sink_nodes', function (Blueprint $table) {
            $table->unsignedBigInteger('last_seq')->nullable()->after('status');
            $table->timestamp('last_seen_at')->nullable()->after('last_seq');
        });

        Schema::table('accelerometer_wireless_sensors', function (Blueprint $table) {
            $table->foreignId('sink_node_id')
                ->nullable()
                ->after('bridge_id')
                ->constrained('sink_nodes')
                ->nullOnDelete();
            $table->unsignedInteger('hardware_node_id')->nullable()->unique()->after('sink_node_id');
            $table->unsignedSmallInteger('battery_level')->nullable()->after('type');
            $table->float('sampling_rate_hz')->nullable()->after('battery_level');
            $table->timestamp('last_recorded_at')->nullable()->after('sampling_rate_hz');

            $table->index(['sink_node_id', 'hardware_node_id'], 'sensors_sink_hardware_idx');
        });

        Schema::table('accelerometer_sensor_data', function (Blueprint $table) {
            $table->float('rms_amplitude')->nullable()->after('amplitude');
            $table->float('peak_to_peak')->nullable()->after('rms_amplitude');
            $table->boolean('truck_vibration_detected')->default(false)->after('peak_to_peak');
        });

        Schema::table('bridges', function (Blueprint $table) {
            $table->float('theoretical_frequency_hz')->nullable()->after('unit_weight_of_concrete');
            $table->float('latest_measured_frequency_hz')->nullable()->after('theoretical_frequency_hz');
            $table->timestamp('last_evaluated_at')->nullable()->after('latest_measured_frequency_hz');
        });

        Schema::create('bridge_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bridge_id')->constrained('bridges')->cascadeOnDelete();
            $table->foreignId('sink_node_id')->nullable()->constrained('sink_nodes')->nullOnDelete();
            $table->float('measured_frequency_hz');
            $table->float('theoretical_frequency_hz');
            $table->float('frequency_ratio');
            $table->float('peak_amplitude')->nullable();
            $table->float('rms_amplitude')->nullable();
            $table->unsignedSmallInteger('nbi_rating');
            $table->string('maintenance_status');
            $table->boolean('truck_activity_detected')->default(false);
            $table->timestamp('evaluated_at')->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bridge_evaluations');

        Schema::table('bridges', function (Blueprint $table) {
            $table->dropColumn([
                'theoretical_frequency_hz',
                'latest_measured_frequency_hz',
                'last_evaluated_at',
            ]);
        });

        Schema::table('accelerometer_sensor_data', function (Blueprint $table) {
            $table->dropColumn([
                'rms_amplitude',
                'peak_to_peak',
                'truck_vibration_detected',
            ]);
        });

        Schema::table('accelerometer_wireless_sensors', function (Blueprint $table) {
            $table->dropIndex('sensors_sink_hardware_idx');
            $table->dropConstrainedForeignId('sink_node_id');
            $table->dropColumn([
                'hardware_node_id',
                'battery_level',
                'sampling_rate_hz',
                'last_recorded_at',
            ]);
        });

        Schema::table('sink_nodes', function (Blueprint $table) {
            $table->dropColumn(['last_seq', 'last_seen_at']);
        });
    }
};
