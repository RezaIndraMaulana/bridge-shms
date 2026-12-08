<?php

namespace App\Services\Dsp;

use InvalidArgumentException;

/**
 * Pure-PHP Digital Signal Processing pipeline equivalent to jdsp.dev:
 *   1. ADC scaling + DC Offset Removal & Linear Detrending
 *   2. Zero-phase 2nd-order Butterworth Bandpass Filter (Cascaded HP + LP)
 *   3. Time-domain vibration & truck excitation metrics (RMS, Peak, Peak-to-Peak, Crest Factor)
 *   4. Windowing (Hann / Hamming / Rectangular) with coherent gain correction
 *   5. 512-point Cooley-Tukey Radix-2 FFT + Parabolic Peak-Picking
 */
class SignalProcessorService
{
    /**
     * Process a time-domain vibration sample array through the full DSP pipeline.
     *
     * @param  array<int, int|float>  $rawSamples
     * @return array{
     *   dominant_frequency_hz: float,
     *   peak_amplitude: float,
     *   spectral_peak_amplitude: float,
     *   rms_amplitude: float,
     *   peak_to_peak: float,
     *   crest_factor: float,
     *   truck_vibration_detected: bool,
     *   sampling_rate_hz: float,
     *   fft_size: int,
     *   top_peaks: array<int, array{frequency_hz: float, amplitude: float}>
     * }
     */
    public function process(
        array $rawSamples,
        ?float $samplingRateHz = null,
        ?float $lowCutHz = null,
        ?float $highCutHz = null,
        ?float $scaleFactor = null,
        ?string $windowType = null
    ): array {
        if (count($rawSamples) < 16) {
            throw new InvalidArgumentException('AcceleroData must contain at least 16 samples for FFT processing.');
        }

        $fs         = $samplingRateHz ?? (float) $this->cfg('shms.dsp.sampling_rate_hz', 200.0);
        $fftSize    = (int) $this->cfg('shms.dsp.fft_size', 512);
        $lowHz      = $lowCutHz ?? (float) $this->cfg('shms.dsp.bandpass.low_hz', 0.5);
        $highHz     = $highCutHz ?? (float) $this->cfg('shms.dsp.bandpass.high_hz', 25.0);
        $scale      = $scaleFactor ?? (float) $this->cfg('shms.dsp.adc_scale_factor', 1.0);
        $windowKind = $windowType ?? (string) $this->cfg('shms.dsp.window', 'hann');

        if ($fs <= 0) {
            throw new InvalidArgumentException('Sampling rate must be positive.');
        }

        // Guard Nyquist limit
        $nyquist = $fs / 2.0;
        $highHz  = min($highHz, $nyquist * 0.95);
        $lowHz   = max(0.05, min($lowHz, $highHz * 0.8));

        // 1. Scale raw ADC samples & normalize to exact FFT length
        $samples = array_map(static fn ($v) => ((float) $v) * $scale, array_values($rawSamples));
        if (count($samples) > $fftSize) {
            $samples = array_slice($samples, 0, $fftSize);
        }

        // 2. DC Offset Removal + Linear Detrending (before any zero-padding)
        $detrended = $this->detrend($samples);

        // Zero-pad if fewer than fftSize (preserving zero baseline)
        $activeCount = count($detrended);
        if ($activeCount < $fftSize) {
            $detrended = array_pad($detrended, $fftSize, 0.0);
        }

        // 3. Zero-phase Butterworth Bandpass Filtering [lowHz, highHz]
        $filtered = $this->bandpassFilter($detrended, $fs, $lowHz, $highHz);

        // 4. Time-domain metrics on active segment
        $activeFiltered = array_slice($filtered, 0, $activeCount);
        $metrics        = $this->computeTimeDomainMetrics($activeFiltered);

        // 5. Windowing with coherent gain compensation
        [$windowed, $coherentGain] = $this->applyWindow($filtered, $windowKind);

        // 6. 512-point Cooley-Tukey Radix-2 FFT + Peak-Picking in [lowHz, highHz]
        [$re, $im] = $this->fftRadix2($windowed);

        $half       = intdiv($fftSize, 2);
        $magnitudes = [];
        $kMin       = max(1, (int) floor(($lowHz * $fftSize) / $fs));
        $kMax       = min($half - 1, (int) ceil(($highHz * $fftSize) / $fs));

        for ($k = 0; $k < $half; $k++) {
            $magnitudes[$k] = (2.0 / ($fftSize * $coherentGain)) * hypot($re[$k], $im[$k]);
        }

        $peakBin   = $kMin;
        $peakMag   = -1.0;
        $localPeaks = [];

        for ($k = $kMin; $k <= $kMax; $k++) {
            $mag = $magnitudes[$k];
            if ($mag > $peakMag) {
                $peakMag = $mag;
                $peakBin = $k;
            }

            if ($k > $kMin && $k < $kMax && $mag >= $magnitudes[$k - 1] && $mag >= $magnitudes[$k + 1]) {
                $localPeaks[] = [
                    'bin'          => $k,
                    'frequency_hz' => round($this->parabolicFrequency($magnitudes, $k, $fs, $fftSize), 4),
                    'amplitude'    => round($mag, 6),
                ];
            }
        }

        usort($localPeaks, static fn ($a, $b) => $b['amplitude'] <=> $a['amplitude']);
        $topPeaks = array_map(
            static fn ($p) => ['frequency_hz' => $p['frequency_hz'], 'amplitude' => $p['amplitude']],
            array_slice($localPeaks, 0, 3)
        );

        $dominantFreq = $peakMag > 0
            ? $this->parabolicFrequency($magnitudes, $peakBin, $fs, $fftSize)
            : 0.0;

        return [
            'dominant_frequency_hz'    => round($dominantFreq, 4),
            'peak_amplitude'           => round($metrics['peak_amplitude'], 6),
            'spectral_peak_amplitude'  => round(max(0.0, $peakMag), 6),
            'rms_amplitude'            => round($metrics['rms_amplitude'], 6),
            'peak_to_peak'             => round($metrics['peak_to_peak'], 6),
            'crest_factor'             => round($metrics['crest_factor'], 4),
            'truck_vibration_detected' => $metrics['truck_vibration_detected'],
            'sampling_rate_hz'         => $fs,
            'fft_size'                 => $fftSize,
            'top_peaks'                => $topPeaks,
            'filtered_samples'         => array_map(static fn ($v) => round($v, 4), $activeFiltered),
        ];
    }

