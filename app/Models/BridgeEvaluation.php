<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BridgeEvaluation extends Model
{
    protected $fillable = [
        'bridge_id',
        'sink_node_id',
        'measured_frequency_hz',
        'theoretical_frequency_hz',
        'frequency_ratio',
        'peak_amplitude',
        'rms_amplitude',
        'nbi_rating',
        'maintenance_status',
        'truck_activity_detected',
        'evaluated_at',
    ];

    protected $casts = [
        'measured_frequency_hz'    => 'float',
        'theoretical_frequency_hz' => 'float',
        'frequency_ratio'          => 'float',
        'peak_amplitude'           => 'float',
        'rms_amplitude'            => 'float',
        'nbi_rating'               => 'integer',
        'truck_activity_detected'  => 'boolean',
        'evaluated_at'             => 'datetime',
    ];

    public function bridge(): BelongsTo
    {
        return $this->belongsTo(Bridge::class);
    }

    public function sinkNode(): BelongsTo
    {
        return $this->belongsTo(SinkNode::class);
    }
}
