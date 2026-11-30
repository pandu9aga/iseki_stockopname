<?php

namespace App\Http\Controllers;

use App\Models\Area;
use App\Models\AuditorRecord;
use App\Models\SoCountHistory;
use App\Models\SoEvent;
use App\Models\SoEventPart;
use App\Models\SoItem;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;

class SoAnalyticsController extends Controller
{
    /**
     * Dapatkan rentang jam kerja aktif berdasarkan hari (Senin - Kamis vs Jumat)
     * Jam kerja:
     * Senin - Kamis: 07:30 - 10:00, 10:10 - 12:00, 12:40 - 15:00, 15:10 - 16:30
     * Jumat        : 07:30 - 10:00, 10:10 - 11:50, 13:00 - 15:00, 15:10 - 17:00
     */
    protected function getWorkingWindows(Carbon $date): array
    {
        $day = $date->dayOfWeekIso; // 1 (Senin) - 7 (Minggu)
        if ($day > 5) {
            return [];
        }

        if ($day === 5) {
            return [
                ['07:30:00', '10:00:00'],
                ['10:10:00', '11:50:00'],
                ['13:00:00', '15:00:00'],
                ['15:10:00', '17:00:00'],
            ];
        }

        return [
            ['07:30:00', '10:00:00'],
            ['10:10:00', '12:00:00'],
            ['12:40:00', '15:00:00'],
            ['15:10:00', '16:30:00'],
        ];
    }

    /**
     * Hitung total detik kerja aktif antara dua waktu (mengabaikan jam istirahat & jam di luar kerja/malam)
     */
    protected function calculateWorkingSeconds($startTime, $endTime): int
    {
        if (!$startTime || !$endTime) {
            return 0;
        }

        $start = $startTime instanceof Carbon ? $startTime->copy() : Carbon::parse($startTime);
        $end   = $endTime instanceof Carbon ? $endTime->copy() : Carbon::parse($endTime);

        if ($start->gt($end)) {
            $temp = $start;
            $start = $end;
            $end = $temp;
        }

        $totalWorkingSeconds = 0;
        $currentDay = $start->copy()->startOfDay();
        $endDay = $end->copy()->startOfDay();

        while ($currentDay->lte($endDay)) {
            $windows = $this->getWorkingWindows($currentDay);

            foreach ($windows as $window) {
                $winStart = Carbon::parse($currentDay->format('Y-m-d') . ' ' . $window[0]);
                $winEnd   = Carbon::parse($currentDay->format('Y-m-d') . ' ' . $window[1]);

                $overlapStart = $start->gt($winStart) ? $start : $winStart;
                $overlapEnd   = $end->lt($winEnd) ? $end : $winEnd;

                if ($overlapStart->lt($overlapEnd)) {
                    $totalWorkingSeconds += abs($overlapEnd->diffInSeconds($overlapStart));
                }
            }

            $currentDay->addDay();
        }

        return $totalWorkingSeconds;
    }

    /**
     * Format durasi detik ke teks rapi (contoh: 2 j 15 mnt, 4 mnt 12 dtk, 45 dtk)
     */
    protected function formatDuration($seconds): string
    {
        if ($seconds === null || $seconds === '') return '-';
        $seconds = (int)$seconds;
        if ($seconds < 60) return $seconds . ' dtk';
        $minutes = floor($seconds / 60);
        $remSeconds = $seconds % 60;
        if ($minutes < 60) {
            return $remSeconds > 0 ? "{$minutes} mnt {$remSeconds} dtk" : "{$minutes} mnt";
        }
        $hours = floor($minutes / 60);
        $remMinutes = $minutes % 60;
        return $remMinutes > 0 ? "{$hours} j {$remMinutes} mnt" : "{$hours} j";
    }

    /**
     * Ambil mapping nama karyawan dari koneksi database rifa berdasarkan kumpulan NIK
     */
    protected function getEmployeeNamesMap(array $niks): array
    {
        $niks = array_values(array_unique(array_filter($niks)));
        if (empty($niks)) return [];

        try {
            return DB::connection('rifa')->table('employees')
                ->whereIn('nik', $niks)
                ->pluck('nama', 'nik')
                ->toArray();
        } catch (\Exception $e) {
            return [];
        }
    }

    // =========================================================================
    // 1. MENU GRAFIK SO (VISUALISASI EXECUTIVE DASHBOARD)
    // =========================================================================

