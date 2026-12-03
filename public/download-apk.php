<?php
require dirname(__DIR__).'/app/bootstrap.php';
require_login();

$apkPath = __DIR__.'/downloads/NOC-Monitor.apk';
$downloadName = 'NOC-Monitor.apk';

if (!is_file($apkPath) || !is_readable($apkPath) || filesize($apkPath) < 1024) {
    http_response_code(404);
    ?><!doctype html>
    <html lang="id">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>APK belum tersedia · NOC Monitor</title>
      <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
      <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
      <link href="assets/app.css" rel="stylesheet">
    </head>
    <body class="login-bg">
      <main class="login-card" style="width:min(560px,calc(100% - 24px))">
        <div class="brand-mark"><i class="bi bi-android2"></i></div>
        <h3 class="fw-bold mt-3">APK NOC Monitor belum tersedia</h3>
        <p class="text-secondary">Tempatkan file APK hasil build Android pada folder berikut di server:</p>
        <div class="alert alert-info text-start">
          <code>public/downloads/NOC-Monitor.apk</code>
        </div>
        <p class="small text-secondary text-start mb-3">
          Dari Android Studio, salin APK hasil build (debug atau release) ke folder tersebut dan ubah namanya menjadi <strong>NOC-Monitor.apk</strong>. Setelah file tersedia, tombol Download APK di Dashboard akan langsung mengunduhnya.
        </p>
        <a class="btn btn-primary w-100" href="dashboard.php"><i class="bi bi-arrow-left me-1"></i>Kembali ke Dashboard</a>
      </main>
    </body>
    </html><?php
    exit;
}

$size = (int)filesize($apkPath);
header('Content-Description: File Transfer');
header('Content-Type: application/vnd.android.package-archive');
header('Content-Disposition: attachment; filename="'.$downloadName.'"');
header('Content-Transfer-Encoding: binary');
header('Content-Length: '.$size);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$handle = fopen($apkPath, 'rb');
if ($handle === false) {
    http_response_code(500);
    exit('File APK tidak dapat dibaca.');
}
fpassthru($handle);
fclose($handle);
exit;
