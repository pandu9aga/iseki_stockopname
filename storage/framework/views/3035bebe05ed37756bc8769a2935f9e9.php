<?php $__env->startSection('style'); ?>
<link rel="stylesheet" href="<?php echo e(asset('assets/js/plugin/datatables/datatables.min.css')); ?>" />
<style>
    .analytics-header {
        background: linear-gradient(135deg, #7c1a22 0%, #a72832 100%);
        color: #fff;
        border-radius: 12px;
        padding: 1.25rem;
    }
    .kpi-card {
        border-radius: 10px;
        border: 1px solid rgba(0,0,0,0.06);
        background: #fff;
        padding: 0.85rem 1rem;
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    .kpi-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 12px rgba(0,0,0,0.06);
    }
    .kpi-icon {
        width: 40px;
        height: 40px;
        min-width: 40px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.1rem;
    }
    #bottleneckTable {
        font-size: 0.75rem !important;
    }
    #bottleneckTable thead th {
        font-size: 0.72rem !important;
        text-transform: uppercase;
        letter-spacing: 0.3px;
        font-weight: 700;
        vertical-align: middle;
        background-color: #f8f9fa !important;
        border-bottom: 2px solid #dee2e6;
        text-align: center;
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
                        <i class="fas fa-hourglass-half text-warning me-2"></i> Analisis Bottleneck & Waktu Mengendap SO: <?php echo e($event->event_name); ?>

                    </h3>
                    <p class="mb-0 text-white-50 small">
                        Mendeteksi antrean barang menumpuk dan titik tunggu terlama di alur kurir, meja hitung, maupun return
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
                                <a class="dropdown-item <?php echo e($ev->id === $event->id ? 'active' : ''); ?>" href="<?php echo e(route('admin.analytics.bottleneck', $ev->id)); ?>">
                                    <strong><?php echo e($ev->event_name); ?></strong> (<?php echo e($ev->event_code); ?>)
                                </a>
                            </li>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </ul>
                    </div>
                    <a href="<?php echo e(route('admin.analytics.charts', $event->id)); ?>" class="btn btn-primary fw-bold shadow-sm">
                        <i class="fas fa-chart-line me-1"></i> Grafik SO
                    </a>
                    <a href="<?php echo e(route('admin.timers.show', $event->id)); ?>" class="btn btn-outline-light fw-bold shadow-sm">
                        <i class="fas fa-stopwatch me-1"></i> Timer Part Table
                    </a>
                </div>
            </div>
        </div>

        <!-- KPI Dwell Time Summary -->
        <div class="row g-2 mb-4">
            <div class="col-6 col-md-3">
                <div class="kpi-card shadow-sm d-flex align-items-center gap-3">
                    <div class="kpi-icon bg-warning-subtle text-warning">
                        <i class="fas fa-clock"></i>
                    </div>
                    <div>
                        <div class="text-muted small">Tunggu Meja Hitung</div>
                        <h5 class="fw-bold text-dark mb-0 font-monospace"><?php echo e($bottleneckSummary['avg_wait_count_text']); ?></h5>
                        <div class="text-muted" style="font-size:0.62rem;">Kurir drop &rarr; Pos 1</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="kpi-card shadow-sm d-flex align-items-center gap-3">
                    <div class="kpi-icon bg-info-subtle text-info">
                        <i class="fas fa-calculator"></i>
                    </div>
                    <div>
                        <div class="text-muted small">Durasi Hitung Pos 1 & 2</div>
                        <h5 class="fw-bold text-dark mb-0 font-monospace"><?php echo e($bottleneckSummary['avg_process_text']); ?></h5>
                        <div class="text-muted" style="font-size:0.62rem;">Pos 1 s/d Pos 2 Selesai</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="kpi-card shadow-sm d-flex align-items-center gap-3">
                    <div class="kpi-icon bg-danger-subtle text-danger">
                        <i class="fas fa-dolly"></i>
                    </div>
                    <div>
                        <div class="text-muted small">Antrean Menunggu Return</div>
                        <h5 class="fw-bold text-dark mb-0 font-monospace"><?php echo e($bottleneckSummary['avg_wait_return_text']); ?></h5>
                        <div class="text-muted" style="font-size:0.62rem;">Selesai hitung &rarr; Balik Rak</div>
                    </div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="kpi-card shadow-sm d-flex align-items-center gap-3">
                    <div class="kpi-icon bg-success-subtle text-success">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <div>
                        <div class="text-muted small">Rata-rata Full Siklus</div>
                        <h5 class="fw-bold text-dark mb-0 font-monospace"><?php echo e($bottleneckSummary['avg_full_cycle_text']); ?></h5>
                        <div class="text-muted" style="font-size:0.62rem;">Total waktu per part</div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tabel Part dengan Dwell Time / Siklus Terlama -->
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3 border-bottom d-flex justify-content-between align-items-center">
                <h5 class="fw-bold text-dark mb-0">
                    <i class="fas fa-exclamation-triangle text-danger me-2"></i> Ranking Part dengan Waktu Mengendap & Siklus Terlama
                </h5>
                <span class="badge bg-secondary-subtle text-secondary border">Otomatis mengabaikan jam istirahat & jam pulang</span>
            </div>
            <div class="card-body p-3">
                <div class="table-responsive">
                    <table class="table table-bordered table-hover align-middle w-100" id="bottleneckTable">
                        <thead>
                            <tr>
                                <th style="width: 5%;">No</th>
                                <th style="width: 10%;">Kode Rak</th>
                                <th style="width: 12%;">Kode Part</th>
                                <th style="width: 20%;">Nama Part</th>
                                <th style="width: 10%;">Lokasi</th>
                                <th style="width: 11%;">Tunggu Hitung</th>
                                <th style="width: 11%;">Tunggu Return</th>
                                <th style="width: 11%;">Total Siklus</th>
                                <th style="width: 10%;">Indikasi Bottleneck</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- Loaded via DataTables AJAX -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>
