<?php
require dirname(__DIR__,2).'/app/api_bootstrap.php';
require BASE_PATH.'/app/RouterOsApi.php';
require BASE_PATH.'/app/MonitoringCache.php';
require BASE_PATH.'/app/AlarmService.php';
require BASE_PATH.'/app/PppoeMonitorService.php';

function pppoe_source_json(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

try {
    $routerId = (int)($_GET['router_id'] ?? 0);
    if ($routerId < 1) pppoe_source_json(['ok'=>false,'error'=>'Router ID tidak valid.'], 422);

    $q = $pdo->prepare('SELECT * FROM routers WHERE id=? LIMIT 1');
    $q->execute([$routerId]);
    $router = $q->fetch();
    if (!$router) pppoe_source_json(['ok'=>false,'error'=>'Router tidak ditemukan.'], 404);

    $result = noc_pppoe_load_snapshot($pdo, $router, ($_GET['force'] ?? '') === '1');
    $snapshot = $result['data'];
    $rows = noc_pppoe_build_rowsets($snapshot, $router);
    pppoe_source_json([
        'ok' => true,
        'router_id' => $routerId,
        'router_name' => (string)$router['name'],
        'active_count' => count($rows['active']),
        'offline_count' => count($rows['offline']),
        'sampled_at' => (string)($snapshot['sampled_at'] ?? ''),
        'stale' => (bool)$result['stale'],
        'cache_age_seconds' => (int)$result['age_seconds'],
        'warning' => $result['warning'] ?? null
    ]);
} catch (Throwable $e) {
    $routerId = (int)($_GET['router_id'] ?? 0);
    if ($routerId > 0) {
        try { noc_set_router_status($pdo, $routerId, 'offline'); } catch (Throwable $ignored) {}
    }
    pppoe_source_json(['ok'=>false,'router_id'=>$routerId,'error'=>$e->getMessage()], 502);
}
