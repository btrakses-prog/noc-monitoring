<?php
require dirname(__DIR__,2).'/app/api_bootstrap.php';
require BASE_PATH.'/app/MonitoringCache.php';
require BASE_PATH.'/app/PppoeMonitorService.php';

function pppoe_list_json(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

try {
    $mode = (($_GET['mode'] ?? 'online') === 'offline') ? 'offline' : 'online';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = (int)($_GET['per_page'] ?? 20);
    if (!in_array($perPage, [20, 50, 100], true)) $perPage = 20;
    $routerFilter = max(0, (int)($_GET['router_id'] ?? 0));
    $search = trim((string)($_GET['q'] ?? ''));
    if (function_exists('mb_substr')) $search = mb_substr($search, 0, 100, 'UTF-8'); else $search = substr($search, 0, 100);
    $needle = function_exists('mb_strtolower') ? mb_strtolower($search, 'UTF-8') : strtolower($search);

    if ($routerFilter > 0) {
        $q = $pdo->prepare('SELECT id,name FROM routers WHERE id=? ORDER BY name');
        $q->execute([$routerFilter]);
        $routers = $q->fetchAll();
    } else {
        $routers = $pdo->query('SELECT id,name FROM routers ORDER BY name')->fetchAll();
    }

    $allRows = [];
    $counts = ['online'=>0, 'offline'=>0];
    $connected = 0;
    $errors = [];
    $staleRouters = [];
    $updatedAt = null;
    foreach ($routers as $router) {
        $routerId = (int)$router['id'];
        $file = noc_monitor_cache_path(noc_pppoe_cache_key($routerId));
        $cached = noc_monitor_cache_read($file);
        if ($cached === null || $cached['age_seconds'] > 120) {
            $errors[] = (string)$router['name'] . ': snapshot belum tersedia; tunggu refresh router.';
            continue;
        }
        $snapshot = $cached['data'];
        $rowsets = noc_pppoe_build_rowsets($snapshot, $router);
        $counts['online'] += count($rowsets['active']);
        $counts['offline'] += count($rowsets['offline']);
        if ($cached['age_seconds'] <= 8) $connected++;
        if ($cached['age_seconds'] > 8) $staleRouters[] = (string)$router['name'];
        $stamp = (string)($snapshot['sampled_at'] ?? '');
        if ($stamp !== '' && ($updatedAt === null || $stamp > $updatedAt)) $updatedAt = $stamp;
        $chosen = $mode === 'online' ? $rowsets['active'] : $rowsets['offline'];
        foreach ($chosen as $row) {
            $row['_stale'] = $cached['age_seconds'] > 8;
            $row['_cache_age_seconds'] = (int)$cached['age_seconds'];
            $allRows[] = $row;
        }
    }

    $filtered = $allRows;
    if ($needle !== '') {
        $filtered = array_values(array_filter($allRows, static function (array $row) use ($needle): bool {
            $haystack = implode(' ', array_map(static fn($v) => is_scalar($v) ? (string)$v : '', $row));
            $haystack = function_exists('mb_strtolower') ? mb_strtolower($haystack, 'UTF-8') : strtolower($haystack);
            return strpos($haystack, $needle) !== false;
        }));
    }

    $total = count($filtered);
    $pages = max(1, (int)ceil($total / $perPage));
    if ($page > $pages) $page = $pages;
    $offset = ($page - 1) * $perPage;
    $items = array_slice($filtered, $offset, $perPage);

    pppoe_list_json([
        'ok' => true,
        'mode' => $mode,
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'pages' => $pages,
        'counts' => $counts,
        'routers_total' => count($routers),
        'routers_connected' => $connected,
        'updated_at' => $updatedAt,
        'errors' => $errors,
        'stale_routers' => $staleRouters
    ]);
} catch (Throwable $e) {
    error_log('[NOC PPPoE pagination] ' . $e->getMessage());
    pppoe_list_json(['ok'=>false,'error'=>$e->getMessage()], 500);
}
