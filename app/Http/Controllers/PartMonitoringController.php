<?php

namespace App\Http\Controllers;

use App\Models\Area;
use App\Models\AuditorRecord;
use App\Models\SoCountHistory;
use App\Models\SoEvent;
use App\Models\SoEventPart;
use App\Models\SoItem;
use App\Models\SoScaleSession;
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

class PartMonitoringController extends Controller
{
    /**
     * Tampilan 1: List Event / Jadwal Stock Opname untuk Member
     */
    public function index(Request $request)
    {
        $member = Auth::guard('member')->user();
        if (!$member) {
            return redirect()->route('page.login');
        }

        $events = SoEvent::withCount(['parts', 'soItems'])
            ->orderBy('id', 'desc')
            ->get();

        $activeEvent = SoEvent::getActiveEvent();

        return view('member.part_events', compact('member', 'events', 'activeEvent'));
    }

    /**
     * Tampilan 2: Detail List Part dari Event SO Tertentu
     */
    public function showEvent(Request $request, $id)
    {
        $member = Auth::guard('member')->user();
        if (!$member) {
            return redirect()->route('page.login');
        }

        $event = SoEvent::withCount(['parts', 'soItems'])->findOrFail($id);
        $events = SoEvent::orderBy('id', 'desc')->get();

        // Summary statistics untuk event ini
        $totalStockopname = SoItem::where('so_event_id', $event->id)->count();
        // Total part on progress (sudah masuk SO tapi BELUM RETURNED ke rak)
        $totalProgress = SoItem::where('so_event_id', $event->id)
            ->where('current_step', '!=', 'RETURNED')
            ->whereNull('returned_at')
            ->count();
        $totalReadyToCount = SoItem::where('so_event_id', $event->id)->where('current_step', 'READY_TO_COUNT')->count();
        // Total selesai (sudah kembali ke rak)
        $totalCounted = SoItem::where('so_event_id', $event->id)
            ->where(function ($q) {
                $q->where('current_step', 'RETURNED')
                  ->orWhereNotNull('returned_at');
            })
            ->count();
        // Total part yang belum disentuh (total snapshot dikurangi total SO items yang ada di snapshot)
        // Diselaraskan: Waiting = max(0, totalPart - (totalCounted + totalProgress))
        $totalUncounted = max(0, (int)$event->parts_count - (int)($totalCounted + $totalProgress));
        
        // Total part/rak-loc unik yang diaudit (bukan jumlah baris riwayat audit)
        $totalAudited = AuditorRecord::where('so_event_id', $event->id)
            ->selectRaw('COUNT(DISTINCT CONCAT(COALESCE(rack_no, ""), "###", COALESCE(location, ""), "###", COALESCE(cell, ""), "###", COALESCE(code_part, ""))) as total')
            ->value('total') ?? 0;

        // Total item yang dihitung NG (mismatch atau riwayat NG)
        $totalNg = SoItem::where('so_event_id', $event->id)
            ->where(function ($q) {
                $q->where('current_step', 'MISMATCH_NG')
                  ->orWhereHas('histories', function ($sub) {
                      $sub->where('status', 'NG');
                  });
            })->count();

        // Total item yang diaudit NG (hasil audit beda dengan hasil final SO)
        $totalAuditNg = AuditorRecord::where('auditor_records.so_event_id', $event->id)
            ->join('so_items', function ($join) {
                $join->on('auditor_records.so_item_id', '=', 'so_items.id')
                    ->orWhere(function ($q) {
                        $q->whereNull('auditor_records.so_item_id')
                          ->whereColumn('auditor_records.tracking_code', 'so_items.tracking_code');
                    });
            })
            ->where(function ($q) {
                $q->where('auditor_records.audit_status', 'NG')
                  ->orWhereRaw('auditor_records.audited_count != so_items.final_count');
            })
            ->selectRaw('COUNT(DISTINCT CONCAT(COALESCE(auditor_records.rack_no, ""), "###", COALESCE(auditor_records.location, ""), "###", COALESCE(auditor_records.cell, ""), "###", COALESCE(auditor_records.code_part, ""))) as total')
            ->value('total') ?? 0;

        // Hitung statistik per area_no (Card Grid Area) dengan cache singkat 15 detik
        $areaCards = Cache::remember("so_area_cards_{$event->id}", 15, function () use ($event) {
            return $this->calculateAreaStatistics($event->id);
        });

        return view('member.part_list', compact(
            'member',
            'event',
            'events',
            'totalStockopname',
            'totalProgress',
            'totalReadyToCount',
            'totalCounted',
            'totalUncounted',
            'totalAudited',
            'totalNg',
            'totalAuditNg',
            'areaCards'
        ));
    }

