<?php
require dirname(__DIR__).'/app/bootstrap.php'; require_login();
require BASE_PATH.'/app/TicketService.php';
$notice=''; $error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    verify_csrf();
    $action=$_POST['action']??'save';
    try{
        if($action==='save'){
            ticket_set_setting($pdo,'wa_server_url',rtrim(trim($_POST['wa_server_url']??''),'/'));
            ticket_set_setting($pdo,'wa_sender',trim($_POST['wa_sender']??''));
            if(trim($_POST['wa_auth_basic_password']??'')!=='') ticket_set_setting($pdo,'wa_auth_basic_password','enc:v1:'.encrypt_secret(trim($_POST['wa_auth_basic_password'])));
            ticket_set_setting($pdo,'wa_country_code',preg_replace('/[^0-9]/','',$_POST['wa_country_code']??'62'));
            ticket_set_setting($pdo,'telegram_bot_token',trim($_POST['telegram_bot_token']??''));
            ticket_set_setting($pdo,'telegram_chat_id',trim($_POST['telegram_chat_id']??''));
            ticket_set_setting($pdo,'notify_telegram',isset($_POST['notify_telegram'])?'1':'0');
            ticket_set_setting($pdo,'notify_whatsapp',isset($_POST['notify_whatsapp'])?'1':'0');
            ticket_set_setting($pdo,'alarm_router_down',isset($_POST['alarm_router_down'])?'1':'0');
            ticket_set_setting($pdo,'alarm_router_up',isset($_POST['alarm_router_up'])?'1':'0');
            ticket_set_setting($pdo,'alarm_cooldown_minutes',(string)max(1,min(1440,(int)($_POST['alarm_cooldown_minutes']??10))));
            ticket_set_setting($pdo,'poll_seconds',(string)max(5,min(300,(int)($_POST['poll_seconds']??5))));
            ticket_set_setting($pdo,'alarm_enabled',isset($_POST['alarm_enabled'])?'1':'0');
            $notice='Seluruh konfigurasi integrasi berhasil disimpan.';
        }elseif($action==='test_telegram'){
            $token=ticket_setting($pdo,'telegram_bot_token');$chat=ticket_setting($pdo,'telegram_chat_id');
            if(!$token||!$chat) throw new RuntimeException('Isi Bot Token dan Chat ID lalu simpan konfigurasi terlebih dahulu.');
            $res=noc_telegram_send($token,$chat,'✅ Tes koneksi MikroTik NOC berhasil. Telegram Bot siap digunakan.');
            if(!$res['ok']) throw new RuntimeException('Tes Telegram gagal: '.$res['message']);
            $notice='Pesan tes Telegram berhasil dikirim.';
        }elseif($action==='test_whatsapp'){
            $phone=preg_replace('/[^0-9]/','',trim($_POST['test_phone']??''));
            if($phone==='') throw new RuntimeException('Masukkan nomor WhatsApp tujuan untuk tes.');
            $res=ticket_send_whatsapp($pdo,$phone,'Tes koneksi WhatsApp Gateway dari MikroTik NOC.',$eventKey='settings-test-'.date('YmdHis'));
            if(!$res['ok']) throw new RuntimeException($res['message']);
            $notice=$res['message'];
        }
    }catch(Throwable $e){$error=$e->getMessage();}
}
function noc_telegram_send(string $token,string $chat,string $message):array{
    if(!function_exists('curl_init')) return ['ok'=>false,'message'=>'PHP cURL belum tersedia.'];
    $ch=curl_init('https://api.telegram.org/bot'.rawurlencode($token).'/sendMessage');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(['chat_id'=>$chat,'text'=>$message],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    $body=curl_exec($ch);$err=curl_error($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $j=is_string($body)?json_decode($body,true):null;
    return ['ok'=>$status>=200&&$status<300&&($j['ok']??false)===true,'message'=>$err?:($j['description']??'HTTP '.$status)];
}
$settings=[];
foreach(['wa_server_url','wa_sender','wa_auth_basic_password','wa_country_code','telegram_bot_token','telegram_chat_id','notify_telegram','notify_whatsapp','alarm_router_down','alarm_router_up','alarm_cooldown_minutes','poll_seconds','alarm_enabled'] as $k) $settings[$k]=ticket_setting($pdo,$k,match($k){'wa_country_code'=>'62','poll_seconds'=>'5','alarm_cooldown_minutes'=>'10',default=>''});
?><!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Integrasi & Pengaturan</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link href="assets/app.css" rel="stylesheet"></head><body><div class="app-shell"><?php require __DIR__.'/includes/sidebar.php';?><main class="main"><header class="topbar"><button class="btn btn-light d-lg-none" id="menuBtn"><i class="bi bi-list"></i></button><div><div class="fw-semibold">Integrasi & Pengaturan</div><small class="text-secondary">Konfigurasi notifikasi dan monitoring jaringan</small></div><div class="ms-auto d-flex align-items-center gap-2"><button class="btn btn-sm btn-outline-secondary" id="themeBtn"><i class="bi bi-moon-stars"></i></button><div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?=e($_SESSION['user_name'])?></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="logout.php">Keluar</a></li></ul></div></div></header><div class="content"><div class="my-3"><h3 class="fw-bold mb-1">Integrasi & Pengaturan</h3><p class="text-secondary mb-0">Atur gateway pesan, alarm router, dan interval pemantauan.</p></div><?php if($notice):?><div class="alert alert-success"><?=e($notice)?></div><?php endif?><?php if($error):?><div class="alert alert-danger"><?=e($error)?></div><?php endif?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="save"><div class="row g-3"><div class="col-12"><section class="panel p-4"><div class="d-flex gap-3 align-items-center mb-3"><span class="stat-icon green"><i class="bi bi-whatsapp"></i></span><div><h5 class="mb-0">WhatsApp Gateway</h5><small class="text-secondary">Kompatibel dengan pola gateway PHPNuxBill</small></div></div><div class="row g-3"><div class="col-md-6"><label class="form-label">Server URL</label><input class="form-control" type="url" name="wa_server_url" value="<?=e($settings['wa_server_url'])?>" placeholder="https://domain/api/v1/whatsapp"></div><div class="col-md-6"><label class="form-label">Sender</label><input class="form-control" name="wa_sender" value="<?=e($settings['wa_sender'])?>" placeholder="Nomor / sender gateway"></div><div class="col-md-6"><label class="form-label">Auth Basic Password</label><input class="form-control" type="password" name="wa_auth_basic_password" placeholder="<?= $settings['wa_auth_basic_password']?'Tersimpan (kosongkan jika tidak diubah)':'Masukkan auth password'?>" autocomplete="new-password"><div class="form-text">Password tersimpan secara terenkripsi dan tidak ditampilkan kembali.</div></div><div class="col-md-6"><label class="form-label">Kode Negara</label><input class="form-control" name="wa_country_code" value="<?=e($settings['wa_country_code'])?>" placeholder="62"></div><div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="notify_whatsapp" id="notify_whatsapp" <?=$settings['notify_whatsapp']==='1'?'checked':''?>><label class="form-check-label" for="notify_whatsapp">Aktifkan notifikasi WhatsApp</label></div><div class="form-text">Autentikasi Basic ke <code>/auth</code>. Simpan konfigurasi, lalu sambungkan nomor WhatsApp melalui QR Code atau Pair Code pada bagian Sambungkan Perangkat di bawah ini.</div></div></div><div class="mt-4 pt-3 border-top" id="waDeviceConnect">
  <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <div class="d-flex gap-3 align-items-center">
      <span class="stat-icon green"><i class="bi bi-phone"></i></span>
      <div><h5 class="mb-0">Sambungkan Perangkat WhatsApp</h5><small class="text-secondary">Pairing perangkat aktif melalui gateway, tanpa membuka panel gateway terpisah.</small></div>
    </div>
    <span class="status-pill" id="waDeviceStatus">Belum diperiksa</span>
  </div>
  <p class="small text-secondary mb-3">Simpan konfigurasi dasar di atas terlebih dahulu. Gunakan QR Code untuk memindai dari WhatsApp, atau Pair Code untuk menghubungkan dengan nomor telepon.</p>
  <div class="d-flex flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-outline-success" id="waShowQr"><i class="bi bi-qr-code me-1"></i> Tampilkan QR Code</button>
    <button type="button" class="btn btn-outline-primary" id="waShowPair"><i class="bi bi-key me-1"></i> Minta Pair Code</button>
    <button type="button" class="btn btn-outline-secondary" id="waCheckStatus"><i class="bi bi-arrow-repeat me-1"></i> Periksa Status</button>
  </div>
  <div id="waPairingMessage" class="alert alert-info py-2 small mb-3" role="status">Belum ada proses pairing. Simpan pengaturan lalu pilih QR Code atau Pair Code.</div>
  <div id="waQrPanel" class="d-none border rounded-3 p-3 mb-3">
    <div class="row align-items-center g-3">
      <div class="col-12 col-md-auto"><div id="waQrCanvas" class="d-flex align-items-center justify-content-center bg-white rounded-3 p-2" style="min-width:220px;min-height:220px"></div></div>
      <div class="col"><h6 class="fw-bold">Pindai QR Code</h6><ol class="small text-secondary mb-0 ps-3"><li>Buka WhatsApp pada HP yang akan dijadikan pengirim.</li><li>Pilih <strong>Perangkat tertaut</strong>.</li><li>Tekan <strong>Tautkan perangkat</strong>, lalu pindai QR Code ini.</li></ol><div class="small text-secondary mt-2" id="waQrTimeout"></div></div>
    </div>
  </div>
  <div id="waPairPanel" class="d-none border rounded-3 p-3 mb-3">
    <h6 class="fw-bold mb-2">Pair Code WhatsApp</h6>
    <div class="d-flex flex-wrap align-items-center gap-3"><div class="display-6 fw-bold font-monospace" style="letter-spacing:.22em" id="waPairCode">--------</div><button type="button" class="btn btn-sm btn-outline-primary" id="waCopyPair"><i class="bi bi-copy me-1"></i>Salin Kode</button></div>
    <p class="small text-secondary mt-2 mb-1">Pada HP buka WhatsApp → Perangkat tertaut → Tautkan perangkat → <strong>Tautkan dengan nomor telepon</strong>, kemudian masukkan kode di atas.</p>
    <div class="small text-secondary" id="waPairTimeout"></div>
  </div>
</div>
</section></div><div class="col-12"><section class="panel p-4"><div class="d-flex gap-3 align-items-center mb-3"><span class="stat-icon blue"><i class="bi bi-telegram"></i></span><div><h5 class="mb-0">Telegram Bot & Alarm</h5><small class="text-secondary">Pemberitahuan ketika router terputus atau kembali online</small></div></div><div class="row g-3"><div class="col-md-6"><label class="form-label">Telegram Bot Token</label><input class="form-control" type="password" name="telegram_bot_token" value="<?=e($settings['telegram_bot_token'])?>" autocomplete="new-password" placeholder="123456:ABC..."></div><div class="col-md-6"><label class="form-label">Chat ID tujuan</label><input class="form-control" name="telegram_chat_id" value="<?=e($settings['telegram_chat_id'])?>" placeholder="Contoh: -1001234567890"></div><div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="notify_telegram" id="notify_telegram" <?=$settings['notify_telegram']==='1'?'checked':''?>><label class="form-check-label" for="notify_telegram">Aktifkan notifikasi Telegram</label></div></div><div class="col-md-4"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="alarm_enabled" id="alarm_enabled" <?=$settings['alarm_enabled']==='1'?'checked':''?>><label class="form-check-label" for="alarm_enabled">Aktifkan alarm perubahan status</label></div></div><div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" name="alarm_router_down" id="alarm_router_down" <?=$settings['alarm_router_down']==='1'?'checked':''?>><label class="form-check-label" for="alarm_router_down">Alarm router offline</label></div></div><div class="col-md-4"><div class="form-check"><input class="form-check-input" type="checkbox" name="alarm_router_up" id="alarm_router_up" <?=$settings['alarm_router_up']==='1'?'checked':''?>><label class="form-check-label" for="alarm_router_up">Notifikasi router online kembali</label></div></div><div class="col-md-6"><label class="form-label">Cooldown alarm (menit)</label><input class="form-control" type="number" min="1" max="1440" name="alarm_cooldown_minutes" value="<?=e($settings['alarm_cooldown_minutes'])?>"><div class="form-text">Mencegah notifikasi berulang saat koneksi naik-turun.</div></div></div></section></div><div class="col-12"><section class="panel p-4"><div class="d-flex gap-3 align-items-center mb-3"><span class="stat-icon violet"><i class="bi bi-speedometer2"></i></span><div><h5 class="mb-0">Monitoring</h5><small class="text-secondary">Pengaturan interval pembaruan data</small></div></div><div class="row g-3"><div class="col-md-5"><label class="form-label">Interval refresh dashboard (detik)</label><input class="form-control" type="number" min="5" max="300" name="poll_seconds" value="<?=e($settings['poll_seconds'])?>"><div class="form-text">Minimum 5 detik untuk menjaga beban API router.</div></div><div class="col-md-7"><label class="form-label">Koneksi MikroTik</label><input class="form-control" value="RouterOS API TCP · Port 8728 · IP Public / VPN" readonly><div class="form-text">Port dan jalur koneksi setiap router diatur pada menu Router.</div></div></div></section></div><div class="col-12 d-flex justify-content-end"><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Simpan Semua Pengaturan</button></div></div></form>
<div class="row g-3 mt-1"><div class="col-md-6"><section class="panel p-4"><h6 class="fw-bold">Tes WhatsApp Gateway</h6><form method="post" class="d-flex flex-wrap gap-2"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="test_whatsapp"><input class="form-control flex-grow-1" style="min-width:180px" name="test_phone" placeholder="Nomor tujuan, contoh 08..." required><button class="btn btn-outline-success">Kirim Tes</button></form></section></div><div class="col-md-6"><section class="panel p-4"><h6 class="fw-bold">Tes Telegram Bot</h6><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="test_telegram"><button class="btn btn-outline-primary"><i class="bi bi-send me-1"></i> Kirim Pesan Tes</button><div class="form-text mt-2">Simpan token dan Chat ID terlebih dahulu.</div></form></section></div></div></div></main></div><script>window.NOC_WA_CSRF=<?=json_encode(csrf_token())?>;</script><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script><script src="assets/app.js"></script><script src="assets/whatsapp-gateway.js?v=1.2.4"></script></body></html>
