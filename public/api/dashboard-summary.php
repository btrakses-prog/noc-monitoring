<?php
require dirname(__DIR__,2).'/app/api_bootstrap.php';
require BASE_PATH.'/app/RouterOsApi.php';
require BASE_PATH.'/app/GenieAcsClient.php';
require BASE_PATH.'/app/MonitoringCache.php';

function dashboard_json(array $payload, int $status=200): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function dashboard_rate_to_bps($value): int {
    $value = trim((string)$value);
    if ($value === '') return 0;
    if (is_numeric($value)) return max(0, (int)round((float)$value));
    if (preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*(bps|kbps|mbps|gbps)$/i', $value, $m)) {
        $factor = ['bps'=>1, 'kbps'=>1000, 'mbps'=>1000000, 'gbps'=>1000000000][strtolower($m[2])];
        return max(0, (int)round((float)$m[1] * $factor));
    }
    throw new RuntimeException('Format nilai throughput tidak dikenali: '.$value);
}

function dashboard_set_router_status(PDO $pdo, int $routerId, string $status): void {
    try {
        $pdo->prepare("UPDATE routers SET status=?, last_seen_at=IF(?='online',NOW(),last_seen_at) WHERE id=?")
            ->execute([$status, $status, $routerId]);
    } catch (Throwable $ignored) {}
}

function dashboard_count_only(RouterOsApi $api, string $command): int {
    $rows = $api->command($command, ['count-only'=>'']);
    $count = $rows[0]['ret'] ?? null;
    if ($count !== null && is_numeric($count)) return max(0, (int)$count);
    // Compatibility fallback for RouterOS builds that omit the ret attribute.
    return count($api->command($command, ['.proplist'=>'name']));
}

function dashboard_fetch_router_snapshot(array $router, string $interface, PDO $pdo): array {
    $api = new RouterOsApi((string)$router['host'], (int)($router['api_port'] ?: 8728), (int)$router['timeout_seconds']);
    try {
        $api->login((string)$router['username'], decrypt_secret($router['password_enc']));
        dashboard_set_router_status($pdo, (int)$router['id'], 'online');
        $snapshot = [
            'router_reached'=>true,
            'pppoe_online'=>0, 'pppoe_offline'=>0, 'hotspot_active'=>0,
            'pppoe_active_ok'=>false, 'pppoe_secret_ok'=>false, 'hotspot_ok'=>false,
            'traffic'=>['ok'=>false, 'rx_bps'=>0, 'tx_bps'=>0, 'interface'=>$interface],
            'warnings'=>[], 'sampled_at'=>date('Y-m-d H:i:s')
        ];

        $activeNames = [];
        try {
            // Request only usernames (not every PPP attribute) so offline matching stays exact.
            $activeRows = $api->command('/ppp/active/print', ['.proplist'=>'name']);
            foreach ($activeRows as $row) {
                $name = strtolower(trim((string)($row['name'] ?? '')));
                if ($name !== '') $activeNames[$name] = true;
            }
            $snapshot['pppoe_online'] = count($activeNames);
            $snapshot['pppoe_active_ok'] = true;
        } catch (Throwable $e) {
            $snapshot['warnings'][] = 'PPPoE online: '.$e->getMessage();
        }

        try {
            $secretRows = $api->command('/ppp/secret/print', ['.proplist'=>'name']);
            $secretNames = [];
            foreach ($secretRows as $row) {
                $name = strtolower(trim((string)($row['name'] ?? '')));
                if ($name !== '') $secretNames[$name] = true;
            }
            $snapshot['pppoe_offline'] = count(array_diff_key($secretNames, $activeNames));
            $snapshot['pppoe_secret_ok'] = true;
        } catch (Throwable $e) {
            $snapshot['warnings'][] = 'PPPoE offline: '.$e->getMessage();
        }

        try {
            $snapshot['hotspot_active'] = dashboard_count_only($api, '/ip/hotspot/active/print');
            $snapshot['hotspot_ok'] = true;
        } catch (Throwable $e) {
            $snapshot['warnings'][] = 'Hotspot: '.$e->getMessage();
        }

        if ($interface !== '') {
            try {
                // RouterOS monitor-traffic returns dynamic counters; do not use .proplist.
                $rows = $api->command('/interface/monitor-traffic', ['interface'=>$interface, 'once'=>'']);
                $row = $rows[0] ?? [];
                if (!$row || !array_key_exists('rx-bits-per-second', $row) || !array_key_exists('tx-bits-per-second', $row)) {
                    throw new RuntimeException('Respons monitor-traffic tidak berisi field RX/TX.');
                }
                $rx = dashboard_rate_to_bps($row['rx-bits-per-second']);
                $tx = dashboard_rate_to_bps($row['tx-bits-per-second']);
                $pdo->prepare('INSERT INTO traffic_samples(router_id,interface_name,rx_bps,tx_bps,sampled_at) VALUES(?,?,?,?,NOW())')
                    ->execute([(int)$router['id'], $interface, $rx, $tx]);
                $snapshot['traffic'] = ['ok'=>true, 'rx_bps'=>$rx, 'tx_bps'=>$tx, 'interface'=>$interface,
                    'raw_rx'=>(string)$row['rx-bits-per-second'], 'raw_tx'=>(string)$row['tx-bits-per-second']];
            } catch (Throwable $e) {
                $snapshot['traffic']['error'] = $e->getMessage();
                $snapshot['warnings'][] = 'Traffic '.$interface.': '.$e->getMessage();
            }
        }
        return $snapshot;
    } catch (Throwable $e) {
        dashboard_set_router_status($pdo, (int)$router['id'], 'offline');
        throw $e;
    } finally {
        $api->close();
    }
}

