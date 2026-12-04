<?php
require dirname(__DIR__).'/app/bootstrap.php';
require_login();
$serverId=(int)($_GET['server_id']??0);
$q=$pdo->prepare('SELECT id,name,base_url,api_path,is_active FROM genieacs_servers WHERE id=? LIMIT 1');
$q->execute([$serverId]);
$server=$q->fetch();
if(!$server){http_response_code(404);exit('Server GenieACS tidak ditemukan.');}
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Perangkat ONT · GenieACS</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="assets/app.css" rel="stylesheet">
</head>
<body>
<div class="app-shell">
<?php require __DIR__.'/includes/sidebar.php'; ?>
<main class="main">
<header class="topbar">
<button class="btn btn-light d-lg-none" id="menuBtn"><i class="bi bi-list"></i></button>
<div><div class="fw-semibold">Perangkat GenieACS</div><small class="text-secondary"><?=e($server['name'])?> · Daftar ONT</small></div>
<div class="ms-auto d-flex align-items-center gap-2">
<button class="btn btn-sm btn-outline-secondary" id="themeBtn" title="Ganti tema"><i class="bi bi-moon-stars"></i></button>
<div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?=e($_SESSION['user_name'])?></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings.php">Pengaturan</a></li><li><a class="dropdown-item" href="logout.php">Keluar</a></li></ul></div>
</div>
</header>
<div class="content">
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 my-3">
<div><h3 class="mb-1">Perangkat ONT</h3><p class="text-secondary mb-0">Server: <strong><?=e($server['name'])?></strong></p></div>
<div class="d-flex gap-2"><a href="acs.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Kembali</a><button class="btn btn-primary btn-sm" id="refreshGenieDevices"><i class="bi bi-arrow-clockwise me-1"></i>Refresh Perangkat</button></div>
</div>
<div id="genieDeviceAlert" class="alert alert-info">Menghubungkan ke GenieACS NBI...</div>
<div class="row g-3 mb-3">
<div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Total Perangkat</div><div class="stat-value" id="genieTotal">—</div></div></div>
<div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Inform ≤ 15 menit</div><div class="stat-value" id="genieOnline">—</div></div></div>
<div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Tidak aktif</div><div class="stat-value" id="genieInactive">—</div></div></div>
<div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Ada RX Power (halaman)</div><div class="stat-value" id="genieRxCount">—</div></div></div>
</div>
<small class="text-secondary d-block mb-3" id="genieSummaryInfo">Menghitung statistik global secara terpisah...</small>
<div class="panel">
<div class="panel-head flex-wrap gap-2">
<div><h6 class="mb-1">Daftar ONT / CPE</h6><small class="text-secondary">SN, model, PPP username, RX Power, dan waktu Inform dari GenieACS.</small></div>
<div class="d-flex flex-wrap gap-2">
<select class="form-select form-select-sm" id="genieStatusFilter" style="min-width:135px"><option value="">Semua status</option><option value="Online">Online</option><option value="Tidak aktif">Tidak aktif</option></select>
<input class="form-control form-control-sm" id="genieSearch" placeholder="Cari SN, PPP username, model..." style="max-width:250px">
<select class="form-select form-select-sm" id="geniePageSize" aria-label="Jumlah perangkat per halaman" style="max-width:115px"><option value="20" selected>20 / halaman</option><option value="50">50 / halaman</option><option value="100">100 / halaman</option></select>
</div>
</div>
<div class="table-responsive">
<table class="table align-middle mb-0">
<thead><tr><th>Status</th><th>Serial Number</th><th>Manufacturer / Model</th><th>PPP Username</th><th>RX Power</th><th>Terakhir Inform</th><th>Device ID</th></tr></thead>
<tbody id="genieDeviceRows"><tr><td colspan="7" class="text-center py-5 text-secondary"><span class="spinner-border spinner-border-sm me-2"></span>Mengambil daftar perangkat...</td></tr></tbody>
</table>
</div>
<div class="panel-foot px-3 py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
<small class="text-secondary" id="genieDeviceInfo">Menyiapkan daftar perangkat...</small>
<div class="d-flex align-items-center gap-2">
<button type="button" class="btn btn-sm btn-outline-secondary" id="geniePrevPage" disabled><i class="bi bi-chevron-left"></i> Sebelumnya</button>
<small class="text-secondary text-nowrap" id="geniePageStatus">Halaman 1</small>
<button type="button" class="btn btn-sm btn-outline-primary" id="genieNextPage" disabled>Berikutnya <i class="bi bi-chevron-right"></i></button>
</div>
</div>
<div class="px-3 pb-2"><small class="text-secondary">Cache GenieACS dibagi per kelompok kecil: 40 ONT untuk tampilan 20/halaman, atau 100 ONT untuk tampilan 50/100. Halaman yang berdekatan memakai kelompok cache yang sama.</small></div>
</div>
</div>
</main>
</div>
<script>window.NOC_GENIEACS_SERVER_ID=<?=$serverId?>;</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/app.js"></script>
<script src="assets/genieacs-devices.js?v=1.2.15"></script>
</body></html>
