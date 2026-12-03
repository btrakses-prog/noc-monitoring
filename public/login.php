<?php
require dirname(__DIR__) . '/app/bootstrap.php';
if (!is_file(BASE_PATH . '/storage/installed.lock')) { header('Location: ' . url('install/')); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
 verify_csrf();
 $q=$pdo->prepare('SELECT * FROM users WHERE username=? AND is_active=1 LIMIT 1');
 $q->execute([trim($_POST['username'] ?? '')]); $u=$q->fetch();
 if ($u && password_verify($_POST['password'] ?? '', $u['password_hash'])) {
  session_regenerate_id(true); $_SESSION['user_id']=$u['id']; $_SESSION['user_name']=$u['name']; $_SESSION['role']=$u['role'];
  $pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$u['id']]);
  header('Location: '.url('dashboard.php')); exit;
 }
 $error='Username atau password tidak sesuai.';
}
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Login · MikroTik NOC</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="assets/app.css" rel="stylesheet"></head><body class="login-bg"><div class="login-card"><div class="brand-mark">N</div><h3 class="fw-bold mt-3">MikroTik NOC</h3><p class="text-secondary">Network Operations Center</p><?php if($error):?><div class="alert alert-danger"><?=e($error)?></div><?php endif?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><label class="form-label">Username</label><input class="form-control mb-3" name="username" required autofocus><label class="form-label">Password</label><input class="form-control mb-4" type="password" name="password" required><button class="btn btn-primary w-100">Masuk Dashboard</button></form></div></body></html>
