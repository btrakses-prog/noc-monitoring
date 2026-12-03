<?php
declare(strict_types=1);

require_once __DIR__.'/WhatsAppGatewayClient.php';

function ticket_schema(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS service_areas (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, area_name VARCHAR(190) NOT NULL UNIQUE,
      is_active TINYINT(1) NOT NULL DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Router locations can be up to 190 characters. Widen legacy tables once
    // without changing primary keys so historical ticket references remain valid.
    $areaNameColumn = $pdo->query("SHOW COLUMNS FROM service_areas LIKE 'area_name'")->fetch();
    if ($areaNameColumn && preg_match('/varchar\\((\\d+)\\)/i', (string)$areaNameColumn['Type'], $areaLength) && (int)$areaLength[1] < 190) {
        $pdo->exec("ALTER TABLE service_areas MODIFY area_name VARCHAR(190) NOT NULL");
    }
    $cols=[];
    foreach($pdo->query("SHOW COLUMNS FROM tickets")->fetchAll() as $c) $cols[$c['Field']]=true;
    $adds=[
      'ticket_type'=>"ALTER TABLE tickets ADD ticket_type ENUM('personal','massal','infrastruktur','instalasi') NOT NULL DEFAULT 'personal'",
      'area_id'=>"ALTER TABLE tickets ADD area_id BIGINT UNSIGNED NULL",
      'assigned_by'=>"ALTER TABLE tickets ADD assigned_by BIGINT UNSIGNED NULL",
      'token_hash'=>"ALTER TABLE tickets ADD token_hash CHAR(64) NULL",
      'token_expires_at'=>"ALTER TABLE tickets ADD token_expires_at DATETIME NULL",
      'started_at'=>"ALTER TABLE tickets ADD started_at DATETIME NULL",
      'resolved_at'=>"ALTER TABLE tickets ADD resolved_at DATETIME NULL"
    ];
    foreach($adds as $col=>$sql) if(!isset($cols[$col])) $pdo->exec($sql);
    $pdo->exec("CREATE TABLE IF NOT EXISTS ticket_reports (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ticket_id BIGINT UNSIGNED NOT NULL,
      technician_id BIGINT UNSIGNED NOT NULL, completion_note TEXT NOT NULL,
      completed_at DATETIME NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
      FOREIGN KEY(technician_id) REFERENCES technicians(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ticket_photos (
      id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, report_id BIGINT UNSIGNED NOT NULL,
      file_path VARCHAR(255) NOT NULL, original_name VARCHAR(255) NULL, mime_type VARCHAR(100) NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(report_id) REFERENCES ticket_reports(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * Keep ticket area choices in sync with configured MikroTik router locations.
 * Old rows are retained (for historical tickets) but marked inactive when no
 * router currently uses that location.
 */
function ticket_sync_areas_from_routers(PDO $pdo): void {
    $pdo->exec("INSERT INTO service_areas (area_name, is_active)
        SELECT DISTINCT TRIM(r.location), 1
        FROM routers r
        WHERE TRIM(COALESCE(r.location, '')) <> ''
        ON DUPLICATE KEY UPDATE is_active = 1");

    $pdo->exec("UPDATE service_areas sa
        SET sa.is_active = 0
        WHERE NOT EXISTS (
            SELECT 1
            FROM routers r
            WHERE TRIM(COALESCE(r.location, '')) <> ''
              AND TRIM(r.location) = sa.area_name
        )");
}

function ticket_setting(PDO $pdo,string $key,string $default=''): string {
    $q=$pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');$q->execute([$key]);$v=$q->fetchColumn();return $v===false?$default:(string)$v;
}
function ticket_set_setting(PDO $pdo,string $key,string $value): void {
    $q=$pdo->prepare('INSERT INTO app_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');$q->execute([$key,$value]);
}
function ticket_base_url(): string {
    $https=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')?'https':'http';
    return $https.'://'.($_SERVER['HTTP_HOST']??'localhost').rtrim(str_replace('\\','/',dirname($_SERVER['SCRIPT_NAME']??'/')),'/');
}
function ticket_send_whatsapp(PDO $pdo,string $phone,string $message,string $eventKey): array {
    $base=rtrim(ticket_setting($pdo,'wa_server_url'),'/');
    $sender=trim(ticket_setting($pdo,'wa_sender'));
    $storedPassword=ticket_setting($pdo,'wa_auth_basic_password');
    $country=trim(ticket_setting($pdo,'wa_country_code','62'));
    $phone=preg_replace('/[^0-9]/','',$phone);
    if(str_starts_with($phone,'0')) $phone=$country.substr($phone,1);
    elseif($country!=='' && !str_starts_with($phone,$country)) $phone=$country.$phone;

    if($base===''||$sender===''||$storedPassword==='') {
        return ['ok'=>false,'message'=>'Konfigurasi PHPNuxBill WhatsApp Gateway belum lengkap.'];
    }

    try {
        $client=new WhatsAppGatewayClient($base,$sender,$storedPassword,8,120);
        $result=$client->sendText($phone,$message);
        $status=$result['ok']?'sent':'failed';
        $pdo->prepare('INSERT INTO notification_logs(channel,event_key,recipient,message,status) VALUES(?,?,?,?,?)')
            ->execute(['whatsapp',$eventKey,$phone,$message,$status]);
        return ['ok'=>$result['ok'],'message'=>$result['message']];
    } catch(Throwable $e) {
        try {
            $pdo->prepare('INSERT INTO notification_logs(channel,event_key,recipient,message,status) VALUES(?,?,?,?,?)')
                ->execute(['whatsapp',$eventKey,$phone,$message,'failed']);
        } catch(Throwable $ignored) {}
        return ['ok'=>false,'message'=>$e->getMessage()];
    }
}


function ticket_default_whatsapp_templates(): array {
    return [
      'technician_assignment' => "Halo {teknisi}, ada tugas pekerjaan baru.\n\nNo Tiket: {nomor_tiket}\nJenis: {jenis_tiket}\nArea: {area}\nPelanggan: {pelanggan}\nNomor HP: {telepon_pelanggan}\nAlamat: {alamat}\nKeluhan/Pekerjaan: {deskripsi}\n\nSilakan buka tautan berikut untuk melihat dan mengisi laporan pekerjaan:\n{link_laporan}\n\nTerima kasih.",
      'ticket_created_customer' => "Halo {pelanggan}, laporan Anda telah kami terima.\nNomor tiket: {nomor_tiket}\nKeluhan: {deskripsi}\nTim kami akan segera menindaklanjuti. Terima kasih.",
      'ticket_resolved_customer' => "Halo {pelanggan}, pekerjaan dengan nomor tiket {nomor_tiket} telah diselesaikan.\nCatatan teknisi: {catatan_penyelesaian}\nTerima kasih telah menggunakan layanan kami."
    ];
}
function ticket_render_whatsapp_template(PDO $pdo,string $key,array $vars): string {
    $defaults=ticket_default_whatsapp_templates();
    $template=ticket_setting($pdo,'wa_template_'.$key,$defaults[$key]??'');
    $replace=[];
    foreach($vars as $k=>$v) $replace['{'.$k.'}']=(string)$v;
    return strtr($template,$replace);
}
