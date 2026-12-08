<?php

namespace Tests\Unit;

use App\Services\Dsp\SignalProcessorService;
use PHPUnit\Framework\TestCase;

class SignalProcessorServiceTest extends TestCase
{
    private SignalProcessorService $dsp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dsp = new SignalProcessorService();
    }

    public function test_it_removes_dc_offset_bandpasses_and_recovers_dominant_frequency(): void
    {
        // Generate 512 samples at fs = 200 Hz:
        //   DC offset = +1500
        //   Linear drift = +0.5 * i
        //   Bridge modal tone = 4.30 Hz (amp = 100)
        //   High-frequency electrical noise = 65 Hz (amp = 250 -> suppressed by 25 Hz LP)
        $fs = 200.0;
        $n  = 512;
        $samples = [];

        for ($i = 0; $i < $n; $i++) {
            $t = $i / $fs;
            $samples[] = 1500.0
                + (0.5 * $i)
                + (100.0 * sin(2.0 * M_PI * 4.30 * $t))
                + (250.0 * sin(2.0 * M_PI * 65.0 * $t));
        }

        $result = $this->dsp->process($samples, $fs, 0.5, 25.0, 1.0, 'hann');

        $this->assertEqualsWithDelta(4.30, $result['dominant_frequency_hz'], 0.25);
        $this->assertEquals(512, $result['fft_size']);
        $this->assertEquals(200.0, $result['sampling_rate_hz']);
        // 4.30 Hz spectral peak should match ~100 amplitude; 1500 DC + 65 Hz (250) noise suppressed
        $this->assertEqualsWithDelta(100.0, $result['spectral_peak_amplitude'], 15.0);
        $this->assertEqualsWithDelta(70.7, $result['rms_amplitude'], 15.0);
        $this->assertLessThan(160.0, $result['peak_amplitude']);
        $this->assertGreaterThan(80.0, $result['peak_amplitude']);
    }

    public function test_it_flags_truck_vibration_when_threshold_exceeded(): void
    {
        $fs      = 200.0;
        $samples = [];
        for ($i = 0; $i < 512; $i++) {
            $samples[] = 200.0 * sin(2.0 * M_PI * 3.5 * ($i / $fs));
        }

        $result = $this->dsp->process($samples, $fs, 0.5, 25.0, 1.0, 'hann');

        $this->assertTrue($result['truck_vibration_detected']);
        $this->assertGreaterThan(100.0, $result['rms_amplitude']);
    }
}