    /**
     * Tampilan Menu Grafik SO
     */
    public function charts(Request $request, $id = null)
    {
        $events = SoEvent::withCount(['parts', 'soItems'])->orderBy('id', 'desc')->get();
        if ($events->isEmpty()) {
            return redirect()->route('admin.dashboard')->with('error', 'Belum ada Event SO yang tersedia.');
        }

        $event = $id ? SoEvent::withCount(['parts', 'soItems'])->findOrFail($id) : ($events->firstWhere('status', 'ACTIVE') ?? $events->first());

        // Ambil data agregasi grafik (Cache 15 detik agar cepat)
        $chartData = Cache::remember("so_analytics_charts_{$event->id}", 15, function () use ($event) {
            return $this->getChartMetrics($event->id);
        });

        return view('admin.analytics.charts', compact('event', 'events', 'chartData'));
    }

    /**
     * Hitung metrik dan dataset visual untuk Grafik SO
     */
    protected function getChartMetrics(int $eventId): array
    {
        $event = SoEvent::withCount(['parts', 'soItems'])->find($eventId);
        $soItems = SoItem::where('so_event_id', $eventId)->get();

        // 1. Distribusi Status SO Keseluruhan
        $totalParts = (int)$event->parts_count;
        $totalReturned = $soItems->filter(fn($i) => $i->current_step === 'RETURNED' || !empty($i->returned_at))->count();
        $totalOnProgress = $soItems->filter(fn($i) => $i->current_step !== 'RETURNED' && empty($i->returned_at))->count();
        $totalWaiting = max(0, $totalParts - ($totalReturned + $totalOnProgress));

        // 2. Akurasi & Hasil Hitung: OK First Time vs Mismatch vs Scale
        $totalMismatch = $soItems->where('current_step', 'MISMATCH_NG')->count();
        $totalCountedValid = $soItems->whereNotNull('final_count')->count();
        $manualItems = $soItems->where('process_type', 'MANUAL')->count();
        $scaleItems = $soItems->where('process_type', 'SCALE')->count();

        // 3. Aktivitas Scan per Jam Kerja (Hourly Activity Trend)
        // Ambil timestamp dari created_at histories dan courier_at
        $hourlyBuckets = [
            '07:00-08:00' => 0,
            '08:00-09:00' => 0,
            '09:00-10:00' => 0,
            '10:00-11:00' => 0,
            '11:00-12:00' => 0,
            '12:00-13:00' => 0,
            '13:00-14:00' => 0,
            '14:00-15:00' => 0,
            '15:00-16:00' => 0,
            '16:00-17:00' => 0,
        ];

        $histories = SoCountHistory::whereIn('so_item_id', $soItems->pluck('id'))
            ->select('created_at')
            ->get();

        foreach ($histories as $h) {
            if ($h->created_at) {
                $hour = (int)$h->created_at->format('H');
                $slotKey = sprintf('%02d:00-%02d:00', $hour, $hour + 1);
                if (isset($hourlyBuckets[$slotKey])) {
                    $hourlyBuckets[$slotKey]++;
                }
            }
        }

        // 4. Progress per 10 Area Teratas
        $partMonitoringController = app(PartMonitoringController::class);
        $areaCards = $partMonitoringController->calculateAreaStatistics($eventId);
        $topAreas = array_slice($areaCards, 0, 10);

        return [
            'total_parts'       => $totalParts,
            'total_returned'    => $totalReturned,
            'total_on_progress' => $totalOnProgress,
            'total_waiting'     => $totalWaiting,
            'total_mismatch'    => $totalMismatch,
            'total_counted'     => $totalCountedValid,
            'manual_count'      => $manualItems,
            'scale_count'       => $scaleItems,
            'hourly_labels'     => array_keys($hourlyBuckets),
            'hourly_values'     => array_values($hourlyBuckets),
            'top_areas'         => $topAreas,
        ];
    }

    // =========================================================================
    // 2. MENU ANALISIS BOTTLENECK (LEAD TIME & DWELL TIME MINING)
    // =========================================================================

    /**
     * Tampilan Menu Analisis Bottleneck
     */
    public function bottleneck(Request $request, $id = null)
    {
        $events = SoEvent::withCount(['parts', 'soItems'])->orderBy('id', 'desc')->get();
        if ($events->isEmpty()) {
            return redirect()->route('admin.dashboard')->with('error', 'Belum ada Event SO yang tersedia.');
        }

        $event = $id ? SoEvent::withCount(['parts', 'soItems'])->findOrFail($id) : ($events->firstWhere('status', 'ACTIVE') ?? $events->first());

        // Statistik Lead Time Tahapan Alur SO
        $bottleneckSummary = Cache::remember("so_analytics_bottleneck_{$event->id}", 15, function () use ($event) {
            return $this->getBottleneckMetrics($event->id);
        });

        return view('admin.analytics.bottleneck', compact('event', 'events', 'bottleneckSummary'));
    }

