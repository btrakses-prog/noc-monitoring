<?php
require dirname(__DIR__).'/app/bootstrap.php';
require_login();

$message='';
$error='';
$editId=(int)($_GET['edit']??0);
$editServer=null;

if($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    $action=(string)($_POST['action']??'save');

    if($action==='toggle') {
        $id=(int)($_POST['id']??0);
        $active=!empty($_POST['is_active'])?1:0;
        $q=$pdo->prepare('UPDATE genieacs_servers SET is_active=? WHERE id=?');
        $q->execute([$active,$id]);
        $message=$active?'Server GenieACS diaktifkan.':'Server GenieACS dinonaktifkan.';
    } elseif($action==='save') {
        $id=(int)($_POST['id']??0);
        $name=trim((string)($_POST['name']??''));
        $baseUrl=rtrim(trim((string)($_POST['base_url']??'')),'/');
        $apiPath=trim((string)($_POST['api_path']??'/devices/'));
        $username=trim((string)($_POST['username']??''));
        $password=(string)($_POST['password']??'');

        if($name===''||$baseUrl==='') {
            $error='Nama server dan Base URL wajib diisi.';
        } elseif(!filter_var($baseUrl,FILTER_VALIDATE_URL)) {
            $error='Base URL harus berupa URL lengkap, misalnya http://10.10.10.5:7557.';
        } else {
            if($apiPath==='') $apiPath='/devices/';
            if($apiPath[0]!=='/') $apiPath='/'.$apiPath;
            if(!str_ends_with($apiPath,'/')) $apiPath.='/';

            if($id>0) {
                if($password!=='') {
                    $q=$pdo->prepare('UPDATE genieacs_servers SET name=?,base_url=?,api_path=?,username=?,password_enc=? WHERE id=?');
                    $q->execute([$name,$baseUrl,$apiPath,$username,encrypt_secret($password),$id]);
                } else {
                    $q=$pdo->prepare('UPDATE genieacs_servers SET name=?,base_url=?,api_path=?,username=? WHERE id=?');
                    $q->execute([$name,$baseUrl,$apiPath,$username,$id]);
                }
                $message='Konfigurasi server GenieACS diperbarui.';
            } else {
                $q=$pdo->prepare('INSERT INTO genieacs_servers(name,base_url,username,password_enc,api_path) VALUES(?,?,?,?,?)');
                $q->execute([$name,$baseUrl,$username,encrypt_secret($password),$apiPath]);
                $message='Server GenieACS berhasil ditambahkan.';
            }
            $editId=0;
        }
    }
}