    /**
     * DataTables AJAX Endpoint untuk List Part & Riwayat Tahap SO per Event
     */
    public function data(Request $request, $id = null)
    {
        $isMember = Auth::guard('member')->check();
        $isAdminOrAuditor = Auth::guard('admin')->check() || Auth::guard('auditor')->check();
        $hideQty = $isMember && !$isAdminOrAuditor;

        $eventId = $id ?: $request->input('event_id');
        $areaNoFilter = $request->input('area_no'); // Opsional: filter per nomor area card
        $quickRackFilter = $request->input('quick_rack'); // Quick search rak

        if (!$eventId) {
            $active = SoEvent::getActiveEvent();
            $eventId = $active ? $active->id : null;
        }

        // Ambil data snapshot parts dari tabel so_event_parts berdasarkan eventId
        $partsQuery = SoEventPart::query();
        if ($eventId) {
            $partsQuery->where('so_event_id', $eventId);
        } else {
            $firstEv = SoEvent::orderBy('id', 'desc')->first();
            if ($firstEv) {
                $partsQuery->where('so_event_id', $firstEv->id);
                $eventId = $firstEv->id;
            }
        }

        // Quick search exact match langsung di kolom rack_no menggunakan index B-Tree (sangat cepat < 5ms)
        if ($quickRackFilter !== null && trim($quickRackFilter) !== '') {
            $rackClean = strtoupper(trim($quickRackFilter));
            $partsQuery->where('rack_no', $rackClean);
        }

        // Terapkan filter area jika diklik dari card (bisa berupa area_no, area_letter, maupun abjad location)
        if ($areaNoFilter !== null && $areaNoFilter !== '') {
            $filterClean = strtoupper(trim($areaNoFilter));
            if ($filterClean !== 'TAMBAHAN') {
                $partsQuery->where(function ($q) use ($filterClean) {
                    $q->where('area_no', $filterClean)
                      ->orWhere('area_letter', $filterClean)
                      ->orWhere('location', 'LIKE', $filterClean . '%')
                      ->orWhere('cell', 'LIKE', $filterClean . '%')
                      ->orWhere('loc_cell_display', 'LIKE', $filterClean . '%')
                      ->orWhere('loc_cell_display', 'LIKE', '%-' . $filterClean . '%');
                });
            }
        }

        $snapshotParts = $partsQuery->orderBy('rack_no', 'asc')->get();

        // Ambil SoItem sesuai eventId beserta relasi histories (hanya yang diperlukan untuk tabel)
        $soItemQuery = SoItem::with([
            'histories' => function ($q) {
                $q->select('id', 'so_item_id', 'count_type', 'member_nik', 'result_count', 'status', 'error_margin_percent', 'created_at')
                  ->orderBy('id', 'asc');
            }
        ]);
        if ($eventId) {
            $soItemQuery->where('so_event_id', $eventId);
        }
        $soItems = $soItemQuery->get();

        // Index soItems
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

            // Simpan juga berdasarkan cell langsung jika cell gabungan (cth: W3-5D, W3-6D)
            if ($so->cell) {
                $cellKey = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no)) . '###' . strtoupper(trim($so->cell));
                $soMapByCombo[$cellKey] = $so;
            }

            // Simpan mapping berdasarkan code_part + rack_no untuk pencocokan multi-cell
            $partRackKey = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no));
            $soMapByPartRack[$partRackKey][] = $so;
        }

        // Ambil auditor records sesuai eventId
        $auditorQuery = AuditorRecord::query();
        if ($eventId) {
            $auditorQuery->where('so_event_id', $eventId);
        }
        $auditorRecords = $auditorQuery->get();
        $auditorMap = [];
        foreach ($auditorRecords as $ar) {
            // Indexing berbasis tracking code
            if ($ar->tracking_code) {
                $auditorMap['TRACKING###' . strtoupper(trim($ar->tracking_code))][] = $ar;
            }
            // Indexing berbasis cell
            if ($ar->cell) {
                $cellKey = strtoupper(trim($ar->code_part ?? '')) . '###' . strtoupper(trim($ar->rack_no)) . '###' . strtoupper(trim($ar->cell));
                $auditorMap['CELL###' . $cellKey][] = $ar;
            }
            // Indexing berbasis so_item_id
            if ($ar->so_item_id) {
                $auditorMap['SOITEM###' . $ar->so_item_id][] = $ar;
            }
            // Fallback combo code_part + rack_no
            $comboKey = strtoupper(trim($ar->code_part ?? '')) . '###' . strtoupper(trim($ar->rack_no));
            $auditorMap['COMBO###' . $comboKey][] = $ar;
        }

        // Cache nama karyawan dari database rifa.employees berdasarkan NIK
        $allNiks = [];
        foreach ($soItems as $so) {
            if ($so->courier_nik) $allNiks[] = $so->courier_nik;
            if ($so->return_nik) $allNiks[] = $so->return_nik;
            if ($so->scale_user_nik) $allNiks[] = $so->scale_user_nik;
            if ($so->scale_partner_nik) $allNiks[] = $so->scale_partner_nik;
            foreach ($so->histories as $h) {
                if ($h->member_nik) $allNiks[] = $h->member_nik;
                if ($h->partner_nik) $allNiks[] = $h->partner_nik;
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

        // Kelompokkan snapshot parts jika berada pada rak & part yang sama dan memiliki abjad area yang sama
        // Contoh: W3-5D dan W3-6D digabung menjadi 1 baris 'W3-5D, W3-6D'
        // Jika abjad area berbeda (misal W3-5D dan E3-6D), tetap terpisah barisnya
        $groupedSnapshot = [];
        foreach ($snapshotParts as $item) {
            $loc = $item->location ?: '-';
            $cell = $item->cell ?: '-';
            $locDisplay = $item->loc_cell_display ?: Area::formatLocDisplay($loc, $cell);

            // Deteksi huruf abjad area (Urutan standar: E, ET, M, W, P, GR, baru OTHER)
            $detectedAreaLetter = !empty($item->area_letter) ? $item->area_letter : Area::detectAreaLetter($loc, $cell);

            // Grouping key: event + part_code + rack_no + area_letter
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

        $flattenedRows = [];

        foreach ($groupedSnapshot as $group) {
            $item = $group['primary_item'];
            $itemsInGroup = $group['items'];
            $isMultiLocation = count($itemsInGroup) > 1 || count($group['loc_displays']) > 1;

            $loc = implode(', ', $group['locations']);
            $cell = implode(', ', $group['cells']);
            $locDisplay = implode(', ', $group['loc_displays']);

            $trackingCode = $item->tracking_code ?: "{$item->item_code}|{$item->part_name}|{$item->rack_no}|{$locDisplay}";
            $comboKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no)) . '###' . strtoupper(trim($locDisplay));

            // Cari apakah sudah pernah diproses SO
            $soItem = $soMapByTracking[$trackingCode] ?? ($soMapByCombo[$comboKey] ?? null);

            // Jika belum ketemu by exact tracking/combo, cari lewat kombinasi multi-cell & fallback
            if (!$soItem) {
                $partRackKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no));
                if (isset($soMapByPartRack[$partRackKey])) {
                    $candidates = $soMapByPartRack[$partRackKey];
                    foreach ($candidates as $cand) {
                        $candCell = strtoupper((string)$cand->cell);
                        $candTracking = strtoupper((string)$cand->tracking_code);
                        
                        // Periksa apakah ada locDisplay atau cell dalam grup ini yang terkandung di kandidat
                        foreach ($group['loc_displays'] as $ld) {
                            if (str_contains($candCell, strtoupper($ld)) || str_contains($candTracking, strtoupper($ld))) {
                                $soItem = $cand;
                                break 2;
                            }
                        }
                        foreach ($group['cells'] as $c) {
                            if ($c !== '-' && str_contains($candCell, strtoupper($c))) {
                                $soItem = $cand;
                                break 2;
                            }
                        }
                    }

                    // Jika masih belum dan kandidat hanya 1 untuk part & rak ini
                    if (!$soItem && count($candidates) === 1) {
                        $soItem = $candidates[0];
                    }
                }
            }

            // Cari riwayat audit secara spesifik per cell / tracking code
            $audits = [];
            if ($soItem && isset($auditorMap['SOITEM###' . $soItem->id])) {
                $audits = $auditorMap['SOITEM###' . $soItem->id];
            } elseif (isset($auditorMap['TRACKING###' . strtoupper(trim($trackingCode))])) {
                $audits = $auditorMap['TRACKING###' . strtoupper(trim($trackingCode))];
            } else {
                foreach ($group['cells'] as $c) {
                    $cKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no)) . '###' . strtoupper(trim($c));
                    if (isset($auditorMap['CELL###' . $cKey])) {
                        $audits = array_merge($audits, $auditorMap['CELL###' . $cKey]);
                    }
                }
                if (empty($audits) && isset($auditorMap['COMBO###' . strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no))])) {
                    $audits = $auditorMap['COMBO###' . strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no))];
                }
            }

            // Susun ringkasan riwayat perhitungan tiap tahap secara LENGKAP (Full History)
            $stepSummary = [];
            $stepLabel = 'BELUM_SO';
            $badgeClass = 'bg-secondary';
            $allMethodsUsed = [];

            $hasCourier = false;
            $hasCount = false;
            $hasReturn = false;
            $hasAudit = false;
            $isNg = false;
            $isAuditNg = false;

            if ($soItem) {
                $stepLabel = $soItem->current_step;
                if ($soItem->current_step === 'MISMATCH_NG') {
                    $isNg = true;
                }
                
                // 1. Kurir
                if ($soItem->courier_nik || in_array($soItem->current_step, ['COURIER_PICKED', 'READY_TO_COUNT', 'POS1_DONE', 'MISMATCH_NG', 'COUNTED', 'READY_TO_RETURN', 'RETURNED'])) {
                    $hasCourier = true;
                    if ($soItem->courier_nik) {
                        $courierTime = $soItem->courier_at ? $soItem->courier_at->format('d/m H:i') : '-';
                        $courierName = $getEmpName($soItem->courier_nik);
                        $stepSummary[] = '<span class="badge bg-secondary me-1">Kurir</span> ' . e($courierName) . ' (' . $courierTime . ')';
                    }
                }

                // 2. Perhitungan Pos 1 / Pos 2 / Timbangan (Full History dari histories table)
                if (in_array($soItem->current_step, ['READY_TO_RETURN', 'RETURNED', 'COUNTED']) || $soItem->final_count !== null || $soItem->histories->isNotEmpty()) {
                    $hasCount = true;
                }

                if ($soItem->histories->isNotEmpty()) {
                    foreach ($soItem->histories as $idx => $h) {
                        $timeStr = $h->created_at ? $h->created_at->format('d/m H:i') : '';
                        $empName = $getEmpName($h->member_nik);

                        if ($h->count_type === 'POS1') {
                            $allMethodsUsed['MANUAL'] = true;
                            if ($h->status === 'NG') {
                                $isNg = true;
                            }
                            $res = $hideQty ? 'Selesai dihitung' : ($h->result_count !== null ? $h->result_count . ' pcs' : '-');
                            $statusBadge = $h->status === 'OK' ? '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">' . ($h->status ?: 'NG') . '</span>';
                            $stepSummary[] = '<span class="badge bg-info text-dark me-1">Pos 1</span> ' . $res . ' ' . $statusBadge . ' <small class="text-muted">(' . e($empName) . ($timeStr ? ' &bull; ' . $timeStr : '') . ')</small>';
                        } elseif ($h->count_type === 'POS2') {
                            $allMethodsUsed['MANUAL'] = true;
                            if ($h->status === 'NG') {
                                $isNg = true;
                            }
                            $res = $hideQty ? 'Selesai dihitung' : ($h->result_count !== null ? $h->result_count . ' pcs' : '-');
                            $statusBadge = $h->status === 'OK' ? '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">' . ($h->status ?: 'NG') . '</span>';
                            $stepSummary[] = '<span class="badge bg-primary text-white me-1">Pos 2</span> ' . $res . ' ' . $statusBadge . ' <small class="text-muted">(' . e($empName) . ($timeStr ? ' &bull; ' . $timeStr : '') . ')</small>';
                        } elseif ($h->count_type === 'SCALE') {
                            $allMethodsUsed['SCALE'] = true;
                            if ($h->status === 'NG') {
                                $isNg = true;
                            }
                            $scaleName = $soItem->scale_number ?: 'Scale';
                            $res = $hideQty ? 'Selesai ditimbang' : ($h->result_count !== null ? $h->result_count . ' pcs' : '-');
                            $moeStr = (!$hideQty && $h->error_margin_percent !== null) ? 'MoE: ' . $h->error_margin_percent . '%' : '';
                            $statusBadge = $h->status === 'OK' ? '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">' . ($h->status ?: 'NG') . '</span>';
                            $stepSummary[] = '<span class="badge bg-primary-subtle text-primary border border-primary me-1">Timbangan (' . $scaleName . ')</span> ' . $res . ' ' . $statusBadge . ($moeStr ? ' <small class="text-muted">[' . $moeStr . ']</small>' : '') . ' <small class="text-muted">(' . e($empName) . ($timeStr ? ' &bull; ' . $timeStr : '') . ')</small>';
                        }
                    }
                } else {
                    // Fallback jika histories kosong tapi di soItem ada data
                    if ($soItem->process_type === 'SCALE') {
                        $allMethodsUsed['SCALE'] = true;
                        $finalCountText = $hideQty ? 'Selesai ditimbang' : ($soItem->final_count !== null ? $soItem->final_count . ' pcs' : 'Proses');
                        $scaleNo = $soItem->scale_number ?: '-';
                        $stepSummary[] = '<span class="badge bg-primary-subtle text-primary border border-primary me-1">Timbangan (' . $scaleNo . ')</span> ' . $finalCountText;
                    } elseif ($soItem->process_type === 'MANUAL' || $soItem->pos1_count !== null || $soItem->pos2_count !== null) {
                        $allMethodsUsed['MANUAL'] = true;
                        if ($hideQty) {
                            $stepSummary[] = '<span class="badge bg-secondary me-1">Manual</span> Selesai dihitung';
                        } else {
                            $p1 = $soItem->pos1_count !== null ? $soItem->pos1_count . ' pcs' : '-';
                            $p2 = $soItem->pos2_count !== null ? $soItem->pos2_count . ' pcs' : '-';
                            $stepSummary[] = '<span class="badge bg-secondary me-1">Manual</span> Pos 1 = ' . $p1 . ' | Pos 2 = ' . $p2;
                        }
                    }
                }

                // 3. Pengembalian (Return)
                if ($soItem->current_step === 'RETURNED' || $soItem->returned_at) {
                    $hasReturn = true;
                    $retTime = $soItem->returned_at ? $soItem->returned_at->format('d/m H:i') : '-';
                    $returnName = $getEmpName($soItem->return_nik);
                    $stepSummary[] = '<span class="badge bg-success me-1">Return</span> Selesai ' . e($returnName) . ' (' . $retTime . ')';
                }

                // Badge color mapping
                switch ($soItem->current_step) {
                    case 'READY_TO_COUNT':
                        $badgeClass = 'bg-warning text-dark';
                        break;
                    case 'POS1_DONE':
                        $badgeClass = 'bg-info text-dark';
                        break;
                    case 'MISMATCH_NG':
                        $badgeClass = 'bg-danger';
                        break;
                    case 'READY_TO_RETURN':
                        $badgeClass = 'bg-primary';
                        break;
                    case 'RETURNED':
                        $badgeClass = 'bg-success';
                        break;
                    default:
                        $badgeClass = 'bg-secondary';
                }
            }

            // 4. Auditor jika ada (Full History seluruh ronde audit)
            if (!empty($audits)) {
                $hasAudit = true;
                foreach ($audits as $idx => $a) {
                    if ($a->method === 'SCALE') {
                        $allMethodsUsed['SCALE'] = true;
                    } elseif ($a->method === 'MANUAL') {
                        $allMethodsUsed['MANUAL'] = true;
                    }

                    // Cek apakah audit NG (hasil audit beda dengan final count atau flag audit_status == NG)
                    if ($a->audit_status === 'NG') {
                        $isAuditNg = true;
                    } elseif ($soItem && $soItem->final_count !== null && (int)$a->audited_count !== (int)$soItem->final_count) {
                        $isAuditNg = true;
                    }

                    $aMethod = $a->method === 'SCALE' ? 'Timbangan' . ($a->scale_number ? ' (' . $a->scale_number . ')' : '') : 'Manual';
                    $aTime = $a->created_at ? $a->created_at->format('d/m H:i') : '';
                    $aStatusBadge = '';
                    if ($a->audit_status === 'OK') {
                        $aStatusBadge = '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>';
                    } elseif ($a->audit_status === 'NG') {
                        $aStatusBadge = '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">NG</span>';
                    } elseif ($soItem && $soItem->final_count !== null) {
                        if ((int)$a->audited_count === (int)$soItem->final_count) {
                            $aStatusBadge = '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>';
                        } else {
                            $aStatusBadge = '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">NG</span>';
                        }
                    }
                    $roundLabel = count($audits) > 1 ? 'Audit #' . ($idx + 1) : 'Audit';
                    $auditQtyText = $hideQty ? 'Selesai diaudit' : (number_format($a->audited_count) . ' pcs');
                    $stepSummary[] = '<span class="badge bg-dark text-warning border border-warning me-1">' . $roundLabel . '</span> ' . $auditQtyText . ' ' . $aStatusBadge . ' <small class="text-muted">(' . $aMethod . ' &bull; ' . $a->auditor_name . ($aTime ? ' &bull; ' . $aTime : '') . ')</small>';
                }
            }

            // Tentukan Metode SO gabungan jika pernah lewat manual & timbangan
            if ($soItem && $soItem->process_type) {
                $allMethodsUsed[$soItem->process_type] = true;
            }
            if ($soItem && ($soItem->pos1_count !== null || $soItem->pos2_count !== null)) {
                $allMethodsUsed['MANUAL'] = true;
            }
            if ($soItem && ($soItem->scale_number || $soItem->scale_id)) {
                $allMethodsUsed['SCALE'] = true;
            }

            $methodList = array_keys($allMethodsUsed);
            $processTypeDisplay = '-';
            if (in_array('MANUAL', $methodList) && in_array('SCALE', $methodList)) {
                $processTypeDisplay = 'MANUAL & SCALE';
            } elseif (in_array('SCALE', $methodList)) {
                $processTypeDisplay = 'SCALE';
            } elseif (in_array('MANUAL', $methodList)) {
                $processTypeDisplay = 'MANUAL';
            }

            // Hitung durasi waktu dari scan kurir sampai dikembalikan ke rak
            $durationFormatted = '-';
            $durationSeconds = null;
            $returnTimeFormatted = '-';
            $returnTimestamp = null;
            if ($soItem) {
                $start = $soItem->courier_at ?: $soItem->created_at;
                $end = $soItem->returned_at;
                if ($end) {
                    $returnTimeFormatted = $end->format('d/m/Y H:i:s');
                    $returnTimestamp = $end->timestamp;
                }
                if ($start && $end) {
                    $durationSeconds = abs($start->diffInSeconds($end, false));
                    $durationFormatted = $this->formatDuration($durationSeconds);
                } elseif ($start) {
                    $durationSeconds = abs($start->diffInSeconds(now(), false));
                    $durationFormatted = '<span class="text-warning small"><i class="fas fa-spinner fa-spin me-1"></i>' . $this->formatDuration($durationSeconds) . '</span>';
                }
            }

            $flattenedRows[] = [
                'id'               => $item->id,
                'rack_no'          => $item->rack_no,
                'item_code'        => $item->item_code,
                'part_name'        => $item->part_name,
                'location'         => $loc,
                'cell'             => $cell,
                'loc_display'      => $locDisplay,
                'area_letter'      => $item->area_letter ?: $group['area_letter'],
                'area_no'          => $item->area_no ?: '-',
                'pair_info'        => $isMultiLocation ? ('Lokasi: ' . count($group['loc_displays']) . ' cell') : null,
                'has_double_cell'  => $isMultiLocation,
                'current_step'     => $stepLabel,
                'badge_class'      => $badgeClass,
                'has_courier'      => $hasCourier,
                'has_count'        => $hasCount,
                'has_return'       => $hasReturn,
                'has_audit'        => $hasAudit,
                'is_ng'            => $isNg,
                'is_audit_ng'      => $isAuditNg,
                'duration'         => $durationFormatted,
                'duration_seconds' => $durationSeconds,
                'return_time'      => $returnTimeFormatted,
                'return_timestamp' => $returnTimestamp,
                'final_count'      => $hideQty ? ($soItem && $soItem->final_count !== null ? '<span class="badge bg-success-subtle text-success border border-success">Sudah Dihitung</span>' : '-') : ($soItem ? ($soItem->final_count !== null ? number_format($soItem->final_count) . ' pcs' : '-') : '-'),
                'process_type'     => $processTypeDisplay,
                'step_summary'     => !empty($stepSummary) ? implode('<br>', $stepSummary) : '<span class="text-muted">Belum ada aktivitas</span>',
                'so_item_id'       => $soItem ? $soItem->id : null,
            ];
        }

        // TAMPILKAN JUGA PART TAMBAHAN (SO ITEM YANG DISCAN TAPI TIDAK ADA DI LIST EXCEL TARGET)
        // Jika filter area_no adalah 'TAMBAHAN' atau filter kosong (semua), sertakan part tambahan ini
        // Catatan: Jika sedang quick search rak, jangan masukkan semua part tambahan kecuali rak-nya exact match!
        if ($areaNoFilter === null || $areaNoFilter === '' || $areaNoFilter === 'TAMBAHAN') {
            foreach ($soItems as $extraSo) {
                // Jika sedang filter quick_rack, hanya proses extraSo yang nomor rak-nya sama persis
                if ($quickRackFilter !== null && trim($quickRackFilter) !== '') {
                    if (strtoupper(trim((string)$extraSo->rack_no)) !== strtoupper(trim($quickRackFilter))) {
                        continue;
                    }
                }

                // Cek apakah soItem ini sudah terpetakan di snapshot target
                $isMapped = false;
                foreach ($flattenedRows as $fr) {
                    if ($fr['so_item_id'] === $extraSo->id) {
                        $isMapped = true;
                        break;
                    }
                }

                if (!$isMapped) {
                    // Cari relasi audit untuk part tambahan ini
                    $extraAudits = [];
                    if (isset($auditorMap['SOITEM###' . $extraSo->id])) {
                        $extraAudits = $auditorMap['SOITEM###' . $extraSo->id];
                    } elseif ($extraSo->tracking_code && isset($auditorMap['TRACKING###' . strtoupper(trim($extraSo->tracking_code))])) {
                        $extraAudits = $auditorMap['TRACKING###' . strtoupper(trim($extraSo->tracking_code))];
                    }

                    // Susun riwayat untuk part tambahan
                    $extraSummary = [];
                    $extraMethods = [];
                    $extraHasCourier = false;
                    $extraHasCount = false;
                    $extraHasReturn = false;
                    $extraHasAudit = false;
                    $extraIsNg = ($extraSo->current_step === 'MISMATCH_NG');
                    $extraIsAuditNg = false;

                    if ($extraSo->courier_nik) {
                        $extraHasCourier = true;
                        $cTime = $extraSo->courier_at ? $extraSo->courier_at->format('d/m H:i') : '-';
                        $courierName = $getEmpName($extraSo->courier_nik);
                        $extraSummary[] = '<span class="badge bg-secondary me-1">Kurir</span> ' . e($courierName) . ' (' . $cTime . ')';
                    }

                    if (in_array($extraSo->current_step, ['READY_TO_RETURN', 'RETURNED', 'COUNTED']) || $extraSo->final_count !== null || $extraSo->histories->isNotEmpty()) {
                        $extraHasCount = true;
                    }

                    if ($extraSo->histories->isNotEmpty()) {
                        foreach ($extraSo->histories as $h) {
                            $timeStr = $h->created_at ? $h->created_at->format('d/m H:i') : '';
                            $empName = $getEmpName($h->member_nik);
                            if ($h->count_type === 'POS1') {
                                $extraMethods['MANUAL'] = true;
                                if ($h->status === 'NG') $extraIsNg = true;
                                $res = $hideQty ? 'Selesai dihitung' : ($h->result_count !== null ? $h->result_count . ' pcs' : '-');
                                $statusBadge = $h->status === 'OK' ? '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">' . ($h->status ?: 'NG') . '</span>';
                                $extraSummary[] = '<span class="badge bg-info text-dark me-1">Pos 1</span> ' . $res . ' ' . $statusBadge . ' <small class="text-muted">(' . e($empName) . ($timeStr ? ' &bull; ' . $timeStr : '') . ')</small>';
                            } elseif ($h->count_type === 'POS2') {
                                $extraMethods['MANUAL'] = true;
                                if ($h->status === 'NG') $extraIsNg = true;
                                $res = $hideQty ? 'Selesai dihitung' : ($h->result_count !== null ? $h->result_count . ' pcs' : '-');
                                $statusBadge = $h->status === 'OK' ? '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">' . ($h->status ?: 'NG') . '</span>';
                                $extraSummary[] = '<span class="badge bg-primary text-white me-1">Pos 2</span> ' . $res . ' ' . $statusBadge . ' <small class="text-muted">(' . e($empName) . ($timeStr ? ' &bull; ' . $timeStr : '') . ')</small>';
                            } elseif ($h->count_type === 'SCALE') {
                                $extraMethods['SCALE'] = true;
                                if ($h->status === 'NG') $extraIsNg = true;
                                $scaleName = $extraSo->scale_number ?: 'Scale';
                                $res = $hideQty ? 'Selesai ditimbang' : ($h->result_count !== null ? $h->result_count . ' pcs' : ($h->weight_with_sample !== null ? (int)$h->weight_with_sample . ' pcs' : '-'));
                                $moeStr = (!$hideQty && $h->error_margin_percent !== null) ? 'MoE: ' . $h->error_margin_percent . '%' : '';
                                $statusBadge = $h->status === 'OK' ? '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>' : '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">' . ($h->status ?: 'NG') . '</span>';
                                $extraSummary[] = '<span class="badge bg-primary-subtle text-primary border border-primary me-1">Timbangan (' . $scaleName . ')</span> ' . $res . ' ' . $statusBadge . ($moeStr ? ' <small class="text-muted">[' . $moeStr . ']</small>' : '') . ' <small class="text-muted">(' . e($empName) . ($timeStr ? ' &bull; ' . $timeStr : '') . ')</small>';
                            }
                        }
                    } else {
                        if ($extraSo->process_type === 'SCALE') {
                            $extraMethods['SCALE'] = true;
                            $finalCountText = $hideQty ? 'Selesai ditimbang' : ($extraSo->final_count !== null ? $extraSo->final_count . ' pcs' : 'Proses');
                            $scaleNo = $extraSo->scale_number ?: '-';
                            $extraSummary[] = '<span class="badge bg-primary-subtle text-primary border border-primary me-1">Timbangan (' . $scaleNo . ')</span> ' . $finalCountText;
                        } elseif ($extraSo->process_type === 'MANUAL' || $extraSo->pos1_count !== null || $extraSo->pos2_count !== null) {
                            $extraMethods['MANUAL'] = true;
                            if ($hideQty) {
                                $extraSummary[] = '<span class="badge bg-secondary me-1">Manual</span> Selesai dihitung';
                            } else {
                                $p1 = $extraSo->pos1_count !== null ? $extraSo->pos1_count . ' pcs' : '-';
                                $p2 = $extraSo->pos2_count !== null ? $extraSo->pos2_count . ' pcs' : '-';
                                $extraSummary[] = '<span class="badge bg-secondary me-1">Manual</span> Pos 1 = ' . $p1 . ' | Pos 2 = ' . $p2;
                            }
                        }
                    }

                    if ($extraSo->current_step === 'RETURNED' || $extraSo->returned_at) {
                        $extraHasReturn = true;
                        $retTime = $extraSo->returned_at ? $extraSo->returned_at->format('d/m H:i') : '-';
                        $returnName = $getEmpName($extraSo->return_nik);
                        $extraSummary[] = '<span class="badge bg-success me-1">Return</span> Selesai ' . e($returnName) . ' (' . $retTime . ')';
                    }

                    if (!empty($extraAudits)) {
                        $extraHasAudit = true;
                        foreach ($extraAudits as $idx => $a) {
                            if ($a->method === 'SCALE') $extraMethods['SCALE'] = true;
                            elseif ($a->method === 'MANUAL') $extraMethods['MANUAL'] = true;

                            if ($a->audit_status === 'NG') {
                                $extraIsAuditNg = true;
                            } elseif ($extraSo->final_count !== null && (int)$a->audited_count !== (int)$extraSo->final_count) {
                                $extraIsAuditNg = true;
                            }

                            $aMethod = $a->method === 'SCALE' ? 'Timbangan' . ($a->scale_number ? ' (' . $a->scale_number . ')' : '') : 'Manual';
                            $aTime = $a->created_at ? $a->created_at->format('d/m H:i') : '';
                            $aStatusBadge = '';
                            if ($a->audit_status === 'OK') {
                                $aStatusBadge = '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>';
                            } elseif ($a->audit_status === 'NG') {
                                $aStatusBadge = '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">NG</span>';
                            } elseif ($extraSo->final_count !== null) {
                                if ((int)$a->audited_count === (int)$extraSo->final_count) {
                                    $aStatusBadge = '<span class="badge bg-success-subtle text-success border border-success" style="font-size:0.7rem;">OK</span>';
                                } else {
                                    $aStatusBadge = '<span class="badge bg-danger-subtle text-danger border border-danger" style="font-size:0.7rem;">NG</span>';
                                }
                            }
                            $roundLabel = count($extraAudits) > 1 ? 'Audit #' . ($idx + 1) : 'Audit';
                            $auditQtyText = $hideQty ? 'Selesai diaudit' : (number_format($a->audited_count) . ' pcs');
                            $extraSummary[] = '<span class="badge bg-dark text-warning border border-warning me-1">' . $roundLabel . '</span> ' . $auditQtyText . ' ' . $aStatusBadge . ' <small class="text-muted">(' . $aMethod . ' &bull; ' . $a->auditor_name . ($aTime ? ' &bull; ' . $aTime : '') . ')</small>';
                        }
                    }

                    if ($extraSo->process_type) $extraMethods[$extraSo->process_type] = true;
                    if ($extraSo->pos1_count !== null || $extraSo->pos2_count !== null) $extraMethods['MANUAL'] = true;
                    if ($extraSo->scale_number || $extraSo->scale_id) $extraMethods['SCALE'] = true;
                    $mList = array_keys($extraMethods);
                    $mDisplay = '-';
                    if (in_array('MANUAL', $mList) && in_array('SCALE', $mList)) $mDisplay = 'MANUAL & SCALE';
                    elseif (in_array('SCALE', $mList)) $mDisplay = 'SCALE';
                    elseif (in_array('MANUAL', $mList)) $mDisplay = 'MANUAL';

                    $extraBadgeClass = match($extraSo->current_step) {
                        'READY_TO_COUNT' => 'bg-warning text-dark',
                        'POS1_DONE'      => 'bg-info text-dark',
                        'MISMATCH_NG'    => 'bg-danger',
                        'READY_TO_RETURN'=> 'bg-primary',
                        'RETURNED'       => 'bg-success',
                        default          => 'bg-secondary'
                    };

                    $extraLocDisplay = Area::formatLocDisplay($extraSo->area, $extraSo->cell);
                    $extraLetter = Area::detectAreaLetter($extraSo->area, $extraSo->cell);

                    $extraDurationFormatted = '-';
                    $extraDurationSeconds = null;
                    $extraReturnTimeFormatted = '-';
                    $extraReturnTimestamp = null;
                    $extraStart = $extraSo->courier_at ?: $extraSo->created_at;
                    $extraEnd = $extraSo->returned_at;
                    if ($extraEnd) {
                        $extraReturnTimeFormatted = $extraEnd->format('d/m/Y H:i:s');
                        $extraReturnTimestamp = $extraEnd->timestamp;
                    }
                    if ($extraStart && $extraEnd) {
                        $extraDurationSeconds = abs($extraStart->diffInSeconds($extraEnd, false));
                        $extraDurationFormatted = $this->formatDuration($extraDurationSeconds);
                    } elseif ($extraStart) {
                        $extraDurationSeconds = abs($extraStart->diffInSeconds(now(), false));
                        $extraDurationFormatted = '<span class="text-warning small"><i class="fas fa-spinner fa-spin me-1"></i>' . $this->formatDuration($extraDurationSeconds) . '</span>';
                    }

                    $flattenedRows[] = [
                        'id'               => 'extra_' . $extraSo->id,
                        'rack_no'          => $extraSo->rack_no,
                        'item_code'        => $extraSo->code_part,
                        'part_name'        => $extraSo->name_part,
                        'location'         => $extraSo->area ?: '-',
                        'cell'             => $extraSo->cell ?: '-',
                        'loc_display'      => $extraLocDisplay . ' <span class="badge bg-secondary-subtle text-secondary border ms-1" style="font-size:0.68rem;"><i class="fas fa-plus-circle me-1"></i>Part Tambahan</span>',
                        'area_letter'      => $extraLetter,
                        'area_no'          => 'TAMBAHAN',
                        'pair_info'        => 'Part Tambahan',
                        'has_double_cell'  => false,
                        'current_step'     => $extraSo->current_step,
                        'badge_class'      => $extraBadgeClass,
                        'has_courier'      => $extraHasCourier,
                        'has_count'        => $extraHasCount,
                        'has_return'       => $extraHasReturn,
                        'has_audit'        => $extraHasAudit,
                        'is_ng'            => $extraIsNg,
                        'is_audit_ng'      => $extraIsAuditNg,
                        'duration'         => $extraDurationFormatted,
                        'duration_seconds' => $extraDurationSeconds,
                        'return_time'      => $extraReturnTimeFormatted,
                        'return_timestamp' => $extraReturnTimestamp,
                        'final_count'      => $hideQty ? ($extraSo->final_count !== null ? '<span class="badge bg-success-subtle text-success border border-success">Sudah Dihitung</span>' : '-') : ($extraSo->final_count !== null ? number_format($extraSo->final_count) . ' pcs' : '-'),
                        'process_type'     => $mDisplay,
                        'step_summary'     => !empty($extraSummary) ? implode('<br>', $extraSummary) : '<span class="text-muted">Belum ada aktivitas</span>',
                        'so_item_id'       => $extraSo->id,
                    ];
                }
            }
        }

        // Terapkan custom filter parameter (baik dari stat cards maupun dropdown filter)
        $filterCourier = $request->input('filter_courier');
        $filterCount   = $request->input('filter_count');
        $filterMethod  = $request->input('filter_method');
        $filterReturn  = $request->input('filter_return');
        $filterAudit   = $request->input('filter_audit');
        $filterNg      = $request->input('filter_ng');
        $activeMetric  = $request->input('active_metric');

        $rowsCollection = collect($flattenedRows);

        if ($activeMetric || $filterCourier || $filterCount || $filterMethod || $filterReturn || $filterAudit || $filterNg) {
            $rowsCollection = $rowsCollection->filter(function ($row) use ($activeMetric, $filterCourier, $filterCount, $filterMethod, $filterReturn, $filterAudit, $filterNg) {
                // Metric Badge Card Filter
                if ($activeMetric) {
                    if ($activeMetric === 'so_in') {
                        // On Progress: sudah ada aktivitas / SO item tapi BELUM RETURN
                        if (empty($row['has_courier']) && empty($row['so_item_id'])) return false;
                        if (!empty($row['has_return'])) return false;
                    }
                    if ($activeMetric === 'counted' && empty($row['has_return'])) return false; // Selesai SO (sudah di-return)
                    if ($activeMetric === 'uncounted' && (!empty($row['has_courier']) || !empty($row['so_item_id']))) return false; // Belum disentuh sama sekali
                    if ($activeMetric === 'ng' && empty($row['is_ng'])) return false;
                    if ($activeMetric === 'audited' && empty($row['has_audit'])) return false;
                    if ($activeMetric === 'audit_ng' && (empty($row['has_audit']) || empty($row['is_audit_ng']))) return false;
                }

                // 1. Kurir
                if ($filterCourier === 'done' && empty($row['has_courier'])) return false;
                if ($filterCourier === 'undone' && !empty($row['has_courier'])) return false;

                // 2. Hitung (Scale/Manual)
                if ($filterCount === 'done' && empty($row['has_count'])) return false;
                if ($filterCount === 'undone' && !empty($row['has_count'])) return false;

                // 3. Return
                if ($filterReturn === 'done' && empty($row['has_return'])) return false;
                if ($filterReturn === 'undone' && !empty($row['has_return'])) return false;

                // 4. Audit
                if ($filterAudit === 'done' && empty($row['has_audit'])) return false;
                if ($filterAudit === 'undone' && !empty($row['has_audit'])) return false;
                if ($filterAudit === 'ng' && (empty($row['has_audit']) || empty($row['is_audit_ng']))) return false;
                if ($filterAudit === 'ok' && (empty($row['has_audit']) || !empty($row['is_audit_ng']))) return false;

                // 5. Filter NG vs OK
                if ($filterNg === 'ng' && empty($row['is_ng'])) return false;
                if ($filterNg === 'ok' && (empty($row['has_count']) || !empty($row['is_ng']))) return false;

                // 6. Filter Metode Hitung
                if ($filterMethod) {
                    $proc = strtoupper($row['process_type'] ?? '');
                    if ($filterMethod === 'manual' && !str_contains($proc, 'MANUAL')) return false;
                    if ($filterMethod === 'scale' && !str_contains($proc, 'SCALE')) return false;
                }

                return true;
            });
        }

        return DataTables::of($rowsCollection)
            ->addIndexColumn()
            ->rawColumns(['step_summary', 'current_step', 'loc_display', 'part_name', 'final_count', 'duration', 'action'])
            ->make(true);
    }

    /**
     * Update Lokasi & Cell Part Snapshot di SO dan Master iseki_label
     */
    public function updatePartLocation(Request $request, $id)
    {
        $request->validate([
            'location' => 'required|string|max:50',
            'cell'     => 'required|string|max:50',
        ]);

        $part = SoEventPart::findOrFail($id);

        $newLoc = strtoupper(trim($request->location));
        $newCell = strtoupper(trim($request->cell));
        $newLocDisplay = Area::formatLocDisplay($newLoc, $newCell);
        $newTrackingCode = "{$part->item_code}|{$part->part_name}|{$part->rack_no}|{$newLocDisplay}";

        DB::beginTransaction();
        try {
            // 1. Update pada snapshot SO (so_event_parts)
            $part->location = $newLoc;
            $part->cell = $newCell;
            $part->loc_cell_display = $newLocDisplay;
            $part->tracking_code = $newTrackingCode;
            $part->save();

            // 2. Update pada master iseki_label.rack_part_lists
            // Bentuk format JSON array seperti ["M85"] dan ["D"]
            $labelRackJson = json_encode([$newLoc]);
            $labelCellJson = json_encode([$newCell]);

            if ($part->label_part_id) {
                DB::connection('label')->table('rack_part_lists')
                    ->where('id', $part->label_part_id)
                    ->update([
                        'rack'       => $labelRackJson,
                        'cell'       => $labelCellJson,
                        'updated_at' => now(),
                    ]);
            } else {
                DB::connection('label')->table('rack_part_lists')
                    ->where('rack_no', $part->rack_no)
                    ->where('item_code', $part->item_code)
                    ->update([
                        'rack'       => $labelRackJson,
                        'cell'       => $labelCellJson,
                        'updated_at' => now(),
                    ]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Lokasi & Cell part {$part->item_code} berhasil diperbarui di snapshot SO dan master iseki_label ({$newLocDisplay})!",
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal memperbarui cell: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Admin: Reset / Buka Kunci Part agar Dapat Dihitung Ulang (Recount)
     * Mengembalikan status ke READY_TO_COUNT, menghapus data return dan audit fisik jika ada.
     */
    public function unlockRecount(Request $request)
    {
        $soItemId = $request->input('so_item_id');
        $partId   = $request->input('part_id');

        $soItem = null;
        if ($soItemId) {
            $soItem = SoItem::find($soItemId);
        } elseif ($partId) {
            $part = SoEventPart::find($partId);
            if ($part) {
                $soItem = SoItem::where('so_event_id', $part->so_event_id)
                    ->where(function ($q) use ($part) {
                        $q->where('tracking_code', $part->tracking_code)
                          ->orWhere(function ($sub) use ($part) {
                              $sub->where('code_part', $part->item_code)
                                  ->where('rack_no', $part->rack_no);
                          });
                    })
                    ->first();
            }
        }

        if (!$soItem) {
            return response()->json([
                'success' => false,
                'message' => 'Data aktivitas SO untuk part ini tidak ditemukan.',
            ], 404);
        }

        DB::beginTransaction();
        try {
            // 1. Reset field return & siklus di so_items ke READY_TO_COUNT
            $soItem->update([
                'current_step'        => 'READY_TO_COUNT',
                'return_nik'          => null,
                'return_rack_scanned' => null,
                'return_photo'        => null,
                'returned_at'         => null,
            ]);

            // 2. Hapus foto bukti pengembalian (RETURN) di so_photos
            SoPhoto::where('so_item_id', $soItem->id)
                ->where('pos_type', 'RETURN')
                ->delete();

            // 3. Hapus catatan audit fisik (auditor_records) agar part kembali muncul di list belum diaudit
            AuditorRecord::where('so_item_id', $soItem->id)
                ->orWhere(function ($q) use ($soItem) {
                    if ($soItem->tracking_code) {
                        $q->where('tracking_code', $soItem->tracking_code);
                    }
                })
                ->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "Part {$soItem->code_part} (Rak: {$soItem->rack_no}) berhasil dibuka kuncinya! Status dikembalikan ke 'READY_TO_COUNT' dan siap dihitung ulang di Timbangan maupun Pos 1/Pos 2.",
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal membuka kunci part: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Detail Riwayat Step-by-Step, Jumlah, dan Foto-foto Part SO
     */
    public function getPartDetail(Request $request, $id)
    {
        $soItem = null;
        $partSnapshot = null;

        if (str_starts_with($id, 'extra_')) {
            $extraId = substr($id, 6);
            $soItem = SoItem::with(['histories.member', 'histories.partner', 'histories.scale', 'scaleRounds', 'scaleSession.rounds', 'photos', 'event'])->find($extraId);
        } else {
            $partSnapshot = SoEventPart::with('event')->find($id);
            if ($partSnapshot) {
                // Cari SoItem yang berelasi
                $locDisplay = $partSnapshot->loc_cell_display ?: Area::formatLocDisplay($partSnapshot->location, $partSnapshot->cell);
                $trackingCode = $partSnapshot->tracking_code ?: "{$partSnapshot->item_code}|{$partSnapshot->part_name}|{$partSnapshot->rack_no}|{$locDisplay}";
                
                $soItem = SoItem::with(['histories.member', 'histories.partner', 'histories.scale', 'scaleRounds', 'scaleSession.rounds', 'photos', 'event'])
                    ->where('so_event_id', $partSnapshot->so_event_id)
                    ->where(function ($q) use ($partSnapshot, $trackingCode, $locDisplay) {
                        $q->where('tracking_code', $trackingCode)
                          ->orWhere(function ($sub) use ($partSnapshot, $locDisplay) {
                              $sub->where('code_part', $partSnapshot->item_code)
                                  ->where('rack_no', $partSnapshot->rack_no);
                          });
                    })->first();
            }
        }

        // Jika id yang dioper adalah so_item_id langsung
        if (!$soItem && is_numeric($id)) {
            $soItem = SoItem::with(['histories.member', 'histories.partner', 'histories.scale', 'scaleRounds', 'scaleSession.rounds', 'photos', 'event'])->find($id);
        }

        // Ambil Data Audit terkait
        $audits = collect();
        if ($soItem) {
            $audits = AuditorRecord::where('so_item_id', $soItem->id)
                ->orWhere(function ($q) use ($soItem) {
                    if ($soItem->tracking_code) {
                        $q->where('tracking_code', $soItem->tracking_code);
                    }
                })->orderBy('id', 'asc')->get();
        } elseif ($partSnapshot) {
            $audits = AuditorRecord::where('so_event_id', $partSnapshot->so_event_id)
                ->where('rack_no', $partSnapshot->rack_no)
                ->where('code_part', $partSnapshot->item_code)
                ->orderBy('id', 'asc')->get();
        }

        // Cache nama employee dari NIK untuk timeline modal detail
        $modalNiks = [];
        if ($soItem) {
            if ($soItem->courier_nik) $modalNiks[] = $soItem->courier_nik;
            if ($soItem->return_nik) $modalNiks[] = $soItem->return_nik;
            if ($soItem->scale_user_nik) $modalNiks[] = $soItem->scale_user_nik;
            if ($soItem->scale_partner_nik) $modalNiks[] = $soItem->scale_partner_nik;
            if ($soItem->scaleSession && $soItem->scaleSession->member_nik) $modalNiks[] = $soItem->scaleSession->member_nik;
            if ($soItem->histories) {
                foreach ($soItem->histories as $h) {
                    if ($h->member_nik) $modalNiks[] = $h->member_nik;
                    if ($h->partner_nik) $modalNiks[] = $h->partner_nik;
                }
            }
        }
        $modalNiks = array_values(array_unique(array_filter($modalNiks)));
        $modalEmpNames = [];
        if (!empty($modalNiks)) {
            try {
                $modalEmpNames = DB::connection('rifa')->table('employees')
                    ->whereIn('nik', $modalNiks)
                    ->pluck('nama', 'nik')
                    ->toArray();
            } catch (\Exception $e) {
                $modalEmpNames = [];
            }
        }
        $getModalEmpName = function ($nik) use ($modalEmpNames) {
            if (!$nik || $nik === '-') return '-';
            return $modalEmpNames[$nik] ?? $nik;
        };

        // Rak, part code, part name, cell
        $rackNo = $soItem ? $soItem->rack_no : ($partSnapshot ? $partSnapshot->rack_no : '-');
        $itemCode = $soItem ? $soItem->code_part : ($partSnapshot ? $partSnapshot->item_code : '-');
        $partName = $soItem ? $soItem->name_part : ($partSnapshot ? $partSnapshot->part_name : '-');
        $locDisplay = $soItem ? Area::formatLocDisplay($soItem->area, $soItem->cell) : ($partSnapshot ? ($partSnapshot->loc_cell_display ?: Area::formatLocDisplay($partSnapshot->location, $partSnapshot->cell)) : '-');
        $areaLetter = $partSnapshot ? $partSnapshot->area_letter : ($soItem ? Area::detectAreaLetter($soItem->area, $soItem->cell) : '-');

        // Susun riwayat tahapan step-by-step
        $timeline = [];

        // 1. Kurir
        $courierPhotos = [];
        if ($soItem && $soItem->courier_photo_part) {
            $courierPhotos[] = [
                'title' => 'Foto Part (Kurir)',
                'url'   => asset($soItem->courier_photo_part),
                'role'  => 'courier_part'
            ];
        }
        if ($soItem && $soItem->courier_photo_rack) {
            $courierPhotos[] = [
                'title' => 'Foto Rak (Kurir)',
                'url'   => asset($soItem->courier_photo_rack),
                'role'  => 'courier_rack'
            ];
        }

        $timeline[] = [
            'step'      => 'Kurir (Pengambilan)',
            'icon'      => 'fa-truck',
            'status'    => ($soItem && ($soItem->courier_nik || $soItem->courier_at)) ? 'COMPLETED' : 'PENDING',
            'badge'     => ($soItem && ($soItem->courier_nik || $soItem->courier_at)) ? 'badge bg-success' : 'badge bg-secondary',
            'pic'       => $soItem ? ($soItem->courier_nik ? $getModalEmpName($soItem->courier_nik) : '-') : '-',
            'time'      => ($soItem && $soItem->courier_at) ? $soItem->courier_at->format('d/m/Y H:i:s') : '-',
            'qty'       => null,
            'details'   => ($soItem && $soItem->courier_nik) ? 'Part diambil oleh kurir dari rak untuk proses perhitungan.' : 'Part belum diambil kurir.',
            'photos'    => $courierPhotos,
        ];

        // 2. Perhitungan Pos 1 / Pos 2 / Timbangan
        $countDetails = [];
        $countPhotos = [];

        if ($soItem && $soItem->histories->isNotEmpty()) {
            foreach ($soItem->histories as $idx => $h) {
                $hPhotos = [];
                // Cari foto dari so_photos untuk history ini
                if ($soItem->photos) {
                    $matchedPhotos = $soItem->photos->where('history_id', $h->id);
                    foreach ($matchedPhotos as $mp) {
                        $hPhotos[] = [
                            'title' => 'Foto ' . $h->count_type . ($mp->photo_role ? ' (' . $mp->photo_role . ')' : ''),
                            'url'   => asset($mp->photo_path),
                            'role'  => $mp->photo_role
                        ];
                    }
                }

                $picMember = $getModalEmpName($h->member_nik);
                $picPartner = $h->partner_nik ? ' &amp; ' . $getModalEmpName($h->partner_nik) : '';

                $timeline[] = [
                    'step'      => 'Perhitungan ' . $h->count_type . ($h->scale_id ? ' (' . ($h->scale ? $h->scale->scale_number : 'Scale') . ')' : ''),
                    'icon'      => $h->count_type === 'SCALE' ? 'fa-balance-scale' : 'fa-calculator',
                    'status'    => $h->status ?: 'OK',
                    'badge'     => $h->status === 'NG' ? 'badge bg-danger' : 'badge bg-success',
                    'pic'       => $picMember . $picPartner,
                    'time'      => $h->created_at ? $h->created_at->format('d/m/Y H:i:s') : '-',
                    'qty'       => $h->result_count !== null ? number_format($h->result_count) . ' pcs' : ($h->weight_with_sample !== null ? number_format($h->weight_with_sample) . ' pcs' : '-'),
                    'details'   => ($h->error_margin_percent !== null ? 'Margin Error: ' . $h->error_margin_percent . '% | ' : '') . ($h->notes ?: 'Hasil hitungan: ' . ($h->status ?: 'OK')),
                    'photos'    => $hPhotos,
                ];
            }
        } elseif ($soItem && ($soItem->pos1_count !== null || $soItem->pos2_count !== null || $soItem->final_count !== null)) {
            // Fallback manual count tanpa history
            if ($soItem->pos1_count !== null) {
                $timeline[] = [
                    'step'      => 'Perhitungan Pos 1',
                    'icon'      => 'fa-calculator',
                    'status'    => 'COMPLETED',
                    'badge'     => 'badge bg-success',
                    'pic'       => '-',
                    'time'      => $soItem->pos1_at ? $soItem->pos1_at->format('d/m/Y H:i:s') : '-',
                    'qty'       => number_format($soItem->pos1_count) . ' pcs',
                    'details'   => 'Hitungan Pos 1 selesai.',
                    'photos'    => [],
                ];
            }
            if ($soItem->pos2_count !== null) {
                $timeline[] = [
                    'step'      => 'Perhitungan Pos 2',
                    'icon'      => 'fa-calculator',
                    'status'    => 'COMPLETED',
                    'badge'     => 'badge bg-success',
                    'pic'       => '-',
                    'time'      => $soItem->pos2_at ? $soItem->pos2_at->format('d/m/Y H:i:s') : '-',
                    'qty'       => number_format($soItem->pos2_count) . ' pcs',
                    'details'   => 'Hitungan Pos 2 selesai.',
                    'photos'    => [],
                ];
            }
        } else {
            $timeline[] = [
                'step'      => 'Perhitungan SO (Pos / Timbangan)',
                'icon'      => 'fa-calculator',
                'status'    => 'PENDING',
                'badge'     => 'badge bg-secondary',
                'pic'       => '-',
                'time'      => '-',
                'qty'       => '-',
                'details'   => 'Belum dihitung oleh tim penghitung.',
                'photos'    => [],
            ];
        }

        // Foto-foto tambahan dari scale session / label proof jika ada
        if ($soItem && $soItem->scaleSession && $soItem->scaleSession->label_photo_path) {
            $timeline[] = [
                'step'      => 'Bukti Cetak Label Timbangan',
                'icon'      => 'fa-receipt',
                'status'    => 'COMPLETED',
                'badge'     => 'badge bg-info',
                'pic'       => $getModalEmpName($soItem->scaleSession->member_nik),
                'time'      => $soItem->scaleSession->updated_at ? $soItem->scaleSession->updated_at->format('d/m/Y H:i:s') : '-',
                'qty'       => $soItem->final_count !== null ? number_format($soItem->final_count) . ' pcs' : '-',
                'details'   => 'Foto bukti label fisik QR yang telah dicetak & ditempel.',
                'photos'    => [[
                    'title' => 'Foto Bukti Label QR',
                    'url'   => asset($soItem->scaleSession->label_photo_path),
                    'role'  => 'LABEL_PROOF'
                ]],
            ];
        }

        // 3. Pengembalian (Return)
        $returnPhotos = [];
        if ($soItem && $soItem->return_photo) {
            $returnPhotos[] = [
                'title' => 'Foto Pengembalian ke Rak',
                'url'   => asset($soItem->return_photo),
                'role'  => 'return'
            ];
        }
        $timeline[] = [
            'step'      => 'Pengembalian ke Rak (Return)',
            'icon'      => 'fa-undo-alt',
            'status'    => ($soItem && ($soItem->current_step === 'RETURNED' || $soItem->returned_at)) ? 'COMPLETED' : 'PENDING',
            'badge'     => ($soItem && ($soItem->current_step === 'RETURNED' || $soItem->returned_at)) ? 'badge bg-success' : 'badge bg-secondary',
            'pic'       => $soItem ? ($soItem->return_nik ? $getModalEmpName($soItem->return_nik) : '-') : '-',
            'time'      => ($soItem && $soItem->returned_at) ? $soItem->returned_at->format('d/m/Y H:i:s') : '-',
            'qty'       => ($soItem && $soItem->final_count !== null) ? number_format($soItem->final_count) . ' pcs' : '-',
            'details'   => ($soItem && $soItem->returned_at) ? 'Part telah diletakkan kembali ke rak fisik: ' . ($soItem->return_rack_scanned ?: $rackNo) : 'Part belum dikembalikan ke rak.',
            'photos'    => $returnPhotos,
        ];

        // 4. Audit Fisik
        if ($audits->isNotEmpty()) {
            foreach ($audits as $idx => $aud) {
                $auditPhotos = [];
                if (!empty($aud->photo_paths) && is_array($aud->photo_paths)) {
                    foreach ($aud->photo_paths as $pIndex => $pPath) {
                        $auditPhotos[] = [
                            'title' => 'Foto Audit #' . ($idx + 1) . ' (' . ($pIndex + 1) . ')',
                            'url'   => asset($pPath),
                            'role'  => 'audit'
                        ];
                    }
                }

                $timeline[] = [
                    'step'      => 'Audit Fisik #' . ($idx + 1) . ' (' . ($aud->method ?: 'MANUAL') . ')',
                    'icon'      => 'fa-clipboard-check',
                    'status'    => $aud->audit_status ?: 'OK',
                    'badge'     => $aud->audit_status === 'NG' ? 'badge bg-danger' : 'badge bg-success',
                    'pic'       => $aud->auditor_name ?: 'Auditor',
                    'time'      => $aud->created_at ? $aud->created_at->format('d/m/Y H:i:s') : '-',
                    'qty'       => number_format($aud->audited_count) . ' pcs',
                    'details'   => 'Hasil Audit: ' . ($aud->audit_status ?: 'OK') . ($aud->notes ? ' | Catatan: ' . $aud->notes : ''),
                    'photos'    => $auditPhotos,
                ];
            }
        }

        // Kumpulkan SEMUA foto dalam satu galeri
        $allGalleryPhotos = [];
        foreach ($timeline as $t) {
            if (!empty($t['photos'])) {
                foreach ($t['photos'] as $p) {
                    $allGalleryPhotos[] = $p;
                }
            }
        }

        // Tambahkan foto dari so_photos yang mungkin belum masuk di timeline
        if ($soItem && $soItem->photos) {
            foreach ($soItem->photos as $sp) {
                $pUrl = asset($sp->photo_path);
                $exists = false;
                foreach ($allGalleryPhotos as $agp) {
                    if ($agp['url'] === $pUrl) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $allGalleryPhotos[] = [
                        'title' => 'Dokumentasi ' . ($sp->pos_type ?: $sp->photo_role),
                        'url'   => $pUrl,
                        'role'  => $sp->photo_role ?: $sp->pos_type,
                    ];
                }
            }
        }

        return response()->json([
            'success'   => true,
            'item'      => [
                'rack_no'       => $rackNo,
                'item_code'     => $itemCode,
                'part_name'     => $partName,
                'loc_display'   => $locDisplay,
                'area_letter'   => $areaLetter,
                'current_step'  => $soItem ? $soItem->current_step : 'BELUM_SO',
                'so_item_id'    => $soItem ? $soItem->id : null,
                'can_unlock'    => ($soItem && in_array($soItem->current_step, ['RETURNED', 'READY_TO_RETURN'], true)),
                'final_count'   => ($soItem && $soItem->final_count !== null) ? number_format($soItem->final_count) : '-',
                'process_type'  => $soItem ? $soItem->process_type : '-',
                'tracking_code' => $soItem ? $soItem->tracking_code : ($partSnapshot ? $partSnapshot->tracking_code : '-'),
            ],
            'timeline'  => $timeline,
            'gallery'   => $allGalleryPhotos,
        ]);
    }

    /**
     * Hitung ringkasan statistik per area_no untuk Card Grid
     */
    public function calculateAreaStatistics($eventId): array
    {
        $parts = SoEventPart::where('so_event_id', $eventId)->get();
        if ($parts->isEmpty()) {
            return [];
        }

        // 1. Ambil SO items yang sudah tuntas siklusnya kembali ke rak (RETURNED)
        $returnedSoItems = SoItem::where('so_event_id', $eventId)
            ->where(function ($q) {
                $q->where('current_step', 'RETURNED')
                  ->orWhereNotNull('returned_at');
            })
            ->get();

        // 2. Ambil SO items yang sedang dalam proses (COURIER_PICKED, READY_TO_COUNT, POS1_DONE, MISMATCH_NG, READY_TO_RETURN) tapi BELUM RETURNED
        $progressSoItems = SoItem::where('so_event_id', $eventId)
            ->where('current_step', '!=', 'RETURNED')
            ->whereNull('returned_at')
            ->get();

        // Index returned items by tracking & combo part+rack
        $returnedByTracking = [];
        $returnedByCombo = [];
        $returnedByPartRack = [];
        foreach ($returnedSoItems as $rsi) {
            if ($rsi->tracking_code) {
                $returnedByTracking[$rsi->tracking_code] = true;
            }
            $loc = ($rsi->area ?? '-') . '-' . ($rsi->cell ?? '-');
            $k = strtoupper(trim($rsi->code_part)) . '###' . strtoupper(trim($rsi->rack_no)) . '###' . strtoupper(trim($loc));
            $returnedByCombo[$k] = true;

            $prKey = strtoupper(trim($rsi->code_part)) . '###' . strtoupper(trim($rsi->rack_no));
            $returnedByPartRack[$prKey][] = $rsi;
        }

        // Index progress items by tracking & combo part+rack
        $progressByTracking = [];
        $progressByCombo = [];
        $progressByPartRack = [];
        foreach ($progressSoItems as $psi) {
            if ($psi->tracking_code) {
                $progressByTracking[$psi->tracking_code] = true;
            }
            $loc = ($psi->area ?? '-') . '-' . ($psi->cell ?? '-');
            $k = strtoupper(trim($psi->code_part)) . '###' . strtoupper(trim($psi->rack_no)) . '###' . strtoupper(trim($loc));
            $progressByCombo[$k] = true;

            $prKey = strtoupper(trim($psi->code_part)) . '###' . strtoupper(trim($psi->rack_no));
            $progressByPartRack[$prKey][] = $psi;
        }

        // Ambil data audit fisik
        $audits = AuditorRecord::where('so_event_id', $eventId)->get();
        $auditedTracking = [];
        $auditedCombo = [];
        $auditedBySoItemId = [];
        foreach ($audits as $ar) {
            if ($ar->tracking_code) {
                $auditedTracking[strtoupper(trim($ar->tracking_code))] = true;
            }
            if ($ar->so_item_id) {
                $auditedBySoItemId[$ar->so_item_id] = true;
            }
            $ck = strtoupper(trim($ar->code_part ?? '')) . '###' . strtoupper(trim($ar->rack_no ?? ''));
            $auditedCombo[$ck] = true;
        }

        // Kelompokkan part snapshot per area_no (atau per area_letter jika event tidak memiliki area_no)
        $hasAnyAreaNo = $parts->contains(function ($p) {
            return !empty($p->area_no);
        });

        $groups = [];
        $mappedSoItemIds = [];

        foreach ($parts as $p) {
            $loc = $p->location ?: '-';
            $cell = $p->cell ?: '-';
            $locDisplay = $p->loc_cell_display ?: Area::formatLocDisplay($loc, $cell);

            // Deteksi area letter (Urutan standar: E, ET, M, W, P, GR, baru OTHER)
            $areaLetter = !empty($p->area_letter) ? $p->area_letter : Area::detectAreaLetter($loc, $cell);

            // Jika ada area_no (mode Excel), kelompokkan per area_no.
            // Jika mode copy langsung iseki_label (tanpa area_no), kelompokkan berdasarkan area_letter saja.
            if ($hasAnyAreaNo) {
                $groupKeyArea = !empty($p->area_no) ? (string)$p->area_no : 'Tanpa Area';
            } else {
                $groupKeyArea = $areaLetter;
            }

            $rowKey = strtoupper(trim($p->item_code)) . '###' . strtoupper(trim($p->rack_no)) . '###' . $areaLetter;

            if (!isset($groups[$groupKeyArea][$rowKey])) {
                $groups[$groupKeyArea][$rowKey] = [
                    'primary'      => $p,
                    'area_letter'  => $areaLetter,
                    'loc_displays' => [$locDisplay],
                ];
            } else {
                if (!in_array($locDisplay, $groups[$groupKeyArea][$rowKey]['loc_displays'], true)) {
                    $groups[$groupKeyArea][$rowKey]['loc_displays'][] = $locDisplay;
                }
            }
        }

        $cards = [];
        // Sort area: Jika mode area_letter (tanpa area_no), urutkan sesuai urutan standar: E, ET, M, W, P, GR, OTHER
        if (!$hasAnyAreaNo) {
            uksort($groups, function ($a, $b) {
                $wA = Area::sortWeight($a);
                $wB = Area::sortWeight($b);
                if ($wA === $wB) {
                    return strnatcasecmp($a, $b);
                }
                return $wA <=> $wB;
            });
        } else {
            // Sort area natural ascending untuk nomor area (01, 02, ...)
            ksort($groups, SORT_NATURAL);
        }

        // Pre-index seluruh snapshot part ke lookup hash map O(1) untuk deteksi Part Tambahan
        $targetTrackingMap = [];
        $targetComboMap    = [];
        $targetPartRackMap = [];

        foreach ($groups as $groupKeyArea => $items) {
            $totalPart = count($items);
            $totalCountedArea = 0;
            $totalProgressArea = 0;
            $totalAudited = 0;
            $letters = [];

            foreach ($items as $rowKey => $row) {
                $p = $row['primary'];
                $letters[$row['area_letter']] = true;
                $mergedLoc = implode(', ', $row['loc_displays']);
                $trackingCode = $p->tracking_code ?: "{$p->item_code}|{$p->part_name}|{$p->rack_no}|{$mergedLoc}";
                $comboKey = strtoupper(trim($p->item_code)) . '###' . strtoupper(trim($p->rack_no)) . '###' . strtoupper(trim($mergedLoc));
                $partRackKey = strtoupper(trim($p->item_code)) . '###' . strtoupper(trim($p->rack_no));

                // Daftarkan ke hash map O(1)
                $targetTrackingMap[strtoupper(trim($trackingCode))] = true;
                $targetComboMap[$comboKey] = true;
                $targetPartRackMap[$partRackKey][] = [
                    'cell' => strtoupper(trim((string)$p->cell)),
                ];

                // Cek apakah part ini sudah selesai tuntas siklusnya kembali ke rak (RETURNED)
                $isReturned = false;
                if (isset($returnedByTracking[$trackingCode])) {
                    $isReturned = true;
                } elseif (isset($returnedByCombo[$comboKey])) {
                    $isReturned = true;
                } elseif (isset($returnedByPartRack[$partRackKey])) {
                    $isReturned = true;
                    foreach ($returnedByPartRack[$partRackKey] as $matchedItem) {
                        $mappedSoItemIds[$matchedItem->id] = true;
                    }
                }

                // Cek apakah part ini sedang berjalan / on progress (sudah masuk SO tapi BELUM RETURNED)
                $isProgress = false;
                if (!$isReturned) {
                    if (isset($progressByTracking[$trackingCode])) {
                        $isProgress = true;
                    } elseif (isset($progressByCombo[$comboKey])) {
                        $isProgress = true;
                    } elseif (isset($progressByPartRack[$partRackKey])) {
                        $isProgress = true;
                        foreach ($progressByPartRack[$partRackKey] as $matchedItem) {
                            $mappedSoItemIds[$matchedItem->id] = true;
                        }
                    }
                }

                if ($isReturned) {
                    $totalCountedArea++;
                } elseif ($isProgress) {
                    $totalProgressArea++;
                }

                // Cek audited
                $isAudited = isset($auditedTracking[strtoupper(trim($trackingCode))]) || isset($auditedCombo[$partRackKey]);
                if ($isAudited) {
                    $totalAudited++;
                }
            }

            $cardTitle = $hasAnyAreaNo ? "Area {$groupKeyArea}" : "Area {$groupKeyArea}";
            $cardBadgeLetter = $hasAnyAreaNo ? implode(', ', array_keys($letters)) : '';
            // Waiting: part yang belum disentuh kurir sama sekali
            $totalWaiting = max(0, $totalPart - ($totalCountedArea + $totalProgressArea));

            $cards[] = [
                'area_no'        => $groupKeyArea,
                'card_title'     => $cardTitle,
                'letters'        => $cardBadgeLetter,
                'total_part'     => $totalPart,
                'total_returned' => $totalCountedArea,  // Selesai tuntas (RETURNED)
                'total_progress' => $totalProgressArea, // On Progress (sedang proses SO, termasuk READY_TO_RETURN)
                'total_waiting'  => $totalWaiting,      // Belum disentuh kurir
                'total_audited'  => $totalAudited,
                'progress_pct'   => $totalPart > 0 ? round(($totalCountedArea / $totalPart) * 100) : 0,
                'is_extra'       => false,
                'is_letter_mode' => !$hasAnyAreaNo,
            ];
        }

        // Hitung Card Tambahan: Seluruh SoItem pada event ini yang tidak ada di snapshot target excel
        // Menggunakan Hash Map O(1) Lookup (bukan nested foreach O(N*M))
        $allEventSoItems = SoItem::where('so_event_id', $eventId)
            ->select('id', 'so_event_id', 'tracking_code', 'code_part', 'rack_no', 'area', 'cell', 'current_step', 'returned_at')
            ->get();
        $extraItems = [];
        foreach ($allEventSoItems as $so) {
            if (isset($mappedSoItemIds[$so->id])) {
                continue;
            }

            $loc = Area::formatLocDisplay($so->area ?? null, $so->cell ?? null);
            $tc = strtoupper(trim((string)$so->tracking_code));
            $ck = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no)) . '###' . strtoupper(trim($loc));
            $prk = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no));

            $matched = false;
            if ($tc && isset($targetTrackingMap[$tc])) {
                $matched = true;
            } elseif (isset($targetComboMap[$ck])) {
                $matched = true;
            } elseif (isset($targetPartRackMap[$prk])) {
                $soCellUpper = strtoupper(trim((string)$so->cell));
                foreach ($targetPartRackMap[$prk] as $cand) {
                    if ($cand['cell'] === $soCellUpper || str_contains($soCellUpper, $cand['cell']) || str_contains($cand['cell'], $soCellUpper)) {
                        $matched = true;
                        break;
                    }
                }
            }

            if (!$matched) {
                $extraItems[] = $so;
            }
        }

        if (!empty($extraItems)) {
            $extraTotal = count($extraItems);
            $extraReturned = 0;
            $extraProgress = 0;
            $extraAudited = 0;

            foreach ($extraItems as $ei) {
                if ($ei->current_step === 'RETURNED' || $ei->returned_at !== null) {
                    $extraReturned++;
                } else {
                    $extraProgress++;
                }
                if (isset($auditedBySoItemId[$ei->id]) || ($ei->tracking_code && isset($auditedTracking[strtoupper(trim($ei->tracking_code))]))) {
                    $extraAudited++;
                }
            }

            $extraWaiting = max(0, $extraTotal - ($extraReturned + $extraProgress));

            $cards[] = [
                'area_no'        => 'TAMBAHAN',
                'letters'        => 'Di Luar List',
                'total_part'     => $extraTotal,
                'total_returned' => $extraReturned,
                'total_progress' => $extraProgress,
                'total_waiting'  => $extraWaiting,
                'total_audited'  => $extraAudited,
                'progress_pct'   => $extraTotal > 0 ? round(($extraReturned / $extraTotal) * 100) : 0,
                'is_extra'       => true,
            ];
        }

        return $cards;
    }

    /**
     * Format durasi detik menjadi string terbaca: ".. menit .. detik" (atau ".. jam .. menit .. detik")
     */
    private function formatDuration(int $totalSeconds): string
    {
        $totalSeconds = abs($totalSeconds);

        if ($totalSeconds < 60) {
            return $totalSeconds . ' detik';
        }

        $hours = floor($totalSeconds / 3600);
        $minutes = floor(($totalSeconds % 3600) / 60);
        $seconds = $totalSeconds % 60;

        if ($hours > 0) {
            $parts = [$hours . ' jam', $minutes . ' menit'];
            if ($seconds > 0) {
                $parts[] = $seconds . ' detik';
            }
            return implode(' ', $parts);
        }

        if ($seconds > 0) {
            return $minutes . ' menit ' . $seconds . ' detik';
        }

        return $minutes . ' menit';
    }

    /**
     * Export Excel Hasil Monitoring List Part SO (Lengkap, Auto Filter, Auto Column Size)
     */
    public function exportPartsExcel(Request $request, $id)
    {
        $event = SoEvent::findOrFail($id);
        $areaNoFilter   = $request->query('area_no');
        $activeMetric   = $request->query('active_metric');
        $quickRack      = $request->query('quick_rack');
        $filterCourier  = $request->query('filter_courier');
        $filterCount    = $request->query('filter_count');
        $filterMethod   = $request->query('filter_method');
        $filterReturn   = $request->query('filter_return');
        $filterAudit    = $request->query('filter_audit');
        $filterNg       = $request->query('filter_ng');

        // Ambil data snapshot parts dari tabel so_event_parts berdasarkan eventId
        $partsQuery = SoEventPart::where('so_event_id', $event->id);

        if ($areaNoFilter !== null && $areaNoFilter !== '') {
            $filterClean = strtoupper(trim($areaNoFilter));
            if ($filterClean !== 'TAMBAHAN') {
                $partsQuery->where(function ($q) use ($filterClean) {
                    $q->where('area_no', $filterClean)
                      ->orWhere('area_letter', $filterClean)
                      ->orWhere('location', 'LIKE', $filterClean . '%')
                      ->orWhere('cell', 'LIKE', $filterClean . '%')
                      ->orWhere('loc_cell_display', 'LIKE', $filterClean . '%')
                      ->orWhere('loc_cell_display', 'LIKE', '%-' . $filterClean . '%');
                });
            } else {
                // Jika filter TAMBAHAN, jangan ambil snapshot part sama sekali
                $partsQuery->whereRaw('1 = 0');
            }
        }

        // Filter Quick Search Rak jika ada
        if (!empty($quickRack)) {
            $rackClean = trim($quickRack);
            $partsQuery->where('rack_no', $rackClean);
        }

        $snapshotParts = $partsQuery->orderBy('rack_no', 'asc')->get();

        // Ambil SoItem beserta relasi
        $soItems = SoItem::with([
            'histories' => function ($q) {
                $q->orderBy('id', 'asc');
            },
            'scaleRounds' => function ($q) {
                $q->orderBy('round_no', 'asc');
            },
            'scale'
        ])->where('so_event_id', $event->id)->get();

        // Index soItems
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

        // Ambil auditor records
        $auditorRecords = AuditorRecord::where('so_event_id', $event->id)->get();
        $auditorMap = [];
        foreach ($auditorRecords as $ar) {
            if ($ar->tracking_code) {
                $auditorMap['TRACKING###' . strtoupper(trim($ar->tracking_code))][] = $ar;
            }
            if ($ar->cell) {
                $cellKey = strtoupper(trim($ar->code_part ?? '')) . '###' . strtoupper(trim($ar->rack_no)) . '###' . strtoupper(trim($ar->cell));
                $auditorMap['CELL###' . $cellKey][] = $ar;
            }
            if ($ar->so_item_id) {
                $auditorMap['SOITEM###' . $ar->so_item_id][] = $ar;
            }
            $comboKey = strtoupper(trim($ar->code_part ?? '')) . '###' . strtoupper(trim($ar->rack_no));
            $auditorMap['COMBO###' . $comboKey][] = $ar;
        }

        // Cache nama karyawan dari iseki_rifa.employees berdasarkan NIK
        $allNiks = [];
        foreach ($soItems as $so) {
            if ($so->courier_nik) $allNiks[] = $so->courier_nik;
            if ($so->return_nik) $allNiks[] = $so->return_nik;
            if ($so->scale_user_nik) $allNiks[] = $so->scale_user_nik;
            if ($so->scale_partner_nik) $allNiks[] = $so->scale_partner_nik;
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

        // Kelompokkan snapshot parts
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

        $exportRows = [];
        $mappedSoItemIds = [];

        foreach ($groupedSnapshot as $group) {
            $item = $group['primary_item'];
            $itemsInGroup = $group['items'];

            $loc = implode(', ', $group['locations']);
            $cell = implode(', ', $group['cells']);
            $locDisplay = implode(', ', $group['loc_displays']);

            $trackingCode = $item->tracking_code ?: "{$item->item_code}|{$item->part_name}|{$item->rack_no}|{$locDisplay}";
            $comboKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no)) . '###' . strtoupper(trim($locDisplay));

            $soItem = $soMapByTracking[$trackingCode] ?? ($soMapByCombo[$comboKey] ?? null);

            if (!$soItem) {
                $partRackKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no));
                if (isset($soMapByPartRack[$partRackKey])) {
                    $candidates = $soMapByPartRack[$partRackKey];
                    foreach ($candidates as $cand) {
                        $candCell = strtoupper((string)$cand->cell);
                        $candTracking = strtoupper((string)$cand->tracking_code);
                        foreach ($group['loc_displays'] as $ld) {
                            if (str_contains($candCell, strtoupper($ld)) || str_contains($candTracking, strtoupper($ld))) {
                                $soItem = $cand;
                                break 2;
                            }
                        }
                        foreach ($group['cells'] as $c) {
                            if ($c !== '-' && str_contains($candCell, strtoupper($c))) {
                                $soItem = $cand;
                                break 2;
                            }
                        }
                    }
                    if (!$soItem && count($candidates) === 1) {
                        $soItem = $candidates[0];
                    }
                }
            }

            if ($soItem) {
                $mappedSoItemIds[$soItem->id] = true;
            }

            $audits = [];
            if ($soItem && isset($auditorMap['SOITEM###' . $soItem->id])) {
                $audits = $auditorMap['SOITEM###' . $soItem->id];
            } elseif (isset($auditorMap['TRACKING###' . strtoupper(trim($trackingCode))])) {
                $audits = $auditorMap['TRACKING###' . strtoupper(trim($trackingCode))];
            } else {
                foreach ($group['cells'] as $c) {
                    $cKey = strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no)) . '###' . strtoupper(trim($c));
                    if (isset($auditorMap['CELL###' . $cKey])) {
                        $audits = array_merge($audits, $auditorMap['CELL###' . $cKey]);
                    }
                }
                if (empty($audits) && isset($auditorMap['COMBO###' . strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no))])) {
                    $audits = $auditorMap['COMBO###' . strtoupper(trim($item->item_code)) . '###' . strtoupper(trim($item->rack_no))];
                }
            }

            $exportRows[] = $this->formatRowForExport(
                rackNo: $item->rack_no,
                areaLetter: $item->area_letter ?: $group['area_letter'],
                areaNo: $item->area_no ?: '-',
                cellDisplay: $locDisplay,
                itemCode: $item->item_code,
                partName: $item->part_name,
                isExtra: false,
                soItem: $soItem,
                audits: $audits,
                employeeNames: $employeeNames
            );
        }

        // Part Tambahan (Hanya sertakan jika tanpa filter atau filternya adalah TAMBAHAN)
        if ($areaNoFilter === null || $areaNoFilter === '' || $areaNoFilter === 'TAMBAHAN') {
            foreach ($soItems as $extraSo) {
                if (!isset($mappedSoItemIds[$extraSo->id])) {
                    if (!empty($quickRack) && strtoupper(trim($extraSo->rack_no)) !== strtoupper(trim($quickRack))) {
                        continue;
                    }

                    $extraAudits = [];
                    if (isset($auditorMap['SOITEM###' . $extraSo->id])) {
                        $extraAudits = $auditorMap['SOITEM###' . $extraSo->id];
                    } elseif ($extraSo->tracking_code && isset($auditorMap['TRACKING###' . strtoupper(trim($extraSo->tracking_code))])) {
                        $extraAudits = $auditorMap['TRACKING###' . strtoupper(trim($extraSo->tracking_code))];
                    }

                    $extraLocDisplay = Area::formatLocDisplay($extraSo->area, $extraSo->cell);
                    $extraLetter = Area::detectAreaLetter($extraSo->area, $extraSo->cell);

                    $exportRows[] = $this->formatRowForExport(
                        rackNo: $extraSo->rack_no,
                        areaLetter: $extraLetter,
                        areaNo: 'TAMBAHAN',
                        cellDisplay: $extraLocDisplay,
                        itemCode: $extraSo->code_part,
                        partName: $extraSo->name_part,
                        isExtra: true,
                        soItem: $extraSo,
                        audits: $extraAudits,
                        employeeNames: $employeeNames
                    );
                }
            }
        }

        // Terapkan filter proses & active metric ke exportRows (jika aktif)
        if ($activeMetric || $filterCourier || $filterCount || $filterMethod || $filterReturn || $filterAudit || $filterNg) {
            $exportRows = array_values(array_filter($exportRows, function ($row) use ($activeMetric, $filterCourier, $filterCount, $filterMethod, $filterReturn, $filterAudit, $filterNg) {
                // Metric Badge Card Filter
                if ($activeMetric) {
                    if ($activeMetric === 'so_in') {
                        // On Progress: sudah ada aktivitas / SO item tapi BELUM RETURN
                        if (empty($row['has_courier']) && empty($row['has_so_item'])) return false;
                        if (!empty($row['has_return'])) return false;
                    }
                    if ($activeMetric === 'counted' && empty($row['has_return'])) return false; // Selesai SO (sudah di-return)
                    if ($activeMetric === 'uncounted' && (!empty($row['has_courier']) || !empty($row['has_so_item']))) return false; // Belum disentuh sama sekali
                    if ($activeMetric === 'ng' && empty($row['is_ng'])) return false;
                    if ($activeMetric === 'audited' && empty($row['has_audit'])) return false;
                    if ($activeMetric === 'audit_ng' && (empty($row['has_audit']) || empty($row['is_audit_ng']))) return false;
                }

                // 1. Kurir
                if ($filterCourier === 'done' && empty($row['has_courier'])) return false;
                if ($filterCourier === 'undone' && !empty($row['has_courier'])) return false;

                // 2. Hitung (Scale/Manual)
                if ($filterCount === 'done' && empty($row['has_count'])) return false;
                if ($filterCount === 'undone' && !empty($row['has_count'])) return false;

                // 3. Return
                if ($filterReturn === 'done' && empty($row['has_return'])) return false;
                if ($filterReturn === 'undone' && !empty($row['has_return'])) return false;

                // 4. Audit
                if ($filterAudit === 'done' && empty($row['has_audit'])) return false;
                if ($filterAudit === 'undone' && !empty($row['has_audit'])) return false;
                if ($filterAudit === 'ng' && (empty($row['has_audit']) || empty($row['is_audit_ng']))) return false;
                if ($filterAudit === 'ok' && (empty($row['has_audit']) || !empty($row['is_audit_ng']))) return false;

                // 5. Filter NG vs OK
                if ($filterNg === 'ng' && empty($row['is_ng'])) return false;
                if ($filterNg === 'ok' && (empty($row['has_count']) || !empty($row['is_ng']))) return false;

                // 6. Filter Metode Hitung
                if ($filterMethod) {
                    $proc = strtoupper($row['process_type'] ?? '');
                    if ($filterMethod === 'manual' && !str_contains($proc, 'MANUAL')) return false;
                    if ($filterMethod === 'scale' && !str_contains($proc, 'SCALE')) return false;
                }

                return true;
            }));
        }

        // Bangun Spreadsheet Excel
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('List Part SO');

        // Nonaktifkan gridlines default? Biarkan aktif agar mudah dibaca
        $sheet->setShowGridLines(true);

        // Judul & Info Event
        $filterParts = [];
        if ($areaNoFilter !== null && $areaNoFilter !== '') $filterParts[] = 'Area: ' . $areaNoFilter;
        if ($activeMetric) $filterParts[] = 'Status: ' . strtoupper($activeMetric);
        if ($filterCourier) $filterParts[] = 'Kurir: ' . strtoupper($filterCourier);
        if ($filterCount) $filterParts[] = 'Hitung: ' . strtoupper($filterCount);
        if ($filterMethod) $filterParts[] = 'Metode: ' . strtoupper($filterMethod);
        if ($filterReturn) $filterParts[] = 'Return: ' . strtoupper($filterReturn);
        if ($filterAudit) $filterParts[] = 'Audit: ' . strtoupper($filterAudit);
        if ($filterNg) $filterParts[] = 'NG: ' . strtoupper($filterNg);
        if (!empty($quickRack)) $filterParts[] = 'Rak: ' . $quickRack;

        $filterInfo = !empty($filterParts) ? ' [Filter: ' . implode(', ', $filterParts) . ']' : ' [Semua Data]';
        $sheet->setCellValue('A1', 'LAPORAN HASIL MONITORING STOCK OPNAME' . $filterInfo);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('1B2A47'));

        $sheet->setCellValue('A2', 'Periode: ' . ($event->start_date ? $event->start_date->format('d/m/Y') : '-') . ' s/d ' . ($event->end_date ? $event->end_date->format('d/m/Y') : '-') . ' | Waktu Download: ' . now()->format('d/m/Y H:i:s') . ' | Total Part: ' . count($exportRows));
        $sheet->getStyle('A2')->getFont()->setSize(10)->setItalic(true);

        // Header Kolom Tabel 2 Baris (Baris 4 dan 5)
        // Group Header (Baris 4):
        $sheet->setCellValue('A4', 'No');
        $sheet->mergeCells('A4:A5');

        $sheet->setCellValue('B4', 'Nomor Rak');
        $sheet->mergeCells('B4:B5');

        $sheet->setCellValue('C4', 'Lokasi / Cell');
        $sheet->mergeCells('C4:C5');

        $sheet->setCellValue('D4', 'Kode Part');
        $sheet->mergeCells('D4:D5');

        $sheet->setCellValue('E4', 'Nama Part');
        $sheet->mergeCells('E4:E5');

        // Pos 1
        $sheet->setCellValue('F4', 'Pos 1');
        $sheet->mergeCells('F4:H4');
        $sheet->setCellValue('F5', 'Qty');
        $sheet->setCellValue('G5', 'PIC');
        $sheet->setCellValue('H5', 'Waktu');

        // Pos 2
        $sheet->setCellValue('I4', 'Pos 2');
        $sheet->mergeCells('I4:K4');
        $sheet->setCellValue('I5', 'Qty');
        $sheet->setCellValue('J5', 'PIC');
        $sheet->setCellValue('K5', 'Waktu');

        // Timbangan
        $sheet->setCellValue('L4', 'Timbangan');
        $sheet->mergeCells('L4:N4');
        $sheet->setCellValue('L5', 'Qty');
        $sheet->setCellValue('M5', 'PIC');
        $sheet->setCellValue('N5', 'Waktu');

        // Kurir
        $sheet->setCellValue('O4', 'Kurir');
        $sheet->mergeCells('O4:P4');
        $sheet->setCellValue('O5', 'PIC');
        $sheet->setCellValue('P5', 'Waktu');

        // Pengembalian
        $sheet->setCellValue('Q4', 'Pengembalian');
        $sheet->mergeCells('Q4:R4');
        $sheet->setCellValue('Q5', 'PIC');
        $sheet->setCellValue('R5', 'Waktu');

        // Audit
        $sheet->setCellValue('S4', 'Audit');
        $sheet->mergeCells('S4:U4');
        $sheet->setCellValue('S5', 'Qty');
        $sheet->setCellValue('T5', 'PIC (Auditor)');
        $sheet->setCellValue('U5', 'Waktu');

        // Waktu Siklus SO
        $sheet->setCellValue('V4', 'Waktu Siklus');
        $sheet->mergeCells('V4:V5');

        // Styling Baris Header (A4:V5)
        $headerRange = 'A4:V5';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFF'));
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1B2A47');
        $sheet->getStyle($headerRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(4)->setRowHeight(20);
        $sheet->getRowDimension(5)->setRowHeight(20);

        // Tulis Data Baris (Mulai Baris 6)
        $currentRow = 6;
        foreach ($exportRows as $index => $row) {
            $sheet->setCellValue('A' . $currentRow, $index + 1);
            $sheet->setCellValue('B' . $currentRow, $row['rack_no']);
            $sheet->setCellValue('C' . $currentRow, $row['cell_display']);
            $sheet->setCellValue('D' . $currentRow, $row['item_code']);
            $sheet->setCellValue('E' . $currentRow, $row['part_name']);

            // Pos 1: Qty, PIC, Waktu
            $sheet->setCellValue('F' . $currentRow, $row['pos1_qty']);
            $sheet->setCellValue('G' . $currentRow, $row['pos1_pic']);
            $sheet->setCellValue('H' . $currentRow, $row['pos1_time']);

            // Pos 2: Qty, PIC, Waktu
            $sheet->setCellValue('I' . $currentRow, $row['pos2_qty']);
            $sheet->setCellValue('J' . $currentRow, $row['pos2_pic']);
            $sheet->setCellValue('K' . $currentRow, $row['pos2_time']);

            // Timbangan: Qty, PIC, Waktu
            $sheet->setCellValue('L' . $currentRow, $row['scale_qty']);
            $sheet->setCellValue('M' . $currentRow, $row['scale_pic']);
            $sheet->setCellValue('N' . $currentRow, $row['scale_time']);

            // Kurir: PIC, Waktu
            $sheet->setCellValue('O' . $currentRow, $row['courier_pic']);
            $sheet->setCellValue('P' . $currentRow, $row['courier_time']);

            // Pengembalian: PIC, Waktu
            $sheet->setCellValue('Q' . $currentRow, $row['return_pic']);
            $sheet->setCellValue('R' . $currentRow, $row['return_time']);

            // Audit: Qty, PIC, Waktu
            $sheet->setCellValue('S' . $currentRow, $row['audit_qty']);
            $sheet->setCellValue('T' . $currentRow, $row['audit_pic']);
            $sheet->setCellValue('U' . $currentRow, $row['audit_time']);

            // Waktu Siklus
            $sheet->setCellValue('V' . $currentRow, $row['cycle_time']);

            $currentRow++;
        }

        $lastDataRow = max($currentRow - 1, 5);

        // Border tipis untuk seluruh sel tabel
        $dataTableRange = 'A4:V' . $lastDataRow;
        $sheet->getStyle($dataTableRange)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF000000'));

        // Alignment kolom data
        $sheet->getStyle('A6:A' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('B6:C' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('D6:D' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        $sheet->getStyle('F6:F' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('H6:H' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('I6:I' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('K6:K' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('L6:L' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('N6:N' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('P6:P' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('R6:R' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('S6:S' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('U6:V' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Aktifkan Wrap Text dan Vertikal Center untuk SEMUA kolom data (A6:V{lastDataRow})
        $sheet->getStyle('A6:V' . $lastDataRow)->getAlignment()->setWrapText(true);
        $sheet->getStyle('A6:V' . $lastDataRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        // Aktifkan Auto Filter pada baris sub-header ke-5
        $sheet->setAutoFilter('A5:V' . $lastDataRow);

        // Atur lebar kolom yang ringkas/pipih (tidak melar melebar, konten wrap ke bawah)
        $columnWidths = [
            'A' => 5,   // No
            'B' => 12,  // Nomor Rak
            'C' => 13,  // Lokasi / Cell
            'D' => 14,  // Kode Part
            'E' => 20,  // Nama Part
            'F' => 8,   // Pos 1 Qty
            'G' => 15,  // Pos 1 PIC
            'H' => 14,  // Pos 1 Waktu
            'I' => 8,   // Pos 2 Qty
            'J' => 15,  // Pos 2 PIC
            'K' => 14,  // Pos 2 Waktu
            'L' => 8,   // Timbangan Qty
            'M' => 15,  // Timbangan PIC
            'N' => 14,  // Timbangan Waktu
            'O' => 15,  // Kurir PIC
            'P' => 14,  // Kurir Waktu
            'Q' => 15,  // Return PIC
            'R' => 14,  // Return Waktu
            'S' => 8,   // Audit Qty
            'T' => 15,  // Audit PIC
            'U' => 14,  // Audit Waktu
            'V' => 15,  // Waktu Siklus
        ];

        foreach ($columnWidths as $col => $w) {
            $sheet->getColumnDimension($col)->setAutoSize(false);
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        // Stream Download File Excel
        $cleanEventCode = preg_replace('/[^A-Za-z0-9_\-]/', '_', $event->event_code);
        $fileName = 'List_Part_SO_' . $cleanEventCode . '_' . date('Ymd_His') . '.xlsx';

        $writer = new Xlsx($spreadsheet);
        return response()->streamDownload(function () use ($writer) {
            if (ob_get_length()) {
                ob_end_clean();
            }
            $writer->save('php://output');
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Export Excel List Posting (ACTUAL STOCK CHECKLIST)
     * Hanya part yang sudah terhitung dan nilainya OK dari perhitungan member.
     */
    public function exportPostingExcel(Request $request, $id)
    {
        $event = SoEvent::findOrFail($id);
        $areaNoFilter = $request->query('area_no');

        // Query langsung dari SoItem yang sudah terhitung & OK (member count valid)
        $soQuery = SoItem::with([
            'histories' => function ($q) {
                $q->orderBy('id', 'asc');
            },
            'scaleRounds' => function ($q) {
                $q->orderBy('round_no', 'asc');
            },
            'scale'
        ])
        ->where('so_event_id', $event->id)
        ->whereNotNull('final_count')
        ->where('current_step', '!=', 'MISMATCH_NG');

        // Filter Area fleksibel jika parameter area_no diberikan
        if ($areaNoFilter !== null && $areaNoFilter !== '') {
            $filterClean = strtoupper(trim($areaNoFilter));
            if ($filterClean === 'TAMBAHAN') {
                $soQuery->where(function ($q) {
                    $q->whereNull('rack_no')
                      ->orWhere('rack_no', '')
                      ->orWhere('area', 'LIKE', '%TAMBAHAN%');
                });
            } else {
                $soQuery->where(function ($q) use ($filterClean) {
                    $q->where('area', 'LIKE', $filterClean . '%')
                      ->orWhere('cell', 'LIKE', $filterClean . '%')
                      ->orWhere('tracking_code', 'LIKE', '%' . $filterClean . '%');
                });
            }
        }

        $soItems = $soQuery->orderBy('rack_no', 'asc')->orderBy('code_part', 'asc')->get();

        // Index snapshot part untuk lookup zone (area_no / area_letter) dan satuan
        $snapshotParts = SoEventPart::where('so_event_id', $event->id)->get();
        $snapshotMap = [];
        foreach ($snapshotParts as $sp) {
            $spKey = strtoupper(trim($sp->item_code)) . '###' . strtoupper(trim($sp->rack_no));
            if (!isset($snapshotMap[$spKey])) {
                $snapshotMap[$spKey] = $sp;
            }
        }

        // Cache nama karyawan dari iseki_rifa.employees berdasarkan NIK
        $allNiks = [];
        foreach ($soItems as $so) {
            if ($so->scale_user_nik) $allNiks[] = $so->scale_user_nik;
            if ($so->scale_partner_nik) $allNiks[] = $so->scale_partner_nik;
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
            if (!$nik) return '-';
            return $employeeNames[$nik] ?? $nik;
        };

        $postingRows = [];
        foreach ($soItems as $so) {
            $spKey = strtoupper(trim($so->code_part)) . '###' . strtoupper(trim($so->rack_no));
            $matchedSnap = $snapshotMap[$spKey] ?? null;

            // Tentukan Zone (No Area / Letter)
            $zone = '-';
            if ($matchedSnap && !empty($matchedSnap->area_no)) {
                $zone = $matchedSnap->area_no;
            } elseif ($matchedSnap && !empty($matchedSnap->area_letter)) {
                $zone = $matchedSnap->area_letter;
            } else {
                $zone = Area::detectAreaLetter($so->area, $so->cell) ?: ($so->area ?: '-');
            }

            // Tentukan Location (Cell / Loc Display)
            $location = Area::formatLocDisplay($so->area, $so->cell);

            // Satuan: default 'PCS/SET' jika tidak ada atau 'PCS'
            $rawSatuan = ($matchedSnap && !empty($matchedSnap->satuan)) ? strtoupper(trim($matchedSnap->satuan)) : 'PCS/SET';
            $satuan = ($rawSatuan === 'PCS') ? 'PCS/SET' : $rawSatuan;

            // Kumpulkan nama PIC penghitung: PIC 1 (Pos 1 / Operator Timbang 1), PIC 2 (Pos 2 / Operator Timbang 2)
            $pic1 = '-';
            $pic2 = '-';

            if ($so->process_type === 'SCALE') {
                if ($so->scale_user_nik) {
                    $pic1 = $getEmpName($so->scale_user_nik);
                }
                if ($so->scale_partner_nik) {
                    $pic2 = $getEmpName($so->scale_partner_nik);
                }
            }

            if ($so->histories && $so->histories->isNotEmpty()) {
                foreach ($so->histories as $h) {
                    if ($h->count_type === 'POS1' && $h->member_nik && $pic1 === '-') {
                        $pic1 = $getEmpName($h->member_nik);
                    } elseif ($h->count_type === 'POS2' && $h->member_nik && $pic2 === '-') {
                        $pic2 = $getEmpName($h->member_nik);
                    } elseif ($h->count_type === 'SCALE' && $h->member_nik) {
                        if ($pic1 === '-') {
                            $pic1 = $getEmpName($h->member_nik);
                        } elseif ($pic2 === '-' && $getEmpName($h->member_nik) !== $pic1) {
                            $pic2 = $getEmpName($h->member_nik);
                        }
                    }
                }
            }

            $postingRows[] = [
                'item_code'        => $so->code_part,
                'item_description' => $so->name_part ?: ($matchedSnap ? $matchedSnap->part_name : '-'),
                'zone'             => $zone,
                'location'         => $location,
                'qty'              => (int)$so->final_count,
                'satuan'           => $satuan,
                'pic1'             => $pic1,
                'pic2'             => $pic2,
            ];
        }

        // Urutkan list berdasarkan kolom Zone (natural asc) lalu Location (natural asc)
        usort($postingRows, function ($a, $b) {
            $cmpZone = strnatcasecmp((string)$a['zone'], (string)$b['zone']);
            if ($cmpZone !== 0) {
                return $cmpZone;
            }
            return strnatcasecmp((string)$a['location'], (string)$b['location']);
        });

        // Bangun Spreadsheet List Posting
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('ACTUAL STOCK CHECKLIST');
        $sheet->setShowGridLines(true);

        // Baris 1: Title PT ISEKI INDONESIA
        $sheet->setCellValue('A1', 'PT ISEKI INDONESIA');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('1B2A47'));

        // Baris 2: ACTUAL STOCK CHECKLIST
        $sheet->setCellValue('A2', 'ACTUAL STOCK CHECKLIST');
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(12)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('333333'));

        // Baris 3: Info download / periode
        $sheet->setCellValue('A3', 'Periode SO: ' . $event->event_name . ' | Waktu Download: ' . now()->format('d/m/Y H:i:s'));
        $sheet->getStyle('A3')->getFont()->setSize(9)->setItalic(true);

        // Baris 5: Header Kolom
        $headers = [
            'A' => 'No',
            'B' => 'Item Code',
            'C' => 'Item Description',
            'D' => 'Zone',
            'E' => 'Location',
            'F' => 'QTY',
            'G' => 'Satuan',
            'H' => 'PIC 1',
            'I' => 'PIC 2',
        ];

        foreach ($headers as $col => $title) {
            $sheet->setCellValue($col . '5', $title);
        }

        // Styling Baris Header (A5:I5)
        $headerRange = 'A5:I5';
        $sheet->getStyle($headerRange)->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFF'));
        $sheet->getStyle($headerRange)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF1B2A47');
        $sheet->getStyle($headerRange)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(5)->setRowHeight(24);

        $currentRow = 6;
        if (!empty($postingRows)) {
            // Tulis Data Baris (Mulai Baris 6)
            foreach ($postingRows as $index => $row) {
                $sheet->setCellValue('A' . $currentRow, $index + 1);
                $sheet->setCellValue('B' . $currentRow, $row['item_code']);
                $sheet->setCellValue('C' . $currentRow, $row['item_description']);
                $sheet->setCellValue('D' . $currentRow, $row['zone']);
                $sheet->setCellValue('E' . $currentRow, $row['location']);

                // QTY Numerik
                $sheet->setCellValueExplicit('F' . $currentRow, $row['qty'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
                $sheet->getStyle('F' . $currentRow)->getNumberFormat()->setFormatCode('#,##0');

                // Satuan
                $sheet->setCellValue('G' . $currentRow, $row['satuan']);

                // PIC 1 & PIC 2
                $sheet->setCellValue('H' . $currentRow, $row['pic1']);
                $sheet->setCellValue('I' . $currentRow, $row['pic2']);

                $currentRow++;
            }
            $lastDataRow = $currentRow - 1;

            // Border tipis seluruh sel tabel data
            $sheet->getStyle('A5:I' . $lastDataRow)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF000000'));

            // Alignment kolom data
            $sheet->getStyle('A6:A' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('B6:B' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            $sheet->getStyle('D6:E' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('F6:F' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle('G6:G' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('H6:I' . $lastDataRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

            // Wrap text dan vertical center untuk semua data
            $sheet->getStyle('A6:I' . $lastDataRow)->getAlignment()->setWrapText(true);
            $sheet->getStyle('A6:I' . $lastDataRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

            // Auto filter pada rentang tabel yang memiliki data
            $sheet->setAutoFilter('A5:I' . $lastDataRow);
        } else {
            // Jika belum ada part yang terhitung / OK
            $sheet->setCellValue('A6', 'Belum ada part yang selesai dihitung dan berstatus OK.');
            $sheet->mergeCells('A6:I6');
            $sheet->getStyle('A6:I6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle('A6:I6')->getFont()->setItalic(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF888888'));
            $sheet->getStyle('A5:I6')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FF000000'));
            $sheet->getRowDimension(6)->setRowHeight(28);
        }

        // Lebar kolom
        $columnWidths = [
            'A' => 6,   // No
            'B' => 16,  // Item Code
            'C' => 32,  // Item Description
            'D' => 10,  // Zone
            'E' => 16,  // Location
            'F' => 12,  // QTY
            'G' => 10,  // Satuan
            'H' => 22,  // PIC 1
            'I' => 22,  // PIC 2
        ];

        foreach ($columnWidths as $col => $w) {
            $sheet->getColumnDimension($col)->setAutoSize(false);
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        // Stream download file Excel
        $cleanEventCode = preg_replace('/[^A-Za-z0-9_\-]/', '_', $event->event_code);
        $fileName = 'Actual_Stock_Checklist_' . $cleanEventCode . '_' . date('Ymd_His') . '.xlsx';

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
     * Helper pemformat data baris untuk Export Excel
     */
    private function formatRowForExport(
        string $rackNo,
        string $areaLetter,
        string $areaNo,
        string $cellDisplay,
        string $itemCode,
        string $partName,
        bool $isExtra,
        ?SoItem $soItem,
        array $audits,
        array $employeeNames = []
    ): array {
        $getEmpName = function ($nik) use ($employeeNames) {
            if (!$nik) return '-';
            return $employeeNames[$nik] ?? $nik;
        };

        // Pos 1 arrays
        $pos1Qtys = [];
        $pos1Pics = [];
        $pos1Times = [];

        // Pos 2 arrays
        $pos2Qtys = [];
        $pos2Pics = [];
        $pos2Times = [];

        // Timbangan arrays
        $scaleQtys = [];
        $scalePics = [];
        $scaleTimes = [];

        $courierPic = '-';
        $courierTime = '-';
        $returnPic = '-';
        $returnTime = '-';
        $durationFormatted = '-';
        $historyList = [];

        if ($soItem) {
            // Hitung durasi siklus SO (kurir -> return)
            $start = $soItem->courier_at ?: $soItem->created_at;
            $end = $soItem->returned_at;
            if ($start && $end) {
                $sec = abs($start->diffInSeconds($end, false));
                $durationFormatted = $this->formatDuration($sec);
            } elseif ($start) {
                $sec = abs($start->diffInSeconds(now(), false));
                $durationFormatted = $this->formatDuration($sec) . ' (Dalam Proses)';
            }

            // Kurir
            if ($soItem->courier_nik) {
                $courierPic = $getEmpName($soItem->courier_nik);
                $courierTime = $soItem->courier_at ? $soItem->courier_at->format('d/m/Y H:i') : '-';
                $historyList[] = '[Kurir] ' . $courierPic . ' (' . $courierTime . ')';
            }

            // Riwayat Perhitungan dari SoCountHistory
            if ($soItem->histories && $soItem->histories->isNotEmpty()) {
                foreach ($soItem->histories as $h) {
                    $timeStr = $h->created_at ? $h->created_at->format('d/m/Y H:i') : '-';
                    $picName = $getEmpName($h->member_nik);

                    if ($h->count_type === 'POS1') {
                        $pos1Qtys[] = (string)($h->result_count ?? '-');
                        $pos1Pics[] = $picName;
                        $pos1Times[] = $timeStr;
                        $historyList[] = '[Pos 1] Qty: ' . ($h->result_count ?? '-') . ' (' . ($h->status ?: 'OK') . ') ' . $picName . ' ' . $timeStr;
                    } elseif ($h->count_type === 'POS2') {
                        $pos2Qtys[] = (string)($h->result_count ?? '-');
                        $pos2Pics[] = $picName;
                        $pos2Times[] = $timeStr;
                        $historyList[] = '[Pos 2] Qty: ' . ($h->result_count ?? '-') . ' (' . ($h->status ?: 'OK') . ') ' . $picName . ' ' . $timeStr;
                    } elseif ($h->count_type === 'SCALE') {
                        $scaleVal = (string)($h->result_count ?? ($h->weight_with_sample !== null ? (int)$h->weight_with_sample : '-'));
                        $scaleQtys[] = $scaleVal;
                        $scalePics[] = $picName;
                        $scaleTimes[] = $timeStr;
                        $historyList[] = '[Scale] Qty: ' . $scaleVal . ' (' . ($h->status ?: 'OK') . ') ' . $picName . ' ' . $timeStr;
                    }
                }
            } else {
                // Fallback jika tidak ada record di histories
                if ($soItem->pos1_count !== null) {
                    $pos1Qtys[] = (string)$soItem->pos1_count;
                    $pos1Pics[] = '-';
                    $pos1Times[] = $soItem->pos1_at ? $soItem->pos1_at->format('d/m/Y H:i') : '-';
                }
                if ($soItem->pos2_count !== null) {
                    $pos2Qtys[] = (string)$soItem->pos2_count;
                    $pos2Pics[] = '-';
                    $pos2Times[] = $soItem->pos2_at ? $soItem->pos2_at->format('d/m/Y H:i') : '-';
                }
            }

            // Jika item diproses via Timbangan dan punya session/rounds
            if ($soItem->process_type === 'SCALE' && empty($scaleQtys)) {
                $scalePicName = $getEmpName($soItem->scale_user_nik);
                if ($soItem->scale_partner_nik) {
                    $scalePicName .= ' & ' . $getEmpName($soItem->scale_partner_nik);
                }
                $scaleTimeStr = $soItem->count_completed_at ? $soItem->count_completed_at->format('d/m/Y H:i') : '-';
                $scaleQtys[] = (string)($soItem->final_count ?? '-');
                $scalePics[] = $scalePicName;
                $scaleTimes[] = $scaleTimeStr;
            }

            // Pengembalian (Return)
            if ($soItem->current_step === 'RETURNED' || $soItem->returned_at) {
                $returnPic = $getEmpName($soItem->return_nik);
                $returnTime = $soItem->returned_at ? $soItem->returned_at->format('d/m/Y H:i') : '-';
                $historyList[] = '[Return] ' . $returnPic . ' (' . $returnTime . ')';
            }
        }

        // Audit
        $auditQtys = [];
        $auditPics = [];
        $auditTimes = [];
        $hasAudit = false;
        $isAuditNg = false;

        if (!empty($audits)) {
            $hasAudit = true;
            foreach ($audits as $idx => $a) {
                if ($a->audit_status === 'NG') {
                    $isAuditNg = true;
                } elseif ($soItem && $soItem->final_count !== null && (int)$a->audited_count !== (int)$soItem->final_count) {
                    $isAuditNg = true;
                }

                $aTime = $a->created_at ? $a->created_at->format('d/m/Y H:i') : '-';
                $aName = $a->auditor_name ?: 'Auditor';
                $auditQtys[] = (string)$a->audited_count;
                $auditPics[] = $aName;
                $auditTimes[] = $aTime;
                $historyList[] = '[Audit #' . ($idx + 1) . '] ' . $a->audited_count . ' pcs ' . $aName . ' ' . $aTime;
            }
        }

        $hasCourier = false;
        $hasCount = false;
        $hasReturn = false;
        $isNg = false;
        $processType = '-';

        if ($soItem) {
            $hasCourier = !empty($soItem->courier_nik) || in_array($soItem->current_step, ['COURIER_PICKED', 'READY_TO_COUNT', 'POS1_DONE', 'MISMATCH_NG', 'COUNTED', 'READY_TO_RETURN', 'RETURNED']);
            $hasCount = in_array($soItem->current_step, ['READY_TO_RETURN', 'RETURNED', 'COUNTED']) || $soItem->final_count !== null || ($soItem->histories && $soItem->histories->isNotEmpty());
            $hasReturn = $soItem->current_step === 'RETURNED' || !empty($soItem->returned_at);
            $isNg = $soItem->current_step === 'MISMATCH_NG';
            if ($soItem->histories) {
                foreach ($soItem->histories as $h) {
                    if ($h->status === 'NG') $isNg = true;
                }
            }
            $processType = $soItem->process_type ?: ($soItem->scaleRounds && $soItem->scaleRounds->isNotEmpty() ? 'SCALE' : 'MANUAL');
        }

        return [
            'rack_no'       => $rackNo,
            'cell_display'  => $cellDisplay,
            'item_code'     => $itemCode,
            'part_name'     => $partName,
            // Flags untuk filter
            'has_so_item'   => $soItem ? true : false,
            'has_courier'   => $hasCourier,
            'has_count'     => $hasCount,
            'has_return'    => $hasReturn,
            'has_audit'     => $hasAudit,
            'is_ng'         => $isNg,
            'is_audit_ng'   => $isAuditNg,
            'process_type'  => $processType,
            // Pos 1
            'pos1_qty'      => !empty($pos1Qtys) ? implode("\n", $pos1Qtys) : '-',
            'pos1_pic'      => !empty($pos1Pics) ? implode("\n", $pos1Pics) : '-',
            'pos1_time'     => !empty($pos1Times) ? implode("\n", $pos1Times) : '-',
            // Pos 2
            'pos2_qty'      => !empty($pos2Qtys) ? implode("\n", $pos2Qtys) : '-',
            'pos2_pic'      => !empty($pos2Pics) ? implode("\n", $pos2Pics) : '-',
            'pos2_time'     => !empty($pos2Times) ? implode("\n", $pos2Times) : '-',
            // Timbangan
            'scale_qty'     => !empty($scaleQtys) ? implode("\n", $scaleQtys) : '-',
            'scale_pic'     => !empty($scalePics) ? implode("\n", $scalePics) : '-',
            'scale_time'    => !empty($scaleTimes) ? implode("\n", $scaleTimes) : '-',
            // Kurir
            'courier_pic'   => $courierPic,
            'courier_time'  => $courierTime,
            // Pengembalian
            'return_pic'    => $returnPic,
            'return_time'   => $returnTime,
            // Audit
            'audit_qty'     => !empty($auditQtys) ? implode("\n", $auditQtys) : '-',
            'audit_pic'     => !empty($auditPics) ? implode("\n", $auditPics) : '-',
            'audit_time'    => !empty($auditTimes) ? implode("\n", $auditTimes) : '-',
            // Waktu Siklus SO
            'cycle_time'    => $durationFormatted,
            // Riwayat Lengkap
            'history_text'  => !empty($historyList) ? implode(" -> ", $historyList) : '-',
        ];
    }
}
