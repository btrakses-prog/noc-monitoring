<?php
require dirname(__DIR__,2).'/app/bootstrap.php';
require_login();
require BASE_PATH.'/app/GenieAcsClient.php';

header('Content-Type: application/json; charset=utf-8');

function genieacs_json(array $data, int $status=200): never {
    http_response_code($status);
    echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}
function genieacs_server(PDO $pdo, int $id): array {
    $q=$pdo->prepare('SELECT * FROM genieacs_servers WHERE id=? LIMIT 1');
    $q->execute([$id]);
    $server=$q->fetch();
    if(!$server) throw new RuntimeException('Server GenieACS tidak ditemukan.');
    if(!(int)$server['is_active']) throw new RuntimeException('Server GenieACS sedang nonaktif. Aktifkan server terlebih dahulu.');
    return $server;
}
function genieacs_devices_cached(array $server, bool $force=false): array {
    $cacheDir=BASE_PATH.'/storage/cache';
    if(!is_dir($cacheDir)) @mkdir($cacheDir,0750,true);
    $cacheFile=$cacheDir.'/acs-devices-'.(int)$server['id'].'.json';
    if(!$force && is_file($cacheFile) && (time()-filemtime($cacheFile))<30) {
        $cached=json_decode((string)file_get_contents($cacheFile),true);
        if(is_array($cached)) return $cached;
    }
    $client=new GenieAcsClient($server,12);
    $devices=$client->devices();
    if(is_dir($cacheDir) && is_writable($cacheDir)) {
        @file_put_contents($cacheFile,json_encode($devices,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX);
    }
    return $devices;
}

try {
    $action=(string)($_GET['action']??'servers');

    if($action==='servers') {
        $rows=$pdo->query("
            SELECT g.id,g.name,g.base_url,g.api_path,g.is_active,
                   COUNT(r.id) AS router_count
            FROM genieacs_servers g
            LEFT JOIN routers r ON r.acs_server_id=g.id
            GROUP BY g.id
            ORDER BY g.name
        ")->fetchAll();
        genieacs_json(['ok'=>true,'servers'=>$rows]);
    }

    $serverId=(int)($_GET['server_id']??0);
    $server=genieacs_server($pdo,$serverId);

    if($action==='test') {
        $client=new GenieAcsClient($server,12);
        $test=$client->testConnection();
        genieacs_json([
            'ok'=>true,
            'server_id'=>$serverId,
            'server_name'=>$server['name'],
            'device_count'=>$test['device_count'],
            'message'=>'Koneksi GenieACS NBI berhasil.'
        ]);
    }

    if($action==='devices') {
        $force=($_GET['refresh']??'')==='1';
        $rawDevices=genieacs_devices_cached($server,$force);
        $devices=[];
        foreach($rawDevices as $raw) {
            if(!is_array($raw)) continue;
            $item=GenieAcsClient::extractDevice($raw);
            $item['tags']=array_values(array_filter((array)($raw['_tags']??[]),'is_string'));
            $devices[]=$item;
        }
        $online=0;
        $withRx=0;
        foreach($devices as $item) {
            if($item['connection_status']==='Online') $online++;
            if($item['rx_power']!==null) $withRx++;
        }
        genieacs_json([
            'ok'=>true,
            'server_id'=>$serverId,
            'server_name'=>$server['name'],
            'total'=>count($devices),
            'online'=>$online,
            'inactive'=>count($devices)-$online,
            'with_rx_power'=>$withRx,
            'devices'=>$devices,
            'cached'=>!$force && is_file(BASE_PATH.'/storage/cache/acs-devices-'.$serverId.'.json')
                && (time()-filemtime(BASE_PATH.'/storage/cache/acs-devices-'.$serverId.'.json'))<30,
            'sampled_at'=>date('Y-m-d H:i:s')
        ]);
    }

    genieacs_json(['ok'=>false,'error'=>'Aksi GenieACS tidak dikenal.'],400);
} catch(Throwable $e) {
    genieacs_json(['ok'=>false,'error'=>$e->getMessage()],500);
}
