<?php $__env->startSection('style'); ?>
<style>
    .analytics-header {
        background: linear-gradient(135deg, #1b4965 0%, #2b6cb0 100%);
        color: #fff;
        border-radius: 12px;
        padding: 1.25rem;
    }
    .leaderboard-card {
        border-radius: 10px;
        border: 1px solid #e9ecef;
        background: #fff;
        box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        height: 100%;
    }
    .rank-badge {
        width: 26px;
        height: 26px;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-weight: bold;
        font-size: 0.75rem;
    }
    .rank-1 { background-color: #ffd700; color: #000; }
    .rank-2 { background-color: #c0c0c0; color: #000; }
    .rank-3 { background-color: #cd7f32; color: #fff; }
    .rank-default { background-color: #f1f3f5; color: #495057; }
</style>
<?php $__env->stopSection(); ?>

<?php $__env->startSection('content'); ?>
<div class="container">
    <div class="page-inner">

        <!-- Top Header Card -->
        <div class="analytics-header shadow-sm mb-4">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1">
                        <span class="badge <?php echo e($event->status === 'ACTIVE' ? 'bg-success' : 'bg-secondary'); ?> px-3 py-1">
                            <?php echo e($event->status); ?>

                        </span>
                        <span class="text-white-50 small font-monospace"><?php echo e($event->event_code); ?></span>
                    </div>
                    <h3 class="fw-bold mb-1">
                        <i class="fas fa-user-check text-warning me-2"></i> Kinerja & Produktivitas Petugas SO: <?php echo e($event->event_name); ?>

                    </h3>
                    <p class="mb-0 text-white-50 small">
                        Rekap volume tugas, rata-rata kecepatan kerja bersih, dan kontribusi per personel (Kurir, Penghitung, Return)
                    </p>
                </div>
                <div class="d-flex gap-2 flex-wrap">
                    <div class="dropdown">
                        <button class="btn btn-outline-light dropdown-toggle fw-bold shadow-sm" type="button" data-bs-toggle="dropdown">
                            <i class="fas fa-calendar-alt me-1"></i> Ganti Event SO
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow">
                            <?php $__currentLoopData = $events; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ev): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                            <li>
                                <a class="dropdown-item <?php echo e($ev->id === $event->id ? 'active' : ''); ?>" href="<?php echo e(route('admin.analytics.productivity', $ev->id)); ?>">
                                    <strong><?php echo e($ev->event_name); ?></strong> (<?php echo e($ev->event_code); ?>)
                                </a>
                            </li>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </ul>
                    </div>
                    <a href="<?php echo e(route('admin.analytics.charts', $event->id)); ?>" class="btn btn-primary fw-bold shadow-sm">
                        <i class="fas fa-chart-line me-1"></i> Grafik SO
                    </a>
                    <a href="<?php echo e(route('admin.analytics.bottleneck', $event->id)); ?>" class="btn btn-warning text-dark fw-bold shadow-sm">
                        <i class="fas fa-hourglass-half me-1"></i> Analisis Bottleneck
                    </a>
                </div>
            </div>
        </div>

        <div class="row g-4 mb-4">
            <!-- 1. Leaderboard Kurir Pengambilan (Pick) -->
            <div class="col-12 col-lg-6">
                <div class="leaderboard-card p-3 shadow-sm">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold text-dark mb-0">
                            <i class="fas fa-truck text-info me-2"></i> Produktivitas Kurir Pengambilan
                        </h5>
                        <span class="badge bg-info-subtle text-info border">Antar ke Meja</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.82rem;">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 8%;">Rank</th>
                                    <th>Nama Petugas</th>
                                    <th class="text-center">Total Pick Rak</th>
                                    <th class="text-center">Kecepatan Bersih</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $__empty_1 = true; $__currentLoopData = $productivityData['couriers']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $idx => $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
                                <tr>
                                    <td class="text-center">
                                        <span class="rank-badge <?php echo e($idx === 0 ? 'rank-1' : ($idx === 1 ? 'rank-2' : ($idx === 2 ? 'rank-3' : 'rank-default'))); ?>">
                                            <?php echo e($idx + 1); ?>

                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark"><?php echo e($c['name']); ?></div>
                                        <small class="text-muted font-monospace" style="font-size:0.68rem;">NIK: <?php echo e($c['nik']); ?></small>
                                    </td>
                                    <td class="text-center font-monospace fw-bold fs-6 text-primary"><?php echo e(number_format($c['total_picks'])); ?></td>
                                    <td class="text-center font-monospace"><?php echo e($c['avg_speed_text']); ?></td>
                                </tr>
                                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted">Belum ada aktivitas kurir.</td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- 2. Leaderboard Kurir Pengembalian (Return) -->
            <div class="col-12 col-lg-6">
                <div class="leaderboard-card p-3 shadow-sm">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold text-dark mb-0">
                            <i class="fas fa-undo-alt text-success me-2"></i> Produktivitas Kurir Return Rak
                        </h5>
                        <span class="badge bg-success-subtle text-success border">Balik ke Rak</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0" style="font-size: 0.82rem;">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 8%;">Rank</th>
                                    <th>Nama Petugas</th>
                                    <th class="text-center">Total Return Rak</th>
                                    <th class="text-center">Kecepatan Bersih</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $__empty_1 = true; $__currentLoopData = $productivityData['returns']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $idx => $r): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
                                <tr>
                                    <td class="text-center">
                                        <span class="rank-badge <?php echo e($idx === 0 ? 'rank-1' : ($idx === 1 ? 'rank-2' : ($idx === 2 ? 'rank-3' : 'rank-default'))); ?>">
                                            <?php echo e($idx + 1); ?>

                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark"><?php echo e($r['name']); ?></div>
                                        <small class="text-muted font-monospace" style="font-size:0.68rem;">NIK: <?php echo e($r['nik']); ?></small>
                                    </td>
                                    <td class="text-center font-monospace fw-bold fs-6 text-success"><?php echo e(number_format($r['total_returns'])); ?></td>
                                    <td class="text-center font-monospace"><?php echo e($r['avg_speed_text']); ?></td>
                                </tr>
                                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted">Belum ada aktivitas return.</td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- 3. Leaderboard Petugas Penghitung (Pos 1, Pos 2, Scale) -->
        <div class="row g-4 mb-4">
            <div class="col-12">
                <div class="leaderboard-card p-3 shadow-sm">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="fw-bold text-dark mb-0">
                            <i class="fas fa-calculator text-primary me-2"></i> Kinerja & Kecepatan Petugas Penghitung (Meja Manual & Timbangan)
                        </h5>
                        <span class="badge bg-primary-subtle text-primary border">Pos 1, Pos 2, & Timbangan</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" style="font-size: 0.82rem;">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 6%;">Rank</th>
                                    <th>Nama Petugas</th>
                                    <th class="text-center">Total Tugas Hitung</th>
                                    <th class="text-center">Pos 1</th>
                                    <th class="text-center">Pos 2</th>
                                    <th class="text-center">Timbangan</th>
                                    <th class="text-center">Total Pcs Dihitung</th>
                                    <th class="text-center">Rata-rata Speed per Part</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $__empty_1 = true; $__currentLoopData = $productivityData['counters']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $idx => $cnt): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
                                <tr>
                                    <td class="text-center">
                                        <span class="rank-badge <?php echo e($idx === 0 ? 'rank-1' : ($idx === 1 ? 'rank-2' : ($idx === 2 ? 'rank-3' : 'rank-default'))); ?>">
                                            <?php echo e($idx + 1); ?>

                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark"><?php echo e($cnt['name']); ?></div>
                                        <small class="text-muted font-monospace" style="font-size:0.68rem;">NIK: <?php echo e($cnt['nik']); ?></small>
                                    </td>
                                    <td class="text-center font-monospace fw-bold fs-6 text-primary"><?php echo e(number_format($cnt['total_items'])); ?></td>
                                    <td class="text-center font-monospace"><?php echo e(number_format($cnt['pos1_count'])); ?></td>
                                    <td class="text-center font-monospace"><?php echo e(number_format($cnt['pos2_count'])); ?></td>
                                    <td class="text-center font-monospace"><?php echo e(number_format($cnt['scale_count'])); ?></td>
                                    <td class="text-center font-monospace fw-bold text-success"><?php echo e(number_format($cnt['total_qty'])); ?> pcs</td>
                                    <td class="text-center font-monospace text-dark fw-bold"><?php echo e($cnt['avg_speed_text']); ?></td>
                                </tr>
                                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
                                <tr>
                                    <td colspan="8" class="text-center text-muted">Belum ada riwayat aktivitas hitung.</td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

    </div>
</div>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('layouts.main', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH C:\xampp\htdocs\iseki_stockopname\resources\views/admin/analytics/productivity.blade.php ENDPATH**/ ?>