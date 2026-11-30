<?php $__env->startSection('style'); ?>
<style>
    .analytics-header {
        background: linear-gradient(135deg, #0d3b66 0%, #1f4e78 100%);
        color: #fff;
        border-radius: 12px;
        padding: 1.25rem;
    }
    .metric-card {
        border-radius: 10px;
        border: 1px solid rgba(0,0,0,0.06);
        background: #fff;
        padding: 1rem;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    .metric-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(0,0,0,0.08);
    }
    .chart-box {
        background: #fff;
        border-radius: 10px;
        border: 1px solid #e9ecef;
        padding: 1.25rem;
        height: 100%;
        box-shadow: 0 2px 6px rgba(0,0,0,0.03);
    }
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
                        <i class="fas fa-chart-pie text-warning me-2"></i> Grafik & Visualisasi Analisis SO: <?php echo e($event->event_name); ?>

                    </h3>
                    <p class="mb-0 text-white-50 small">
                        Monitoring visual komparasi status, akurasi perhitungan, dan ritme scan per jam kerja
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
                                <a class="dropdown-item <?php echo e($ev->id === $event->id ? 'active' : ''); ?>" href="<?php echo e(route('admin.analytics.charts', $ev->id)); ?>">
                                    <strong><?php echo e($ev->event_name); ?></strong> (<?php echo e($ev->event_code); ?>)
                                </a>
                            </li>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </ul>
                    </div>
                    <a href="<?php echo e(route('admin.analytics.bottleneck', $event->id)); ?>" class="btn btn-warning text-dark fw-bold shadow-sm">
                        <i class="fas fa-hourglass-half me-1"></i> Analisis Bottleneck
                    </a>
                    <a href="<?php echo e(route('admin.analytics.productivity', $event->id)); ?>" class="btn btn-info text-dark fw-bold shadow-sm">
                        <i class="fas fa-user-check me-1"></i> Produktivitas Petugas
                    </a>
                </div>
            </div>
        </div>

        <!-- 4 KPI Metrics Mini Cards -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="metric-card shadow-sm border-start border-4 border-primary">
                    <div class="text-muted small fw-bold text-uppercase">Total Part Target</div>
                    <div class="fs-4 fw-bold text-dark font-monospace mt-1"><?php echo e(number_format($chartData['total_parts'])); ?></div>
                    <div class="small text-muted">Snapshot Excel Event</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="metric-card shadow-sm border-start border-4 border-success">
                    <div class="text-muted small fw-bold text-uppercase">Selesai (Returned)</div>
                    <div class="fs-4 fw-bold text-success font-monospace mt-1"><?php echo e(number_format($chartData['total_returned'])); ?></div>
                    <div class="small text-muted"><?php echo e($chartData['total_parts'] > 0 ? round(($chartData['total_returned'] / $chartData['total_parts']) * 100, 1) : 0); ?>% dari total part</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="metric-card shadow-sm border-start border-4 border-warning">
                    <div class="text-muted small fw-bold text-uppercase">Sedang On Progress</div>
                    <div class="fs-4 fw-bold text-warning font-monospace mt-1"><?php echo e(number_format($chartData['total_on_progress'])); ?></div>
                    <div class="small text-muted">Sedang di Meja / Antre Return</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="metric-card shadow-sm border-start border-4 border-secondary">
                    <div class="text-muted small fw-bold text-uppercase">Waiting (Belum SO)</div>
                    <div class="fs-4 fw-bold text-secondary font-monospace mt-1"><?php echo e(number_format($chartData['total_waiting'])); ?></div>
                    <div class="small text-muted">Belum disentuh kurir</div>
                </div>
            </div>
        </div>

        <!-- Chart Row 1: Status Donut & Metode Bar -->
        <div class="row g-3 mb-4">
            <div class="col-12 col-lg-5">
                <div class="chart-box">
                    <h5 class="fw-bold text-dark mb-3">
                        <i class="fas fa-chart-pie text-primary me-2"></i> Proporsi Status SO Saat Ini
                    </h5>
                    <div style="height: 270px; position: relative;">
                        <canvas id="statusDonutChart"></canvas>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-7">
                <div class="chart-box">
                    <h5 class="fw-bold text-dark mb-3">
                        <i class="fas fa-chart-line text-info me-2"></i> Ritme Scan Hitung per Jam Kerja (Hourly Productivity)
                    </h5>
                    <div style="height: 270px; position: relative;">
                        <canvas id="hourlyLineChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- Chart Row 2: Metode Hitung & Top Area Progress -->
        <div class="row g-3 mb-4">
            <div class="col-12 col-lg-5">
                <div class="chart-box">
                    <h5 class="fw-bold text-dark mb-3">
                        <i class="fas fa-balance-scale text-success me-2"></i> Metode Perhitungan Digunakan
                    </h5>
                    <div style="height: 250px; position: relative;">
                        <canvas id="methodBarChart"></canvas>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-7">
                <div class="chart-box">
                    <h5 class="fw-bold text-dark mb-3">
                        <i class="fas fa-tasks text-warning me-2"></i> Progress Penyelesaian 10 Area Teratas
                    </h5>
                    <div class="table-responsive">
                        <table class="table table-sm table-striped align-middle mb-0" style="font-size: 0.8rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Area</th>
                                    <th class="text-center">Total Part</th>
                                    <th class="text-center">Returned</th>
                                    <th class="text-center">On Progress</th>
                                    <th class="text-center">Waiting</th>
                                    <th style="width: 30%;">Progres</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php $__empty_1 = true; $__currentLoopData = $chartData['top_areas']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ar): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
                                <tr>
                                    <td class="fw-bold"><?php echo e($ar['card_title'] ?? 'Area ' . $ar['area_no']); ?></td>
                                    <td class="text-center font-monospace"><?php echo e($ar['total_part']); ?></td>
                                    <td class="text-center font-monospace text-success fw-bold"><?php echo e($ar['total_returned']); ?></td>
                                    <td class="text-center font-monospace text-primary"><?php echo e($ar['total_progress'] ?? 0); ?></td>
                                    <td class="text-center font-monospace text-muted"><?php echo e($ar['total_waiting'] ?? 0); ?></td>
                                    <td>
                                        <div class="progress" style="height: 10px;">
                                            <div class="progress-bar bg-success" role="progressbar" style="width: <?php echo e($ar['progress_pct']); ?>%;" aria-valuenow="<?php echo e($ar['progress_pct']); ?>" aria-valuemin="0" aria-valuemax="100"></div>
                                        </div>
                                        <div class="small text-muted text-end mt-1" style="font-size:0.68rem;"><?php echo e($ar['progress_pct']); ?>%</div>
                                    </td>
                                </tr>
                                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted">Belum ada data area.</td>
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