    /**
     * DataTables AJAX Endpoint untuk Part dengan Dwell Time / Siklus Terlama
     */
    public function bottleneckData(Request $request, $id)
    {
        $soItems = SoItem::where('so_event_id', $id)
            ->whereNotNull('courier_at')
            ->with(['histories' => function ($q) {
                $q->orderBy('created_at', 'asc');
            }])
            ->get();

        $allNiks = [];
        foreach ($soItems as $so) {
            if ($so->courier_nik) $allNiks[] = $so->courier_nik;
            if ($so->return_nik) $allNiks[] = $so->return_nik;
            foreach ($so->histories as $h) {
                if ($h->member_nik) $allNiks[] = $h->member_nik;
            }
        }
        $empNames = $this->getEmployeeNamesMap($allNiks);

        $rows = [];
        foreach ($soItems as $so) {
            // 1. Total siklus (courier -> return atau courier -> now)
            $endTime = $so->returned_at ?: now();
            $totalCycleSec = $this->calculateWorkingSeconds($so->courier_at, $endTime);

            // 2. Waktu tunggu hitung (dari courier_at s/d hitung pertama)
            $firstCountTime = $so->histories->first()?->created_at;
            $waitCountSec = $firstCountTime ? $this->calculateWorkingSeconds($so->courier_at, $firstCountTime) : $this->calculateWorkingSeconds($so->courier_at, now());

            // 3. Waktu tunggu return (dari hitung terakhir s/d returned_at)
            $lastCountTime = $so->histories->last()?->created_at;
            $waitReturnSec = null;
            if ($lastCountTime) {
                $waitReturnSec = $so->returned_at ? $this->calculateWorkingSeconds($lastCountTime, $so->returned_at) : $this->calculateWorkingSeconds($lastCountTime, now());
            }

            // Tentukan titik bottleneck utama part ini
            $primaryBottleneck = 'Normal';
            $badgeColor = 'success';
            if ($totalCycleSec > 3600) { // Lebih dari 1 jam kerja bersih
                if ($so->current_step === 'READY_TO_RETURN' || ($waitReturnSec && $waitReturnSec > $waitCountSec)) {
                    $primaryBottleneck = 'Menunggu Return Kurir';
                    $badgeColor = 'danger';
                } elseif ($waitCountSec > 1800) {
                    $primaryBottleneck = 'Antrean Meja Hitung';
                    $badgeColor = 'warning';
                } else {
                    $primaryBottleneck = 'Proses Hitung/Mismatch';
                    $badgeColor = 'secondary';
                }
            }

            $loc = Area::formatLocDisplay($so->area, $so->cell);

            $rows[] = [
                'id'                 => $so->id,
                'rack_no'            => $so->rack_no ?: '-',
                'code_part'          => $so->code_part,
                'name_part'          => $so->name_part ?: '-',
                'location'           => $loc,
                'current_step'       => $so->current_step,
                'courier_name'       => $so->courier_nik ? ($empNames[$so->courier_nik] ?? $so->courier_nik) : '-',
                'wait_count_sec'     => $waitCountSec,
                'wait_count_text'    => $this->formatDuration($waitCountSec),
                'wait_return_sec'    => $waitReturnSec ?? 0,
                'wait_return_text'   => $waitReturnSec !== null ? $this->formatDuration($waitReturnSec) : '-',
                'total_cycle_sec'    => $totalCycleSec,
                'total_cycle_text'   => $this->formatDuration($totalCycleSec),
                'bottleneck_tag'     => "<span class='badge bg-{$badgeColor}'>{$primaryBottleneck}</span>",
                'is_returned'        => !empty($so->returned_at),
            ];
        }

        // Urutkan default dari durasi siklus kerja terlama
        usort($rows, fn($a, $b) => $b['total_cycle_sec'] <=> $a['total_cycle_sec']);

        return DataTables::of(collect($rows))
            ->rawColumns(['bottleneck_tag'])
            ->make(true);
    }

