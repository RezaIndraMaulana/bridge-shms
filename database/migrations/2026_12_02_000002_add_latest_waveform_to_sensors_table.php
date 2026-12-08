<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accelerometer_wireless_sensors', function (Blueprint $table) {
            $table->json('latest_waveform')->nullable()->after('last_recorded_at');
        });
    }

    public function down(): void
    {
        Schema::table('accelerometer_wireless_sensors', function (Blueprint $table) {
            $table->dropColumn('latest_waveform');
        });
    }
};
