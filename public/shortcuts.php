<?php
require dirname(__DIR__).'/app/bootstrap.php';
require_login();

$msg=''; $error='';
$uploadDir=BASE_PATH.'/public/uploads/shortcuts';
$uploadUrl='uploads/shortcuts/';
if(!is_dir($uploadDir)) mkdir($uploadDir,0755,true);

function shortcut_logo_upload(string $field, string $uploadDir): ?string {
    if(empty($_FILES[$field]) || ($_FILES[$field]['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) return null;
    $f=$_FILES[$field];
    if($f['error']!==UPLOAD_ERR_OK) throw new RuntimeException('Upload logo gagal. Periksa ukuran file dan izin folder.');
    if($f['size']>2*1024*1024) throw new RuntimeException('Ukuran logo maksimal 2 MB.');
    $info=@getimagesize($f['tmp_name']);
    if(!$info) throw new RuntimeException('File harus berupa gambar PNG, JPG, atau WebP.');
    $mime=$info['mime']??'';
    $ext=match($mime){'image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp',default=>null};
    if(!$ext) throw new RuntimeException('Format logo hanya boleh PNG, JPG, atau WebP.');
    $name=bin2hex(random_bytes(16)).'.'.$ext;
    if(!move_uploaded_file($f['tmp_name'],$uploadDir.'/'.$name)) throw new RuntimeException('Tidak dapat menyimpan file logo.');
    return 'uploads/shortcuts/'.$name;
}
function shortcut_delete_logo(?string $path): void {
    if(!$path || !str_starts_with($path,'uploads/shortcuts/')) return;
    $full=BASE_PATH.'/public/'.$path;
    if(is_file($full)) @unlink($full);
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        verify_csrf();
        $action=$_POST['action']??'save';
        if($action==='delete'){
            $id=(int)($_POST['id']??0);
            $q=$pdo->prepare('SELECT logo_path FROM shortcuts WHERE id=?');$q->execute([$id]);$old=$q->fetch();
            $pdo->prepare('DELETE FROM shortcuts WHERE id=?')->execute([$id]);
            if($old) shortcut_delete_logo($old['logo_path']??null);
            $msg='Shortcut berhasil dihapus.';
        }else{
            $label=trim($_POST['label']??'');$url=trim($_POST['target_url']??'');$icon=trim($_POST['icon']??'link');
            if($label==='' || !filter_var($url,FILTER_VALIDATE_URL) || !in_array(parse_url($url,PHP_URL_SCHEME),['http','https'],true)) throw new RuntimeException('Nama dan URL HTTP/HTTPS yang valid wajib diisi.');
            $logo=shortcut_logo_upload('logo',$uploadDir);
            if(!empty($_POST['id'])){
                $id=(int)$_POST['id'];$q=$pdo->prepare('SELECT logo_path FROM shortcuts WHERE id=?');$q->execute([$id]);$old=$q->fetch();
                if(!$old) throw new RuntimeException('Shortcut tidak ditemukan.');
                if($logo){$pdo->prepare('UPDATE shortcuts SET label=?,target_url=?,icon=?,logo_path=? WHERE id=?')->execute([$label,$url,$icon?:'link',$logo,$id]);shortcut_delete_logo($old['logo_path']??null);}
                else $pdo->prepare('UPDATE shortcuts SET label=?,target_url=?,icon=? WHERE id=?')->execute([$label,$url,$icon?:'link',$id]);
                $msg='Shortcut berhasil diperbarui.';
            }else{
                $pdo->prepare('INSERT INTO shortcuts(label,target_url,icon,logo_path) VALUES(?,?,?,?)')->execute([$label,$url,$icon?:'link',$logo]);
                $msg='Shortcut berhasil ditambahkan.';
            }
        }
    }catch(Throwable $e){$error=$e->getMessage();}
}
$rows=$pdo->query('SELECT * FROM shortcuts ORDER BY sort_order,id')->fetchAll();
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Kelola Shortcut · MikroTik NOC</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link href="assets/app.css" rel="stylesheet"></head><body><div class="app-shell"><?php require __DIR__.'/includes/sidebar.php'; ?><main class="main"><header class="topbar"><button class="btn btn-light d-lg-none" id="menuBtn"><i class="bi bi-list"></i></button><div><div class="fw-semibold">Kelola Shortcut</div><small class="text-secondary">Tautan cepat aplikasi eksternal</small></div><div class="ms-auto d-flex align-items-center gap-2"><button class="btn btn-sm btn-outline-secondary" id="themeBtn" title="Ganti tema"><i class="bi bi-moon-stars"></i></button><div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?=e($_SESSION['user_name'])?></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings.php">Pengaturan</a></li><li><a class="dropdown-item" href="logout.php">Keluar</a></li></ul></div></div></header><div class="content">
<div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-4"><div><h4 class="fw-bold mb-1">Kelola Shortcut</h4><p class="text-secondary mb-0">Tambahkan tautan aplikasi. Setiap shortcut otomatis muncul di sidebar, tepat di bawah menu Kelola Shortcut.</p></div><span class="status-pill"><?=count($rows)?> shortcut</span></div>
<?php if($msg):?><div class="alert alert-success"><i class="bi bi-check-circle me-2"></i><?=e($msg)?></div><?php endif?><?php if($error):?><div class="alert alert-danger"><i class="bi bi-exclamation-triangle me-2"></i><?=e($error)?></div><?php endif?>
<div class="panel mb-4"><div class="panel-head"><div><h6>Tambah Shortcut</h6><small class="text-secondary">Logo opsional, format PNG/JPG/WebP maksimal 2 MB.</small></div></div><form method="post" enctype="multipart/form-data" class="p-3"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><div class="row g-3"><div class="col-md-5"><label class="form-label">Nama Shortcut</label><input class="form-control" name="label" placeholder="Contoh: Portainer" required></div><div class="col-md-7"><label class="form-label">URL / Alamat Website</label><input class="form-control" name="target_url" type="url" placeholder="https://..." required></div><div class="col-md-5"><label class="form-label">Logo</label><input class="form-control" name="logo" type="file" accept="image/png,image/jpeg,image/webp"><div class="form-text">Logo akan menggantikan ikon default di sidebar.</div></div><div class="col-md-3"><label class="form-label">Ikon Bootstrap</label><input class="form-control" name="icon" value="link-45deg" list="shortcutIconList" placeholder="globe"><datalist id="shortcutIconList"><option value="link-45deg"><option value="house"><option value="globe"><option value="server"><option value="github"><option value="whatsapp"><option value="database"><option value="cloud"><option value="box-seam"><option value="diagram-3"><option value="speedometer2"><option value="gear"></datalist><div class="form-text">Contoh: globe, server, github, whatsapp, database.</div></div><div class="col-md-4 d-flex align-items-end"><button class="btn btn-primary w-100"><i class="bi bi-plus-lg me-1"></i> Tambah Shortcut</button></div></div></form></div>
<div class="panel"><div class="panel-head"><div><h6>Daftar Shortcut</h6><small class="text-secondary">Kelola tautan dan logo yang sudah terdaftar.</small></div></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Logo</th><th>Nama</th><th>URL</th><th>Aksi</th></tr></thead><tbody><?php if(!$rows):?><tr><td colspan="4" class="text-center text-secondary py-4">Belum ada shortcut.</td></tr><?php endif?><?php foreach($rows as $r):?><tr><td><?php if(!empty($r['logo_path'])):?><img class="shortcut-logo-preview" src="<?=e($r['logo_path'])?>" alt="Logo <?=e($r['label'])?>"><?php else:?><span class="shortcut-logo-fallback"><i class="bi bi-link-45deg"></i></span><?php endif?></td><td class="fw-semibold"><?=e($r['label'])?></td><td><a href="<?=e($r['target_url'])?>" target="_blank" rel="noopener"><?=e($r['target_url'])?></a></td><td><div class="d-flex gap-2 flex-wrap"><button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#edit<?=$r['id']?>"><i class="bi bi-pencil"></i> Edit</button><form method="post" onsubmit="return confirm('Hapus shortcut ini?')"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form></div>
<div class="modal fade" id="edit<?=$r['id']?>" tabindex="-1"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" enctype="multipart/form-data"><div class="modal-header"><h5 class="modal-title">Edit Shortcut</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="id" value="<?=$r['id']?>"><div class="mb-3"><label class="form-label">Nama</label><input class="form-control" name="label" value="<?=e($r['label'])?>" required></div><div class="mb-3"><label class="form-label">URL</label><input class="form-control" type="url" name="target_url" value="<?=e($r['target_url'])?>" required></div><div class="mb-3"><label class="form-label">Ganti Logo (opsional)</label><input class="form-control" type="file" name="logo" accept="image/png,image/jpeg,image/webp"></div><?php if(!empty($r['logo_path'])):?><img class="shortcut-logo-preview mb-3" src="<?=e($r['logo_path'])?>" alt="Logo saat ini"><?php endif?><div><label class="form-label">Ikon Bootstrap</label><input class="form-control" name="icon" list="shortcutIconList" value="<?=e($r['icon'])?>" placeholder="globe"><div class="form-text">Contoh: globe, server, github, whatsapp.</div></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button><button class="btn btn-primary">Simpan Perubahan</button></div></form></div></div></div></td></tr><?php endforeach?></tbody></table></div></div>
</div></main></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/app.js"></script></body></html>