    /**
     * Hitung ringkasan rata-rata waktu mengendap (dwell time) per fase
     */
    protected function getBottleneckMetrics(int $eventId): array
    {
        $soItems = SoItem::where('so_event_id', $eventId)
            ->whereNotNull('courier_at')
            ->with(['histories' => function ($q) {
                $q->orderBy('created_at', 'asc');
            }])
            ->get();

        $waitCountDeltas = [];
        $processCountDeltas = [];
        $waitReturnDeltas = [];
        $fullCycleDeltas = [];

        foreach ($soItems as $so) {
            $firstH = $so->histories->first();
            $lastH  = $so->histories->last();

            if ($firstH) {
                $waitCountDeltas[] = $this->calculateWorkingSeconds($so->courier_at, $firstH->created_at);
            }
            if ($firstH && $lastH && $firstH->id !== $lastH->id) {
                $processCountDeltas[] = $this->calculateWorkingSeconds($firstH->created_at, $lastH->created_at);
            }
            if ($lastH && $so->returned_at) {
                $waitReturnDeltas[] = $this->calculateWorkingSeconds($lastH->created_at, $so->returned_at);
            }
            if ($so->returned_at) {
                $fullCycleDeltas[] = $this->calculateWorkingSeconds($so->courier_at, $so->returned_at);
            }
        }

        $avgWaitCount   = !empty($waitCountDeltas) ? round(array_sum($waitCountDeltas) / count($waitCountDeltas)) : 0;
        $avgProcess     = !empty($processCountDeltas) ? round(array_sum($processCountDeltas) / count($processCountDeltas)) : 0;
        $avgWaitReturn  = !empty($waitReturnDeltas) ? round(array_sum($waitReturnDeltas) / count($waitReturnDeltas)) : 0;
        $avgFullCycle   = !empty($fullCycleDeltas) ? round(array_sum($fullCycleDeltas) / count($fullCycleDeltas)) : 0;

        return [
            'avg_wait_count_text'    => $this->formatDuration($avgWaitCount),
            'avg_process_text'       => $this->formatDuration($avgProcess),
            'avg_wait_return_text'   => $this->formatDuration($avgWaitReturn),
            'avg_full_cycle_text'    => $this->formatDuration($avgFullCycle),
            'total_items_analyzed'   => $soItems->count(),
        ];
    }

    // =========================================================================
    // 3. MENU ANALISIS KINERJA & PRODUKTIVITAS PETUGAS
    // =========================================================================

    /**
     * Tampilan Menu Analisis Kinerja & Produktivitas Petugas
     */
    public function productivity(Request $request, $id = null)
    {
        $events = SoEvent::withCount(['parts', 'soItems'])->orderBy('id', 'desc')->get();
        if ($events->isEmpty()) {
            return redirect()->route('admin.dashboard')->with('error', 'Belum ada Event SO yang tersedia.');
        }

        $event = $id ? SoEvent::withCount(['parts', 'soItems'])->findOrFail($id) : ($events->firstWhere('status', 'ACTIVE') ?? $events->first());

        // Ambil data rekap performa per member
        $productivityData = Cache::remember("so_analytics_productivity_{$event->id}", 15, function () use ($event) {
            return $this->getMemberProductivityData($event->id);
        });

        return view('admin.analytics.productivity', compact('event', 'events', 'productivityData'));
    }