<?php $__env->stopSection(); ?>

<?php $__env->startSection('script'); ?>
<script src="<?php echo e(asset('assets/js/plugin/datatables/datatables.min.js')); ?>"></script>
<script>
$(document).ready(function() {
    $('#bottleneckTable').DataTable({
        processing: true,
        serverSide: true,
        ajax: "<?php echo e(route('admin.analytics.bottleneck-data', $event->id)); ?>",
        pageLength: 25,
        order: [[7, 'desc']], // Urutkan default kolom Total Siklus
        columns: [
            { data: null, searchable: false, orderable: false, className: 'text-center',
              render: function(data, type, row, meta) { return meta.row + meta.settings._iDisplayStart + 1; } },
            { data: 'rack_no', name: 'rack_no', className: 'text-center font-monospace fw-bold' },
            { data: 'code_part', name: 'code_part', className: 'text-center font-monospace' },
            { data: 'name_part', name: 'name_part' },
            { data: 'location', name: 'location', className: 'text-center' },
            { data: 'wait_count_text', name: 'wait_count_sec', className: 'text-center font-monospace' },
            { data: 'wait_return_text', name: 'wait_return_sec', className: 'text-center font-monospace' },
            { data: 'total_cycle_text', name: 'total_cycle_sec', className: 'text-center font-monospace fw-bold text-danger' },
            { data: 'bottleneck_tag', name: 'bottleneck_tag', className: 'text-center', orderable: false, searchable: false }
        ],
        language: {
            search: "Cari Part / Rak:",
            lengthMenu: "Tampilkan _MENU_ data",
            info: "Menampilkan _START_ s/d _END_ dari _TOTAL_ part",
            paginate: { first: "«", previous: "‹", next: "›", last: "»" }
        }
    });
});
</script>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('layouts.main', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH C:\xampp\htdocs\iseki_stockopname\resources\views/admin/analytics/bottleneck.blade.php ENDPATH**/ ?>