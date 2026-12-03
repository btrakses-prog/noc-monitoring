<?php
require dirname(__DIR__,2).'/app/bootstrap.php';
require_login();
require BASE_PATH.'/app/RouterOsApi.php';
require BASE_PATH.'/app/GenieAcsClient.php';

header('Content-Type: application/json; charset=utf-8');

function dashboard_json(array $payload, int $status=200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}
function dashboard_rate_to_bps($value): int {
    $value=trim((string)$value);
    if($value==='') return 0;
    if(is_numeric($value)) return max(0,(int)round((float)$value));
    if(preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*(bps|kbps|mbps|gbps)$/i',$value,$m)){
        $factor=['bps'=>1,'kbps'=>1000,'mbps'=>1000000,'gbps'=>1000000000][strtolower($m[2])];
        return max(0,(int)round((float)$m[1]*$factor));
    }
    throw new RuntimeException('Format nilai throughput tidak dikenali: '.$value);
}
function dashboard_cache_acs_devices(array $server): array {
    $cacheDir=BASE_PATH.'/storage/cache';
    if(!is_dir($cacheDir) && !@mkdir($cacheDir,0750,true) && !is_dir($cacheDir)){
        throw new RuntimeException('Direktori cache GenieACS tidak dapat dibuat.');
    }
    $cacheFile=$cacheDir.'/dashboard-acs-'.$server['id'].'.json';
    if(is_file($cacheFile) && (time()-filemtime($cacheFile))<30){
        $cached=json_decode((string)file_get_contents($cacheFile),true);
        if(is_array($cached)) return $cached;
    }
    $client=new GenieAcsClient($server,8);
    $devices=$client->devices();
    @file_put_contents($cacheFile,json_encode($devices,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX);
    return $devices;
}
function dashboard_set_router_status(PDO $pdo, int $routerId, string $status): void {
    try {
        $pdo->prepare("UPDATE routers SET status=?, last_seen_at=IF(?='online',NOW(),last_seen_at) WHERE id=?")
            ->execute([$status,$status,$routerId]);
    } catch(Throwable $ignored) {}
}

try {
    // These tables also get created for databases upgraded from earlier releases.
    $pdo->exec("CREATE TABLE IF NOT EXISTS traffic_monitor_preferences (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        router_id BIGINT UNSIGNED NOT NULL,
        interface_name VARCHAR(190) NOT NULL DEFAULT '',
        is_enabled TINYINT(1) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_user_router (user_id, router_id),
        KEY idx_router (router_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS traffic_samples (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        router_id BIGINT UNSIGNED NOT NULL,
        interface_name VARCHAR(120) NOT NULL,
        rx_bps BIGINT UNSIGNED NOT NULL DEFAULT 0,
        tx_bps BIGINT UNSIGNED NOT NULL DEFAULT 0,
        sampled_at DATETIME NOT NULL,
        INDEX idx_traffic_router_interface_time (router_id, interface_name, sampled_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $routers=$pdo->query('SELECT id,name,host,api_port,timeout_seconds,username,password_enc,acs_server_id,status FROM routers ORDER BY name')->fetchAll();
    $knownRouterIds=[];
    foreach($routers as $knownRouter) $knownRouterIds[(int)$knownRouter['id']]=true;
    $preferencesQuery=$pdo->prepare('SELECT router_id,interface_name,is_enabled FROM traffic_monitor_preferences WHERE user_id=? AND is_enabled=1');
    $preferencesQuery->execute([(int)$_SESSION['user_id']]);
    $preferences=[];
    $preferenceSources=[];
    foreach($preferencesQuery->fetchAll() as $pref){
        $prefRouterId=(int)$pref['router_id'];
        $prefInterface=trim((string)$pref['interface_name']);
        if(isset($knownRouterIds[$prefRouterId]) && $prefInterface!==''){
            $preferences[$prefRouterId]=$prefInterface;
            $preferenceSources[$prefRouterId]='saved';
        }
    }

    // Fallback: if a router has no active saved preference, reuse the last
    // interface that successfully produced a traffic sample. Never guess WAN.
    $lastSamples=$pdo->query("
        SELECT s.router_id,s.interface_name
        FROM traffic_samples s
        INNER JOIN (
            SELECT router_id,MAX(id) AS last_id
            FROM traffic_samples
            GROUP BY router_id
        ) latest ON latest.last_id=s.id
    ")->fetchAll();
    $fallbackRouters=0;
    foreach($lastSamples as $sample){
        $sampleRouterId=(int)$sample['router_id'];
        $sampleInterface=trim((string)$sample['interface_name']);
        if(isset($knownRouterIds[$sampleRouterId]) && $sampleInterface!=='' && !isset($preferences[$sampleRouterId])){
            $preferences[$sampleRouterId]=$sampleInterface;
            $preferenceSources[$sampleRouterId]='last_sample';
            $fallbackRouters++;
        }
    }

    $summary=[
        'pppoe_online'=>0,
        'pppoe_offline'=>0,
        'hotspot_active'=>0,
        'onu_total'=>0
    ];
    $coverage=[
        'routers_total'=>count($routers),
        'routers_reached'=>0,
        'pppoe_complete'=>0,
        'hotspot_complete'=>0,
        'traffic_selected'=>count($preferences),
        'traffic_configured'=>count(array_filter($preferenceSources,static fn($source)=>$source==='saved')),
        'traffic_fallback'=> $fallbackRouters,
        'traffic_reached'=>0,
        'acs_total'=>0,
        'acs_reached'=>0
    ];
    $traffic=['rx_bps'=>0,'tx_bps'=>0,'interface_count'=>0,'router_count'=>0,'results'=>[]];
    $warnings=[];
    $sampleInsert=$pdo->prepare('INSERT INTO traffic_samples(router_id,interface_name,rx_bps,tx_bps,sampled_at) VALUES(?,?,?,?,NOW())');

    foreach($routers as $router){
        $routerId=(int)$router['id'];
        $api=null;
        $routerOnline=false;
        $routerPppComplete=false;
        $routerHotspotComplete=false;
        try {
            $api=new RouterOsApi((string)$router['host'],(int)($router['api_port'] ?: 8728),(int)$router['timeout_seconds']);
            $api->login((string)$router['username'],decrypt_secret($router['password_enc']));
            $routerOnline=true;
            $coverage['routers_reached']++;
            dashboard_set_router_status($pdo,$routerId,'online');

            // PPPoE online and offline: offline = configured secrets minus active sessions.
            $activeNames=[];
            $activeRead=false;
            $secretRead=false;
            try {
                $activeRows=$api->command('/ppp/active/print',['.proplist'=>'name']);
                foreach($activeRows as $row){
                    $name=trim((string)($row['name']??''));
                    if($name!=='') $activeNames[strtolower($name)]=true;
                }
                $summary['pppoe_online']+=count($activeNames);
                $activeRead=true;
            } catch(Throwable $e) {
                $warnings[]='PPPoE online '.$router['name'].': '.$e->getMessage();
            }
            try {
                $secretRows=$api->command('/ppp/secret/print',['.proplist'=>'name']);
                $secretNames=[];
                foreach($secretRows as $row){
                    $name=trim((string)($row['name']??''));
                    if($name!=='') $secretNames[strtolower($name)]=true;
                }
                $summary['pppoe_offline']+=count(array_diff_key($secretNames,$activeNames));
                $secretRead=true;
            } catch(Throwable $e) {
                $warnings[]='PPPoE offline '.$router['name'].': '.$e->getMessage();
            }
            $routerPppComplete=$activeRead && $secretRead;

            // Hotspot active users from this router.
            try {
                $hotspotRows=$api->command('/ip/hotspot/active/print',['.proplist'=>'user']);
                $summary['hotspot_active']+=count($hotspotRows);
                $routerHotspotComplete=true;
            } catch(Throwable $e) {
                $warnings[]='Hotspot '.$router['name'].': '.$e->getMessage();
            }

            // Sum the saved interface on every router for the current dashboard user.
            $interface=$preferences[$routerId]??'';
            if($interface!==''){
                try {
                    // monitor-traffic is called with interface + once; don't request print-only properties.
                    $rows=$api->command('/interface/monitor-traffic',['interface'=>$interface,'once'=>'']);
                    $row=$rows[0]??[];
                    if(!$row || !array_key_exists('rx-bits-per-second',$row) || !array_key_exists('tx-bits-per-second',$row)){
                        throw new RuntimeException('Respons monitor-traffic tidak berisi field RX/TX.');
                    }
                    $rawRx=(string)$row['rx-bits-per-second'];
                    $rawTx=(string)$row['tx-bits-per-second'];
                    $rx=dashboard_rate_to_bps($rawRx);
                    $tx=dashboard_rate_to_bps($rawTx);
                    $sampleInsert->execute([$routerId,$interface,$rx,$tx]);
                    $traffic['rx_bps']+=$rx;
                    $traffic['tx_bps']+=$tx;
                    $traffic['interface_count']++;
                    $traffic['router_count']++;
                    $coverage['traffic_reached']++;
                    $traffic['results'][]=[
                        'router_id'=>$routerId,
                        'router_name'=>$router['name'],
                        'interface'=>$interface,
                        'ok'=>true,
                        'rx_bps'=>$rx,
                        'tx_bps'=>$tx,
                        'raw_rx'=>$rawRx,
                        'raw_tx'=>$rawTx,
                        'source'=>$preferenceSources[$routerId]??'saved'
                    ];
                } catch(Throwable $e) {
                    $traffic['results'][]=[
                        'router_id'=>$routerId,
                        'router_name'=>$router['name'],
                        'interface'=>$interface,
                        'ok'=>false,
                        'error'=>$e->getMessage()
                    ];
                    $warnings[]='Traffic '.$router['name'].'/'.$interface.': '.$e->getMessage();
                }
            }
        } catch(Throwable $e) {
            dashboard_set_router_status($pdo,$routerId,'offline');
            $warnings[]='Router '.$router['name'].': '.$e->getMessage();
            if(isset($preferences[$routerId]) && $preferences[$routerId]!==''){
                $traffic['results'][]=[
                    'router_id'=>$routerId,
                    'router_name'=>$router['name'],
                    'interface'=>$preferences[$routerId],
                    'ok'=>false,
                    'error'=>$e->getMessage()
                ];
            }
        } finally {
            if($api instanceof RouterOsApi) $api->close();
        }
        if($routerPppComplete) $coverage['pppoe_complete']++;
        if($routerHotspotComplete) $coverage['hotspot_complete']++;
    }

    // Count each configured ACS server once, even if several routers use it.
    $acsServers=$pdo->query("SELECT DISTINCT g.* FROM genieacs_servers g
        INNER JOIN routers r ON r.acs_server_id=g.id
        WHERE g.is_active=1 ORDER BY g.id")->fetchAll();
    $coverage['acs_total']=count($acsServers);
    $onuIds=[];
    foreach($acsServers as $server){
        try {
            $devices=dashboard_cache_acs_devices($server);
            foreach($devices as $index=>$device){
                if(!is_array($device)) continue;
                $deviceId=trim((string)($device['_id']??''));
                $key=$deviceId!==''?$deviceId:('acs-'.$server['id'].'-device-'.$index);
                $onuIds[$key]=true;
            }
            $coverage['acs_reached']++;
        } catch(Throwable $e) {
            $warnings[]='GenieACS '.$server['name'].': '.$e->getMessage();
        }
    }
    $summary['onu_total']=count($onuIds);

    $coverage['pppoe_complete_all']=($coverage['routers_total']===0)?true:($coverage['pppoe_complete']===$coverage['routers_total']);
    $coverage['hotspot_complete_all']=($coverage['routers_total']===0)?true:($coverage['hotspot_complete']===$coverage['routers_total']);
    $coverage['traffic_complete_all']=($coverage['traffic_selected']===0)?false:($coverage['traffic_reached']===$coverage['traffic_selected']);
    $coverage['acs_complete_all']=($coverage['acs_total']===0)?false:($coverage['acs_reached']===$coverage['acs_total']);

    dashboard_json([
        'ok'=>true,
        'sampled_at'=>date('Y-m-d H:i:s'),
        'poll_seconds'=>5,
        'router_count'=>count($routers),
        'counts'=>$summary,
        'traffic'=>$traffic,
        'coverage'=>$coverage,
        'warnings'=>$warnings
    ]);
} catch(Throwable $e) {
    dashboard_json(['ok'=>false,'error'=>$e->getMessage()],500);
}
