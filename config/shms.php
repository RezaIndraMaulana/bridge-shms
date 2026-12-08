<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Digital Signal Processing (DSP) Configuration
    |--------------------------------------------------------------------------
    */
    'dsp' => [
        // Default sensor sampling rate in Hz (used when sensor.sampling_rate_hz is null)
        'sampling_rate_hz' => (float) env('SHMS_SAMPLING_RATE_HZ', 200.0),

        // Expected FFT window size (power of 2)
        'fft_size' => (int) env('SHMS_FFT_SIZE', 512),

        // Bandpass filter cutoff frequencies (Hz) for bridge modal frequencies
        'bandpass' => [
            'low_hz'  => (float) env('SHMS_BANDPASS_LOW_HZ', 0.5),
            'high_hz' => (float) env('SHMS_BANDPASS_HIGH_HZ', 25.0),
        ],

        // Scale factor applied to raw AcceleroData integers/floats before DSP (e.g., ADC -> in/s² or g)
        'adc_scale_factor' => (float) env('SHMS_ADC_SCALE_FACTOR', 1.0),

        // Window type: 'hann' | 'hamming' | 'rectangular'
        'window' => env('SHMS_DSP_WINDOW', 'hann'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Real-time Vehicle / Truck Vibration Detection Thresholds
    |--------------------------------------------------------------------------
    */
    'truck_detection' => [
        // RMS amplitude threshold (post-bandpass, scaled) indicating heavy vehicle excitation
        'rms_threshold'          => (float) env('SHMS_TRUCK_RMS_THRESHOLD', 50.0),
        // Peak amplitude threshold indicating heavy vehicle excitation
        'peak_threshold'         => (float) env('SHMS_TRUCK_PEAK_THRESHOLD', 120.0),
        // Crest factor (peak / RMS) minimum when combined with moderate amplitude
        'crest_factor_threshold' => (float) env('SHMS_TRUCK_CREST_THRESHOLD', 3.5),
        // Seconds around sensor timestamp to correlate with CameraData truck_detected
        'camera_window_seconds'  => (int) env('SHMS_CAMERA_CORRELATION_WINDOW', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | ODOT / NBI Condition Rating (0-9) Configuration
    |--------------------------------------------------------------------------
    | Maps frequency ratio (f_measured / f_new) to NBI Condition Rating 0-9.
    */
    'nbi' => [
        // Minimum acceptable ratio for each NBI condition rating (sorted high -> low)
        'thresholds' => [
            9 => ['min_ratio' => 0.98, 'status' => 'Excellent Condition'],
            8 => ['min_ratio' => 0.94, 'status' => 'Very Good Condition'],
            7 => ['min_ratio' => 0.88, 'status' => 'Good Condition'],
            6 => ['min_ratio' => 0.80, 'status' => 'Satisfactory Condition'],
            5 => ['min_ratio' => 0.72, 'status' => 'Fair - Preventive Maintenance'],
            4 => ['min_ratio' => 0.62, 'status' => 'Poor - Corrective Action Needed'],
            3 => ['min_ratio' => 0.50, 'status' => 'Serious - Major Repair Needed'],
            2 => ['min_ratio' => 0.35, 'status' => 'Critical Condition'],
            1 => ['min_ratio' => 0.20, 'status' => 'Imminent Failure'],
            0 => ['min_ratio' => 0.00, 'status' => 'Failed Condition'],
        ],
    ],
];
