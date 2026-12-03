<?php
declare(strict_types=1);
$base=dirname(__DIR__,2);$errors=[];$done=false;
$checks=['PHP 8.1+' => version_compare(PHP_VERSION,'8.1.0','>='),'PDO MySQL'=>extension_loaded('pdo_mysql'),'OpenSSL'=>extension_loaded('openssl'),'cURL'=>extension_loaded('curl'),'JSON'=>extension_loaded('json'),'storage writable'=>is_writable($base.'/storage')];
if($_SERVER['REQUEST_METHOD']==='POST'){
 foreach($checks as $n=>$ok)if(!$ok)$errors[]="$n belum tersedia.";
 $host=trim($_POST['host']??'127.0.0.1');$port=(int)($_POST['port']??3306);$db=trim($_POST['database']??'');$user=trim($_POST['db_user']??'');$pass=$_POST['db_pass']??'';
 $admin=trim($_POST['admin_name']??'');$username=trim($_POST['admin_user']??'');$pw=$_POST['admin_pass']??'';
 $pwLength = function_exists('mb_strlen') ? mb_strlen($pw, 'UTF-8') : (preg_match_all('/./us', $pw, $pwChars) ?: strlen($pw));
 if(!$db||!$user||!$admin||!$username||$pwLength<4)$errors[]='Lengkapi database dan admin. Password admin minimal 4 karakter.';
 if(!$errors){try{
  $pdo=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  $pdo->exec("CREATE DATABASE IF NOT EXISTS `".str_replace('`','',$db)."` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
  $pdo->exec("USE `".str_replace('`','',$db)."`");
  $schema=file_get_contents($base.'/database/schema.sql');
  foreach(array_filter(array_map('trim',explode(';',$schema))) as $sql)$pdo->exec($sql);
  $q=$pdo->prepare('INSERT INTO users(name,username,password_hash,role) VALUES(?,?,?,?)');
  $q->execute([$admin,$username,password_hash($pw,PASSWORD_DEFAULT),'superadmin']);
  if(!is_dir($base.'/storage'))mkdir($base.'/storage',0750,true);
  file_put_contents($base.'/storage/database.php',"<?php\nreturn ".var_export(['host'=>$host,'port'=>$port,'database'=>$db,'username'=>$user,'password'=>$pass,'charset'=>'utf8mb4'],true).";\n",LOCK_EX);
  file_put_contents($base.'/storage/app.key',bin2hex(random_bytes(32)),LOCK_EX);
  file_put_contents($base.'/storage/installed.lock',date(DATE_ATOM),LOCK_EX);
  $done=true;
 }catch(Throwable $e){$errors[]='Instalasi gagal: '.$e->getMessage();}}
}
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Installer · MikroTik NOC</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="../assets/app.css" rel="stylesheet"></head><body class="login-bg"><div class="login-card" style="width:min(680px,calc(100% - 24px))"><div class="brand-mark">N</div><h3 class="fw-bold mt-3">MikroTik NOC Installer</h3><p class="text-secondary">Wizard instalasi aplikasi monitoring jaringan.</p><?php if($done):?><div class="alert alert-success">Instalasi berhasil. Installer sudah dikunci. Silakan masuk ke halaman login.</div><a class="btn btn-primary w-100" href="../login.php">Buka Login</a><?php else:?><?php if($errors):?><div class="alert alert-danger"><ul class="mb-0"><?php foreach($errors as $e):?><li><?=htmlspecialchars($e)?></li><?php endforeach?></ul></div><?php endif?><h6>1. Pemeriksaan Server</h6><ul class="list-group mb-4"><?php foreach($checks as $n=>$ok):?><li class="list-group-item d-flex justify-content-between"><?=htmlspecialchars($n)?><b class="<?=$ok?'text-success':'text-danger'?>"><?=$ok?'OK':'Gagal'?></b></li><?php endforeach?></ul><form method="post"><h6>2. Database</h6><div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" name="host" placeholder="DB Host" value="<?=htmlspecialchars($_POST['host']??'127.0.0.1')?>"></div><div class="col-md-6"><input class="form-control" name="port" type="number" value="<?=htmlspecialchars($_POST['port']??'3306')?>"></div><div class="col-md-6"><input class="form-control" name="database" placeholder="Nama database" required></div><div class="col-md-6"><input class="form-control" name="db_user" placeholder="Database username" required></div><div class="col-12"><input class="form-control" name="db_pass" type="password" placeholder="Database password"></div></div><h6>3. Super Administrator</h6><div class="row g-2 mb-4"><div class="col-md-6"><input class="form-control" name="admin_name" placeholder="Nama administrator" required></div><div class="col-md-6"><input class="form-control" name="admin_user" placeholder="Username" required></div><div class="col-12"><input class="form-control" name="admin_pass" type="password" placeholder="Password minimal 4 karakter" minlength="4" required></div></div><button class="btn btn-primary w-100">Install MikroTik NOC</button></form><?php endif?></div></body></html>
