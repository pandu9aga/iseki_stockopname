<?php

namespace App\Http\Controllers;

use App\Models\Area;
use App\Models\SoEvent;
use App\Models\SoEventPart;
use App\Models\SoItem;
use App\Models\SoCountHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Yajra\DataTables\Facades\DataTables;

class SoTimerController extends Controller
{
    /**
     * Tampilan 1: List Event Stock Opname untuk Modul Timer
     */
    public function index()
    {
        $events = SoEvent::withCount(['parts', 'soItems'])
            ->orderBy('id', 'desc')
            ->get();

        $activeEvent = SoEvent::getActiveEvent();

        return view('admin.timers.index', compact('events', 'activeEvent'));
    }

    /**
     * Tampilan 2: Detail Analisis Timer per Event SO
     */
    public function showEventTimer(Request $request, $id)
    {
        $event = SoEvent::withCount(['parts', 'soItems'])->findOrFail($id);
        $events = SoEvent::orderBy('id', 'desc')->get();

        // Ambil rekap KPI Durasi Singkat (Cache 15 detik agar ringan)
        $summaryStats = Cache::remember("so_timer_summary_{$event->id}", 15, function () use ($event) {
            return $this->calculateEventTimerSummary($event->id);
        });

        // Ambil data Card Area (Cache 15 detik)
        $partMonitoringController = app(\App\Http\Controllers\PartMonitoringController::class);
        $areaCards = Cache::remember("so_area_cards_{$event->id}", 15, function () use ($partMonitoringController, $event) {
            return $partMonitoringController->calculateAreaStatistics($event->id);
        });

        return view('admin.timers.detail', compact('event', 'events', 'summaryStats', 'areaCards'));
    }

