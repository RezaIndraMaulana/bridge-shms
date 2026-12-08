<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccelerometerWirelessSensor extends Model
{
    protected $fillable = [
        'bridge_id',
        'sink_node_id',
        'hardware_node_id',
        'brand_model',
        'mac_address',
        'name',
        'type',
        'battery_level',
        'sampling_rate_hz',
        'last_recorded_at',
        'latest_waveform',
    ];

    protected $casts = [
        'hardware_node_id' => 'integer',
        'battery_level'    => 'integer',
        'sampling_rate_hz' => 'float',
        'last_recorded_at' => 'datetime',
        'latest_waveform'  => 'array',
    ];

    public function bridge(): BelongsTo
    {
        return $this->belongsTo(Bridge::class);
    }

    public function sinkNode(): BelongsTo
    {
        return $this->belongsTo(SinkNode::class);
    }

    public function sensorData(): HasMany
    {
        return $this->hasMany(AccelerometerSensorData::class);
    }

    public function latestData()
    {
        return $this->hasOne(AccelerometerSensorData::class)->latestOfMany('recorded_at');
    }
}