try {
    // Tables are created by the installer/schema migrations, never by a polling request.
    $routers = $pdo->query('SELECT id,name,host,api_port,timeout_seconds,username,password_enc,acs_server_id,status FROM routers ORDER BY name')->fetchAll();
    $knownRouterIds = [];
    foreach ($routers as $item) $knownRouterIds[(int)$item['id']] = true;

    $prefQuery = $pdo->prepare('SELECT router_id,interface_name,is_enabled FROM traffic_monitor_preferences WHERE user_id=?');
    $prefQuery->execute([(int)($_SESSION['user_id'] ?? 0)]);
    $preferences = [];
    $preferenceSources = [];
    $explicitPreferenceRouters = [];
    foreach ($prefQuery->fetchAll() as $pref) {
        $rid = (int)$pref['router_id'];
        $ifname = trim((string)$pref['interface_name']);
        if (isset($knownRouterIds[$rid])) $explicitPreferenceRouters[$rid] = true;
        if (isset($knownRouterIds[$rid]) && (int)$pref['is_enabled'] === 1 && $ifname !== '') {
            $preferences[$rid] = $ifname;
            $preferenceSources[$rid] = 'saved';
        }
    }

    // Fallback only to an interface that has already produced a valid sample.
    $lastSamples = $pdo->query("SELECT s.router_id,s.interface_name FROM traffic_samples s INNER JOIN (SELECT router_id,MAX(id) last_id FROM traffic_samples GROUP BY router_id) x ON x.last_id=s.id")->fetchAll();
    $fallbackCount = 0;
    foreach ($lastSamples as $sample) {
        $rid = (int)$sample['router_id'];
        $ifname = trim((string)$sample['interface_name']);
        if (isset($knownRouterIds[$rid]) && $ifname !== '' && !isset($preferences[$rid]) && !isset($explicitPreferenceRouters[$rid])) {
            $preferences[$rid] = $ifname;
            $preferenceSources[$rid] = 'last_sample';
            $fallbackCount++;
        }
    }

    $summary = ['pppoe_online'=>0, 'pppoe_offline'=>0, 'hotspot_active'=>0, 'onu_total'=>0];
    $coverage = [
        'routers_total'=>count($routers), 'routers_reached'=>0,
        'pppoe_complete'=>0, 'hotspot_complete'=>0,
        'traffic_selected'=>count($preferences),
        'traffic_configured'=>count(array_filter($preferenceSources, static fn($v)=>$v==='saved')),
        'traffic_fallback'=>$fallbackCount, 'traffic_reached'=>0,
        'acs_total'=>0, 'acs_reached'=>0, 'acs_stale'=>0
    ];
    $traffic = ['rx_bps'=>0, 'tx_bps'=>0, 'interface_count'=>0, 'router_count'=>0, 'results'=>[]];
    $warnings = [];

    foreach ($routers as $router) {
        $rid = (int)$router['id'];
        $interface = (string)($preferences[$rid] ?? '');
        $key = 'dashboard-router-'.$rid.'-'.substr(hash('sha256', $interface), 0, 10);
        try {
            // Refresh each router independently. A slow/offline router no longer blocks
            // the other routers' cached samples or causes duplicate API connections.
            $cached = noc_monitor_cached($key, 5, 60, static function () use ($router, $interface, $pdo): array {
                return dashboard_fetch_router_snapshot($router, $interface, $pdo);
            });
            $snap = $cached['data'];
            if (!empty($snap['router_reached'])) $coverage['routers_reached']++;
            if (!empty($snap['pppoe_active_ok']) && !empty($snap['pppoe_secret_ok'])) {
                $coverage['pppoe_complete']++;
                $summary['pppoe_online'] += (int)$snap['pppoe_online'];
                $summary['pppoe_offline'] += (int)$snap['pppoe_offline'];
            } else {
                $warnings[] = 'PPPoE '.$router['name'].': pembacaan belum lengkap.';
            }
            if (!empty($snap['hotspot_ok'])) {
                $coverage['hotspot_complete']++;
                $summary['hotspot_active'] += (int)$snap['hotspot_active'];
            }
            foreach (($snap['warnings'] ?? []) as $warning) $warnings[] = $router['name'].': '.$warning;
            if ($cached['stale']) $warnings[] = 'Data router '.$router['name'].' memakai cache lama ('.$cached['age_seconds'].' detik): '.($cached['warning'] ?? 'refresh tertunda');

            if ($interface !== '') {
                $t = $snap['traffic'] ?? [];
                if (!empty($t['ok'])) {
                    $traffic['rx_bps'] += (int)$t['rx_bps'];
                    $traffic['tx_bps'] += (int)$t['tx_bps'];
                    $traffic['interface_count']++;
                    $traffic['router_count']++;
                    $coverage['traffic_reached']++;
                } else {
                    $traffic['results'][] = ['router_id'=>$rid,'router_name'=>$router['name'],'interface'=>$interface,'ok'=>false,'error'=>$t['error'] ?? 'Traffic belum tersedia.'];
                }
                if (!empty($t['ok'])) $traffic['results'][] = ['router_id'=>$rid,'router_name'=>$router['name'],'interface'=>$interface,'ok'=>true,'rx_bps'=>(int)$t['rx_bps'],'tx_bps'=>(int)$t['tx_bps'],'source'=>$preferenceSources[$rid] ?? 'saved','stale'=>(bool)$cached['stale'],'cache_age_seconds'=>(int)$cached['age_seconds']];
            }
        } catch (Throwable $e) {
            dashboard_set_router_status($pdo, $rid, 'offline');
            $warnings[] = 'Router '.$router['name'].': '.$e->getMessage();
            if ($interface !== '') $traffic['results'][] = ['router_id'=>$rid,'router_name'=>$router['name'],'interface'=>$interface,'ok'=>false,'error'=>$e->getMessage()];
        }
    }

    // The dashboard needs only the device count. Use GenieACS projection=_id,
    // not the full TR-069 object trees used by the detailed PPPoE/ONT view.
    $acsServers = $pdo->query("SELECT DISTINCT g.* FROM genieacs_servers g INNER JOIN routers r ON r.acs_server_id=g.id WHERE g.is_active=1 ORDER BY g.id")->fetchAll();
    $coverage['acs_total'] = count($acsServers);
    foreach ($acsServers as $server) {
        try {
            $cached = noc_cached_genieacs_device_count($server, 60);
            $summary['onu_total'] += (int)($cached['data']['count'] ?? 0);
            $coverage['acs_reached']++;
            if ($cached['stale']) {
                $coverage['acs_stale']++;
                $warnings[] = 'GenieACS '.$server['name'].' memakai cache lama ('.$cached['age_seconds'].' detik).';
            }
        } catch (Throwable $e) {
            $warnings[] = 'GenieACS '.$server['name'].': '.$e->getMessage();
        }
    }

    $coverage['pppoe_complete_all'] = ($coverage['routers_total'] === 0) ? true : ($coverage['pppoe_complete'] === $coverage['routers_total']);
    $coverage['hotspot_complete_all'] = ($coverage['routers_total'] === 0) ? true : ($coverage['hotspot_complete'] === $coverage['routers_total']);
    $coverage['traffic_complete_all'] = ($coverage['traffic_selected'] === 0) ? false : ($coverage['traffic_reached'] === $coverage['traffic_selected']);
    $coverage['acs_complete_all'] = ($coverage['acs_total'] === 0) ? false : ($coverage['acs_reached'] === $coverage['acs_total']);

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
} catch (Throwable $e) {
    dashboard_json(['ok'=>false,'error'=>$e->getMessage()], 500);
}
