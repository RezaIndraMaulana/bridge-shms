<x-app-layout>
    <x-slot name="pageTitle">{{ $bridge->name }}</x-slot>

    {{-- Top Navigation & Live Telemetry Bar --}}
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <a href="{{ route('dashboard') }}"
           class="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-blue-600 transition-colors">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/>
            </svg>
            Back to Dashboard
        </a>

        <div class="flex flex-wrap items-center gap-2.5 text-xs">
            {{-- Sink Node Badge --}}
            @if($sinkNodeSummary)
            <div id="sink-node-badge" class="inline-flex items-center gap-2 bg-white border border-gray-200 rounded-lg px-3 py-1.5 shadow-sm">
                <span class="w-2 h-2 rounded-full {{ $sinkNodeSummary['status'] === 'active' ? 'bg-green-500 animate-pulse' : 'bg-gray-400' }}"></span>
                <span class="font-semibold text-gray-700">Sink Node #{{ $sinkNodeSummary['id'] }}</span>
                @if($sinkNodeSummary['ip_address'])
                    <span class="font-mono text-gray-400">{{ $sinkNodeSummary['ip_address'] }}</span>
                @endif
                <span class="text-gray-300">|</span>
                <span class="text-gray-500">Seq: <b id="sink-seq" class="font-mono text-gray-800">{{ $sinkNodeSummary['last_seq'] ?? '—' }}</b></span>
            </div>
            @endif

            {{-- Live Polling Toggle --}}
            <button type="button" id="live-toggle-btn"
                    class="inline-flex items-center gap-2 bg-emerald-50 border border-emerald-200 text-emerald-700 font-semibold rounded-lg px-3 py-1.5 shadow-sm hover:bg-emerald-100 transition">
                <span id="live-dot" class="w-2 h-2 rounded-full bg-emerald-500 animate-ping"></span>
                <span id="live-label">Live Polling (5s): ON</span>
            </button>
            <span id="last-sync-text" class="text-gray-400 font-mono">Synced</span>
        </div>
    </div>

    {{-- =========================================================
         HERO: Photo + Rating + History Rating
    ========================================================= --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6 overflow-hidden">
        <div class="grid grid-cols-1 lg:grid-cols-5 gap-0">

            {{-- Left: Bridge Photo --}}
            <div class="lg:col-span-3">
                @if($bridge->photo_url)
                    <img src="{{ asset('storage/' . $bridge->photo_url) }}"
                         alt="{{ $bridge->name }}"
                         class="w-full h-72 lg:h-full object-cover"
                         onerror="this.src='https://placehold.co/800x500/1e293b/ffffff?text=No+Photo'">
                @else
                    <div class="w-full h-72 lg:h-full bg-slate-800 flex items-center justify-center">
                        <span class="text-slate-400 text-sm">No Photo Available</span>
                    </div>
                @endif
            </div>

            {{-- Right: Rating + History --}}
            <div class="lg:col-span-2 flex flex-col p-6 gap-5">

                {{-- Rating Box --}}
                <div class="text-center border border-gray-100 rounded-xl p-5">
                    <p class="text-sm text-gray-500 font-medium mb-1">NBI Condition Rating (0–9)</p>
                    @php $r = $bridge->rating ?? 0; @endphp
                    <p id="bridge-rating-val" class="text-7xl font-black leading-none
                        {{ $r >= 7 ? 'text-green-500' : ($r >= 5 ? 'text-amber-500' : 'text-red-500') }}">
                        {{ $r }}
                    </p>
                    <p id="bridge-status-val" class="text-sm font-semibold mt-2
                        {{ str_contains(strtolower($bridge->maintenance_status ?? ''), 'good') || str_contains(strtolower($bridge->maintenance_status ?? ''), 'excellent') ? 'text-green-600' :
                           (str_contains(strtolower($bridge->maintenance_status ?? ''), 'satisfactory') ? 'text-blue-600' :
                           (str_contains(strtolower($bridge->maintenance_status ?? ''), 'major') || str_contains(strtolower($bridge->maintenance_status ?? ''), 'critical') || str_contains(strtolower($bridge->maintenance_status ?? ''), 'poor') ? 'text-red-600' : 'text-amber-600')) }}">
                        {{ $bridge->maintenance_status ?? '—' }}
                    </p>
                    <div class="mt-3 pt-3 border-t border-gray-100 flex items-center justify-center gap-4 text-xs text-gray-500">
                        <span>f<sub>new</sub>: <b id="f-new-val" class="font-mono text-gray-800">{{ $theoreticalFrequencyHz !== null ? number_format($theoreticalFrequencyHz, 3) . ' Hz' : '—' }}</b></span>
                        <span class="text-gray-300">|</span>
                        <span>Measured: <b id="f-meas-val" class="font-mono text-blue-700">{{ $bridge->latest_measured_frequency_hz !== null ? number_format($bridge->latest_measured_frequency_hz, 3) . ' Hz' : '—' }}</b></span>
                    </div>
                </div>

                {{-- History Rating Table --}}
                <div class="flex-1 overflow-auto">
                    <p class="text-sm font-semibold text-gray-700 mb-2">History Rating</p>
                    <div class="overflow-auto rounded-lg border border-gray-100" style="max-height: 240px;">
                        <table class="w-full text-xs">
                            <thead class="sticky top-0 z-10">
                                <tr class="bg-blue-600 text-white">
                                    <th class="px-3 py-2 font-semibold text-center">No</th>
                                    <th class="px-3 py-2 font-semibold text-center">Avg Frequency</th>
                                    <th class="px-3 py-2 font-semibold text-center">Rating</th>
                                    <th class="px-3 py-2 font-semibold text-center">Time</th>
                                </tr>
                            </thead>
                            <tbody id="history-rating-tbody" class="divide-y divide-gray-100">
                                @foreach($historyRating as $i => $h)
                                <tr class="{{ $i % 2 === 0 ? 'bg-white' : 'bg-gray-50' }} hover:bg-blue-50/50 transition-colors">
                                    <td class="px-3 py-1.5 text-center text-gray-500">{{ $i + 1 }}</td>
                                    <td class="px-3 py-1.5 text-center font-mono text-gray-700">
                                        {{ number_format($h['avg_frequency'], 5) }}
                                        @if(!empty($h['truck']))
                                            <span class="ml-1 inline-block px-1 py-0.2 bg-red-100 text-red-700 rounded text-[9px] font-bold">TRUCK</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-1.5 text-center">
                                        <span class="font-bold {{ $h['rating'] >= 7 ? 'text-green-600' : ($h['rating'] >= 5 ? 'text-amber-600' : 'text-red-600') }}">
                                            {{ $h['rating'] }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-1.5 text-center text-gray-400">
                                        {{ \Carbon\Carbon::parse($h['time'])->format('M j, Y H:i:s') }}
                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
        </div>
    </div>

    {{-- =========================================================
         LIVE HEAVY VEHICLE / TRUCK DETECTION + EVENT LOG
    ========================================================= --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6 overflow-hidden">
        <div class="px-5 pt-4 pb-3 border-b border-gray-100 flex items-center justify-between">
            <h3 class="text-base font-semibold text-gray-800 flex items-center gap-2">
                <svg class="w-5 h-5 text-amber-500" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/>
                </svg>
                Heavy Vehicle / Truck Activity Monitor
            </h3>
            <span class="text-xs text-gray-400">Active window: {{ $truckDetection['window_seconds'] }}s (Camera CV + Vibration DSP)</span>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-0 divide-y lg:divide-y-0 lg:divide-x divide-gray-100">
            {{-- Live Status Indicator Card --}}
            @php
                $truckActive = $truckDetection['is_active'];
                $latestTruck = $truckDetection['latest_event'];
            @endphp
            <div id="truck-live-card" class="p-5 transition-colors {{ $truckActive ? 'bg-red-50/80' : 'bg-slate-50/60' }}">
                <div class="flex items-center justify-between mb-3">
                    <span class="text-xs font-semibold uppercase tracking-wider text-gray-500">Live Status</span>
                    <span id="truck-status-pill"
                          class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold {{ $truckActive ? 'bg-red-600 text-white animate-pulse' : 'bg-emerald-100 text-emerald-700' }}">
                        <span id="truck-status-dot" class="w-2 h-2 rounded-full {{ $truckActive ? 'bg-white' : 'bg-emerald-500' }}"></span>
                        <span id="truck-status-text">{{ $truckActive ? 'TRUCK DETECTED' : 'STANDBY / NORMAL' }}</span>
                    </span>
                </div>

                <div id="truck-live-details" class="text-xs text-gray-600 space-y-1.5">
                    @if($latestTruck)
                        <p>
                            <span class="text-gray-400">{{ $truckActive ? 'Detected at:' : 'Last truck passed:' }}</span>
                            <b class="text-gray-800">{{ $latestTruck['time'] }}</b>
                        </p>
                        <p>
                            <span class="text-gray-400">Source:</span>
                            <span class="font-semibold text-gray-800">{{ $latestTruck['source'] }}</span>
                            <span class="text-gray-400">({{ $latestTruck['sensor'] }})</span>
                        </p>
                        @if($latestTruck['frequency_hz'] !== null)
                        <p class="font-mono text-[11px] bg-white border border-gray-200 rounded px-2.5 py-1.5 mt-2">
                            Freq: <b>{{ $latestTruck['frequency_hz'] }} Hz</b> &bull;
                            Peak: <b>{{ $latestTruck['amplitude'] }}</b>
                            @if($latestTruck['rms'] !== null)
                                &bull; RMS: <b>{{ $latestTruck['rms'] }}</b>
                            @endif
                        </p>
                        @endif
                        @if(!empty($latestTruck['image_url']))
                        <img src="{{ $latestTruck['image_url'] }}" alt="Truck capture"
                             class="mt-2 w-full h-28 object-cover rounded-lg border border-gray-200">
                        @endif
                    @else
                        <p class="text-gray-400 py-4 text-center">No heavy vehicle events recorded yet.</p>
                    @endif
                </div>
            </div>

            {{-- Truck Event Log Table --}}
            <div class="lg:col-span-2 p-5">
                <p class="text-xs font-semibold uppercase tracking-wider text-gray-500 mb-3">Recent Truck Passage Log</p>
                <div class="overflow-auto rounded-lg border border-gray-100" style="max-height: 210px;">
                    <table class="w-full text-xs">
                        <thead class="sticky top-0 bg-gray-100 text-gray-600">
                            <tr>
                                <th class="px-3 py-2 text-left font-semibold">Time</th>
                                <th class="px-3 py-2 text-left font-semibold">Source</th>
                                <th class="px-3 py-2 text-left font-semibold">Sensor / Camera</th>
                                <th class="px-3 py-2 text-center font-semibold">Freq (Hz)</th>
                                <th class="px-3 py-2 text-center font-semibold">Peak Amp</th>
                                <th class="px-3 py-2 text-center font-semibold">RMS</th>
                            </tr>
                        </thead>
                        <tbody id="truck-events-tbody" class="divide-y divide-gray-100">
                            @forelse($truckDetection['events'] as $ev)
                            <tr class="hover:bg-amber-50/40">
                                <td class="px-3 py-1.5 font-mono text-gray-600 whitespace-nowrap">{{ $ev['time'] }}</td>
                                <td class="px-3 py-1.5">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold {{ str_contains($ev['source'], 'Camera') ? 'bg-purple-100 text-purple-700' : 'bg-red-100 text-red-700' }}">
                                        {{ $ev['source'] }}
                                    </span>
                                </td>
                                <td class="px-3 py-1.5 text-gray-700">{{ $ev['sensor'] }}</td>
                                <td class="px-3 py-1.5 text-center font-mono text-gray-700">{{ $ev['frequency_hz'] !== null ? number_format($ev['frequency_hz'], 3) : '—' }}</td>
                                <td class="px-3 py-1.5 text-center font-mono text-gray-700">{{ $ev['amplitude'] !== null ? number_format($ev['amplitude'], 4) : '—' }}</td>
                                <td class="px-3 py-1.5 text-center font-mono text-gray-700">{{ $ev['rms'] !== null ? number_format($ev['rms'], 4) : '—' }}</td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="6" class="px-3 py-6 text-center text-gray-400">No truck activity events logged yet.</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    {{-- =========================================================
         BRIDGE INFO + TECHNICAL DATA
    ========================================================= --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6 p-6">
        <h3 class="text-lg font-bold text-gray-800 mb-1">{{ $bridge->name }}</h3>
        <p class="text-sm text-gray-500 mb-5">
            {{ optional($bridge->city)->name ?? '—' }} &bull;
            {{ $bridge->latitude }}, {{ $bridge->longitude }}
        </p>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-x-6 gap-y-3 text-sm">
            @php
            $fields = [
                'Box Beam Length (m)'                   => $bridge->box_beam_length,
                'Box Beam Inside Width (m)'             => $bridge->box_beam_inside_width,
                'Box Beam Outside Width (m)'            => $bridge->box_beam_outside_width,
                'Box Beam Inside Height (m)'            => $bridge->box_beam_inside_height,
                'Box Beam Outside Height (m)'           => $bridge->box_beam_outside_height,
                'Number of Box Beams'                   => $bridge->number_of_box_beams,
                'No. of Diaphragms per Box Beam'        => $bridge->number_of_diaphragms_per_box_beam,
                'Thickness at Diaphragms (m)'           => $bridge->thickness_at_diaphragms,
                'Thickness of Box Beam End (m)'         => $bridge->thickness_of_box_beam_end,
                'Thickness of Wearing Surface (m)'      => $bridge->thickness_of_wearing_surface,
                'Compressive Strength 28 Days (MPa)'    => $bridge->compressive_strength_28_days,
                'Unit Weight of Concrete (kg/m³)'       => $bridge->unit_weight_of_concrete,
                'Support Type'                          => $bridge->support_type,
                'Theoretical Frequency f_new (Hz)'      => $theoreticalFrequencyHz !== null ? number_format($theoreticalFrequencyHz, 4) : null,
            ];
            @endphp
            @foreach($fields as $label => $value)
            <div class="border-b border-dashed border-gray-100 pb-2">
                <span class="text-xs text-gray-400 block">{{ $label }}</span>
                <span class="font-semibold text-gray-800">{{ $value ?? '—' }}</span>
            </div>
            @endforeach
        </div>
    </div>

    {{-- =========================================================
         SENSOR LIST
    ========================================================= --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6">
        <div class="px-5 pt-4 pb-3 border-b border-gray-100">
            <h3 class="text-base font-semibold text-gray-800 flex items-center gap-2">
                <svg class="w-5 h-5 text-blue-500" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 3H5a2 2 0 00-2 2v4m6-6h10a2 2 0 012 2v4M9 3v18m0 0h10a2 2 0 002-2V9M9 21H5a2 2 0 01-2-2V9m0 0h18"/>
                </svg>
                Sensor List
            </h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="bg-blue-600 text-white text-xs uppercase tracking-wider">
                        <th class="px-4 py-3 font-semibold text-left">No</th>
                        <th class="px-4 py-3 font-semibold text-left">Code</th>
                        <th class="px-4 py-3 font-semibold text-center">Node ID</th>
                        <th class="px-4 py-3 font-semibold text-left">Sensor</th>
                        <th class="px-4 py-3 font-semibold text-left">Type</th>
                        <th class="px-4 py-3 font-semibold text-left">MAC Address</th>
                        <th class="px-4 py-3 font-semibold text-center">Battery</th>
                        <th class="px-4 py-3 font-semibold text-left">Last Triggered</th>
                    </tr>
                </thead>
                <tbody id="sensor-list-tbody" class="divide-y divide-gray-100">
                    @foreach($sensorsSummary as $i => $s)
                    @php
                        $bat = $s['battery_level'];
                        $batColor = $bat === null ? 'bg-gray-100 text-gray-400' : ($bat >= 50 ? 'bg-emerald-100 text-emerald-700' : ($bat >= 20 ? 'bg-amber-100 text-amber-700' : 'bg-red-100 text-red-700'));
                    @endphp
                    <tr class="{{ $i % 2 === 0 ? 'bg-white' : 'bg-gray-50' }} hover:bg-blue-50/40 transition-colors">
                        <td class="px-4 py-3 text-gray-500">{{ $s['no'] }}</td>
                        <td class="px-4 py-3 font-mono text-xs font-semibold text-blue-700">{{ $s['code'] }}</td>
                        <td class="px-4 py-3 text-center font-mono text-xs text-gray-700">{{ $s['hardware_node_id'] ?? '—' }}</td>
                        <td class="px-4 py-3 text-gray-700">{{ $s['name'] }}</td>
                        <td class="px-4 py-3 text-gray-500">{{ $s['type'] }}</td>
                        <td class="px-4 py-3 font-mono text-xs text-gray-400">{{ $s['mac_address'] }}</td>
                        <td class="px-4 py-3 text-center">
                            <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $batColor }}">
                                {{ $bat !== null ? $bat . '%' : '—' }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-gray-500 text-xs">
                            @if($s['last_triggered'])
                                {{ $s['last_triggered'] }}
                                <span class="ml-1.5 inline-block w-2 h-2 rounded-full bg-green-400 animate-pulse"></span>
                            @else
                                <span class="text-gray-300">No data</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    {{-- =========================================================
         FREQUENCY CHART + MODE SHAPE
    ========================================================= --}}
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">

        {{-- Frequency Chart --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <h3 class="text-sm font-semibold text-gray-700 mb-4 flex items-center gap-2">
                <svg class="w-4 h-4 text-blue-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                </svg>
                Frequency, Hz
            </h3>
            <canvas id="freqChart" height="200"></canvas>
        </div>

        {{-- Mode Shape --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5">
            <h3 class="text-sm font-semibold text-gray-700 mb-4 flex items-center gap-2">
                <svg class="w-4 h-4 text-purple-500" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M7 12l3-3 3 3 4-4M8 21l4-4 4 4M3 4h18M4 4h16v12a1 1 0 01-1 1H5a1 1 0 01-1-1V4z"/>
                </svg>
                Mode Shape
            </h3>
            <canvas id="modeChart" height="200"></canvas>
        </div>

    </div>

    {{-- =========================================================
         FREQUENCY TABLE + AMPLITUDE TABLE
    ========================================================= --}}
    <div class="grid grid-cols-1 xl:grid-cols-2 gap-6 mb-6">

        {{-- Fundamental Frequency of Field Bridge --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200">
            <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                <h3 class="text-sm font-semibold text-gray-800">Fundamental Frequency of Field Bridge (Hz)</h3>
            </div>
            <div class="overflow-auto" style="max-height: 340px;">
                <table class="w-full text-xs">
                    <thead class="sticky top-0 z-10">
                        <tr class="bg-blue-600 text-white">
                            @foreach($sensors as $i => $s)
                            <th class="px-3 py-2 font-semibold text-center">{{ $i + 1 }}</th>
                            @endforeach
                            <th class="px-3 py-2 font-semibold text-center">Time</th>
                        </tr>
                    </thead>
                    <tbody id="freq-table-tbody" class="divide-y divide-gray-100">
                        @foreach($freqTableData as $ri => $row)
                        <tr class="{{ $ri % 2 === 0 ? 'bg-white' : 'bg-blue-50/30' }}">
                            @foreach($row['values'] as $v)
                            <td class="px-2 py-1.5 text-center font-mono text-gray-700">
                                {{ is_numeric($v) ? number_format($v, 4) : $v }}
                            </td>
                            @endforeach
                            <td class="px-2 py-1.5 text-center text-gray-400 whitespace-nowrap">
                                {{ \Carbon\Carbon::parse($row['time'])->format('M j, Y H:i:s') }}
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Peak Amplitude of Field Bridge --}}
        <div class="bg-white rounded-xl shadow-sm border border-gray-200">
            <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                <h3 class="text-sm font-semibold text-gray-800">Peak Amplitude of Field Bridge (in/sec)</h3>
            </div>
            <div class="overflow-auto" style="max-height: 340px;">
                <table class="w-full text-xs">
                    <thead class="sticky top-0 z-10">
                        <tr class="bg-blue-600 text-white">
                            @foreach($sensors as $i => $s)
                            <th class="px-3 py-2 font-semibold text-center">{{ $i + 1 }}</th>
                            @endforeach
                            <th class="px-3 py-2 font-semibold text-center">Time</th>
                        </tr>
                    </thead>
                    <tbody id="amp-table-tbody" class="divide-y divide-gray-100">
                        @foreach($ampTableData as $ri => $row)
                        <tr class="{{ $ri % 2 === 0 ? 'bg-white' : 'bg-blue-50/30' }}">
                            @foreach($row['values'] as $v)
                            <td class="px-2 py-1.5 text-center font-mono text-gray-700">
                                {{ is_numeric($v) ? number_format($v, 4) : $v }}
                            </td>
                            @endforeach
                            <td class="px-2 py-1.5 text-center text-gray-400 whitespace-nowrap">
                                {{ \Carbon\Carbon::parse($row['time'])->format('M j, Y H:i:s') }}
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    {{-- =========================================================
         REPRESENTATIVE ACCELERATION — TIME & FREQUENCY DOMAIN
         One row of two charts per sensor (Time Domain | Frequency Domain)
    ========================================================= --}}
    <div class="mb-6">
        <div class="flex items-center gap-3 mb-4">
            <div class="w-1 h-6 bg-blue-600 rounded-full"></div>
            <h3 class="text-base font-bold text-gray-800">
                Representative Acceleration of Field Bridge
            </h3>
            <span class="text-xs text-gray-400 font-normal">Time &amp; Frequency Domain — per Sensor</span>
        </div>

        <div id="fft-sensor-grid" class="space-y-5">
            @foreach($perSensorTimeDomain as $s)
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
                {{-- Sensor label header --}}
                <div class="flex items-center gap-2 px-5 py-3 border-b border-gray-100 bg-gray-50/60">
                    <span class="font-mono text-xs font-bold text-blue-700 bg-blue-50 border border-blue-100 px-2.5 py-1 rounded-full">
                        {{ $s['code'] }}
                    </span>
                    <span class="text-sm font-semibold text-gray-700">{{ $s['label'] }}</span>
                    <span id="wf-badge-{{ $s['code'] }}"
                          class="ml-2 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase {{ !empty($s['is_real_waveform']) ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500' }}">
                        {{ !empty($s['is_real_waveform']) ? 'LIVE 512-pt' : 'Simulated' }}
                    </span>
                    <span id="wf-pts-{{ $s['code'] }}" class="ml-auto text-xs text-gray-400">{{ count($s['data']) }} data points</span>
                </div>

                {{-- Two charts side by side --}}
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-0 divide-x divide-gray-100">

                    {{-- Time Domain --}}
                    <div class="p-5">
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3">
                            Time Domain
                        </p>
                        <canvas id="td-{{ $s['code'] }}" height="180"></canvas>
                        <p class="text-[10px] text-gray-400 text-center mt-2">Time, msec</p>
                    </div>

                    {{-- Frequency Domain --}}
                    <div class="p-5">
                        <p class="text-xs font-semibold text-gray-500 uppercase tracking-wider mb-3">
                            Frequency Domain <span class="font-normal normal-case text-gray-400">(FFT)</span>
                        </p>
                        <canvas id="fd-{{ $s['code'] }}" height="180"></canvas>
                        <p class="text-[10px] text-gray-400 text-center mt-2">Frequency, Hz</p>
                    </div>
                </div>
            </div>
            @endforeach

            @if($perSensorTimeDomain->isEmpty())
            <div class="bg-white rounded-xl border border-gray-200 py-14 text-center text-gray-400">
                <svg class="w-10 h-10 mx-auto mb-3 opacity-30" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                </svg>
                <p class="text-sm font-medium">No sensor data available yet.</p>
            </div>
            @endif
        </div>
    </div>

    {{-- =========================================================
         SENSOR HISTORY (streaming-style)
    ========================================================= --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 mb-6">
        <div class="flex items-center justify-between px-5 pt-4 pb-3 border-b border-gray-100">
            <h3 class="text-base font-semibold text-gray-800 flex items-center gap-2">
                <span class="inline-block w-2 h-2 rounded-full bg-green-400 animate-pulse"></span>
                Sensor Histories
            </h3>
            <div class="relative">
                <input id="history-search"
                       type="text"
                       placeholder="Search sensor..."
                       class="pl-8 pr-3 py-1.5 text-xs border border-gray-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-blue-300 w-40 transition">
                <svg class="w-3.5 h-3.5 text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none"
                     fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/>
                </svg>
            </div>
        </div>
        <div class="overflow-auto" style="max-height: 420px;">
            <table class="w-full text-sm">
                <thead class="sticky top-0 z-10">
                    <tr class="bg-blue-600 text-white text-xs uppercase tracking-wider">
                        <th class="px-5 py-3 font-semibold text-left">No</th>
                        <th class="px-5 py-3 font-semibold text-left">Sensor</th>
                        <th class="px-5 py-3 font-semibold text-center">Frequency (Hz)</th>
                        <th class="px-5 py-3 font-semibold text-center">Amplitude</th>
                        <th class="px-5 py-3 font-semibold text-center">RMS</th>
                        <th class="px-5 py-3 font-semibold text-center">Event</th>
                        <th class="px-5 py-3 font-semibold text-center">Recorded At</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100" id="history-tbody">
                    @foreach($sensorHistoryRows as $i => $row)
                    <tr class="{{ $i % 2 === 0 ? 'bg-white' : 'bg-gray-50' }} hover:bg-blue-50/40 transition-colors history-row"
                        data-sensor="{{ strtolower($row['code']) }}">
                        <td class="px-5 py-2.5 text-gray-400 text-xs">{{ $row['no'] }}</td>
                        <td class="px-5 py-2.5">
                            <span class="font-mono text-xs font-semibold text-blue-700 bg-blue-50 px-2 py-0.5 rounded">
                                {{ $row['code'] }}
                            </span>
                        </td>
                        <td class="px-5 py-2.5 text-center font-mono text-gray-700">{{ $row['frequency_hz'] }}</td>
                        <td class="px-5 py-2.5 text-center font-mono text-gray-700">{{ $row['amplitude'] }}</td>
                        <td class="px-5 py-2.5 text-center font-mono text-gray-500">{{ $row['rms_amplitude'] }}</td>
                        <td class="px-5 py-2.5 text-center">
                            @if($row['truck_detected'])
                                <span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700 text-[10px] font-bold">TRUCK</span>
                            @else
                                <span class="text-gray-300 text-xs">—</span>
                            @endif
                        </td>
                        <td class="px-5 py-2.5 text-center text-xs text-gray-500">{{ $row['recorded_at'] }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div id="history-count-footer" class="px-5 py-3 border-t border-gray-100 text-xs text-gray-400">
            {{ count($sensorHistoryRows) }} latest records shown
        </div>
    </div>


    {{-- Chart.js --}}
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

    <script>
    Chart.defaults.font.family = "'Inter', 'Arial', sans-serif";

    // ─── Frequency Chart ──────────────────────────────────────────────────────
    const freqRaw = @json($frequencyChartData);
    const freqChart = new Chart(document.getElementById('freqChart').getContext('2d'), {
        type: 'line',
        data: {
            labels: freqRaw.map(d => d.time),
            datasets: [{
                label: 'Frequency',
                data: freqRaw.map(d => d.frequency),
                borderColor: '#6366f1',
                backgroundColor: 'rgba(99,102,241,0.12)',
                borderWidth: 1.5,
                pointRadius: 0,
                tension: 0.3,
                fill: true,
            }]
        },
        options: {
            responsive: true,
            plugins: {
                legend: { display: true, position: 'bottom', labels: { font: { size: 10 } } },
                tooltip: { mode: 'index', intersect: false }
            },
            scales: {
                x: { ticks: { maxTicksLimit: 6, font: { size: 9 }, maxRotation: 0 }, grid: { color: 'rgba(0,0,0,0.04)' } },
                y: { title: { display: true, text: 'Frequency, Hz', font: { size: 10 } }, ticks: { font: { size: 9 } }, grid: { color: 'rgba(0,0,0,0.04)' } }
            }
        }
    });

    // ─── Mode Shape Chart ─────────────────────────────────────────────────────
    const modeRaw = @json($modeShapeData);
    const modeChart = new Chart(document.getElementById('modeChart').getContext('2d'), {
        type: 'line',
        data: {
            labels: modeRaw.map(d => d.x),
            datasets: [{
                label: 'Amplitude',
                data: modeRaw.map(d => d.y),
                borderColor: '#64748b',
                backgroundColor: 'rgba(100,116,139,0.08)',
                borderWidth: 2,
                pointRadius: 3,
                pointBackgroundColor: '#64748b',
                tension: 0.45,
                fill: true,
            }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: true, position: 'bottom', labels: { font: { size: 10 } } } },
            scales: {
                x: { title: { display: true, text: 'Sensor Index', font: { size: 10 } }, ticks: { font: { size: 9 } }, grid: { color: 'rgba(0,0,0,0.04)' } },
                y: { title: { display: true, text: 'Amplitude', font: { size: 10 } }, ticks: { font: { size: 9 } }, grid: { color: 'rgba(0,0,0,0.04)' } }
            }
        }
    });

    // ─── Sensor History Search ────────────────────────────────────────────────
    let currentSearchQuery = '';
    document.getElementById('history-search').addEventListener('input', function () {
        currentSearchQuery = this.value.toLowerCase();
        applyHistoryFilter();
    });
    function applyHistoryFilter() {
        document.querySelectorAll('.history-row').forEach(row => {
            row.style.display = row.dataset.sensor.includes(currentSearchQuery) ? '' : 'none';
        });
    }

    // ═══════════════════════════════════════════════════════════════════════════
    //  REPRESENTATIVE ACCELERATION — TIME & FREQUENCY DOMAIN CHARTS (FFT)
    // ═══════════════════════════════════════════════════════════════════════════
    function fft(signal) {
        const N = signal.length;
        const re = new Float64Array(N);
        const im = new Float64Array(N);

        for (let i = 0; i < N; i++) {
            re[i] = signal[i];
            im[i] = 0;
        }
        let j = 0;
        for (let i = 1; i < N; i++) {
            let bit = N >> 1;
            for (; j & bit; bit >>= 1) j ^= bit;
            j ^= bit;
            if (i < j) {
                [re[i], re[j]] = [re[j], re[i]];
                [im[i], im[j]] = [im[j], im[i]];
            }
        }
        for (let len = 2; len <= N; len <<= 1) {
            const ang = -2 * Math.PI / len;
            const wRe = Math.cos(ang), wIm = Math.sin(ang);
            for (let i = 0; i < N; i += len) {
                let curRe = 1, curIm = 0;
                for (let k = 0; k < len / 2; k++) {
                    const uRe = re[i + k], uIm = im[i + k];
                    const vRe = re[i + k + len/2] * curRe - im[i + k + len/2] * curIm;
                    const vIm = re[i + k + len/2] * curIm + im[i + k + len/2] * curRe;
                    re[i + k]         = uRe + vRe;
                    im[i + k]         = uIm + vIm;
                    re[i + k + len/2] = uRe - vRe;
                    im[i + k + len/2] = uIm - vIm;
                    const newCurRe = curRe * wRe - curIm * wIm;
                    curIm = curRe * wIm + curIm * wRe;
                    curRe = newCurRe;
                }
            }
        }
        return { re, im };
    }

    function nextPow2(n) {
        let p = 1;
        while (p < n) p <<= 1;
        return p;
    }

    function computeFftSpectrum(pts, fallbackFs) {
        const rawAcc = pts.map(p => p.acc);
        const N = nextPow2(rawAcc.length);
        const signal = new Float64Array(N);
        rawAcc.forEach((v, i) => { signal[i] = v; });

        let fs = fallbackFs ?? 200.0;
        if (pts.length >= 2) {
            const dtMs = (pts[pts.length - 1].t_ms - pts[0].t_ms) / (pts.length - 1);
            if (dtMs > 0) fs = 1000 / dtMs;
        }

        const { re, im } = fft(signal);
        const half = Math.floor(N / 2);
        const out = [];
        const maxDispHz = 50;

        for (let k = 0; k < half; k++) {
            const freqHz = (k * fs) / N;
            if (freqHz > maxDispHz) break;
            const mag = (2 / N) * Math.sqrt(re[k] * re[k] + im[k] * im[k]);
            out.push({ x: freqHz, y: mag });
        }
        return out;
    }

    const tdCharts = {};
    const fdCharts = {};
    const lastWaveformSig = {};

    function renderSensorWaveforms(sensorList) {
        sensorList.forEach(sensor => {
            const pts = sensor.data;
            if (!pts || pts.length === 0) return;

            const code = sensor.code;
            const sigKey = `${sensor.recorded_at ?? ''}|${sensor.is_real_waveform}|${pts.length}|${pts[0].acc}`;
            if (lastWaveformSig[code] === sigKey) return;
            lastWaveformSig[code] = sigKey;

            const badgeEl = document.getElementById('wf-badge-' + code);
            if (badgeEl) {
                badgeEl.textContent = sensor.is_real_waveform ? 'LIVE 512-pt' : 'Simulated';
                badgeEl.className = 'ml-2 px-2 py-0.5 rounded-full text-[10px] font-bold uppercase ' +
                    (sensor.is_real_waveform ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500');
            }
            const ptsEl = document.getElementById('wf-pts-' + code);
            if (ptsEl) ptsEl.textContent = `${pts.length} data points`;

            const tdPoints = pts.map(p => ({ x: p.t_ms, y: p.acc }));
            const fdPoints = computeFftSpectrum(pts, sensor.fs);

            if (tdCharts[code]) {
                tdCharts[code].data.datasets[0].data = tdPoints;
                tdCharts[code].options.scales.x.max = pts[pts.length - 1]?.t_ms ?? 2560;
                tdCharts[code].update('none');
            } else {
                const tdCanvas = document.getElementById('td-' + code);
                if (tdCanvas) {
                    const tdCtx = tdCanvas.getContext('2d');
                    const grad = tdCtx.createLinearGradient(0, 0, 0, tdCanvas.height * 0.9 || 200);
                    grad.addColorStop(0, 'rgba(30,64,175,0.15)');
                    grad.addColorStop(0.5, 'rgba(30,64,175,0.04)');
                    grad.addColorStop(1, 'rgba(30,64,175,0)');

                    tdCharts[code] = new Chart(tdCtx, {
                        type: 'line',
                        data: {
                            datasets: [{
                                label: 'Acceleration',
                                data: tdPoints,
                                borderColor: '#1e3a8a',
                                backgroundColor: grad,
                                borderWidth: 0.75,
                                pointRadius: 0,
                                tension: 0,
                                fill: true,
                            }]
                        },
                        options: {
                            responsive: true,
                            animation: false,
                            parsing: false,
                            normalized: true,
                            plugins: {
                                decimation: { enabled: true, algorithm: 'lttb', samples: 800, threshold: 800 },
                                legend: { display: false },
                                title: { display: true, text: sensor.label + ' — Time Domain', font: { size: 12, weight: '600' }, color: '#1f2937', padding: { bottom: 6 } }
                            },
                            scales: {
                                x: { type: 'linear', min: 0, max: pts[pts.length - 1]?.t_ms ?? 2560, title: { display: true, text: 'Time, msec', font: { size: 10 } }, ticks: { font: { size: 9 }, maxTicksLimit: 10 } },
                                y: { title: { display: true, text: 'Amplitude', font: { size: 10 } }, ticks: { font: { size: 9 } } }
                            }
                        }
                    });
                }
            }

            if (fdCharts[code]) {
                fdCharts[code].data.datasets[0].data = fdPoints;
                fdCharts[code].update('none');
            } else {
                const fdCanvas = document.getElementById('fd-' + code);
                if (fdCanvas) {
                    fdCharts[code] = new Chart(fdCanvas.getContext('2d'), {
                        type: 'line',
                        data: {
                            datasets: [{
                                label: 'Amplitude',
                                data: fdPoints,
                                borderColor: '#111827',
                                borderWidth: 0.85,
                                pointRadius: 0,
                                tension: 0,
                                fill: false,
                            }]
                        },
                        options: {
                            responsive: true,
                            animation: false,
                            parsing: false,
                            normalized: true,
                            plugins: {
                                decimation: { enabled: true, algorithm: 'lttb', samples: 600, threshold: 600 },
                                legend: { display: false },
                                title: { display: true, text: sensor.label + ' — Frequency Domain (FFT)', font: { size: 12, weight: '600' }, color: '#1f2937', padding: { bottom: 6 } }
                            },
                            scales: {
                                x: { type: 'linear', min: 0, max: 50, title: { display: true, text: 'Frequency, Hz', font: { size: 10 } }, ticks: { font: { size: 9 }, stepSize: 5 } },
                                y: { title: { display: true, text: 'Amplitude', font: { size: 10 } }, ticks: { font: { size: 9 } }, beginAtZero: true }
                            }
                        }
                    });
                }
            }
        });
    }

    renderSensorWaveforms(@json($perSensorTimeDomain));

    // ═══════════════════════════════════════════════════════════════════════════
    //  LIVE POLLING (every 5 seconds)
    // ═══════════════════════════════════════════════════════════════════════════
    let liveEnabled = true;
    const telemetryUrl = "{{ route('dashboard.bridge.telemetry', $bridge) }}";

    document.getElementById('live-toggle-btn').addEventListener('click', () => {
        liveEnabled = !liveEnabled;
        const btn = document.getElementById('live-toggle-btn');
        const dot = document.getElementById('live-dot');
        const lbl = document.getElementById('live-label');
        if (liveEnabled) {
            btn.className = 'inline-flex items-center gap-2 bg-emerald-50 border border-emerald-200 text-emerald-700 font-semibold rounded-lg px-3 py-1.5 shadow-sm hover:bg-emerald-100 transition';
            dot.className = 'w-2 h-2 rounded-full bg-emerald-500 animate-ping';
            lbl.textContent = 'Live Polling (5s): ON';
            fetchTelemetry();
        } else {
            btn.className = 'inline-flex items-center gap-2 bg-gray-100 border border-gray-200 text-gray-500 font-semibold rounded-lg px-3 py-1.5 shadow-sm hover:bg-gray-200 transition';
            dot.className = 'w-2 h-2 rounded-full bg-gray-400';
            lbl.textContent = 'Live Polling: PAUSED';
        }
    });

    function escHtml(str) {
        return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }

    function updateTelemetryUI(data) {
        if (!data || data.status !== 'success') return;

        // Sink node seq
        if (data.sinkNode) {
            const seqEl = document.getElementById('sink-seq');
            if (seqEl) seqEl.textContent = data.sinkNode.last_seq ?? '—';
        }

        // Bridge NBI rating & status
        const b = data.bridge;
        const ratingEl = document.getElementById('bridge-rating-val');
        const statusEl = document.getElementById('bridge-status-val');
        const fNewEl = document.getElementById('f-new-val');
        const fMeasEl = document.getElementById('f-meas-val');
        if (ratingEl) {
            ratingEl.textContent = b.rating;
            ratingEl.className = 'text-7xl font-black leading-none ' +
                (b.rating >= 7 ? 'text-green-500' : (b.rating >= 5 ? 'text-amber-500' : 'text-red-500'));
        }
        if (statusEl) statusEl.textContent = b.maintenance_status ?? '—';
        if (fNewEl) fNewEl.textContent = b.theoretical_frequency_hz !== null ? Number(b.theoretical_frequency_hz).toFixed(3) + ' Hz' : '—';
        if (fMeasEl) fMeasEl.textContent = b.latest_measured_frequency_hz !== null ? Number(b.latest_measured_frequency_hz).toFixed(3) + ' Hz' : '—';

        // History rating table
        const hrTbody = document.getElementById('history-rating-tbody');
        if (hrTbody && Array.isArray(data.historyRating)) {
            hrTbody.innerHTML = data.historyRating.map((h, i) => `
                <tr class="${i % 2 === 0 ? 'bg-white' : 'bg-gray-50'} hover:bg-blue-50/50 transition-colors">
                    <td class="px-3 py-1.5 text-center text-gray-500">${i + 1}</td>
                    <td class="px-3 py-1.5 text-center font-mono text-gray-700">
                        ${Number(h.avg_frequency).toFixed(5)}
                        ${h.truck ? '<span class="ml-1 inline-block px-1 bg-red-100 text-red-700 rounded text-[9px] font-bold">TRUCK</span>' : ''}
                    </td>
                    <td class="px-3 py-1.5 text-center">
                        <span class="font-bold ${h.rating >= 7 ? 'text-green-600' : (h.rating >= 5 ? 'text-amber-600' : 'text-red-600')}">${h.rating}</span>
                    </td>
                    <td class="px-3 py-1.5 text-center text-gray-400">${escHtml(h.time)}</td>
                </tr>
            `).join('');
        }

        // Truck live status + events log
        if (data.truckDetection) {
            const td = data.truckDetection;
            const card = document.getElementById('truck-live-card');
            const pill = document.getElementById('truck-status-pill');
            const dot = document.getElementById('truck-status-dot');
            const txt = document.getElementById('truck-status-text');
            const details = document.getElementById('truck-live-details');

            if (card) card.className = 'p-5 transition-colors ' + (td.is_active ? 'bg-red-50/80' : 'bg-slate-50/60');
            if (pill) pill.className = 'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold ' +
                (td.is_active ? 'bg-red-600 text-white animate-pulse' : 'bg-emerald-100 text-emerald-700');
            if (dot) dot.className = 'w-2 h-2 rounded-full ' + (td.is_active ? 'bg-white' : 'bg-emerald-500');
            if (txt) txt.textContent = td.is_active ? 'TRUCK DETECTED' : 'STANDBY / NORMAL';

            if (details) {
                const ev = td.latest_event;
                if (ev) {
                    details.innerHTML = `
                        <p><span class="text-gray-400">${td.is_active ? 'Detected at:' : 'Last truck passed:'}</span> <b class="text-gray-800">${escHtml(ev.time)}</b></p>
                        <p><span class="text-gray-400">Source:</span> <span class="font-semibold text-gray-800">${escHtml(ev.source)}</span> <span class="text-gray-400">(${escHtml(ev.sensor)})</span></p>
                        ${ev.frequency_hz !== null ? `<p class="font-mono text-[11px] bg-white border border-gray-200 rounded px-2.5 py-1.5 mt-2">Freq: <b>${ev.frequency_hz} Hz</b> &bull; Peak: <b>${ev.amplitude}</b>${ev.rms !== null ? ` &bull; RMS: <b>${ev.rms}</b>` : ''}</p>` : ''}
                        ${ev.image_url ? `<img src="${escHtml(ev.image_url)}" alt="Truck capture" class="mt-2 w-full h-28 object-cover rounded-lg border border-gray-200">` : ''}
                    `;
                } else {
                    details.innerHTML = '<p class="text-gray-400 py-4 text-center">No heavy vehicle events recorded yet.</p>';
                }
            }

            const evTbody = document.getElementById('truck-events-tbody');
            if (evTbody) {
                evTbody.innerHTML = td.events.length ? td.events.map(ev => `
                    <tr class="hover:bg-amber-50/40">
                        <td class="px-3 py-1.5 font-mono text-gray-600 whitespace-nowrap">${escHtml(ev.time)}</td>
                        <td class="px-3 py-1.5"><span class="px-2 py-0.5 rounded-full text-[10px] font-semibold ${ev.source.includes('Camera') ? 'bg-purple-100 text-purple-700' : 'bg-red-100 text-red-700'}">${escHtml(ev.source)}</span></td>
                        <td class="px-3 py-1.5 text-gray-700">${escHtml(ev.sensor)}</td>
                        <td class="px-3 py-1.5 text-center font-mono text-gray-700">${ev.frequency_hz !== null ? Number(ev.frequency_hz).toFixed(3) : '—'}</td>
                        <td class="px-3 py-1.5 text-center font-mono text-gray-700">${ev.amplitude !== null ? Number(ev.amplitude).toFixed(4) : '—'}</td>
                        <td class="px-3 py-1.5 text-center font-mono text-gray-700">${ev.rms !== null ? Number(ev.rms).toFixed(4) : '—'}</td>
                    </tr>
                `).join('') : '<tr><td colspan="6" class="px-3 py-6 text-center text-gray-400">No truck activity events logged yet.</td></tr>';
            }
        }

        // Sensor List table
        const slTbody = document.getElementById('sensor-list-tbody');
        if (slTbody && Array.isArray(data.sensorsSummary)) {
            slTbody.innerHTML = data.sensorsSummary.map((s, i) => {
                const bat = s.battery_level;
                const batCls = bat === null ? 'bg-gray-100 text-gray-400' : (bat >= 50 ? 'bg-emerald-100 text-emerald-700' : (bat >= 20 ? 'bg-amber-100 text-amber-700' : 'bg-red-100 text-red-700'));
                return `
                    <tr class="${i % 2 === 0 ? 'bg-white' : 'bg-gray-50'} hover:bg-blue-50/40 transition-colors">
                        <td class="px-4 py-3 text-gray-500">${s.no}</td>
                        <td class="px-4 py-3 font-mono text-xs font-semibold text-blue-700">${escHtml(s.code)}</td>
                        <td class="px-4 py-3 text-center font-mono text-xs text-gray-700">${s.hardware_node_id ?? '—'}</td>
                        <td class="px-4 py-3 text-gray-700">${escHtml(s.name)}</td>
                        <td class="px-4 py-3 text-gray-500">${escHtml(s.type)}</td>
                        <td class="px-4 py-3 font-mono text-xs text-gray-400">${escHtml(s.mac_address)}</td>
                        <td class="px-4 py-3 text-center"><span class="px-2 py-0.5 rounded-full text-xs font-semibold ${batCls}">${bat !== null ? bat + '%' : '—'}</span></td>
                        <td class="px-4 py-3 text-gray-500 text-xs">${s.last_triggered ? escHtml(s.last_triggered) + ' <span class="ml-1.5 inline-block w-2 h-2 rounded-full bg-green-400 animate-pulse"></span>' : '<span class="text-gray-300">No data</span>'}</td>
                    </tr>
                `;
            }).join('');
        }

        // Update Frequency & Mode Shape charts
        if (Array.isArray(data.frequencyChartData)) {
            freqChart.data.labels = data.frequencyChartData.map(d => d.time);
            freqChart.data.datasets[0].data = data.frequencyChartData.map(d => d.frequency);
            freqChart.update('none');
        }
        if (Array.isArray(data.modeShapeData)) {
            modeChart.data.labels = data.modeShapeData.map(d => d.x);
            modeChart.data.datasets[0].data = data.modeShapeData.map(d => d.y);
            modeChart.update('none');
        }

        // Update Time & Frequency Domain waveforms
        if (Array.isArray(data.perSensorTimeDomain)) {
            renderSensorWaveforms(data.perSensorTimeDomain);
        }

        // Update Fundamental Frequency & Peak Amplitude Tables
        const renderMatrixTable = (tbodyId, rows) => {
            const tbody = document.getElementById(tbodyId);
            if (!tbody || !Array.isArray(rows)) return;
            tbody.innerHTML = rows.map((row, ri) => `
                <tr class="${ri % 2 === 0 ? 'bg-white' : 'bg-blue-50/30'}">
                    ${row.values.map(v => `<td class="px-2 py-1.5 text-center font-mono text-gray-700">${typeof v === 'number' || (!isNaN(parseFloat(v)) && isFinite(v)) ? Number(v).toFixed(4) : escHtml(v)}</td>`).join('')}
                    <td class="px-2 py-1.5 text-center text-gray-400 whitespace-nowrap">${escHtml(row.time)}</td>
                </tr>
            `).join('');
        };
        renderMatrixTable('freq-table-tbody', data.freqTableData);
        renderMatrixTable('amp-table-tbody', data.ampTableData);

        // Update Sensor Histories table
        const histTbody = document.getElementById('history-tbody');
        if (histTbody && Array.isArray(data.sensorHistoryRows)) {
            histTbody.innerHTML = data.sensorHistoryRows.map((row, i) => `
                <tr class="${i % 2 === 0 ? 'bg-white' : 'bg-gray-50'} hover:bg-blue-50/40 transition-colors history-row" data-sensor="${escHtml(row.code).toLowerCase()}">
                    <td class="px-5 py-2.5 text-gray-400 text-xs">${row.no}</td>
                    <td class="px-5 py-2.5"><span class="font-mono text-xs font-semibold text-blue-700 bg-blue-50 px-2 py-0.5 rounded">${escHtml(row.code)}</span></td>
                    <td class="px-5 py-2.5 text-center font-mono text-gray-700">${escHtml(row.frequency_hz)}</td>
                    <td class="px-5 py-2.5 text-center font-mono text-gray-700">${escHtml(row.amplitude)}</td>
                    <td class="px-5 py-2.5 text-center font-mono text-gray-500">${escHtml(row.rms_amplitude)}</td>
                    <td class="px-5 py-2.5 text-center">${row.truck_detected ? '<span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700 text-[10px] font-bold">TRUCK</span>' : '<span class="text-gray-300 text-xs">—</span>'}</td>
                    <td class="px-5 py-2.5 text-center text-xs text-gray-500">${escHtml(row.recorded_at)}</td>
                </tr>
            `).join('');
            applyHistoryFilter();
            const footer = document.getElementById('history-count-footer');
            if (footer) footer.textContent = `${data.sensorHistoryRows.length} latest records shown`;
        }

        const syncText = document.getElementById('last-sync-text');
        if (syncText) syncText.textContent = 'Synced ' + new Date().toLocaleTimeString();
    }

    async function fetchTelemetry() {
        if (!liveEnabled) return;
        try {
            const res = await fetch(telemetryUrl, { headers: { 'Accept': 'application/json' } });
            if (res.ok) {
                const json = await res.json();
                updateTelemetryUI(json);
            }
        } catch (err) {
            console.warn('Telemetry poll failed:', err);
        }
    }

    setInterval(fetchTelemetry, 5000);
    </script>

</x-app-layout>
