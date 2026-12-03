<?php
require dirname(__DIR__,2).'/app/bootstrap.php';
require_login();
require BASE_PATH.'/app/RouterOsApi.php';
require BASE_PATH.'/app/AlarmService.php';
header('Content-Type: application/json; charset=utf-8');

function traffic_json(array $data, int $status = 200): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}
function traffic_rate_to_bps($value): int {
    $value = trim((string)$value);
    if ($value === '') return 0;
    if (is_numeric($value)) return max(0, (int)round((float)$value));
    if (preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*(bps|kbps|mbps|gbps)$/i', $value, $m)) {
        $multipliers = ['bps'=>1, 'kbps'=>1000, 'mbps'=>1000000, 'gbps'=>1000000000];
        return max(0, (int)round((float)$m[1] * $multipliers[strtolower($m[2])]));
    }
    throw new RuntimeException('Format nilai traffic RouterOS tidak dikenali: '.$value);
}
function traffic_ensure_tables(PDO $pdo): void {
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
}

try {
    $mode = (string)($_GET['mode'] ?? 'sample');
    if (in_array($mode, ['preferences','save_preference','aggregate'], true)) {
        traffic_ensure_tables($pdo);
    }

    if ($mode === 'preferences') {
        $q = $pdo->prepare('SELECT router_id,interface_name,is_enabled FROM traffic_monitor_preferences WHERE user_id=?');
        $q->execute([(int)$_SESSION['user_id']]);
        traffic_json(['ok'=>true,'preferences'=>$q->fetchAll()]);
    }

    if ($mode === 'save_preference') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            traffic_json(['ok'=>false,'error'=>'Metode request tidak diizinkan.'],405);
        }
        $payload = json_decode((string)file_get_contents('php://input'), true) ?: [];
        if (!hash_equals($_SESSION['csrf'] ?? '', (string)($payload['csrf'] ?? ''))) {
            traffic_json(['ok'=>false,'error'=>'Sesi keamanan kedaluwarsa. Muat ulang halaman.'],419);
        }
        $routerId = (int)($payload['router_id'] ?? 0);
        $interface = trim((string)($payload['interface'] ?? ''));
        $enabled = !empty($payload['enabled']) ? 1 : 0;
        $q = $pdo->prepare('SELECT id FROM routers WHERE id=? LIMIT 1');
        $q->execute([$routerId]);
        if (!$q->fetchColumn()) traffic_json(['ok'=>false,'error'=>'Router tidak ditemukan.'],404);
        if ($enabled && $interface === '') traffic_json(['ok'=>false,'error'=>'Pilih interface sebelum menyimpan.'],422);
        $q = $pdo->prepare('INSERT INTO traffic_monitor_preferences(user_id,router_id,interface_name,is_enabled)
            VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE interface_name=VALUES(interface_name),is_enabled=VALUES(is_enabled)');
        $q->execute([(int)$_SESSION['user_id'],$routerId,$interface,$enabled]);
        traffic_json(['ok'=>true,'message'=>'Pilihan monitoring berhasil disimpan.']);
    }

    /*
     * Server-side aggregation:
     * The browser submits every checked router/interface in one request.
     * The server samples them sequentially and sums only successful replies.
     */
    if ($mode === 'aggregate') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            traffic_json(['ok'=>false,'error'=>'Metode request tidak diizinkan.'],405);
        }
        $payload = json_decode((string)file_get_contents('php://input'), true) ?: [];
        if (!hash_equals($_SESSION['csrf'] ?? '', (string)($payload['csrf'] ?? ''))) {
            traffic_json(['ok'=>false,'error'=>'Sesi keamanan kedaluwarsa. Muat ulang halaman.'],419);
        }
        $selections = $payload['selections'] ?? [];
        if (!is_array($selections)) traffic_json(['ok'=>false,'error'=>'Format daftar router tidak valid.'],422);

        $totalRx = 0;
        $totalTx = 0;
        $success = 0;
        $results = [];
        $seen = [];

        foreach ($selections as $selection) {
            $routerId = (int)($selection['router_id'] ?? 0);
            $interface = trim((string)($selection['interface'] ?? ''));
            if ($routerId < 1 || $interface === '' || isset($seen[$routerId])) continue;
            $seen[$routerId] = true;

            $q = $pdo->prepare('SELECT id,name,host,api_port,timeout_seconds,username,password_enc FROM routers WHERE id=? LIMIT 1');
            $q->execute([$routerId]);
            $router = $q->fetch();
            if (!$router) {
                $results[] = ['router_id'=>$routerId,'ok'=>false,'error'=>'Router tidak ditemukan di database.'];
                continue;
            }

            $api = null;
            try {
                $api = new RouterOsApi((string)$router['host'], (int)($router['api_port'] ?: 8728), (int)$router['timeout_seconds']);
                $api->login((string)$router['username'], decrypt_secret($router['password_enc']));

                // Explicitly request one sample and the two rate fields.
                $rows = $api->command('/interface/monitor-traffic', [
                    'interface'=>$interface,
                    'once'=>'',
                    '.proplist'=>'name,rx-bits-per-second,tx-bits-per-second'
                ]);
                $row = $rows[0] ?? [];
                // Compatibility fallback for RouterOS builds that ignore .proplist for this command.
                if (!$row || !array_key_exists('rx-bits-per-second', $row) || !array_key_exists('tx-bits-per-second', $row)) {
                    $fallbackRows = $api->command('/interface/monitor-traffic', [
                        'interface'=>$interface,
                        'once'=>''
                    ]);
                    $fallbackRow = $fallbackRows[0] ?? [];
                    if ($fallbackRow) $row = $fallbackRow;
                }
                if (!$row) {
                    throw new RuntimeException('RouterOS mengembalikan sampel kosong untuk interface '.$interface.'. Periksa nama interface, API service, dan izin read/test.');
                }
                $hasRx = array_key_exists('rx-bits-per-second', $row);
                $hasTx = array_key_exists('tx-bits-per-second', $row);
                if (!$hasRx || !$hasTx) {
                    throw new RuntimeException('Balasan monitor-traffic tidak lengkap. Field diterima: '.implode(', ', array_keys($row)).'.');
                }
                $rx = traffic_rate_to_bps($row['rx-bits-per-second'] ?? 0);
                $tx = traffic_rate_to_bps($row['tx-bits-per-second'] ?? 0);

                $pdo->prepare('INSERT INTO traffic_samples(router_id,interface_name,rx_bps,tx_bps,sampled_at) VALUES(?,?,?,?,NOW())')
                    ->execute([$routerId,$interface,$rx,$tx]);
                try { noc_set_router_status($pdo,$routerId,'online'); } catch (Throwable $ignored) {}

                $totalRx += $rx;
                $totalTx += $tx;
                $success++;
                $results[] = [
                    'router_id'=>$routerId,'router_name'=>$router['name'],'interface'=>$interface,
                    'ok'=>true,'rx_bps'=>$rx,'tx_bps'=>$tx,
                    'raw_rx'=>(string)($row['rx-bits-per-second'] ?? ''),
                    'raw_tx'=>(string)($row['tx-bits-per-second'] ?? '')
                ];
            } catch (Throwable $e) {
                try { noc_set_router_status($pdo,$routerId,'offline'); } catch (Throwable $ignored) {}
                $results[] = ['router_id'=>$routerId,'router_name'=>$router['name'],'interface'=>$interface,'ok'=>false,'error'=>$e->getMessage()];
            } finally {
                if ($api instanceof RouterOsApi) $api->close();
            }
        }

        traffic_json([
            'ok'=>true,
            'total_rx_bps'=>$totalRx,
            'total_tx_bps'=>$totalTx,
            'successful_routers'=>$success,
            'selected_routers'=>count($seen),
            'sampled_at'=>date('Y-m-d H:i:s'),
            'results'=>$results
        ]);
    }

    // Individual API modes are retained for backward compatibility.
    $routerId = (int)($_GET['router_id'] ?? 0);
    $q = $pdo->prepare('SELECT * FROM routers WHERE id=? LIMIT 1');
    $q->execute([$routerId]);
    $router = $q->fetch();
    if (!$router) traffic_json(['ok'=>false,'error'=>'Router tidak ditemukan.'],404);

    $api = new RouterOsApi((string)$router['host'], (int)($router['api_port'] ?: 8728), (int)$router['timeout_seconds']);
    try {
        $api->login((string)$router['username'], decrypt_secret($router['password_enc']));
        if ($mode === 'interfaces') {
            $items = $api->command('/interface/print',['.proplist'=>'name,type,running,disabled']);
            $interfaces = [];
            foreach ($items as $item) {
                if (!empty($item['name']) && ($item['disabled'] ?? 'false') !== 'true') {
                    $interfaces[] = ['name'=>$item['name'],'type'=>$item['type'] ?? '', 'running'=>($item['running'] ?? 'false') === 'true'];
                }
            }
            try { noc_set_router_status($pdo,$routerId,'online'); } catch (Throwable $ignored) {}
            traffic_json(['ok'=>true,'interfaces'=>$interfaces]);
        }

        $interface = trim((string)($_GET['interface'] ?? ''));
        if ($interface === '') traffic_json(['ok'=>false,'error'=>'Pilih interface terlebih dahulu.'],422);
        // For monitor-traffic, issue the command without .proplist first.
        // RouterOS returns one !re row containing dynamic RX/TX counters.
        $rows = $api->command('/interface/monitor-traffic', [
            'interface'=>$interface,
            'once'=>''
        ]);
        $row = $rows[0] ?? [];

        if (!$row) {
            throw new RuntimeException(
                'RouterOS tidak mengembalikan baris monitor-traffic untuk '.$interface.
                '. API berhasil login, tetapi perintah monitoring tidak menghasilkan data.'
            );
        }

        $rxKey = 'rx-bits-per-second';
        $txKey = 'tx-bits-per-second';
        if (!array_key_exists($rxKey, $row) || !array_key_exists($txKey, $row)) {
            throw new RuntimeException(
                'Field RX/TX tidak ada pada respons monitor-traffic. Field yang diterima: '.
                implode(', ', array_keys($row)).
                '. Periksa versi RouterOS dan hak akses API read.'
            );
        }

        $rawRx = (string)$row[$rxKey];
        $rawTx = (string)$row[$txKey];
        $rx = traffic_rate_to_bps($rawRx);
        $tx = traffic_rate_to_bps($rawTx);

        $pdo->prepare('INSERT INTO traffic_samples(router_id,interface_name,rx_bps,tx_bps,sampled_at) VALUES(?,?,?,?,NOW())')
            ->execute([$routerId,$interface,$rx,$tx]);
        try { noc_set_router_status($pdo,$routerId,'online'); } catch (Throwable $ignored) {}

        traffic_json([
            'ok'=>true,
            'router'=>$router['name'],
            'interface'=>$interface,
            'rx_bps'=>$rx,
            'tx_bps'=>$tx,
            'raw_rx'=>$rawRx,
            'raw_tx'=>$rawTx,
            'response_fields'=>array_keys($row),
            'sampled_at'=>date('Y-m-d H:i:s')
        ]);
    } finally {
        $api->close();
    }
} catch (Throwable $e) {
    traffic_json(['ok'=>false,'error'=>$e->getMessage()],500);
}
