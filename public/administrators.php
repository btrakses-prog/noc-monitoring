<?php
require dirname(__DIR__).'/app/bootstrap.php';
require_login();
if (($_SESSION['role'] ?? '') !== 'superadmin') {
    http_response_code(403);
    exit('Akses ditolak. Hanya Super Admin yang dapat mengelola administrator.');
}
$msg=''; $error='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verify_csrf();
    $action=$_POST['action'] ?? '';
    try {
        if ($action==='create') {
            $name=trim($_POST['name'] ?? '');
            $username=trim($_POST['username'] ?? '');
            $email=trim($_POST['email'] ?? '');
            $password=$_POST['password'] ?? '';
            $role=$_POST['role'] ?? 'admin';
            $passwordLength = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : (preg_match_all('/./us', $password, $passwordChars) ?: strlen($password));
            if ($name==='' || $username==='' || $passwordLength<4) throw new RuntimeException('Nama, username, dan password minimal 4 karakter wajib diisi.');
            if (!in_array($role,['admin','superadmin'],true)) throw new RuntimeException('Role tidak valid.');
            $q=$pdo->prepare('INSERT INTO users(name,username,email,password_hash,role,is_active) VALUES(?,?,?,?,?,1)');
            $q->execute([$name,$username,$email ?: null,password_hash($password,PASSWORD_DEFAULT),$role]);
            $msg='Akun administrator berhasil dibuat.';
        } elseif ($action==='toggle') {
            $id=(int)($_POST['id'] ?? 0);
            if ($id===(int)$_SESSION['user_id']) throw new RuntimeException('Anda tidak dapat menonaktifkan akun sendiri.');
            $q=$pdo->prepare('SELECT role,is_active FROM users WHERE id=? AND role IN ("admin","superadmin")');
            $q->execute([$id]); $target=$q->fetch();
            if (!$target) throw new RuntimeException('Administrator tidak ditemukan.');
            if ($target['role']==='superadmin' && $target['is_active']) {
                $count=(int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='superadmin' AND is_active=1")->fetchColumn();
                if ($count<=1) throw new RuntimeException('Minimal harus ada satu Super Admin aktif.');
            }
            $pdo->prepare('UPDATE users SET is_active=1-is_active WHERE id=?')->execute([$id]);
            $msg='Status akun diperbarui.';
        } elseif ($action==='reset_password') {
            $id=(int)($_POST['id'] ?? 0); $password=$_POST['new_password'] ?? '';
            $passwordLength = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : (preg_match_all('/./us', $password, $passwordChars) ?: strlen($password));
            if ($passwordLength<4) throw new RuntimeException('Password baru minimal 4 karakter.');
            $q=$pdo->prepare('UPDATE users SET password_hash=? WHERE id=? AND role IN ("admin","superadmin")');
            $q->execute([password_hash($password,PASSWORD_DEFAULT),$id]);
            if (!$q->rowCount()) throw new RuntimeException('Administrator tidak ditemukan atau password tidak berubah.');
            $msg='Password administrator berhasil diubah.';
        }
    } catch (PDOException $e) {
        $error = $e->getCode()==='23000' ? 'Username sudah digunakan.' : 'Terjadi kesalahan database.';
    } catch (Throwable $e) { $error=$e->getMessage(); }
}
$rows=$pdo->query("SELECT id,name,username,email,role,is_active,last_login_at,created_at FROM users WHERE role IN ('admin','superadmin') ORDER BY role,id")->fetchAll();
$adminCount=count($rows);
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Administrator · MikroTik NOC</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link href="assets/app.css" rel="stylesheet"></head><body><div class="app-shell"><?php require __DIR__.'/includes/sidebar.php'; ?><main class="main"><header class="topbar"><button class="btn btn-light d-lg-none" id="menuBtn"><i class="bi bi-list"></i></button><div><div class="fw-semibold">Administrator</div><small class="text-secondary">Manajemen akun Admin dan Super Admin</small></div><div class="ms-auto d-flex align-items-center gap-2"><button class="btn btn-sm btn-outline-secondary" id="themeBtn"><i class="bi bi-moon-stars"></i></button><div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?=e($_SESSION['user_name'])?></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings.php">Pengaturan</a></li><li><a class="dropdown-item" href="logout.php">Keluar</a></li></ul></div></div></header><div class="content"><div class="d-flex flex-wrap justify-content-between align-items-center my-3"><div><h3 class="fw-bold mb-1">Manajemen Administrator</h3><p class="text-secondary mb-0">Kelola akun yang memiliki akses ke panel MikroTik NOC.</p></div><span class="badge text-bg-primary"><?=count($rows)?> akun</span></div><?php if($msg):?><div class="alert alert-success"><?=e($msg)?></div><?php endif?><?php if($error):?><div class="alert alert-danger"><?=e($error)?></div><?php endif?><div class="row g-3 mb-4"><div class="col-md-4"><div class="stat-card"><div class="stat-icon blue"><i class="bi bi-shield-lock"></i></div><div class="stat-label">Total Administrator</div><div class="stat-value"><?=count($rows)?></div></div></div><div class="col-md-4"><div class="stat-card"><div class="stat-icon green"><i class="bi bi-person-check"></i></div><div class="stat-label">Akun Aktif</div><div class="stat-value"><?=count(array_filter($rows,fn($r)=>(int)$r['is_active']===1))?></div></div></div><div class="col-md-4"><div class="stat-card"><div class="stat-icon violet"><i class="bi bi-person-gear"></i></div><div class="stat-label">Super Admin</div><div class="stat-value"><?=count(array_filter($rows,fn($r)=>$r['role']==='superadmin'))?></div></div></div></div><div class="panel p-3 mb-4"><h6 class="fw-bold mb-3"><i class="bi bi-person-plus me-2"></i>Tambah Administrator</h6><form method="post" class="row g-3"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="create"><div class="col-md-3"><label class="form-label">Nama lengkap</label><input class="form-control" name="name" required></div><div class="col-md-2"><label class="form-label">Username</label><input class="form-control" name="username" required autocomplete="off"></div><div class="col-md-3"><label class="form-label">Email (opsional)</label><input class="form-control" type="email" name="email"></div><div class="col-md-2"><label class="form-label">Role</label><select class="form-select" name="role"><option value="admin">Admin</option><option value="superadmin">Super Admin</option></select></div><div class="col-md-2"><label class="form-label">Password awal</label><input class="form-control" type="password" name="password" minlength="4" required></div><div class="col-12"><button class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Buat Akun</button><small class="text-secondary ms-2">Password minimal 4 karakter.</small></div></form></div><div class="panel p-3"><div class="d-flex justify-content-between align-items-center mb-3"><h6 class="fw-bold mb-0">Daftar Administrator</h6><span class="small text-secondary">Akses halaman ini khusus Super Admin</span></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Nama / Username</th><th>Role</th><th>Status</th><th>Login terakhir</th><th class="text-end">Tindakan</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><b><?=e($r['name'])?></b><div class="small text-secondary">@<?=e($r['username'])?> · <?=e($r['email']??'—')?></div></td><td><span class="badge <?=$r['role']==='superadmin'?'text-bg-primary':'text-bg-secondary'?>"><?=$r['role']==='superadmin'?'Super Admin':'Admin'?></span></td><td><span class="status-pill <?=$r['is_active']?'online':'offline'?>"><?=$r['is_active']?'Aktif':'Nonaktif'?></span></td><td class="small text-secondary"><?=e($r['last_login_at']?:'Belum pernah')?></td><td class="text-end"><div class="d-inline-flex flex-wrap gap-1"><form method="post" class="d-inline"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="btn btn-sm btn-outline-<?=$r['is_active']?'danger':'success'?>" <?=$r['id']==$_SESSION['user_id']?'disabled':''?>><?=$r['is_active']?'Nonaktifkan':'Aktifkan'?></button></form><button class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#pw<?=$r['id']?>">Reset password</button></div><form method="post" class="collapse mt-2" id="pw<?=$r['id']?>"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="reset_password"><input type="hidden" name="id" value="<?=$r['id']?>"><div class="input-group input-group-sm"><input class="form-control" type="password" name="new_password" minlength="4" placeholder="Password baru (minimal 4 karakter)" required><button class="btn btn-outline-primary">Simpan</button></div></form></td></tr><?php endforeach?><?php if(!$rows):?><tr><td colspan="5" class="text-center text-secondary py-4">Belum ada administrator.</td></tr><?php endif?></tbody></table></div></div></div></main></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/app.js"></script></body></html>
