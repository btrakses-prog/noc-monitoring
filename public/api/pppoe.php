<?php
require dirname(__DIR__,2).'/app/bootstrap.php';
require_login();
require BASE_PATH.'/app/RouterOsApi.php';
require BASE_PATH.'/app/AlarmService.php';
require BASE_PATH.'/app/GenieAcsClient.php';
header('Content-Type: application/json; charset=utf-8');

function pppoe_acs_index(PDO $pdo, array $router): array {
    if(empty($router['acs_server_id'])) return ['index'=>[],'status'=>'Router belum dipasangkan ke server GenieACS.'];
    $q=$pdo->prepare('SELECT * FROM genieacs_servers WHERE id=? AND is_active=1 LIMIT 1');
    $q->execute([(int)$router['acs_server_id']]);$server=$q->fetch();
    if(!$server) return ['index'=>[],'status'=>'Server GenieACS tidak ditemukan atau nonaktif.'];
    $cacheDir=BASE_PATH.'/storage/cache';
    if(!is_dir($cacheDir)) @mkdir($cacheDir,0750,true);
    $cacheFile=$cacheDir.'/acs-devices-'.$server['id'].'.json';
    $devices=null;
    if(is_file($cacheFile) && (time()-filemtime($cacheFile))<30){
        $cached=json_decode((string)file_get_contents($cacheFile),true);
        if(is_array($cached)) $devices=$cached;
    }
    if($devices===null){
        $client=new GenieAcsClient($server,8);
        $devices=$client->devices();
        @file_put_contents($cacheFile,json_encode($devices,JSON_UNESCAPED_SLASHES),LOCK_EX);
    }
    return ['index'=>GenieAcsClient::indexByPppUsername($devices),'status'=>'GenieACS tersinkron · '.count($devices).' perangkat'];
}
try {
    $routerId=(int)($_GET['router_id']??0);
    $q=$pdo->prepare('SELECT r.*,g.name AS acs_name FROM routers r LEFT JOIN genieacs_servers g ON g.id=r.acs_server_id WHERE r.id=? LIMIT 1');
    $q->execute([$routerId]);$router=$q->fetch();
    if(!$router) throw new RuntimeException('Router tidak ditemukan.');
    $api=new RouterOsApi($router['host'],(int)($router['api_port']?:8728),(int)$router['timeout_seconds']);
    try {
        $api->login($router['username'],decrypt_secret($router['password_enc']));
        $activeRows=$api->command('/ppp/active/print',['.proplist'=>'name,address,caller-id,uptime,service']);
        $secretRows=$api->command('/ppp/secret/print',['.proplist'=>'name,profile,service,disabled,last-logged-out,last-caller-id,comment']);
        noc_set_router_status($pdo,$routerId,'online');
        try { $acs=pppoe_acs_index($pdo,$router); }
        catch(Throwable $acsError) { $acs=['index'=>[],'status'=>'GenieACS gagal: '.$acsError->getMessage()]; }
        $acsIndex=$acs['index'];
        $active=[];$activeNames=[];
        foreach($activeRows as $row){
            $username=(string)($row['name']??'');
            if($username==='') continue;
            $activeNames[strtolower($username)]=true;
            $ont=$acsIndex[strtolower($username)]??null;
            $active[]=[
                'username'=>$username,'ip_address'=>$row['address']??'','caller_id'=>$row['caller-id']??'',
                'uptime'=>$row['uptime']??'','service'=>$row['service']??'',
                'ont_serial'=>$ont['serial_number']??'',
                'ont_manufacturer'=>$ont['manufacturer']??'',
                'ont_model'=>$ont['model']??($ont['product_class']??''),
                'rx_power'=>$ont['rx_power']??null,
                'rx_path'=>$ont['rx_path']??'','acs_found'=>$ont!==null
            ];
        }
        $offline=[];
        foreach($secretRows as $row){
            $username=(string)($row['name']??'');
            if($username===''||isset($activeNames[strtolower($username)])) continue;
            $offline[]=[
                'username'=>$username,'profile'=>$row['profile']??'','service'=>$row['service']??'',
                'disabled'=>($row['disabled']??'false')==='true',
                'last_logged_out'=>$row['last-logged-out']??'','last_caller_id'=>$row['last-caller-id']??'',
                'comment'=>$row['comment']??''
            ];
        }
        echo json_encode(['ok'=>true,'router_id'=>$routerId,'router_name'=>$router['name'],'acs_name'=>$router['acs_name'],
            'acs_status'=>$acs['status'],'active'=>$active,'offline'=>$offline,'active_count'=>count($active),
            'offline_count'=>count($offline),'sampled_at'=>date('Y-m-d H:i:s')],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    } finally {$api->close();}
} catch(Throwable $e) {
    if(isset($routerId)&&$routerId>0) try{noc_set_router_status($pdo,$routerId,'offline');}catch(Throwable $ignore){}
    echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'router_id'=>$routerId??0],JSON_UNESCAPED_UNICODE);
}
