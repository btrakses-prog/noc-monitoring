<?php
require dirname(__DIR__,2).'/app/bootstrap.php';
require_login();
require BASE_PATH.'/app/RouterOsApi.php';
require BASE_PATH.'/app/AlarmService.php';
header('Content-Type: application/json; charset=utf-8');
try {
    $routerId=(int)($_GET['router_id']??0);
    $q=$pdo->prepare('SELECT * FROM routers WHERE id=? LIMIT 1');
    $q->execute([$routerId]); $router=$q->fetch();
    if(!$router) throw new RuntimeException('Router tidak ditemukan.');
    $api=new RouterOsApi($router['host'],8728,(int)$router['timeout_seconds']);
    try {
        $api->login($router['username'],decrypt_secret($router['password_enc']));
        $rows=$api->command('/ip/hotspot/active/print',[
            '.proplist'=>'user,address,mac-address,uptime,server,bytes-in,bytes-out'
        ]);
        $sessions=[];
        foreach($rows as $row){
            $sessions[]=[
                'username'=>$row['user']??'—',
                'ip_address'=>$row['address']??'—',
                'mac_address'=>$row['mac-address']??'—',
                'uptime'=>$row['uptime']??'—',
                'server'=>$row['server']??'—',
                'bytes_in'=>(int)($row['bytes-in']??0),
                'bytes_out'=>(int)($row['bytes-out']??0)
            ];
        }
        // Refresh local session snapshot for this router only.
        $pdo->prepare('DELETE FROM hotspot_sessions WHERE router_id=?')->execute([$routerId]);
        if($sessions){
            $ins=$pdo->prepare('INSERT INTO hotspot_sessions(router_id,username,ip_address,mac_address,uptime,updated_at) VALUES(?,?,?,?,?,NOW())');
            foreach($sessions as $s) $ins->execute([$routerId,$s['username'],$s['ip_address'],$s['mac_address'],$s['uptime']]);
        }
        noc_set_router_status($pdo,$routerId,'online');
        echo json_encode([
            'ok'=>true,'router_id'=>$routerId,'router_name'=>$router['name'],
            'sessions'=>$sessions,'count'=>count($sessions),'sampled_at'=>date('Y-m-d H:i:s')
        ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    } finally { $api->close(); }
} catch(Throwable $e) {
    if(isset($routerId)&&$routerId>0){
        try{noc_set_router_status($pdo,$routerId,'offline');}catch(Throwable $ignore){}
    }
    http_response_code(200);
    echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'router_id'=>$routerId??0],JSON_UNESCAPED_UNICODE);
}
