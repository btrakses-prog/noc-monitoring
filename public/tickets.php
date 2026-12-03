<?php
require dirname(__DIR__).'/app/bootstrap.php';
require_login();
require BASE_PATH.'/app/TicketService.php';

ticket_schema($pdo);
ticket_sync_areas_from_routers($pdo);

$msg='';
$err='';
$msgClass='success';

// Show one-time messages after POST/Redirect/GET.
if(isset($_SESSION['ticket_flash']) && is_array($_SESSION['ticket_flash'])){
    $flash=$_SESSION['ticket_flash'];
    unset($_SESSION['ticket_flash']);
    if(($flash['type']??'')==='error') $err=(string)($flash['message']??'');
    else {
        $msg=(string)($flash['message']??'');
        $msgClass=($flash['type']??'')==='info'?'info':'success';
    }
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    try {
        verify_csrf();

        // A one-time submission key prevents double-clicks and browser resubmits.
        $submissionKey=trim((string)($_POST['submission_key']??''));
        $validKeys=$_SESSION['ticket_submission_tokens']??[];
        if($submissionKey==='' || !is_array($validKeys) || !isset($validKeys[$submissionKey])){
            $_SESSION['ticket_flash']=[
                'type'=>'info',
                'message'=>'Permintaan tiket ini sudah diproses atau kedaluwarsa. Tidak ada tiket baru yang dibuat.'
            ];
            header('Location: tickets.php',true,303);
            exit;
        }
        unset($validKeys[$submissionKey]);
        $_SESSION['ticket_submission_tokens']=$validKeys;

        $action=(string)($_POST['action']??'');
        if($action!=='create_ticket'){
            throw new RuntimeException('Aksi tiket tidak dikenal. Area operasional dikelola melalui lokasi router MikroTik.');
        }

        $type=(string)($_POST['ticket_type']??'personal');
        $allowed=['personal','massal','infrastruktur','instalasi'];
        if(!in_array($type,$allowed,true)) throw new RuntimeException('Jenis tiket tidak valid.');

        $areaId=(int)($_POST['area_id']??0);
        $techId=(int)($_POST['technician_id']??0);

        $techQ=$pdo->prepare('SELECT * FROM technicians WHERE id=? AND is_active=1');
        $techQ->execute([$techId]);
        $tech=$techQ->fetch();
        if(!$tech) throw new RuntimeException('Pilih teknisi yang aktif.');

        // Ticket locations are synchronized from routers.location.
        $areaQ=$pdo->prepare('SELECT * FROM service_areas WHERE id=? AND is_active=1');
        $areaQ->execute([$areaId]);
        $area=$areaQ->fetch();
        if(!$area) throw new RuntimeException('Pilih lokasi MikroTik yang tersedia. Isi kolom Lokasi pada menu Router jika belum ada.');

        $issue=trim((string)($_POST['issue']??''));
        if($issue==='') throw new RuntimeException('Deskripsi gangguan wajib diisi.');

        $customer=trim((string)($_POST['customer_name']??''));
        if($customer===''){
            $customer=match($type){
                'massal'=>'Gangguan Massal - '.$area['area_name'],
                'infrastruktur'=>'Gangguan Infrastruktur - '.$area['area_name'],
                'instalasi'=>'Instalasi Baru - '.$area['area_name'],
                default=>'Pelanggan belum diisi'
            };
        }

        $phone=trim((string)($_POST['phone']??''));
        $address=trim((string)($_POST['address']??''));
        $token=bin2hex(random_bytes(32));
        $ticketNo='NOC-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(3)));

        $ins=$pdo->prepare("INSERT INTO tickets(ticket_no,customer_name,phone,address,issue,technician_id,status,ticket_type,area_id,assigned_by,token_hash,token_expires_at,updated_at)
            VALUES(?,?,?,?,?,?, 'assigned',?,?,?,?,DATE_ADD(NOW(),INTERVAL 14 DAY),NOW())");
        $ins->execute([
            $ticketNo,$customer,$phone,$address,$issue,$techId,$type,$areaId,
            (int)$_SESSION['user_id'],hash('sha256',$token)
        ]);

        $ticketId=(int)$pdo->lastInsertId();
        $link=ticket_base_url().'/technician-report.php?token='.$token;
        $message=ticket_render_whatsapp_template($pdo,'technician_assignment',[
            'teknisi'=>$tech['full_name'],
            'nomor_tiket'=>$ticketNo,
            'jenis_tiket'=>strtoupper($type),
            'area'=>$area['area_name'],
            'pelanggan'=>$customer,
            'telepon_pelanggan'=>$phone,
            'alamat'=>$address,
            'deskripsi'=>$issue,
            'link_laporan'=>$link
        ]);
        $wa=ticket_send_whatsapp($pdo,$tech['phone'],$message,'ticket-assigned-'.$ticketId);
        $_SESSION['ticket_flash']=[
            'type'=>'success',
            'message'=>'Tiket '.$ticketNo.' berhasil dibuat dan diberikan kepada '.$tech['full_name'].'. '.($wa['message']??'')
        ];
    } catch(Throwable $e) {
        $_SESSION['ticket_flash']=[
            'type'=>'error',
            'message'=>$e instanceof PDOException
                ? 'Gagal menyimpan tiket. Periksa data teknisi dan lokasi MikroTik.'
                : $e->getMessage()
        ];
    }

    // POST/Redirect/GET: refreshing the page now reloads the ticket list,
    // never repeats the ticket INSERT request.
    header('Location: tickets.php',true,303);
    exit;
}

// Keep a small pool so multiple browser tabs can each submit one ticket.
$submissionTokens=$_SESSION['ticket_submission_tokens']??[];
if(!is_array($submissionTokens)) $submissionTokens=[];
$now=time();
foreach($submissionTokens as $key=>$createdAt){
    if(!is_int($createdAt) || ($now-$createdAt)>3600) unset($submissionTokens[$key]);
}
$submissionKey=bin2hex(random_bytes(24));
$submissionTokens[$submissionKey]=$now;
if(count($submissionTokens)>12){
    asort($submissionTokens);
    $submissionTokens=array_slice($submissionTokens,-12,null,true);
}
$_SESSION['ticket_submission_tokens']=$submissionTokens;

$areas=$pdo->query('SELECT * FROM service_areas WHERE is_active=1 ORDER BY area_name')->fetchAll();
$techs=$pdo->query('SELECT * FROM technicians WHERE is_active=1 ORDER BY full_name')->fetchAll();
$rows=$pdo->query("SELECT t.*,a.area_name,te.full_name AS technician_name,
        tr.completion_note,tr.completed_at
    FROM tickets t
    LEFT JOIN service_areas a ON a.id=t.area_id
    LEFT JOIN technicians te ON te.id=t.technician_id
    LEFT JOIN (
        SELECT rp.ticket_id, rp.completion_note, rp.completed_at
        FROM ticket_reports rp
        INNER JOIN (
            SELECT ticket_id, MAX(id) AS latest_id
            FROM ticket_reports
            GROUP BY ticket_id
        ) latest ON latest.latest_id=rp.id
    ) tr ON tr.ticket_id=t.id
    ORDER BY t.created_at DESC, t.id DESC LIMIT 200")->fetchAll();
?>
<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tiket Gangguan · MikroTik NOC</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet"><link href="assets/app.css" rel="stylesheet"></head><body><div class="app-shell"><?php require __DIR__.'/includes/sidebar.php'; ?><main class="main"><header class="topbar"><button class="btn btn-light d-lg-none" id="menuBtn"><i class="bi bi-list"></i></button><div><div class="fw-semibold">Tiket Gangguan & Pekerjaan</div><small class="text-secondary">Penugasan teknisi dan berita acara penyelesaian</small></div><div class="ms-auto d-flex align-items-center gap-2"><button class="btn btn-sm btn-outline-secondary" id="themeBtn"><i class="bi bi-moon-stars"></i></button><div class="dropdown"><button class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown"><?=e($_SESSION['user_name'])?></button><ul class="dropdown-menu dropdown-menu-end"><li><a class="dropdown-item" href="settings.php">Pengaturan</a></li><li><a class="dropdown-item" href="logout.php">Keluar</a></li></ul></div></div></header><div class="content"><div class="d-flex flex-wrap justify-content-between align-items-center mb-3"><div><h3 class="fw-bold">Tiket Gangguan</h3><p class="text-secondary mb-0">Buat tiket berdasarkan lokasi MikroTik, tugaskan teknisi, dan pantau laporan hingga selesai.</p></div><button class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#newTicket"><i class="bi bi-plus-lg me-1"></i> Buat Tiket</button></div>
<?php if($msg):?><div class="alert alert-<?=e($msgClass)?>"><?=e($msg)?></div><?php endif?><?php if($err):?><div class="alert alert-danger"><?=e($err)?></div><?php endif?>
<div class="row g-3 mb-4"><div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Total Tiket</div><div class="stat-value"><?=count($rows)?></div></div></div><div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Menunggu / Ditugaskan</div><div class="stat-value"><?=count(array_filter($rows,fn($r)=>in_array($r['status'],['open','assigned','on_progress'])))?></div></div></div><div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Selesai</div><div class="stat-value"><?=count(array_filter($rows,fn($r)=>$r['status']==='resolved'||$r['status']==='closed'))?></div></div></div><div class="col-6 col-xl-3"><div class="stat-card"><div class="stat-label">Teknisi Aktif</div><div class="stat-value"><?=count($techs)?></div></div></div></div>
<div class="collapse mb-4" id="newTicket"><div class="panel p-3 p-lg-4"><h5 class="mb-3">Buat Tiket dan Tugaskan Teknisi</h5><form method="post" class="row g-3" id="createTicketForm"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="submission_key" value="<?=e($submissionKey)?>"><input type="hidden" name="action" value="create_ticket"><div class="col-md-4"><label class="form-label">Jenis Tiket</label><select class="form-select" name="ticket_type" id="ticketType"><option value="personal">Personal / Pelanggan</option><option value="massal">Massal / Banyak Pelanggan</option><option value="infrastruktur">Infrastruktur Jaringan</option><option value="instalasi">Instalasi / Aktivasi Baru</option></select></div><div class="col-md-4"><label class="form-label">Lokasi MikroTik</label><select class="form-select" name="area_id" required <?=$areas?'':'disabled'?>><option value=""><?=$areas?'Pilih lokasi router':'Belum ada lokasi router'?></option><?php foreach($areas as $a):?><option value="<?=$a['id']?>"><?=e($a['area_name'])?></option><?php endforeach?></select><div class="form-text">Pilihan otomatis mengikuti kolom Lokasi pada menu Router MikroTik.</div><?php if(!$areas):?><div class="small text-warning mt-1">Belum ada lokasi. Isi kolom Lokasi pada konfigurasi minimal satu router.</div><?php endif?></div><div class="col-md-4"><label class="form-label">Teknisi Penanggung Jawab</label><select class="form-select" name="technician_id" required><option value="">Pilih teknisi</option><?php foreach($techs as $t):?><option value="<?=$t['id']?>"><?=e($t['full_name'])?> · <?=e($t['area']??'')?></option><?php endforeach?></select></div><div class="col-md-6"><label class="form-label">Nama Pelanggan / Objek</label><input class="form-control" name="customer_name" placeholder="Nama pelanggan atau nama perangkat/lokasi"></div><div class="col-md-6"><label class="form-label">Nomor HP Pelanggan (opsional)</label><input class="form-control" name="phone" placeholder="08xxxxxxxxxx"></div><div class="col-12"><label class="form-label">Alamat / Titik Lokasi</label><input class="form-control" name="address" placeholder="Alamat, ODP, tiang, ruas kabel, atau koordinat"></div><div class="col-12"><label class="form-label">Keluhan / Detail Pekerjaan</label><textarea class="form-control" name="issue" rows="3" required placeholder="Jelaskan gejala, jumlah pelanggan terdampak, atau pekerjaan yang harus dilakukan"></textarea></div><div class="col-12 d-flex justify-content-between flex-wrap gap-2"><small class="text-secondary">Tiket akan dikirim melalui WhatsApp ke teknisi yang dipilih.</small><button class="btn btn-primary"><i class="bi bi-send me-1"></i> Buat & Tugaskan</button></div></form></div></div>
<div class="panel"><div class="panel-head"><div><h6>Daftar Tiket</h6><small class="text-secondary">Klik detail untuk melihat berita acara dan foto bukti.</small></div></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>No Tiket</th><th>Jenis</th><th>Pelanggan / Objek</th><th>Lokasi MikroTik</th><th>Teknisi</th><th>Status</th><th>Waktu</th><th></th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td class="fw-semibold"><?=e($r['ticket_no'])?></td><td><?=e(ucfirst($r['ticket_type']))?></td><td><?=e($r['customer_name'])?></td><td><?=e($r['area_name']??'—')?></td><td><?=e($r['technician_name']??'—')?></td><td><?php $colors=['open'=>'secondary','assigned'=>'warning','on_progress'=>'info','resolved'=>'success','closed'=>'dark'];?><span class="badge text-bg-<?=$colors[$r['status']]??'secondary'?>"><?=e($r['status']==='resolved'?'Selesai':($r['status']==='on_progress'?'Dalam Pengerjaan':ucfirst($r['status'])))?></span></td><td class="small"><?=e($r['created_at'])?></td><td><a class="btn btn-sm btn-outline-primary" href="ticket-detail.php?id=<?=$r['id']?>">Detail</a></td></tr><?php endforeach?><?php if(!$rows):?><tr><td colspan="8" class="text-center text-secondary py-5">Belum ada tiket.</td></tr><?php endif?></tbody></table></div></div></div></main></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/app.js"></script><script>document.getElementById("createTicketForm")?.addEventListener("submit",function(){const button=this.querySelector("button[type=submit],button:not([type])");if(button){button.disabled=true;button.innerHTML='<span class="spinner-border spinner-border-sm me-1"></span>Menyimpan tiket...';}});</script></body></html>