if($editId>0) {
    $q=$pdo->prepare('SELECT * FROM genieacs_servers WHERE id=? LIMIT 1');
    $q->execute([$editId]);
    $editServer=$q->fetch()?:null;
    if(!$editServer) {$editId=0;$error='Server GenieACS yang akan diedit tidak ditemukan.';}
}
$rows=$pdo->query("
    SELECT g.id,g.name,g.base_url,g.api_path,g.username,g.is_active,
           COUNT(r.id) AS router_count
    FROM genieacs_servers g
    LEFT JOIN routers r ON r.acs_server_id=g.id
    GROUP BY g.id
    ORDER BY g.name
")->fetchAll();
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GenieACS · MikroTik NOC</title>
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
<div><div class="fw-semibold">GenieACS</div><small class="text-secondary">Server NBI & perangkat ONT</small></div>
<div class="ms-auto d-flex align-items-center gap-2">
<button class="btn btn-sm btn-outline-secondary" id="themeBtn" title="Ganti tema"><i class="bi bi-moon-stars"></i></button>
<div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?=e($_SESSION['user_name'])?></button>
<ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings.php">Pengaturan</a></li><li><a class="dropdown-item" href="logout.php">Keluar</a></li></ul></div>
</div>
</header>
<div class="content">
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-3">
<div><h3 class="mb-1">Manajemen GenieACS</h3><p class="text-secondary mb-0">Kelola koneksi NBI, uji server, dan lihat perangkat ONT.</p></div>
<span class="status-pill"><?=count($rows)?> server terdaftar</span>
</div>

<?php if($message):?><div class="alert alert-success"><?=e($message)?></div><?php endif?>
<?php if($error):?><div class="alert alert-danger"><?=e($error)?></div><?php endif?>

<div class="panel p-3 mb-4">
<div class="d-flex align-items-center justify-content-between mb-3">
<h6 class="mb-0"><?= $editServer?'Edit Server: '.e($editServer['name']):'Tambah Server GenieACS' ?></h6>
<?php if($editServer):?><a class="btn btn-sm btn-outline-secondary" href="acs.php">Batal edit</a><?php endif?>
</div>
<form method="post" class="row g-3">
<input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
<input type="hidden" name="action" value="save">
<input type="hidden" name="id" value="<?=$editServer?(int)$editServer['id']:0?>">
<div class="col-md-4"><label class="form-label">Nama Server</label><input class="form-control" name="name" required value="<?=e($editServer['name']??'')?>"></div>
<div class="col-md-5"><label class="form-label">Base URL NBI</label><input class="form-control" name="base_url" type="url" required placeholder="http://IP-GenieACS:7557" value="<?=e($editServer['base_url']??'')?>"><div class="form-text">Gunakan alamat Northbound Interface (NBI), umumnya port 7557.</div></div>
<div class="col-md-3"><label class="form-label">API Path</label><input class="form-control" name="api_path" value="<?=e($editServer['api_path']??'/devices/')?>"></div>
<div class="col-md-4"><label class="form-label">Username NBI (opsional)</label><input class="form-control" name="username" autocomplete="off" value="<?=e($editServer['username']??'')?>"></div>
<div class="col-md-4"><label class="form-label">Password NBI (opsional)</label><input class="form-control" name="password" type="password" autocomplete="new-password" placeholder="<?=$editServer?'Kosongkan jika tidak diubah':'Isi jika NBI memakai Basic Auth'?>"></div>
<div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary w-100"><i class="bi bi-save me-1"></i><?=$editServer?'Simpan Perubahan':'Simpan Server'?></button></div>
</form>
</div>

<div class="panel">
<div class="panel-head"><div><h6 class="mb-1">Daftar Server GenieACS</h6><small class="text-secondary">Pasangkan satu server ACS ke router melalui menu Router MikroTik.</small></div></div>
<div class="table-responsive">
<table class="table align-middle mb-0">
<thead><tr><th>Nama Server</th><th>Endpoint NBI</th><th>Router</th><th>Status</th><th style="min-width:250px">Aksi</th></tr></thead>
<tbody>
<?php if(!$rows):?><tr><td colspan="5" class="text-center text-secondary py-5">Belum ada server GenieACS yang didaftarkan.</td></tr>
<?php else:foreach($rows as $row):?>
<tr>
<td><strong><?=e($row['name'])?></strong><div class="small text-secondary">ID #<?=$row['id']?></div></td>
<td><span class="small font-monospace"><?=e($row['base_url'].$row['api_path'])?></span></td>
<td><?=$row['router_count']?> router</td>
<td><span class="status-pill <?=$row['is_active']?'online':'offline'?>"><?=$row['is_active']?'Aktif':'Nonaktif'?></span><span class="small ms-1 test-status" data-test-status="<?=$row['id']?>"></span></td>
<td class="text-nowrap">
<button type="button" class="btn btn-sm btn-outline-success test-genieacs" data-server-id="<?=$row['id']?>"><i class="bi bi-plug me-1"></i>Uji Koneksi</button>
<a class="btn btn-sm btn-outline-primary" href="genieacs-devices.php?server_id=<?=$row['id']?>"><i class="bi bi-hdd-network me-1"></i>Perangkat</a>
<a class="btn btn-sm btn-outline-secondary" href="acs.php?edit=<?=$row['id']?>" title="Edit server"><i class="bi bi-pencil"></i></a>
<form method="post" class="d-inline">
<input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
<input type="hidden" name="action" value="toggle">
<input type="hidden" name="id" value="<?=$row['id']?>">
<input type="hidden" name="is_active" value="<?=$row['is_active']?0:1?>">
<button class="btn btn-sm btn-outline-<?=$row['is_active']?'danger':'success'?>" onclick="return confirm('<?=$row['is_active']?'Nonaktifkan':'Aktifkan'?> server ini?')"><?=$row['is_active']?'Nonaktifkan':'Aktifkan'?></button>
</form>
</td>
</tr>
<?php endforeach;endif?>
</tbody>
</table>
</div>
<div class="p-3 small text-secondary">Status koneksi aktual diperiksa melalui tombol Uji Koneksi. Status Aktif hanya menunjukkan konfigurasi server diaktifkan, bukan jaminan NBI dapat dijangkau.</div>
</div>

<div class="alert alert-info mt-3 mb-0"><strong>Alur integrasi:</strong> daftarkan endpoint NBI GenieACS, tekan Uji Koneksi, lalu pasangkan server tersebut ke router di menu Router MikroTik. Daftar perangkat, serial number, model, PPP username, RX Power, dan waktu Inform dapat dilihat melalui tombol Perangkat.</div>
</div>
</main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="assets/app.js"></script>
<script src="assets/genieacs.js?v=1.2.0"></script>
</body></html>
