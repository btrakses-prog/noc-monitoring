<?php
declare(strict_types=1);

/**
 * Shared PPPoE snapshot service. RouterOS polling is cached independently from
 * page rendering, so pagination/search requests never reconnect to the router.
 */
function noc_pppoe_cache_key(int $routerId): string {
    return 'pppoe-raw-' . $routerId;
}

function noc_pppoe_load_snapshot(PDO $pdo, array $router, bool $force = false): array {
    $routerId = (int)($router['id'] ?? 0);
    if ($routerId < 1) throw new RuntimeException('Router ID tidak valid.');

    $ttl = $force ? -1 : 8;
    return noc_monitor_cached(noc_pppoe_cache_key($routerId), $ttl, 120, static function () use ($pdo, $router, $routerId): array {
        $api = new RouterOsApi(
            (string)$router['host'],
            (int)($router['api_port'] ?: 8728),
            (int)($router['timeout_seconds'] ?? 5)
        );
        try {
            $api->login((string)$router['username'], decrypt_secret($router['password_enc'] ?? ''));
            $activeRows = $api->command('/ppp/active/print', [
                '.proplist' => 'name,address,caller-id,uptime,service'
            ]);
            $secretRows = $api->command('/ppp/secret/print', [
                '.proplist' => 'name,profile,service,disabled,last-logged-out,last-caller-id,comment'
            ]);
            try { noc_set_router_status($pdo, $routerId, 'online'); } catch (Throwable $ignored) {}

            return [
                'router_id' => $routerId,
                'router_name' => (string)($router['name'] ?? ('Router ' . $routerId)),
                'active_rows' => array_values($activeRows),
                'secret_rows' => array_values($secretRows),
                'sampled_at' => date('Y-m-d H:i:s')
            ];
        } finally {
            $api->close();
        }
    });
}

function noc_pppoe_build_rowsets(array $snapshot, array $router): array {
    $routerId = (int)($router['id'] ?? $snapshot['router_id'] ?? 0);
    $routerName = (string)($router['name'] ?? $snapshot['router_name'] ?? ('Router ' . $routerId));
    $activeRows = (array)($snapshot['active_rows'] ?? []);
    $secretRows = (array)($snapshot['secret_rows'] ?? []);

    $active = [];
    $activeNames = [];
    foreach ($activeRows as $row) {
        if (!is_array($row)) continue;
        $username = trim((string)($row['name'] ?? ''));
        if ($username === '') continue;
        $activeNames[strtolower($username)] = true;
        $active[] = [
            'router_id' => $routerId,
            'router_name' => $routerName,
            'username' => $username,
            'ip_address' => (string)($row['address'] ?? ''),
            'caller_id' => (string)($row['caller-id'] ?? ''),
            'uptime' => (string)($row['uptime'] ?? ''),
            'service' => (string)($row['service'] ?? ''),
            'ont_serial' => '',
            'ont_manufacturer' => '',
            'ont_model' => '',
            'rx_power' => null,
            'rx_path' => '',
            'acs_found' => false
        ];
    }

    $offline = [];
    foreach ($secretRows as $row) {
        if (!is_array($row)) continue;
        $username = trim((string)($row['name'] ?? ''));
        if ($username === '' || isset($activeNames[strtolower($username)])) continue;
        $disabled = strtolower((string)($row['disabled'] ?? 'false')) === 'true';
        $offline[] = [
            'router_id' => $routerId,
            'router_name' => $routerName,
            'username' => $username,
            'profile' => (string)($row['profile'] ?? ''),
            'service' => (string)($row['service'] ?? ''),
            'disabled' => $disabled,
            'last_logged_out' => (string)($row['last-logged-out'] ?? ''),
            'last_caller_id' => (string)($row['last-caller-id'] ?? ''),
            'comment' => (string)($row['comment'] ?? '')
        ];
    }

    return ['active' => $active, 'offline' => $offline];
}