<?php $__env->startSection('script'); ?>
<script src="<?php echo e(asset('assets/js/plugin/chart.js/chart.min.js')); ?>"></script>
<script>
$(document).ready(function() {
    // 1. Donut Chart Status SO
    const ctxStatus = document.getElementById('statusDonutChart').getContext('2d');
    new Chart(ctxStatus, {
        type: 'doughnut',
        data: {
            labels: ['Selesai (Returned)', 'On Progress', 'Waiting (Belum SO)'],
            datasets: [{
                data: [
                    <?php echo e($chartData['total_returned']); ?>,
                    <?php echo e($chartData['total_on_progress']); ?>,
                    <?php echo e($chartData['total_waiting']); ?>

                ],
                backgroundColor: ['#28a745', '#ffc107', '#6c757d'],
                borderWidth: 2,
                borderColor: '#ffffff'
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            legend: {
                position: 'bottom',
                labels: { boxWidth: 12, fontSize: 11 }
            }
        }
    });

    // 2. Line Chart Hourly Scan
    const ctxHourly = document.getElementById('hourlyLineChart').getContext('2d');
    new Chart(ctxHourly, {
        type: 'line',
        data: {
            labels: <?php echo json_encode($chartData['hourly_labels']); ?>,
            datasets: [{
                label: 'Jumlah Scan Aktivitas',
                data: <?php echo json_encode($chartData['hourly_values']); ?>,
                borderColor: '#17a2b8',
                backgroundColor: 'rgba(23, 162, 184, 0.15)',
                borderWidth: 2,
                pointRadius: 4,
                pointBackgroundColor: '#17a2b8',
                fill: true,
                tension: 0.3
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                yAxes: [{
                    ticks: { beginAtZero: true }
                }]
            },
            legend: {
                position: 'bottom',
                labels: { boxWidth: 12, fontSize: 11 }
            }
        }
    });

    // 3. Bar Chart Metode Hitung
    const ctxMethod = document.getElementById('methodBarChart').getContext('2d');
    new Chart(ctxMethod, {
        type: 'bar',
        data: {
            labels: ['Hitung Manual (Pos 1 & 2)', 'Timbangan Digital (Scale)'],
            datasets: [{
                label: 'Jumlah Part',
                data: [
                    <?php echo e($chartData['manual_count']); ?>,
                    <?php echo e($chartData['scale_count']); ?>

                ],
                backgroundColor: ['#0d6efd', '#20c997'],
                borderWidth: 1
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            scales: {
                yAxes: [{
                    ticks: { beginAtZero: true }
                }]
            },
            legend: { display: false }
        }
    });
});
</script>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('layouts.main', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH C:\xampp\htdocs\iseki_stockopname\resources\views/admin/analytics/charts.blade.php ENDPATH**/ ?>