    /**
     * Server-side DataTables AJAX Endpoint untuk Tabel Timer Part
     */
    public function timerData(Request $request, $id)
    {
        $eventId = $id;

        // Ambil data snapshot parts
        $partsQuery = SoEventPart::where('so_event_id', $eventId);
        $areaFilter = $request->input('area_no');
        if ($areaFilter !== null && $areaFilter !== '') {
            $filterClean = strtoupper(trim($areaFilter));
            if ($filterClean !== 'TAMBAHAN') {
                $partsQuery->where(function ($q) use ($filterClean) {
                    $q->where('area_no', $filterClean)
                      ->orWhere('area_letter', $filterClean)
                      ->orWhere('location', 'LIKE', $filterClean . '%')
                      ->orWhere('cell', 'LIKE', $filterClean . '%')
                      ->orWhere('loc_cell_display', 'LIKE', $filterClean . '%');
                });
            }
        }
        $snapshotParts = $partsQuery->orderBy('rack_no', 'asc')->get();

        // Ambil seluruh SoItem pada event ini dengan histories-nya
        $soItems = SoItem::where('so_event_id', $eventId)
            ->with(['histories' => function ($q) {
                $q->select('id', 'so_item_id', 'count_type', 'member_nik', 'created_at', 'status', 'result_count')
                  ->orderBy('created_at', 'asc');
            }])
            ->get();

        // Ambil mapping nama karyawan dari DB rifa
        $allNiks = [];
        foreach ($soItems as $so) {
            if ($so->courier_nik) $allNiks[] = $so->courier_nik;
            if ($so->return_nik) $allNiks[] = $so->return_nik;
            foreach ($so->histories as $h) {
                if ($h->member_nik) $allNiks[] = $h->member_nik;
            }
        }
        $allNiks = array_values(array_unique(array_filter($allNiks)));
        $employeeNames = [];
        if (!empty($allNiks)) {
            try {
                $employeeNames = DB::connection('rifa')->table('employees')
                    ->whereIn('nik', $allNiks)
                    ->pluck('nama', 'nik')
                    ->toArray();
            } catch (\Exception $e) {
                $employeeNames = [];
            }
        }
        $getEmpName = function ($nik) use ($employeeNames) {
            if (!$nik || $nik === '-') return '-';
            return $employeeNames[$nik] ?? $nik;
        };

        // =========================================================================
        // ALGORITMA SUPER CEPAT (O(N)): Perhitungan Delta Time per User Sebelumnya
        // =========================================================================

        // 1. Hitung Delta Time Kurir: urutkan semua soItem yang punya courier_at berdasarkan courier_nik, courier_at asc
        $courierSorted = $soItems->filter(fn($i) => !empty($i->courier_nik) && !empty($i->courier_at))
            ->sortBy([
                ['courier_nik', 'asc'],
                ['courier_at', 'asc'],
            ]);

        $courierDeltaMap = []; // [so_item_id => ['delta_seconds' => int, 'prev_time' => Carbon, 'curr_time' => Carbon]]
        $lastCourierTime = []; // [nik => Carbon]

        foreach ($courierSorted as $cItem) {
            $nik = $cItem->courier_nik;
            $currTime = $cItem->courier_at;

            if (isset($lastCourierTime[$nik])) {
                $prevTime = $lastCourierTime[$nik];
                $diffSec = $this->calculateWorkingSeconds($prevTime, $currTime);
                $courierDeltaMap[$cItem->id] = [
                    'delta_seconds' => $diffSec,
                    'prev_time'     => $prevTime,
                    'curr_time'     => $currTime,
                    'is_first'      => false,
                ];
            } else {
                $courierDeltaMap[$cItem->id] = [
                    'delta_seconds' => null,
                    'prev_time'     => null,
                    'curr_time'     => $currTime,
                    'is_first'      => true,
                ];
            }
            $lastCourierTime[$nik] = $currTime;
        }

        // 2. Hitung Delta Time Return: urutkan semua soItem yang punya returned_at berdasarkan return_nik, returned_at asc
        $returnSorted = $soItems->filter(fn($i) => !empty($i->return_nik) && !empty($i->returned_at))
            ->sortBy([
                ['return_nik', 'asc'],
                ['returned_at', 'asc'],
            ]);

        $returnDeltaMap = [];
        $lastReturnTime = [];

        foreach ($returnSorted as $rItem) {
            $nik = $rItem->return_nik;
            $currTime = $rItem->returned_at;

            if (isset($lastReturnTime[$nik])) {
                $prevTime = $lastReturnTime[$nik];
                $diffSec = $this->calculateWorkingSeconds($prevTime, $currTime);
                $returnDeltaMap[$rItem->id] = [
                    'delta_seconds' => $diffSec,
                    'prev_time'     => $prevTime,
                    'curr_time'     => $currTime,
                    'is_first'      => false,
                ];
            } else {
                $returnDeltaMap[$rItem->id] = [
                    'delta_seconds' => null,
                    'prev_time'     => null,
                    'curr_time'     => $currTime,
                    'is_first'      => true,
                ];
            }
            $lastReturnTime[$nik] = $currTime;
        }

        // 3. Hitung Delta Time Penghitungan (Pos 1 / Pos 2 / Timbangan):
        // Kumpulkan semua riwayat per-hitung, urutkan per member_nik, created_at asc
        $allHistories = [];
        foreach ($soItems as $so) {
            foreach ($so->histories as $h) {
                if ($h->member_nik && $h->created_at) {
                    $allHistories[] = [
                        'history_id' => $h->id,
                        'so_item_id' => $so->id,
                        'member_nik' => $h->member_nik,
                        'count_type' => $h->count_type,
                        'time'       => $h->created_at,
                    ];
                }
            }
        }
        $historiesSorted = collect($allHistories)->sortBy([
            ['member_nik', 'asc'],
            ['time', 'asc'],
        ]);

        $countDeltaMap = []; // [so_item_id => array of delta histories]
        $lastCountTime = []; // [member_nik => Carbon]

        foreach ($historiesSorted as $hData) {
            $nik = $hData['member_nik'];
            $currTime = $hData['time'];
            $soId = $hData['so_item_id'];

            if (isset($lastCountTime[$nik])) {
                $prevTime = $lastCountTime[$nik];
                $diffSec = $this->calculateWorkingSeconds($prevTime, $currTime);
                $countDeltaMap[$soId][] = [
                    'delta_seconds' => $diffSec,
                    'count_type'    => $hData['count_type'],
                    'member_nik'    => $nik,
                    'prev_time'     => $prevTime,
                    'curr_time'     => $currTime,
                    'is_first'      => false,
                ];
            } else {
                $countDeltaMap[$soId][] = [
                    'delta_seconds' => null,
                    'count_type'    => $hData['count_type'],
                    'member_nik'    => $nik,
                    'prev_time'     => null,
                    'curr_time'     => $currTime,
                    'is_first'      => true,
                ];
            }
            $lastCountTime[$nik] = $currTime;
        }

        // Index SoItems by tracking code and combo key
        $soMapByTracking = [];
        $soMapByCombo = [];
        $soMapByPartRack = [];
        foreach ($soItems as $so) {
            if ($so->tracking_code) {
                $soMapByTracking[$so->tracking_code] = $so;
            }
            $loc = Area::formatLocDisplay($so->area ?? null, $so->cell ?? null);
            $key = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no)) . '###' . strtoupper(trim($loc));
            $soMapByCombo[$key] = $so;
            if ($so->cell) {
                $cellKey = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no)) . '###' . strtoupper(trim($so->cell));
                $soMapByCombo[$cellKey] = $so;
            }
            $partRackKey = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no));
            $soMapByPartRack[$partRackKey][] = $so;
        }

        // Kelompokkan Snapshot Part jika lokasi sama
        $groupedSnapshot = [];
        foreach ($snapshotParts as $item) {
            $loc = $item->location ?: '-';
            $cell = $item->cell ?: '-';
            $locDisplay = $item->loc_cell_display ?: Area::formatLocDisplay($loc, $cell);
            $detectedAreaLetter = !empty($item->area_letter) ? $item->area_letter : Area::detectAreaLetter($loc, $cell);
            $groupKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no)) . '###' . $detectedAreaLetter;

            if (!isset($groupedSnapshot[$groupKey])) {
                $groupedSnapshot[$groupKey] = [
                    'primary_item' => $item,
                    'items'        => [$item],
                    'locations'    => [$loc],
                    'cells'        => [$cell],
                    'loc_displays' => [$locDisplay],
                    'area_letter'  => $detectedAreaLetter,
                ];
            } else {
                $groupedSnapshot[$groupKey]['items'][] = $item;
                if (!in_array($loc, $groupedSnapshot[$groupKey]['locations'], true)) {
                    $groupedSnapshot[$groupKey]['locations'][] = $loc;
                }
                if (!in_array($cell, $groupedSnapshot[$groupKey]['cells'], true)) {
                    $groupedSnapshot[$groupKey]['cells'][] = $cell;
                }
                if (!in_array($locDisplay, $groupedSnapshot[$groupKey]['loc_displays'], true)) {
                    $groupedSnapshot[$groupKey]['loc_displays'][] = $locDisplay;
                }
            }
        }

        $rows = [];
        foreach ($groupedSnapshot as $group) {
            $item = $group['primary_item'];
            $loc = implode(', ', $group['locations']);
            $cell = implode(', ', $group['cells']);
            $locDisplay = implode(', ', $group['loc_displays']);

            $trackingCode = $item->tracking_code ?: "{$item->item_code}|{$item->part_name}|{$item->rack_no}|{$locDisplay}";
            $comboKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no)) . '###' . strtoupper(trim($locDisplay));

            $soItem = $soMapByTracking[$trackingCode] ?? ($soMapByCombo[$comboKey] ?? null);
            if (!$soItem) {
                $partRackKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no));
                if (isset($soMapByPartRack[$partRackKey]) && count($soMapByPartRack[$partRackKey]) === 1) {
                    $soItem = $soMapByPartRack[$partRackKey][0];
                }
            }

            // Susun info timer
            $rowCourierHtml = '<span class="text-muted">-</span>';
            $rowCourierSec = null;
            $rowCourierNik = null;

            $rowPos1Html = '<span class="text-muted">-</span>';
            $rowPos1Sec  = null;

            $rowPos2Html = '<span class="text-muted">-</span>';
            $rowPos2Sec  = null;

            $rowScaleHtml = '<span class="text-muted">-</span>';
            $rowScaleSec  = null;

            $rowReturnHtml = '<span class="text-muted">-</span>';
            $rowReturnSec = null;
            $rowReturnNik = null;

            $rowCycleHtml = '<span class="text-muted">-</span>';
            $rowCycleSec = null;

            if ($soItem) {
                // 1. Courier Timer
                if ($soItem->courier_nik && $soItem->courier_at) {
                    $cNik = $soItem->courier_nik;
                    $rowCourierNik = $cNik;
                    $cName = $getEmpName($cNik);
                    $cTimeStr = $soItem->courier_at->format('H:i');
                    $cDelta = $courierDeltaMap[$soItem->id] ?? null;

                    if ($cDelta && $cDelta['delta_seconds'] !== null) {
                        $rowCourierSec = $cDelta['delta_seconds'];
                        $durText = $this->formatDuration($rowCourierSec);
                        $prevStr = $cDelta['prev_time']->format('H:i');
                        $badgeBg = $rowCourierSec > 600 ? 'bg-danger-subtle text-danger border border-danger' : ($rowCourierSec > 300 ? 'bg-warning-subtle text-warning border border-warning' : 'bg-success-subtle text-success border border-success');
                        $rowCourierHtml = "<span class='badge {$badgeBg} font-monospace timer-badge'><i class='fas fa-stopwatch me-1'></i>{$durText}</span>
                                           <div class='timer-subtext text-truncate mt-1' title='" . e($cName) . "'><strong>" . e($cName) . "</strong> ({$cTimeStr})</div>
                                           <div class='timer-subtext' style='font-size:0.58rem;'>Sblm: {$prevStr}</div>";
                    } elseif ($cDelta && $cDelta['is_first']) {
                        $rowCourierSec = 0;
                        $rowCourierHtml = "<span class='badge bg-info-subtle text-info border border-info font-monospace timer-badge'>Scan 1st</span>
                                           <div class='timer-subtext text-truncate mt-1' title='" . e($cName) . "'><strong>" . e($cName) . "</strong> ({$cTimeStr})</div>";
                    } else {
                        $rowCourierHtml = "<div class='timer-subtext text-truncate'><strong>" . e($cName) . "</strong> ({$cTimeStr})</div>";
                    }
                }

                // 2. Count Timer dipisah: Pos 1, Pos 2, dan Timbangan (Scale)
                if (isset($countDeltaMap[$soItem->id])) {
                    $hDeltas = $countDeltaMap[$soItem->id];
                    foreach ($hDeltas as $hD) {
                        $mName = $getEmpName($hD['member_nik']);
                        $cType = $hD['count_type'];
                        $hTimeStr = $hD['curr_time']->format('H:i');

                        $durBadge = '';
                        $prevInfo = '';

                        if ($hD['delta_seconds'] !== null) {
                            $durText = $this->formatDuration($hD['delta_seconds']);
                            $prevStr = $hD['prev_time']->format('H:i');
                            $badgeBg = $hD['delta_seconds'] > 300 ? 'bg-warning-subtle text-warning border border-warning' : 'bg-primary-subtle text-primary border border-primary';
                            $durBadge = "<span class='badge {$badgeBg} font-monospace timer-badge'><i class='fas fa-stopwatch me-1'></i>{$durText}</span>";
                            $prevInfo = "<div class='timer-subtext' style='font-size:0.58rem;'>Sblm: {$prevStr}</div>";
                        } else {
                            $durBadge = "<span class='badge bg-info-subtle text-info border border-info font-monospace timer-badge'>Hitung 1st</span>";
                        }

                        $cellContent = "{$durBadge}
                                        <div class='timer-subtext text-truncate mt-1' title='" . e($mName) . "'><strong>" . e($mName) . "</strong> ({$hTimeStr})</div>
                                        {$prevInfo}";

                        if ($cType === 'POS1') {
                            $rowPos1Html = $cellContent;
                            $rowPos1Sec  = $hD['delta_seconds'] ?? 0;
                        } elseif ($cType === 'POS2') {
                            $rowPos2Html = $cellContent;
                            $rowPos2Sec  = $hD['delta_seconds'] ?? 0;
                        } elseif ($cType === 'SCALE') {
                            $rowScaleHtml = $cellContent;
                            $rowScaleSec  = $hD['delta_seconds'] ?? 0;
                        }
                    }
                }

                // 3. Return Timer
                if ($soItem->return_nik && $soItem->returned_at) {
                    $rNik = $soItem->return_nik;
                    $rowReturnNik = $rNik;
                    $rName = $getEmpName($rNik);
                    $rTimeStr = $soItem->returned_at->format('H:i');
                    $rDelta = $returnDeltaMap[$soItem->id] ?? null;

                    if ($rDelta && $rDelta['delta_seconds'] !== null) {
                        $rowReturnSec = $rDelta['delta_seconds'];
                        $durText = $this->formatDuration($rowReturnSec);
                        $prevStr = $rDelta['prev_time']->format('H:i');
                        $badgeBg = $rowReturnSec > 600 ? 'bg-danger-subtle text-danger border border-danger' : 'bg-success-subtle text-success border border-success';
                        $rowReturnHtml = "<span class='badge {$badgeBg} font-monospace timer-badge'><i class='fas fa-undo-alt me-1'></i>{$durText}</span>
                                          <div class='timer-subtext text-truncate mt-1' title='" . e($rName) . "'><strong>" . e($rName) . "</strong> ({$rTimeStr})</div>
                                          <div class='timer-subtext' style='font-size:0.58rem;'>Sblm: {$prevStr}</div>";
                    } elseif ($rDelta && $rDelta['is_first']) {
                        $rowReturnSec = 0;
                        $rowReturnHtml = "<span class='badge bg-info-subtle text-info border border-info font-monospace timer-badge'>Return 1st</span>
                                          <div class='timer-subtext text-truncate mt-1' title='" . e($rName) . "'><strong>" . e($rName) . "</strong> ({$rTimeStr})</div>";
                    } else {
                        $rowReturnHtml = "<div class='timer-subtext text-truncate'><strong>" . e($rName) . "</strong> ({$rTimeStr})</div>";
                    }
                }

                // 4. Total Siklus Part (Dari Scan Kurir sampai Return Rak)
                if ($soItem->courier_at && $soItem->returned_at) {
                    $rowCycleSec = $this->calculateWorkingSeconds($soItem->courier_at, $soItem->returned_at);
                    $durText = $this->formatDuration($rowCycleSec);
                    $rowCycleHtml = "<span class='badge bg-success-subtle text-success border border-success font-monospace timer-badge px-1 py-1'><i class='fas fa-check-double me-1'></i>{$durText}</span>";
                } elseif ($soItem->courier_at) {
                    $rowCycleSec = $this->calculateWorkingSeconds($soItem->courier_at, now());
                    $durText = $this->formatDuration($rowCycleSec);
                    $rowCycleHtml = "<span class='badge bg-warning-subtle text-warning border border-warning font-monospace timer-badge px-1 py-1'><i class='fas fa-spinner fa-spin me-1'></i>{$durText}</span>";
                }
            }

            $rows[] = [
                'id'               => $item->id,
                'rack_no'          => $item->rack_no,
                'area_no'          => $item->area_no ?: '-',
                'loc_display'      => $locDisplay,
                'item_code'        => $item->item_code,
                'part_name'        => $item->part_name,
                'courier_timer'    => $rowCourierHtml,
                'courier_seconds'  => $rowCourierSec ?? 999999,
                'courier_nik'      => $rowCourierNik,
                'pos1_timer'       => $rowPos1Html,
                'pos1_seconds'     => $rowPos1Sec ?? 999999,
                'pos2_timer'       => $rowPos2Html,
                'pos2_seconds'     => $rowPos2Sec ?? 999999,
                'scale_timer'      => $rowScaleHtml,
                'scale_seconds'    => $rowScaleSec ?? 999999,
                'return_timer'     => $rowReturnHtml,
                'return_seconds'   => $rowReturnSec ?? 999999,
                'return_nik'       => $rowReturnNik,
                'cycle_timer'      => $rowCycleHtml,
                'cycle_seconds'    => $rowCycleSec ?? 999999,
                'so_item_id'       => $soItem ? $soItem->id : null,
                'has_courier'      => $soItem && $soItem->courier_nik ? true : false,
                'has_pos1'         => $rowPos1Sec !== null,
                'has_pos2'         => $rowPos2Sec !== null,
                'has_scale'        => $rowScaleSec !== null,
                'has_count'        => ($rowPos1Sec !== null || $rowPos2Sec !== null || $rowScaleSec !== null || ($soItem && $soItem->final_count !== null)),
                'has_return'       => $soItem && $soItem->returned_at ? true : false,
            ];
        }

        // Terapkan filter proses
        $filterCourier = $request->input('filter_courier');
        $filterCount   = $request->input('filter_count');
        $filterMethod  = $request->input('filter_method');
        $filterReturn  = $request->input('filter_return');
        $filterCourierNik = $request->input('filter_courier_nik');
        $filterReturnNik  = $request->input('filter_return_nik');

        $collection = collect($rows);

        if ($filterCourier) {
            if ($filterCourier === 'done') {
                $collection = $collection->filter(fn($r) => !empty($r['has_courier']));
            } elseif ($filterCourier === 'undone') {
                $collection = $collection->filter(fn($r) => empty($r['has_courier']));
            }
        }

        if ($filterCount) {
            if ($filterCount === 'done') {
                $collection = $collection->filter(fn($r) => !empty($r['has_count']));
            } elseif ($filterCount === 'undone') {
                $collection = $collection->filter(fn($r) => empty($r['has_count']));
            }
        }

        if ($filterMethod) {
            if ($filterMethod === 'manual') {
                $collection = $collection->filter(fn($r) => !empty($r['has_pos1']) || !empty($r['has_pos2']));
            } elseif ($filterMethod === 'scale') {
                $collection = $collection->filter(fn($r) => !empty($r['has_scale']));
            }
        }

        if ($filterReturn) {
            if ($filterReturn === 'done') {
                $collection = $collection->filter(fn($r) => !empty($r['has_return']));
            } elseif ($filterReturn === 'undone') {
                $collection = $collection->filter(fn($r) => empty($r['has_return']));
            }
        }

        if ($filterCourierNik) {
            $collection = $collection->filter(fn($r) => $r['courier_nik'] === $filterCourierNik);
        }
        if ($filterReturnNik) {
            $collection = $collection->filter(fn($r) => $r['return_nik'] === $filterReturnNik);
        }

        return DataTables::of($collection)
            ->addIndexColumn()
            ->rawColumns(['courier_timer', 'pos1_timer', 'pos2_timer', 'scale_timer', 'return_timer', 'cycle_timer', 'loc_display', 'part_name', 'area_no', 'rack_no'])
            ->make(true);
    }

    /**
     * Export Excel Data Timer & Lead Time SO Sesuai Filter yang Aktif
     */
    public function exportTimerExcel(Request $request, $id)
    {
        $event = SoEvent::findOrFail($id);
        $eventId = $event->id;

        // Ambil parameter filter
        $areaFilter    = $request->query('area_no');
        $filterCourier = $request->query('filter_courier');
        $filterCount   = $request->query('filter_count');
        $filterMethod  = $request->query('filter_method');
        $filterReturn  = $request->query('filter_return');

        // 1. Ambil data snapshot parts
        $partsQuery = SoEventPart::where('so_event_id', $eventId);
        if ($areaFilter !== null && $areaFilter !== '') {
            $filterClean = strtoupper(trim($areaFilter));
            if ($filterClean !== 'TAMBAHAN') {
                $partsQuery->where(function ($q) use ($filterClean) {
                    $q->where('area_no', $filterClean)
                      ->orWhere('area_letter', $filterClean)
                      ->orWhere('location', 'LIKE', $filterClean . '%')
                      ->orWhere('cell', 'LIKE', $filterClean . '%')
                      ->orWhere('loc_cell_display', 'LIKE', $filterClean . '%');
                });
            }
        }
        $snapshotParts = $partsQuery->orderBy('rack_no', 'asc')->get();

        // 2. Ambil seluruh SoItem pada event ini dengan histories-nya
        $soItems = SoItem::where('so_event_id', $eventId)
            ->with(['histories' => function ($q) {
                $q->select('id', 'so_item_id', 'count_type', 'member_nik', 'created_at', 'status', 'result_count')
                  ->orderBy('created_at', 'asc');
            }])
            ->get();

        // 3. Ambil mapping nama karyawan
        $allNiks = [];
        foreach ($soItems as $so) {
            if ($so->courier_nik) $allNiks[] = $so->courier_nik;
            if ($so->return_nik) $allNiks[] = $so->return_nik;
            foreach ($so->histories as $h) {
                if ($h->member_nik) $allNiks[] = $h->member_nik;
            }
        }
        $allNiks = array_values(array_unique(array_filter($allNiks)));
        $employeeNames = [];
        if (!empty($allNiks)) {
            try {
                $employeeNames = DB::connection('rifa')->table('employees')
                    ->whereIn('nik', $allNiks)
                    ->pluck('nama', 'nik')
                    ->toArray();
            } catch (\Exception $e) {
                $employeeNames = [];
            }
        }
        $getEmpName = function ($nik) use ($employeeNames) {
            if (!$nik || $nik === '-') return '-';
            return $employeeNames[$nik] ?? $nik;
        };

        // 4. Hitung Delta Time Kurir
        $courierSorted = $soItems->filter(fn($i) => !empty($i->courier_nik) && !empty($i->courier_at))
            ->sortBy([['courier_nik', 'asc'], ['courier_at', 'asc']]);
        $courierDeltaMap = [];
        $lastCourierTime = [];
        foreach ($courierSorted as $cItem) {
            $nik = $cItem->courier_nik;
            $currTime = $cItem->courier_at;
            if (isset($lastCourierTime[$nik])) {
                $prevTime = $lastCourierTime[$nik];
                $diffSec = $this->calculateWorkingSeconds($prevTime, $currTime);
                $courierDeltaMap[$cItem->id] = [
                    'delta_seconds' => $diffSec,
                    'prev_time'     => $prevTime,
                    'curr_time'     => $currTime,
                    'is_first'      => false,
                ];
            } else {
                $courierDeltaMap[$cItem->id] = [
                    'delta_seconds' => null,
                    'prev_time'     => null,
                    'curr_time'     => $currTime,
                    'is_first'      => true,
                ];
            }
            $lastCourierTime[$nik] = $currTime;
        }

        // 5. Hitung Delta Time Return
        $returnSorted = $soItems->filter(fn($i) => !empty($i->return_nik) && !empty($i->returned_at))
            ->sortBy([['return_nik', 'asc'], ['returned_at', 'asc']]);
        $returnDeltaMap = [];
        $lastReturnTime = [];
        foreach ($returnSorted as $rItem) {
            $nik = $rItem->return_nik;
            $currTime = $rItem->returned_at;
            if (isset($lastReturnTime[$nik])) {
                $prevTime = $lastReturnTime[$nik];
                $diffSec = $this->calculateWorkingSeconds($prevTime, $currTime);
                $returnDeltaMap[$rItem->id] = [
                    'delta_seconds' => $diffSec,
                    'prev_time'     => $prevTime,
                    'curr_time'     => $currTime,
                    'is_first'      => false,
                ];
            } else {
                $returnDeltaMap[$rItem->id] = [
                    'delta_seconds' => null,
                    'prev_time'     => null,
                    'curr_time'     => $currTime,
                    'is_first'      => true,
                ];
            }
            $lastReturnTime[$nik] = $currTime;
        }

        // 6. Hitung Delta Time Penghitungan (Pos 1 / Pos 2 / Timbangan)
        $allHistories = [];
        foreach ($soItems as $so) {
            foreach ($so->histories as $h) {
                if ($h->member_nik && $h->created_at) {
                    $allHistories[] = [
                        'history_id' => $h->id,
                        'so_item_id' => $so->id,
                        'member_nik' => $h->member_nik,
                        'count_type' => $h->count_type,
                        'time'       => $h->created_at,
                    ];
                }
            }
        }
        $historiesSorted = collect($allHistories)->sortBy([['member_nik', 'asc'], ['time', 'asc']]);
        $countDeltaMap = [];
        $lastCountTime = [];
        foreach ($historiesSorted as $hData) {
            $nik = $hData['member_nik'];
            $currTime = $hData['time'];
            $soId = $hData['so_item_id'];
            if (isset($lastCountTime[$nik])) {
                $prevTime = $lastCountTime[$nik];
                $diffSec = $this->calculateWorkingSeconds($prevTime, $currTime);
                $countDeltaMap[$soId][] = [
                    'delta_seconds' => $diffSec,
                    'count_type'    => $hData['count_type'],
                    'member_nik'    => $nik,
                    'prev_time'     => $prevTime,
                    'curr_time'     => $currTime,
                    'is_first'      => false,
                ];
            } else {
                $countDeltaMap[$soId][] = [
                    'delta_seconds' => null,
                    'count_type'    => $hData['count_type'],
                    'member_nik'    => $nik,
                    'prev_time'     => null,
                    'curr_time'     => $currTime,
                    'is_first'      => true,
                ];
            }
            $lastCountTime[$nik] = $currTime;
        }

        // Index SoItems
        $soMapByTracking = [];
        $soMapByCombo = [];
        $soMapByPartRack = [];
        foreach ($soItems as $so) {
            if ($so->tracking_code) {
                $soMapByTracking[$so->tracking_code] = $so;
            }
            $loc = Area::formatLocDisplay($so->area ?? null, $so->cell ?? null);
            $key = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no)) . '###' . strtoupper(trim($loc));
            $soMapByCombo[$key] = $so;
            if ($so->cell) {
                $cellKey = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no)) . '###' . strtoupper(trim($so->cell));
                $soMapByCombo[$cellKey] = $so;
            }
            $partRackKey = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no));
            $soMapByPartRack[$partRackKey][] = $so;
        }

        // Susun baris data export
        $exportRows = [];
        foreach ($snapshotParts as $item) {
            $locDisplay = $item->loc_cell_display ?: Area::formatLocDisplay($item->location, $item->cell);
            $trackingCode = $item->tracking_code ?: "{$item->item_code}|{$item->part_name}|{$item->rack_no}|{$locDisplay}";
            $comboKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no)) . '###' . strtoupper(trim($locDisplay));

            $soItem = null;
            if (isset($soMapByTracking[$trackingCode])) {
                $soItem = $soMapByTracking[$trackingCode];
            } elseif (isset($soMapByCombo[$comboKey])) {
                $soItem = $soMapByCombo[$comboKey];
            } else {
                $partRackKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no));
                if (isset($soMapByPartRack[$partRackKey]) && count($soMapByPartRack[$partRackKey]) === 1) {
                    $soItem = $soMapByPartRack[$partRackKey][0];
                }
            }

            // Inisialisasi teks untuk kolom Excel
            $courierText = '-';
            $courierName = '-';
            $courierTime = '-';
            $hasCourier  = false;

            $pos1Text = '-';
            $pos1Name = '-';
            $pos1Time = '-';
            $hasPos1  = false;

            $pos2Text = '-';
            $pos2Name = '-';
            $pos2Time = '-';
            $hasPos2  = false;

            $scaleText = '-';
            $scaleName = '-';
            $scaleTime = '-';
            $hasScale  = false;

            $returnText = '-';
            $returnName = '-';
            $returnTime = '-';
            $hasReturn  = false;

            $cycleText = '-';

            if ($soItem) {
                // 1. Kurir
                if ($soItem->courier_nik && $soItem->courier_at) {
                    $hasCourier = true;
                    $courierName = $getEmpName($soItem->courier_nik);
                    $courierTime = $soItem->courier_at->format('d/m H:i');
                    $cDelta = $courierDeltaMap[$soItem->id] ?? null;
                    if ($cDelta && $cDelta['delta_seconds'] !== null) {
                        $courierText = $this->formatDuration($cDelta['delta_seconds']);
                    } elseif ($cDelta && $cDelta['is_first']) {
                        $courierText = 'Scan 1st';
                    }
                }

                // 2. Pos 1, Pos 2, Scale
                if (isset($countDeltaMap[$soItem->id])) {
                    foreach ($countDeltaMap[$soItem->id] as $hD) {
                        $mName = $getEmpName($hD['member_nik']);
                        $cType = $hD['count_type'];
                        $hTime = $hD['curr_time']->format('d/m H:i');
                        $dur = $hD['delta_seconds'] !== null ? $this->formatDuration($hD['delta_seconds']) : 'Hitung 1st';

                        if ($cType === 'POS1') {
                            $hasPos1 = true;
                            $pos1Text = $dur;
                            $pos1Name = $mName;
                            $pos1Time = $hTime;
                        } elseif ($cType === 'POS2') {
                            $hasPos2 = true;
                            $pos2Text = $dur;
                            $pos2Name = $mName;
                            $pos2Time = $hTime;
                        } elseif ($cType === 'SCALE') {
                            $hasScale = true;
                            $scaleText = $dur;
                            $scaleName = $mName;
                            $scaleTime = $hTime;
                        }
                    }
                }

                // 3. Return
                if ($soItem->return_nik && $soItem->returned_at) {
                    $hasReturn = true;
                    $returnName = $getEmpName($soItem->return_nik);
                    $returnTime = $soItem->returned_at->format('d/m H:i');
                    $rDelta = $returnDeltaMap[$soItem->id] ?? null;
                    if ($rDelta && $rDelta['delta_seconds'] !== null) {
                        $returnText = $this->formatDuration($rDelta['delta_seconds']);
                    } elseif ($rDelta && $rDelta['is_first']) {
                        $returnText = 'Return 1st';
                    }
                }

                // 4. Siklus
                if ($soItem->courier_at && $soItem->returned_at) {
                    $cycleSec = $this->calculateWorkingSeconds($soItem->courier_at, $soItem->returned_at);
                    $cycleText = $this->formatDuration($cycleSec);
                } elseif ($soItem->courier_at) {
                    $cycleSec = $this->calculateWorkingSeconds($soItem->courier_at, now());
                    $cycleText = $this->formatDuration($cycleSec) . ' (Proses)';
                }
            }

            $hasCount = $hasPos1 || $hasPos2 || $hasScale || ($soItem && $soItem->final_count !== null);

            $exportRows[] = [
                'rack_no'       => $item->rack_no,
                'area_no'       => $item->area_no ?: '-',
                'loc_display'   => $locDisplay,
                'item_code'     => $item->item_code,
                'part_name'     => $item->part_name,
                // Kurir
                'courier_dur'   => $courierText,
                'courier_name'  => $courierName,
                'courier_time'  => $courierTime,
                // Pos 1
                'pos1_dur'      => $pos1Text,
                'pos1_name'     => $pos1Name,
                'pos1_time'     => $pos1Time,
                // Pos 2
                'pos2_dur'      => $pos2Text,
                'pos2_name'     => $pos2Name,
                'pos2_time'     => $pos2Time,
                // Timbangan
                'scale_dur'     => $scaleText,
                'scale_name'    => $scaleName,
                'scale_time'    => $scaleTime,
                // Return
                'return_dur'    => $returnText,
                'return_name'   => $returnName,
                'return_time'   => $returnTime,
                // Siklus
                'cycle_dur'     => $cycleText,
                // Flag filter
                'has_courier'   => $hasCourier,
                'has_pos1'      => $hasPos1,
                'has_pos2'      => $hasPos2,
                'has_scale'     => $hasScale,
                'has_count'     => $hasCount,
                'has_return'    => $hasReturn,
            ];
        }

        // Terapkan filter proses
        if ($filterCourier || $filterCount || $filterMethod || $filterReturn) {
            $exportRows = array_values(array_filter($exportRows, function ($r) use ($filterCourier, $filterCount, $filterMethod, $filterReturn) {
                if ($filterCourier === 'done' && empty($r['has_courier'])) return false;
                if ($filterCourier === 'undone' && !empty($r['has_courier'])) return false;

                if ($filterCount === 'done' && empty($r['has_count'])) return false;
                if ($filterCount === 'undone' && !empty($r['has_count'])) return false;

                if ($filterMethod === 'manual' && empty($r['has_pos1']) && empty($r['has_pos2'])) return false;
                if ($filterMethod === 'scale' && empty($r['has_scale'])) return false;

                if ($filterReturn === 'done' && empty($r['has_return'])) return false;
                if ($filterReturn === 'undone' && !empty($r['has_return'])) return false;

                return true;
            }));
        }

        // Bangun Spreadsheet
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Timer & Lead Time SO');
        $sheet->setShowGridLines(true);

        // Judul Laporan
        $filterParts = [];
        if ($areaFilter !== null && $areaFilter !== '') $filterParts[] = 'Area: ' . $areaFilter;
        if ($filterCourier) $filterParts[] = 'Kurir: ' . strtoupper($filterCourier);
        if ($filterCount) $filterParts[] = 'Hitung: ' . strtoupper($filterCount);
        if ($filterMethod) $filterParts[] = 'Metode: ' . strtoupper($filterMethod);
        if ($filterReturn) $filterParts[] = 'Return: ' . strtoupper($filterReturn);

        $filterInfo = !empty($filterParts) ? ' [Filter: ' . implode(', ', $filterParts) . ']' : ' [Semua Data]';
        $sheet->setCellValue('A1', 'LAPORAN TIMER & LEAD TIME STOCK OPNAME' . $filterInfo);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('1B2A47'));

        $sheet->setCellValue('A2', 'Event: ' . $event->event_name . ' (' . $event->event_code . ') | Waktu Download: ' . now()->format('d/m/Y H:i:s') . ' | Total Data: ' . count($exportRows));
        $sheet->getStyle('A2')->getFont()->setSize(10)->setItalic(true);

        // Header Kolom 2 Baris (Baris 4 & 5)
        $sheet->setCellValue('A4', 'No');
        $sheet->mergeCells('A4:A5');

        $sheet->setCellValue('B4', 'Nomor Rak');
        $sheet->mergeCells('B4:B5');

        $sheet->setCellValue('C4', 'Area');
        $sheet->mergeCells('C4:C5');

        $sheet->setCellValue('D4', 'Lokasi / Cell');
        $sheet->mergeCells('D4:D5');

        $sheet->setCellValue('E4', 'Kode Part');
        $sheet->mergeCells('E4:E5');

        $sheet->setCellValue('F4', 'Nama Part');
        $sheet->mergeCells('F4:F5');

        // Kurir
        $sheet->setCellValue('G4', 'Kurir (Pick)');
        $sheet->mergeCells('G4:I4');
        $sheet->setCellValue('G5', 'Durasi');
        $sheet->setCellValue('H5', 'Petugas');
        $sheet->setCellValue('I5', 'Waktu Scan');

        // Pos 1
        $sheet->setCellValue('J4', 'Pos 1 (Manual)');
        $sheet->mergeCells('J4:L4');
        $sheet->setCellValue('J5', 'Durasi');
        $sheet->setCellValue('K5', 'Petugas');
        $sheet->setCellValue('L5', 'Waktu Scan');

        // Pos 2
        $sheet->setCellValue('M4', 'Pos 2 (Manual)');
        $sheet->mergeCells('M4:O4');
        $sheet->setCellValue('M5', 'Durasi');
        $sheet->setCellValue('N5', 'Petugas');
        $sheet->setCellValue('O5', 'Waktu Scan');

        // Timbangan
        $sheet->setCellValue('P4', 'Timbangan (Scale)');
        $sheet->mergeCells('P4:R4');
        $sheet->setCellValue('P5', 'Durasi');
        $sheet->setCellValue('Q5', 'Petugas');
        $sheet->setCellValue('R5', 'Waktu Scan');

        // Return
        $sheet->setCellValue('S4', 'Return (Balik Rak)');
        $sheet->mergeCells('S4:U4');
        $sheet->setCellValue('S5', 'Durasi');
        $sheet->setCellValue('T5', 'Petugas');
        $sheet->setCellValue('U5', 'Waktu Scan');

        // Siklus
        $sheet->setCellValue('V4', 'Total Siklus');
        $sheet->mergeCells('V4:V5');

        // Styling Header (A4:V5)
        $headerRange = 'A4:V5';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFF'));
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1B2A47');
        $sheet->getStyle($headerRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(22);
        $sheet->getRowDimension(5)->setRowHeight(20);

        // Isi Data
        $currentRow = 6;
        foreach ($exportRows as $index => $row) {
            $sheet->setCellValue('A' . $currentRow, $index + 1);
            $sheet->setCellValue('B' . $currentRow, $row['rack_no']);
            $sheet->setCellValue('C' . $currentRow, $row['area_no']);
            $sheet->setCellValue('D' . $currentRow, $row['loc_display']);
            $sheet->setCellValue('E' . $currentRow, $row['item_code']);
            $sheet->setCellValue('F' . $currentRow, $row['part_name']);

            // Kurir
            $sheet->setCellValue('G' . $currentRow, $row['courier_dur']);
            $sheet->setCellValue('H' . $currentRow, $row['courier_name']);
            $sheet->setCellValue('I' . $currentRow, $row['courier_time']);

            // Pos 1
            $sheet->setCellValue('J' . $currentRow, $row['pos1_dur']);
            $sheet->setCellValue('K' . $currentRow, $row['pos1_name']);
            $sheet->setCellValue('L' . $currentRow, $row['pos1_time']);

            // Pos 2
            $sheet->setCellValue('M' . $currentRow, $row['pos2_dur']);
            $sheet->setCellValue('N' . $currentRow, $row['pos2_name']);
            $sheet->setCellValue('O' . $currentRow, $row['pos2_time']);

            // Timbangan
            $sheet->setCellValue('P' . $currentRow, $row['scale_dur']);
            $sheet->setCellValue('Q' . $currentRow, $row['scale_name']);
            $sheet->setCellValue('R' . $currentRow, $row['scale_time']);

            // Return
            $sheet->setCellValue('S' . $currentRow, $row['return_dur']);
            $sheet->setCellValue('T' . $currentRow, $row['return_name']);
            $sheet->setCellValue('U' . $currentRow, $row['return_time']);

            // Siklus
            $sheet->setCellValue('V' . $currentRow, $row['cycle_dur']);

            $currentRow++;
        }

        $lastDataRow = max($currentRow - 1, 5);
        $sheet->getStyle('A4:V' . $lastDataRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF000000'));
        $sheet->getStyle('A6:A' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('B6:E' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('G6:V' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->getStyle('A6:V' . $lastDataRow)->getAlignment()->setWrapText(true);
        $sheet->getStyle('A6:V' . $lastDataRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->setAutoFilter('A5:V' . $lastDataRow);

        $columnWidths = [
            'A' => 6,   // No
            'B' => 12,  // Rak
            'C' => 10,  // Area
            'D' => 14,  // Lokasi
            'E' => 15,  // Kode Part
            'F' => 24,  // Nama Part
            'G' => 12,  // Kurir Dur
            'H' => 16,  // Kurir PIC
            'I' => 13,  // Kurir Time
            'J' => 12,  // Pos1 Dur
            'K' => 16,  // Pos1 PIC
            'L' => 13,  // Pos1 Time
            'M' => 12,  // Pos2 Dur
            'N' => 16,  // Pos2 PIC
            'O' => 13,  // Pos2 Time
            'P' => 12,  // Scale Dur
            'Q' => 16,  // Scale PIC
            'R' => 13,  // Scale Time
            'S' => 12,  // Return Dur
            'T' => 16,  // Return PIC
            'U' => 13,  // Return Time
            'V' => 14,  // Siklus
        ];

        foreach ($columnWidths as $col => $w) {
            $sheet->getColumnDimension($col)->setAutoSize(false);
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $cleanEventCode = preg_replace('/[^A-Za-z0-9_\-]/', '_', $event->event_code);
        $fileName = 'Timer_LeadTime_SO_' . $cleanEventCode . '_' . date('Ymd_His') . '.xlsx';

        $writer = new Xlsx($spreadsheet);
        return response()->streamDownload(function () use ($writer) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $writer->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Hitung Rekap KPI Rata-rata Durasi Step untuk Header Event (Kurir, Pos 1, Pos 2, Scale, Return, Siklus)
     */
    protected function calculateEventTimerSummary($eventId)
    {
        $soItems = SoItem::where('so_event_id', $eventId)
            ->select('id', 'courier_nik', 'courier_at', 'return_nik', 'returned_at')
            ->get();

        // 1. Rata-rata Kurir
        $courierSorted = $soItems->filter(fn($i) => !empty($i->courier_nik) && !empty($i->courier_at))
            ->sortBy([
                ['courier_nik', 'asc'],
                ['courier_at', 'asc'],
            ]);

        $courierDeltas = [];
        $lastCourierTime = [];
        foreach ($courierSorted as $item) {
            $nik = $item->courier_nik;
            $curr = $item->courier_at;
            if (isset($lastCourierTime[$nik])) {
                $courierDeltas[] = $this->calculateWorkingSeconds($lastCourierTime[$nik], $curr);
            }
            $lastCourierTime[$nik] = $curr;
        }
        $avgCourierSec = !empty($courierDeltas) ? round(array_sum($courierDeltas) / count($courierDeltas)) : null;

        // 2. Rata-rata Pos 1, Pos 2, Timbangan (Scale)
        $soItemIds = $soItems->pluck('id')->toArray();
        $histories = SoCountHistory::whereIn('so_item_id', $soItemIds)
            ->select('id', 'so_item_id', 'count_type', 'member_nik', 'created_at')
            ->orderBy('created_at', 'asc')
            ->get();

        $calcTypeAvg = function ($type) use ($histories) {
            $filtered = $histories->where('count_type', $type)->sortBy([
                ['member_nik', 'asc'],
                ['created_at', 'asc'],
            ]);
            $deltas = [];
            $lastTimes = [];
            foreach ($filtered as $h) {
                $nik = $h->member_nik;
                $curr = $h->created_at;
                if (isset($lastTimes[$nik])) {
                    $deltas[] = $this->calculateWorkingSeconds($lastTimes[$nik], $curr);
                }
                $lastTimes[$nik] = $curr;
            }
            return !empty($deltas) ? round(array_sum($deltas) / count($deltas)) : null;
        };

        $avgPos1Sec  = $calcTypeAvg('POS1');
        $avgPos2Sec  = $calcTypeAvg('POS2');
        $avgScaleSec = $calcTypeAvg('SCALE');

        // 3. Rata-rata Return
        $returnSorted = $soItems->filter(fn($i) => !empty($i->return_nik) && !empty($i->returned_at))
            ->sortBy([
                ['return_nik', 'asc'],
                ['returned_at', 'asc'],
            ]);

        $returnDeltas = [];
        $lastReturnTime = [];
        foreach ($returnSorted as $item) {
            $nik = $item->return_nik;
            $curr = $item->returned_at;
            if (isset($lastReturnTime[$nik])) {
                $returnDeltas[] = $this->calculateWorkingSeconds($lastReturnTime[$nik], $curr);
            }
            $lastReturnTime[$nik] = $curr;
        }
        $avgReturnSec = !empty($returnDeltas) ? round(array_sum($returnDeltas) / count($returnDeltas)) : null;

        // 4. Rata-rata Siklus Part (Courier -> Return)
        $completedCycles = $soItems->filter(fn($i) => !empty($i->courier_at) && !empty($i->returned_at))
            ->map(fn($i) => $this->calculateWorkingSeconds($i->courier_at, $i->returned_at))
            ->toArray();
        $avgCycleSec = !empty($completedCycles) ? round(array_sum($completedCycles) / count($completedCycles)) : null;

        return [
            'total_scanned_courier' => $soItems->whereNotNull('courier_at')->count(),
            'total_returned'        => $soItems->whereNotNull('returned_at')->count(),
            'avg_courier_formatted' => $avgCourierSec !== null ? $this->formatDuration($avgCourierSec) : '-',
            'avg_pos1_formatted'    => $avgPos1Sec !== null ? $this->formatDuration($avgPos1Sec) : '-',
            'avg_pos2_formatted'    => $avgPos2Sec !== null ? $this->formatDuration($avgPos2Sec) : '-',
            'avg_scale_formatted'   => $avgScaleSec !== null ? $this->formatDuration($avgScaleSec) : '-',
            'avg_return_formatted'  => $avgReturnSec !== null ? $this->formatDuration($avgReturnSec) : '-',
            'avg_cycle_formatted'   => $avgCycleSec !== null ? $this->formatDuration($avgCycleSec) : '-',
        ];
    }

    /**
     * Format durasi detik ke teks rapi (contoh: 2 j 15 mnt, 4 mnt 12 dtk, 45 dtk)
     */
    protected function formatDuration($seconds)
    {
        if ($seconds === null) return '-';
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
     * Dapatkan rentang jam kerja aktif berdasarkan hari (Senin - Kamis vs Jumat)
     * Jam kerja:
     * Senin - Kamis: 07:30 - 10:00, 10:10 - 12:00, 12:40 - 15:00, 15:10 - 16:30
     * Jumat        : 07:30 - 10:00, 10:10 - 11:50, 13:00 - 15:00, 15:10 - 17:00
     */
    protected function getWorkingWindows(\Carbon\Carbon $date): array
    {
        $day = $date->dayOfWeekIso; // 1 (Senin) - 7 (Minggu)

        // Akhir pekan (Sabtu & Minggu libur kerja)
        if ($day > 5) {
            return [];
        }

        if ($day === 5) {
            // Hari Jumat
            return [
                ['07:30:00', '10:00:00'],
                ['10:10:00', '11:50:00'],
                ['13:00:00', '15:00:00'],
                ['15:10:00', '17:00:00'],
            ];
        }

        // Senin s/d Kamis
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

        $start = $startTime instanceof \Carbon\Carbon ? $startTime->copy() : \Carbon\Carbon::parse($startTime);
        $end   = $endTime instanceof \Carbon\Carbon ? $endTime->copy() : \Carbon\Carbon::parse($endTime);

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
                $winStart = \Carbon\Carbon::parse($currentDay->format('Y-m-d') . ' ' . $window[0]);
                $winEnd   = \Carbon\Carbon::parse($currentDay->format('Y-m-d') . ' ' . $window[1]);

                // Cari irisan waktu [start, end] dengan window kerja [winStart, winEnd]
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
}
