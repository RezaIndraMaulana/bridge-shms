<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccelerometerWirelessSensor;
use Illuminate\Http\Request;

class AccelerometerSensorController extends Controller
{
    /** GET /api/accelerometer-sensors */
    public function index()
    {
        $sensors = AccelerometerWirelessSensor::with(['bridge:id,name', 'sinkNode:id,ip_address,status'])
            ->orderBy('id')
            ->get();

        return response()->json([
            'status'  => 'success',
            'message' => 'Accelerometer sensors retrieved.',
            'data'    => $sensors,
        ]);
    }

    /** POST /api/accelerometer-sensors */
    public function store(Request $request)
    {
        $data = $request->validate([
            'bridge_id'        => 'required|integer|exists:bridges,id',
            'sink_node_id'     => 'nullable|integer|exists:sink_nodes,id',
            'hardware_node_id' => 'nullable|integer|min:1|unique:accelerometer_wireless_sensors,hardware_node_id',
            'name'             => 'required|string|max:255',
            'brand_model'      => 'nullable|string|max:255',
            'mac_address'      => 'required|string|max:255|unique:accelerometer_wireless_sensors,mac_address',
            'type'             => 'nullable|string|max:255',
            'battery_level'    => 'nullable|integer|min:0|max:100',
            'sampling_rate_hz' => 'nullable|numeric|min:1|max:5000',
        ]);

        $sensor = AccelerometerWirelessSensor::create($data);

        return response()->json([
            'status'  => 'success',
            'message' => 'Accelerometer sensor created.',
            'data'    => $sensor->load(['bridge:id,name', 'sinkNode:id,ip_address,status']),
        ], 201);
    }

    /** GET /api/accelerometer-sensors/{id} */
    public function show(int $id)
    {
        $sensor = AccelerometerWirelessSensor::with(['bridge:id,name', 'sinkNode:id,ip_address,status', 'latestData'])->findOrFail($id);

        return response()->json([
            'status'  => 'success',
            'message' => 'Sensor detail.',
            'data'    => $sensor,
        ]);
    }

    /** PUT /api/accelerometer-sensors/{id} */
    public function update(Request $request, int $id)
    {
        $sensor = AccelerometerWirelessSensor::findOrFail($id);

        $data = $request->validate([
            'bridge_id'        => 'sometimes|integer|exists:bridges,id',
            'sink_node_id'     => 'nullable|integer|exists:sink_nodes,id',
            'hardware_node_id' => 'nullable|integer|min:1|unique:accelerometer_wireless_sensors,hardware_node_id,' . $id,
            'name'             => 'sometimes|string|max:255',
            'brand_model'      => 'nullable|string|max:255',
            'mac_address'      => 'sometimes|string|max:255|unique:accelerometer_wireless_sensors,mac_address,' . $id,
            'type'             => 'nullable|string|max:255',
            'battery_level'    => 'nullable|integer|min:0|max:100',
            'sampling_rate_hz' => 'nullable|numeric|min:1|max:5000',
        ]);

        $sensor->update($data);

        return response()->json([
            'status'  => 'success',
            'message' => 'Sensor updated.',
            'data'    => $sensor->fresh(['bridge:id,name', 'sinkNode:id,ip_address,status']),
        ]);
    }

    /** DELETE /api/accelerometer-sensors/{id} */
    public function destroy(int $id)
    {
        $sensor = AccelerometerWirelessSensor::findOrFail($id);
        $sensor->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Sensor deleted.',
            'data'    => null,
        ]);
    }
}
