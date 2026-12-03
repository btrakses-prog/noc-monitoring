<?php
require dirname(__DIR__).'/app/bootstrap.php';
require_login();

// Area kerja teknisi selalu diambil dari kolom lokasi router MikroTik.
$pdo->exec("CREATE TABLE IF NOT EXISTS technician_work_areas (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 technician_id BIGINT UNSIGNED NOT NULL,
 area_name VARCHAR(190) NOT NULL,
 created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_technician_area (technician_id, area_name),
 CONSTRAINT fk_technician_work_area FOREIGN KEY (technician_id) REFERENCES technicians(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$msg=''; $err='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  verify_csrf();
  $action=$_POST['action']??'save';
  if($action==='delete'){
   $id=(int)($_POST['id']??0);
   $pdo->prepare('DELETE FROM technicians WHERE id=?')->execute([$id]);
   $msg='Data teknisi dihapus.';
  } else {
   $id=(int)($_POST['id']??0);
   $name=trim($_POST['full_name']??'');
   $phone=trim($_POST['phone']??'');
   $selected=array_values(array_unique(array_filter(array_map('strval',$_POST['areas']??[]))));
   if($name===''||$phone==='') throw new RuntimeException('Nama lengkap dan nomor WhatsApp wajib diisi.');
   if(!$selected) throw new RuntimeException('Pilih minimal satu area kerja dari lokasi router MikroTik.');
   $in=implode(',',array_fill(0,count($selected),'?'));
   $q=$pdo->prepare("SELECT DISTINCT TRIM(location) FROM routers WHERE TRIM(COALESCE(location,''))<>'' AND TRIM(location) IN ($in)");
   $q->execute($selected);$valid=$q->fetchAll(PDO::FETCH_COLUMN);
   if(count($valid)!==count($selected)) throw new RuntimeException('Ada area yang tidak lagi sesuai dengan lokasi router. Muat ulang halaman dan pilih kembali.');
   $pdo->beginTransaction();
   if($id){
    $q=$pdo->prepare('UPDATE technicians SET full_name=?,phone=? WHERE id=?');$q->execute([$name,$phone,$id]);
    if(!$q->rowCount() && !$pdo->query('SELECT 1 FROM technicians WHERE id='.(int)$id)->fetchColumn()) throw new RuntimeException('Teknisi tidak ditemukan.');
   } else {
    $q=$pdo->prepare('INSERT INTO technicians(full_name,phone,area) VALUES(?,?,?)');$q->execute([$name,$phone,implode(', ',$valid)]);$id=(int)$pdo->lastInsertId();
   }
   $pdo->prepare('DELETE FROM technician_work_areas WHERE technician_id=?')->execute([$id]);
   $ins=$pdo->prepare('INSERT INTO technician_work_areas(technician_id,area_name) VALUES(?,?)');
   foreach($valid as $area)$ins->execute([$id,$area]);
   $pdo->prepare('UPDATE technicians SET area=? WHERE id=?')->execute([implode(', ',$valid),$id]);
   $pdo->commit();$msg='Data teknisi dan area kerjanya berhasil disimpan.';
  }
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$err=$e instanceof PDOException?'Gagal menyimpan data teknisi. Periksa kembali data dan relasi tiket.':$e->getMessage();}
}
$editId=(int)($_GET['edit']??0);$editing=null;$selectedAreas=[];
if($editId){$q=$pdo->prepare('SELECT * FROM technicians WHERE id=?');$q->execute([$editId]);$editing=$q->fetch();if($editing){$q=$pdo->prepare('SELECT area_name FROM technician_work_areas WHERE technician_id=?');$q->execute([$editId]);$selectedAreas=$q->fetchAll(PDO::FETCH_COLUMN);}else{$err='Teknisi tidak ditemukan.';$editId=0;}}
$areas=$pdo->query("SELECT DISTINCT TRIM(location) AS area_name FROM routers WHERE TRIM(COALESCE(location,''))<>'' ORDER BY area_name")->fetchAll(PDO::FETCH_COLUMN);
$rows=$pdo->query('SELECT * FROM technicians ORDER BY full_name')->fetchAll();
$areaQ=$pdo->prepare('SELECT area_name FROM technician_work_areas WHERE technician_id=? ORDER BY area_name');
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Teknisi</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link href="assets/app.css" rel="stylesheet"></head><body><div class="app-shell"><?php require __DIR__.'/includes/sidebar.php'; ?><main class="main"><header class="topbar"><button class="btn btn-light d-lg-none" id="menuBtn"><i class="bi bi-list"></i></button><div><div class="fw-semibold">Data Teknisi</div><small class="text-secondary">MikroTik NOC · Network operations</small></div><div class="ms-auto d-flex align-items-center gap-2"><button class="btn btn-sm btn-outline-secondary" id="themeBtn" title="Ganti tema"><i class="bi bi-moon-stars"></i></button><div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?=e($_SESSION['user_name'])?></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings.php">Pengaturan</a></li><li><a class="dropdown-item" href="logout.php">Keluar</a></li></ul></div></div></header><div class="content"><h3 class="my-3">Data Teknisi</h3><?php if($msg):?><div class="alert alert-success"><?=e($msg)?></div><?php endif?><?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif?>
<div class="panel p-3 mb-4"><h6><?=$editing?'Edit Teknisi':'Tambah Teknisi'?></h6><form method="post" class="row g-3"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?=$editing?(int)$editing['id']:0?>"><div class="col-md-6"><label class="form-label">Nama lengkap</label><input class="form-control" name="full_name" value="<?=e($editing['full_name']??'')?>" required></div><div class="col-md-6"><label class="form-label">Nomor WhatsApp</label><input class="form-control" name="phone" value="<?=e($editing['phone']??'')?>" required></div><div class="col-12"><label class="form-label">Area kerja (berdasarkan lokasi MikroTik)</label><?php if($areas):?><div class="row g-2"><?php foreach($areas as $area):?><div class="col-sm-6 col-lg-4"><label class="border rounded p-2 d-flex align-items-center gap-2 h-100"><input class="form-check-input mt-0" type="checkbox" name="areas[]" value="<?=e($area)?>" <?=in_array($area,$selectedAreas,true)?'checked':''?>><span><?=e($area)?></span></label></div><?php endforeach?></div><div class="form-text">Pilih satu atau beberapa lokasi. Daftar ini otomatis mengikuti nilai Lokasi pada menu Router MikroTik.</div><?php else:?><div class="alert alert-warning mb-0">Belum ada lokasi router. Isi kolom <strong>Lokasi</strong> pada menu Router MikroTik terlebih dahulu.</div><?php endif?></div><div class="col-12"><button class="btn btn-primary" <?=$areas?'':'disabled'?>><?=$editing?'Simpan Perubahan':'Tambah Teknisi'?></button><?php if($editing):?> <a class="btn btn-outline-secondary" href="technicians.php">Batal Edit</a><?php endif?></div></form></div>
<div class="panel p-3"><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Nama</th><th>WhatsApp</th><th>Area Kerja</th><th>Status</th><th>Aksi</th></tr></thead><tbody><?php foreach($rows as $r):$areaQ->execute([$r['id']]);$workAreas=$areaQ->fetchAll(PDO::FETCH_COLUMN);?><tr><td><?=e($r['full_name'])?></td><td><?=e($r['phone'])?></td><td><?php if($workAreas):?><?php foreach($workAreas as $wa):?><span class="badge rounded-pill text-bg-light border me-1 mb-1"><?=e($wa)?></span><?php endforeach?><?php else:?><span class="text-secondary">Belum diatur</span><?php endif?></td><td><?=$r['is_active']?'Aktif':'Nonaktif'?></td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="technicians.php?edit=<?=$r['id']?>"><i class="bi bi-pencil-square"></i> Edit</a> <form method="post" class="d-inline" onsubmit="return confirm('Hapus teknisi ini?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></td></tr><?php endforeach?><?php if(!$rows):?><tr><td colspan="5" class="text-center text-secondary py-4">Belum ada teknisi.</td></tr><?php endif?></tbody></table></div></div></div></main></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/app.js"></script></body></html>