    /**
     * Hitung statistik performa dan kecepatan tiap petugas (Kurir, Pos 1, Pos 2, Timbangan, Return)
     */
    protected function getMemberProductivityData(int $eventId): array
    {
        $soItems = SoItem::where('so_event_id', $eventId)
            ->with(['histories' => function ($q) {
                $q->orderBy('created_at', 'asc');
            }])
            ->get();

        $allNiks = [];
        foreach ($soItems as $so) {
            if ($so->courier_nik) $allNiks[] = $so->courier_nik;
            if ($so->return_nik) $allNiks[] = $so->return_nik;
            foreach ($so->histories as $h) {
                if ($h->member_nik) $allNiks[] = $h->member_nik;
            }
        }
        $empNames = $this->getEmployeeNamesMap($allNiks);

        // Agregasi Kurir
        $courierStats = [];
        $courierSorted = $soItems->filter(fn($i) => !empty($i->courier_nik) && !empty($i->courier_at))
            ->sortBy([['courier_nik', 'asc'], ['courier_at', 'asc']]);

        $lastCourierTime = [];
        foreach ($courierSorted as $c) {
            $nik = $c->courier_nik;
            $curr = $c->courier_at;
            if (!isset($courierStats[$nik])) {
                $courierStats[$nik] = [
                    'nik'           => $nik,
                    'name'          => $empNames[$nik] ?? $nik,
                    'total_picks'   => 0,
                    'deltas'        => [],
                ];
            }
            $courierStats[$nik]['total_picks']++;

            if (isset($lastCourierTime[$nik])) {
                $courierStats[$nik]['deltas'][] = $this->calculateWorkingSeconds($lastCourierTime[$nik], $curr);
            }
            $lastCourierTime[$nik] = $curr;
        }

        foreach ($courierStats as &$cs) {
            $avgSec = !empty($cs['deltas']) ? round(array_sum($cs['deltas']) / count($cs['deltas'])) : null;
            $cs['avg_speed_sec'] = $avgSec;
            $cs['avg_speed_text'] = $this->formatDuration($avgSec);
            unset($cs['deltas']);
        }
        unset($cs);
        usort($courierStats, fn($a, $b) => $b['total_picks'] <=> $a['total_picks']);

        // Agregasi Petugas Hitung (Pos 1, Pos 2, Scale)
        $counterStats = [];
        $histories = SoCountHistory::whereIn('so_item_id', $soItems->pluck('id'))
            ->whereNotNull('member_nik')
            ->orderBy('member_nik', 'asc')
            ->orderBy('created_at', 'asc')
            ->get();

        $lastCountTime = [];
        foreach ($histories as $h) {
            $nik = $h->member_nik;
            $curr = $h->created_at;
            if (!isset($counterStats[$nik])) {
                $counterStats[$nik] = [
                    'nik'           => $nik,
                    'name'          => $empNames[$nik] ?? $nik,
                    'pos1_count'    => 0,
                    'pos2_count'    => 0,
                    'scale_count'   => 0,
                    'total_items'   => 0,
                    'total_qty'     => 0,
                    'deltas'        => [],
                ];
            }

            $counterStats[$nik]['total_items']++;
            $counterStats[$nik]['total_qty'] += (int)($h->result_count ?? 0);

            if ($h->count_type === 'POS1') $counterStats[$nik]['pos1_count']++;
            elseif ($h->count_type === 'POS2') $counterStats[$nik]['pos2_count']++;
            elseif ($h->count_type === 'SCALE') $counterStats[$nik]['scale_count']++;

            if (isset($lastCountTime[$nik])) {
                $counterStats[$nik]['deltas'][] = $this->calculateWorkingSeconds($lastCountTime[$nik], $curr);
            }
            $lastCountTime[$nik] = $curr;
        }

        foreach ($counterStats as &$cnt) {
            $avgSec = !empty($cnt['deltas']) ? round(array_sum($cnt['deltas']) / count($cnt['deltas'])) : null;
            $cnt['avg_speed_sec'] = $avgSec;
            $cnt['avg_speed_text'] = $this->formatDuration($avgSec);
            unset($cnt['deltas']);
        }
        unset($cnt);
        usort($counterStats, fn($a, $b) => $b['total_items'] <=> $a['total_items']);

        // Agregasi Kurir Return
        $returnStats = [];
        $returnSorted = $soItems->filter(fn($i) => !empty($i->return_nik) && !empty($i->returned_at))
            ->sortBy([['return_nik', 'asc'], ['returned_at', 'asc']]);

        $lastReturnTime = [];
        foreach ($returnSorted as $r) {
            $nik = $r->return_nik;
            $curr = $r->returned_at;
            if (!isset($returnStats[$nik])) {
                $returnStats[$nik] = [
                    'nik'           => $nik,
                    'name'          => $empNames[$nik] ?? $nik,
                    'total_returns' => 0,
                    'deltas'        => [],
                ];
            }
            $returnStats[$nik]['total_returns']++;

            if (isset($lastReturnTime[$nik])) {
                $returnStats[$nik]['deltas'][] = $this->calculateWorkingSeconds($lastReturnTime[$nik], $curr);
            }
            $lastReturnTime[$nik] = $curr;
        }

        foreach ($returnStats as &$rs) {
            $avgSec = !empty($rs['deltas']) ? round(array_sum($rs['deltas']) / count($rs['deltas'])) : null;
            $rs['avg_speed_sec'] = $avgSec;
            $rs['avg_speed_text'] = $this->formatDuration($avgSec);
            unset($rs['deltas']);
        }
        unset($rs);
        usort($returnStats, fn($a, $b) => $b['total_returns'] <=> $a['total_returns']);

        return [
            'couriers' => $courierStats,
            'counters' => $counterStats,
            'returns'  => $returnStats,
        ];
    }
}
