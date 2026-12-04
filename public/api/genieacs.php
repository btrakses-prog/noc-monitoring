<?php
require dirname(__DIR__,2).'/app/api_bootstrap.php';
require BASE_PATH.'/app/GenieAcsClient.php';
require BASE_PATH.'/app/MonitoringCache.php';
require BASE_PATH.'/app/GenieAcsChunkCache.php';

header('Content-Type: application/json; charset=utf-8');

function genieacs_json(array $data, int $status=200): void {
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

/** Build a GenieACS/Mongo-compatible query for status and common inventory fields. */
function genieacs_device_query(string $search, string $status): ?array {
    $parts=[];
    if($status==='Online' || $status==='Tidak aktif') {
        $cutoff=gmdate('Y-m-d H:i:s O',(intdiv(time(),60)*60)-900);
        if($status==='Online') {
            $parts[]=['_lastInform'=>['$gte'=>$cutoff]];
        } else {
            $parts[]=['$or'=>[
                ['_lastInform'=>['$lt'=>$cutoff]],
                ['_lastInform'=>['$exists'=>false]],
                ['_lastInform'=>null]
            ]];
        }
    }
    $search=trim($search);
    if($search!=='') {
        $search=substr($search,0,100);
        // Search against stable device identifiers and the most common TR-098/TR-181 fields.
        $fields=[
            '_id','DeviceID.SerialNumber',
            'InternetGatewayDevice.DeviceInfo.SerialNumber','Device.DeviceInfo.SerialNumber',
            'InternetGatewayDevice.DeviceInfo.ModelName','Device.DeviceInfo.ModelName',
            'InternetGatewayDevice.DeviceInfo.Manufacturer','Device.DeviceInfo.Manufacturer',
            'InternetGatewayDevice.DeviceInfo.ProductClass','Device.DeviceInfo.ProductClass'
        ];
        for($i=1;$i<=4;$i++) {
            $fields[]="InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.$i.Username";
            $fields[]="Device.PPP.Interface.$i.Username";
        }
        $pattern=preg_quote($search,'/');
        $or=[];
        foreach(array_unique($fields) as $field) {
            $or[]=[$field=>['$regex'=>$pattern,'$options'=>'i']];
        }
        $parts[]=['$or'=>$or];
    }
    if(!$parts) return null;
    return count($parts)===1?$parts[0]:['$and'=>$parts];
}

function genieacs_page_cached(array $server, ?array $query, int $page, int $perPage, bool $force): array {
    return noc_genieacs_cached_device_page($server, $query, $page, $perPage, $force);
}

function genieacs_count_cached(array $server, string $kind, ?array $query, int $ttl=60, bool $force=false): array {
    $id=(int)($server['id']??0);
    return noc_monitor_cached('acs-count-'.$kind.'-'.$id,$force?-1:$ttl,600,static function() use($server,$query): array {
        $client=new GenieAcsClient($server,20);
        return ['count'=>$client->countDevices($query,1000)];
    });
}

try {
    $action=(string)($_GET['action']??'servers');

    if($action==='servers') {
        $rows=$pdo->query("\n            SELECT g.id,g.name,g.base_url,g.api_path,g.is_active,\n                   COUNT(r.id) AS router_count\n            FROM genieacs_servers g\n            LEFT JOIN routers r ON r.acs_server_id=g.id\n            GROUP BY g.id\n            ORDER BY g.name\n        ")->fetchAll();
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

    if($action==='summary') {
        // Summary scans only lightweight IDs; it is independent from page data.
        $summaryForce=($_GET['refresh']??'')==='1';
        $total=null; $online=null; $warnings=[]; $totalAge=null; $onlineAge=null;
        try {
            $totalCache=genieacs_count_cached($server,'total',['_id'=>['$exists'=>true]],120,$summaryForce);
            $total=(int)($totalCache['data']['count']??0);
            $totalAge=(int)$totalCache['age_seconds'];
            if(!empty($totalCache['warning'])) $warnings[]='Total: '.$totalCache['warning'];
        } catch(Throwable $countError) {
            $warnings[]='Total perangkat belum dapat dihitung: '.$countError->getMessage();
        }
        try {
            $cutoff=gmdate('Y-m-d H:i:s O',time()-900);
            $onlineCache=genieacs_count_cached($server,'online',['_lastInform'=>['$gte'=>$cutoff]],60,$summaryForce);
            $online=(int)($onlineCache['data']['count']??0);
            $onlineAge=(int)$onlineCache['age_seconds'];
            if(!empty($onlineCache['warning'])) $warnings[]='Online: '.$onlineCache['warning'];
        } catch(Throwable $countError) {
            $warnings[]='Jumlah online belum dapat dihitung: '.$countError->getMessage();
        }
        genieacs_json([
            'ok'=>true,
            'server_id'=>$serverId,
            'server_name'=>$server['name'],
            'total'=>$total,
            'online'=>$online,
            'inactive'=>($total!==null && $online!==null)?max(0,$total-$online):null,
            'sampled_at'=>date('Y-m-d H:i:s'),
            'cache_age_seconds'=>max($totalAge??0,$onlineAge??0),
            'warning'=>$warnings?implode(' | ',$warnings):null
        ]);
    }

    if($action==='devices') {
        $force=($_GET['refresh']??'')==='1';
        $page=max(1,(int)($_GET['page']??1));
        $perPage=(int)($_GET['per_page']??20);
        if(!in_array($perPage,[20,50,100],true)) $perPage=20;
        $search=trim((string)($_GET['q']??''));
        $status=trim((string)($_GET['status']??''));
        if(!in_array($status,['','Online','Tidak aktif'],true)) $status='';
        $query=genieacs_device_query($search,$status);

        $pageCache=genieacs_page_cached($server,$query,$page,$perPage,$force);
        $items=$pageCache['data']['items']??[];
        $pageRx=0;
        foreach($items as $item) if(($item['rx_power']??null)!==null) $pageRx++;

        // List endpoint returns only the requested page. Summary statistics are loaded
        // independently so a slow count scan cannot delay the ONT table.

        genieacs_json([
            'ok'=>true,
            'server_id'=>$serverId,
            'server_name'=>$server['name'],
            'total'=>null,
            'online'=>null,
            'inactive'=>null,
            'with_rx_power'=>$pageRx,
            'rx_count_scope'=>'page',
            'devices'=>$items,
            'page'=>$page,
            'per_page'=>$perPage,
            'has_more'=>(bool)($pageCache['data']['has_more']??false),
            'cached'=>!$force && (int)$pageCache['age_seconds']>0,
            'stale'=>(bool)$pageCache['stale'],
            'cache_age_seconds'=>(int)$pageCache['age_seconds'],
            'cache_chunk_size'=>(int)($pageCache['chunk_size']??0),
            'cache_chunk_number'=>(int)($pageCache['chunk_number']??0),
            'sampled_at'=>(string)($pageCache['data']['fetched_at']??date('Y-m-d H:i:s')),
            'search'=>$search,
            'status'=>$status,
            'count_warning'=>null
        ]);
    }

    genieacs_json(['ok'=>false,'error'=>'Aksi GenieACS tidak dikenal.'],400);
} catch(Throwable $e) {
    error_log('[NOC GenieACS API] '.$e->getMessage());
    genieacs_json(['ok'=>false,'error'=>$e->getMessage()],500);
}
