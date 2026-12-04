<?php
require dirname(__DIR__,2).'/app/api_bootstrap.php';
require BASE_PATH.'/app/RouterOsApi.php';
require BASE_PATH.'/app/AlarmService.php';
require BASE_PATH.'/app/GenieAcsClient.php';
require BASE_PATH.'/app/MonitoringCache.php';

function pppoe_json(array $data, int $status=200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function pppoe_acs_index(PDO $pdo, array $router): array {
    if (empty($router['acs_server_id'])) return ['index'=>[], 'status'=>'Router belum dipasangkan ke server GenieACS.', 'stale'=>false];
    $q = $pdo->prepare('SELECT * FROM genieacs_servers WHERE id=? AND is_active=1 LIMIT 1');
    $q->execute([(int)$router['acs_server_id']]);
    $server = $q->fetch();
    if (!$server) return ['index'=>[], 'status'=>'Server GenieACS tidak ditemukan atau nonaktif.', 'stale'=>false];

    $cached = noc_cached_genieacs_index($server, 60);
    $indexData = $cached['data'];
    $index = (array)($indexData['index'] ?? []);
    $stale = (bool)$cached['stale'] || !empty($indexData['devices_stale']);
    $warning = $cached['warning'] ?? ($indexData['devices_warning'] ?? null);
    $status = 'GenieACS tersinkron · '.count($index).' akun PPP terindeks';
    if ($stale) $status = 'Cache GenieACS · '.count($index).' akun PPP · pembaruan tertunda';
    return ['index'=>$index, 'status'=>$status, 'stale'=>$stale, 'warning'=>$warning];
}

try {
    $routerId = (int)($_GET['router_id'] ?? 0);
    if ($routerId < 1) pppoe_json(['ok'=>false, 'error'=>'Router ID tidak valid.'], 422);

    $q = $pdo->prepare('SELECT r.*,g.name AS acs_name FROM routers r LEFT JOIN genieacs_servers g ON g.id=r.acs_server_id WHERE r.id=? LIMIT 1');
    $q->execute([$routerId]);
    $router = $q->fetch();
    if (!$router) pppoe_json(['ok'=>false, 'error'=>'Router tidak ditemukan.'], 404);

    // Each router has its own short cache. If RouterOS/ACS momentarily stalls,
    // return the last good table rows instead of making the UI blink empty.
    $cached = noc_monitor_cached('pppoe-router-'.$routerId, 4, 30, static function () use ($router, $routerId, $pdo): array {
        $api = new RouterOsApi((string)$router['host'], (int)($router['api_port'] ?: 8728), (int)$router['timeout_seconds']);
        try {
            $api->login((string)$router['username'], decrypt_secret($router['password_enc']));
            $activeRows = $api->command('/ppp/active/print', ['.proplist'=>'name,address,caller-id,uptime,service']);
            $secretRows = $api->command('/ppp/secret/print', ['.proplist'=>'name,profile,service,disabled,last-logged-out,last-caller-id,comment']);
            try { noc_set_router_status($pdo, $routerId, 'online'); } catch (Throwable $ignored) {}

            $acs = ['index'=>[], 'status'=>'GenieACS tidak dihubungkan.', 'stale'=>false];
            try { $acs = pppoe_acs_index($pdo, $router); }
            catch (Throwable $acsError) { $acs = ['index'=>[], 'status'=>'GenieACS gagal: '.$acsError->getMessage(), 'stale'=>true]; }
            $acsIndex = $acs['index'];

            $active = [];
            $activeNames = [];
            foreach ($activeRows as $row) {
                $username = trim((string)($row['name'] ?? ''));
                if ($username === '') continue;
                $activeNames[strtolower($username)] = true;
                $ont = $acsIndex[strtolower($username)] ?? null;
                $active[] = [
                    'username'=>$username,
                    'ip_address'=>$row['address'] ?? '',
                    'caller_id'=>$row['caller-id'] ?? '',
                    'uptime'=>$row['uptime'] ?? '',
                    'service'=>$row['service'] ?? '',
                    'ont_serial'=>$ont['serial_number'] ?? '',
                    'ont_manufacturer'=>$ont['manufacturer'] ?? '',
                    'ont_model'=>$ont['model'] ?? ($ont['product_class'] ?? ''),
                    'rx_power'=>$ont['rx_power'] ?? null,
                    'rx_path'=>$ont['rx_path'] ?? '',
                    'acs_found'=>$ont !== null
                ];
            }

            $offline = [];
            foreach ($secretRows as $row) {
                $username = trim((string)($row['name'] ?? ''));
                if ($username === '' || isset($activeNames[strtolower($username)])) continue;
                $offline[] = [
                    'username'=>$username,
                    'profile'=>$row['profile'] ?? '',
                    'service'=>$row['service'] ?? '',
                    'disabled'=>($row['disabled'] ?? 'false') === 'true',
                    'last_logged_out'=>$row['last-logged-out'] ?? '',
                    'last_caller_id'=>$row['last-caller-id'] ?? '',
                    'comment'=>$row['comment'] ?? ''
                ];
            }

            return [
                'router_id'=>$routerId,
                'router_name'=>$router['name'],
                'acs_name'=>$router['acs_name'],
                'acs_status'=>$acs['status'],
                'active'=>$active,
                'offline'=>$offline,
                'active_count'=>count($active),
                'offline_count'=>count($offline),
                'sampled_at'=>date('Y-m-d H:i:s'),
                'acs_stale'=>!empty($acs['stale']),
                'acs_warning'=>$acs['warning'] ?? null
            ];
        } finally {
            $api->close();
        }
    });

    $payload = $cached['data'];
    $payload['ok'] = true;
    $payload['stale'] = (bool)$cached['stale'];
    $payload['cache_age_seconds'] = (int)$cached['age_seconds'];
    if ($cached['warning']) $payload['warning'] = $cached['warning'];
    pppoe_json($payload);
} catch (Throwable $e) {
    if (isset($routerId) && $routerId > 0) {
        try { noc_set_router_status($pdo, $routerId, 'offline'); } catch (Throwable $ignored) {}
    }
    pppoe_json(['ok'=>false, 'error'=>$e->getMessage(), 'router_id'=>$routerId ?? 0], 502);
}