    /**
     * Remove DC offset (mean) and linear drift using ordinary least squares.
     *
     * @param  array<int, float>  $x
     * @return array<int, float>
     */
    public function detrend(array $x): array
    {
        $n = count($x);
        if ($n < 2) {
            return [0.0];
        }

        $sumX  = 0.0;
        $sumY  = 0.0;
        $sumXY = 0.0;
        $sumXX = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $sumX  += $i;
            $sumY  += $x[$i];
            $sumXY += $i * $x[$i];
            $sumXX += $i * $i;
        }

        $denom = ($n * $sumXX) - ($sumX * $sumX);
        if (abs($denom) < 1e-12) {
            $mean = $sumY / $n;
            return array_map(static fn ($v) => $v - $mean, $x);
        }

        $slope     = (($n * $sumXY) - ($sumX * $sumY)) / $denom;
        $intercept = ($sumY - ($slope * $sumX)) / $n;

        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[$i] = $x[$i] - ($intercept + ($slope * $i));
        }

        return $out;
    }

    /**
     * Zero-phase (forward + backward) 2nd-order Butterworth bandpass filter
     * implemented as cascaded High-Pass and Low-Pass biquad filters.
     *
     * @param  array<int, float>  $signal
     * @return array<int, float>
     */
    public function bandpassFilter(array $signal, float $fs, float $lowHz, float $highHz): array
    {
        $hpCoeffs = $this->butterworthBiquadCoefficients('highpass', $lowHz, $fs);
        $lpCoeffs = $this->butterworthBiquadCoefficients('lowpass', $highHz, $fs);

        $hpFiltered = $this->zeroPhaseBiquad($signal, $hpCoeffs);

        return $this->zeroPhaseBiquad($hpFiltered, $lpCoeffs);
    }

    /**
     * Apply window function and return [windowed_signal, coherent_gain].
     *
     * @param  array<int, float>  $signal
     * @return array{0: array<int, float>, 1: float}
     */
    public function applyWindow(array $signal, string $type = 'hann'): array
    {
        $n = count($signal);
        if ($n <= 1) {
            return [$signal, 1.0];
        }

        $windowed = [];
        $sumW     = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $w = match ($type) {
                'hann'    => 0.5 * (1.0 - cos((2.0 * M_PI * $i) / ($n - 1))),
                'hamming' => 0.54 - (0.46 * cos((2.0 * M_PI * $i) / ($n - 1))),
                default   => 1.0,
            };
            $windowed[$i] = $signal[$i] * $w;
            $sumW        += $w;
        }

        $coherentGain = max($sumW / $n, 1e-12);

        return [$windowed, $coherentGain];
    }

    /**
     * Iterative Cooley-Tukey Radix-2 FFT.
     *
     * @param  array<int, float>  $realInput  Length must be a power of 2
     * @return array{0: array<int, float>, 1: array<int, float>}
     */
    public function fftRadix2(array $realInput): array
    {
        $n = count($realInput);
        if ($n <= 0 || ($n & ($n - 1)) !== 0) {
            throw new InvalidArgumentException("FFT input length ({$n}) must be a power of 2.");
        }

        $re = array_values($realInput);
        $im = array_fill(0, $n, 0.0);

        // Bit-reversal permutation
        $j = 0;
        for ($i = 1; $i < $n; $i++) {
            $bit = $n >> 1;
            while (($j & $bit) !== 0) {
                $j  ^= $bit;
                $bit >>= 1;
            }
            $j ^= $bit;

            if ($i < $j) {
                [$re[$i], $re[$j]] = [$re[$j], $re[$i]];
            }
        }

        // Butterfly stages
        for ($len = 2; $len <= $n; $len <<= 1) {
            $halfLen = $len >> 1;
            $ang     = -2.0 * M_PI / $len;
            $wStepRe = cos($ang);
            $wStepIm = sin($ang);

            for ($i = 0; $i < $n; $i += $len) {
                $wRe = 1.0;
                $wIm = 0.0;

                for ($k = 0; $k < $halfLen; $k++) {
                    $idx1 = $i + $k;
                    $idx2 = $idx1 + $halfLen;

                    $tRe = ($re[$idx2] * $wRe) - ($im[$idx2] * $wIm);
                    $tIm = ($re[$idx2] * $wIm) + ($im[$idx2] * $wRe);

                    $re[$idx2] = $re[$idx1] - $tRe;
                    $im[$idx2] = $im[$idx1] - $tIm;
                    $re[$idx1] += $tRe;
                    $im[$idx1] += $tIm;

                    $nextWRe = ($wRe * $wStepRe) - ($wIm * $wStepIm);
                    $wIm     = ($wRe * $wStepIm) + ($wIm * $wStepRe);
                    $wRe     = $nextWRe;
                }
            }
        }

        return [$re, $im];
    }

    /**
     * Sub-bin parabolic frequency interpolation around peak bin.
     *
     * @param  array<int, float>  $magnitudes
     */
    private function parabolicFrequency(array $magnitudes, int $k, float $fs, int $fftSize): float
    {
        $maxBin = count($magnitudes) - 1;
        if ($k <= 1 || $k >= $maxBin) {
            return ($k * $fs) / $fftSize;
        }

        $alpha = $magnitudes[$k - 1];
        $beta  = $magnitudes[$k];
        $gamma = $magnitudes[$k + 1];
        $denom = $alpha - (2.0 * $beta) + $gamma;

        if (abs($denom) < 1e-12) {
            return ($k * $fs) / $fftSize;
        }

        $delta = max(-0.5, min(0.5, 0.5 * (($alpha - $gamma) / $denom)));

        return (($k + $delta) * $fs) / $fftSize;
    }

    /**
     * Compute RMS, peak amplitude, peak-to-peak, crest factor, and vehicle trigger.
     *
     * @param  array<int, float>  $signal
     */
    private function computeTimeDomainMetrics(array $signal): array
    {
        $n = count($signal);
        if ($n === 0) {
            return [
                'peak_amplitude'           => 0.0,
                'rms_amplitude'            => 0.0,
                'peak_to_peak'             => 0.0,
                'crest_factor'             => 0.0,
                'truck_vibration_detected' => false,
            ];
        }

        $sumSq = 0.0;
        $minV  = $signal[0];
        $maxV  = $signal[0];
        $peak  = 0.0;

        foreach ($signal as $v) {
            $sumSq += $v * $v;
            if ($v < $minV) {
                $minV = $v;
            }
            if ($v > $maxV) {
                $maxV = $v;
            }
            $absV = abs($v);
            if ($absV > $peak) {
                $peak = $absV;
            }
        }

        $rms        = sqrt($sumSq / $n);
        $peakToPeak = $maxV - $minV;
        $crest      = $rms > 1e-12 ? ($peak / $rms) : 0.0;

        $rmsThresh   = (float) $this->cfg('shms.truck_detection.rms_threshold', 50.0);
        $peakThresh  = (float) $this->cfg('shms.truck_detection.peak_threshold', 120.0);
        $crestThresh = (float) $this->cfg('shms.truck_detection.crest_factor_threshold', 3.5);

        $truckDetected = ($rms >= $rmsThresh)
            || ($peak >= $peakThresh)
            || ($crest >= $crestThresh && $rms >= ($rmsThresh * 0.5));

        return [
            'peak_amplitude'           => $peak,
            'rms_amplitude'            => $rms,
            'peak_to_peak'             => $peakToPeak,
            'crest_factor'             => $crest,
            'truck_vibration_detected' => $truckDetected,
        ];
    }

    /**
     * Normalized 2nd-order Butterworth biquad coefficients (Q = 1/sqrt(2)).
     *
     * @return array{b0: float, b1: float, b2: float, a1: float, a2: float}
     */
    private function butterworthBiquadCoefficients(string $mode, float $cutoffHz, float $fs): array
    {
        $omega = (2.0 * M_PI * $cutoffHz) / $fs;
        $cosW  = cos($omega);
        $sinW  = sin($omega);
        $alpha = $sinW / M_SQRT2; // Q = 1 / sqrt(2)

        if ($mode === 'highpass') {
            $b0 = (1.0 + $cosW) / 2.0;
            $b1 = -(1.0 + $cosW);
            $b2 = (1.0 + $cosW) / 2.0;
        } else {
            $b0 = (1.0 - $cosW) / 2.0;
            $b1 = 1.0 - $cosW;
            $b2 = (1.0 - $cosW) / 2.0;
        }

        $a0 = 1.0 + $alpha;
        $a1 = -2.0 * $cosW;
        $a2 = 1.0 - $alpha;

        return [
            'b0' => $b0 / $a0,
            'b1' => $b1 / $a0,
            'b2' => $b2 / $a0,
            'a1' => $a1 / $a0,
            'a2' => $a2 / $a0,
        ];
    }

    /**
     * Zero-phase biquad filter (forward + reverse pass with pad reflection).
     *
     * @param  array<int, float>  $x
     * @param  array{b0: float, b1: float, b2: float, a1: float, a2: float}  $c
     * @return array<int, float>
     */
    private function zeroPhaseBiquad(array $x, array $c): array
    {
        $n = count($x);
        if ($n < 4) {
            return $x;
        }

        // Reflect 12 edge samples to minimize startup/end transients
        $pad    = min(12, $n - 1);
        $padded = [];
        for ($i = $pad; $i >= 1; $i--) {
            $padded[] = (2.0 * $x[0]) - $x[$i];
        }
        foreach ($x as $val) {
            $padded[] = $val;
        }
        for ($i = 1; $i <= $pad; $i++) {
            $padded[] = (2.0 * $x[$n - 1]) - $x[$n - 1 - $i];
        }

        $forward  = $this->runBiquad($padded, $c);
        $reversed = $this->runBiquad(array_reverse($forward), $c);
        $restored = array_reverse($reversed);

        return array_slice($restored, $pad, $n);
    }

    /**
     * Direct Form II Transposed biquad pass.
     *
     * @param  array<int, float>  $x
     * @param  array{b0: float, b1: float, b2: float, a1: float, a2: float}  $c
     * @return array<int, float>
     */
    private function runBiquad(array $x, array $c): array
    {
        $y  = [];
        $z1 = 0.0;
        $z2 = 0.0;

        foreach ($x as $i => $xi) {
            $yi    = ($c['b0'] * $xi) + $z1;
            $z1    = ($c['b1'] * $xi) - ($c['a1'] * $yi) + $z2;
            $z2    = ($c['b2'] * $xi) - ($c['a2'] * $yi);
            $y[$i] = $yi;
        }

        return $y;
    }

    private function cfg(string $key, mixed $default): mixed
    {
        return (function_exists('app') && app()->bound('config'))
            ? config($key, $default)
            : $default;
    }
}
