<?php
declare(strict_types=1);
require_once __DIR__.'/TicketService.php';
function noc_set_router_status(PDO $pdo,int $routerId,string $newStatus):void {
    if(!in_array($newStatus,['online','offline'],true)) return;
    $q=$pdo->prepare('SELECT name,status FROM routers WHERE id=? LIMIT 1'); $q->execute([$routerId]); $router=$q->fetch();
    if(!$router) return;
    $old=(string)$router['status'];
    $pdo->prepare('UPDATE routers SET status=?,last_seen_at=IF(?="online",NOW(),last_seen_at) WHERE id=?')->execute([$newStatus,$newStatus,$routerId]);
    if($old===$newStatus || !in_array($old,['online','offline'],true)) return;
    if(ticket_setting($pdo,'alarm_enabled')!=='1' || ticket_setting($pdo,'notify_telegram')!=='1') return;
    if($newStatus==='offline' && ticket_setting($pdo,'alarm_router_down')!=='1') return;
    if($newStatus==='online' && ticket_setting($pdo,'alarm_router_up')!=='1') return;
    $event='router-'.$routerId.'-'.$newStatus;
    $minutes=max(1,min(1440,(int)ticket_setting($pdo,'alarm_cooldown_minutes','10')));
    $check=$pdo->prepare("SELECT COUNT(*) FROM notification_logs WHERE channel='telegram' AND event_key=? AND status='sent' AND created_at>=DATE_SUB(NOW(),INTERVAL ? MINUTE)");
    $check->execute([$event,$minutes]); if((int)$check->fetchColumn()>0) return;
    $token=ticket_setting($pdo,'telegram_bot_token'); $chat=ticket_setting($pdo,'telegram_chat_id');
    if(!$token || !$chat || !function_exists('curl_init')) return;
    $msg=$newStatus==='offline' ? "🚨 ALARM ROUTER OFFLINE\\nRouter: {$router['name']}\\nWaktu: ".date('d-m-Y H:i:s')."\\nMohon periksa koneksi IP Public/VPN dan perangkat." : "✅ ROUTER ONLINE KEMBALI\\nRouter: {$router['name']}\\nWaktu: ".date('d-m-Y H:i:s');
    $ch=curl_init('https://api.telegram.org/bot'.rawurlencode($token).'/sendMessage');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(['chat_id'=>$chat,'text'=>$msg],JSON_UNESCAPED_UNICODE)]);
    $body=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $j=is_string($body)?json_decode($body,true):null; $ok=$status>=200 && $status<300 && ($j['ok']??false)===true;
    $pdo->prepare('INSERT INTO notification_logs(channel,event_key,recipient,message,status) VALUES(?,?,?,?,?)')->execute(['telegram',$event,$chat,$msg,$ok?'sent':'failed']);
}
