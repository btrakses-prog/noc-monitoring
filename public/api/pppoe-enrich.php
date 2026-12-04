<?php
require dirname(__DIR__,2).'/app/api_bootstrap.php';
require BASE_PATH.'/app/GenieAcsClient.php';
require BASE_PATH.'/app/MonitoringCache.php';

function pppoe_enrich_json(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

try {
    $routerId = (int)($_POST['router_id'] ?? $_GET['router_id'] ?? 0);
    if ($routerId < 1) pppoe_enrich_json(['ok'=>false,'error'=>'Router ID tidak valid.'], 422);
    $usernames = $_POST['usernames'] ?? $_GET['usernames'] ?? [];
    if (is_string($usernames)) $usernames = explode(',', $usernames);
    if (!is_array($usernames)) $usernames = [];
    $usernames = array_values(array_unique(array_filter(array_map(static fn($v)=>trim((string)$v), $usernames), static fn($v)=>$v!=='')));
    $usernames = array_slice($usernames, 0, 20);
    if (!$usernames) pppoe_enrich_json(['ok'=>true,'items'=>[],'stale'=>false]);

    $q = $pdo->prepare('SELECT acs_server_id FROM routers WHERE id=? LIMIT 1');
    $q->execute([$routerId]);
    $router = $q->fetch();
    if (!$router || empty($router['acs_server_id'])) pppoe_enrich_json(['ok'=>true,'items'=>[],'matched_count'=>0,'requested_count'=>count($usernames),'status'=>'Router belum terhubung ke GenieACS.']);

    $q = $pdo->prepare('SELECT * FROM genieacs_servers WHERE id=? AND is_active=1 LIMIT 1');
    $q->execute([(int)$router['acs_server_id']]);
    $server = $q->fetch();
    if (!$server) pppoe_enrich_json(['ok'=>true,'items'=>[],'matched_count'=>0,'requested_count'=>count($usernames),'status'=>'Server GenieACS tidak ditemukan atau nonaktif.']);

    $cached = noc_cached_genieacs_index($server, 60);
    $index = (array)($cached['data']['index'] ?? []);
    $items = [];
    $matched = 0;
    foreach ($usernames as $username) {
        $matchKey = GenieAcsClient::normalizePppUsername($username);
        $found = $index[$matchKey] ?? null;
        if (is_array($found)) $matched++;
        $items[$username] = [
            'ont_serial' => is_array($found) ? (string)($found['serial_number'] ?? '') : '',
            'ont_manufacturer' => is_array($found) ? (string)($found['manufacturer'] ?? '') : '',
            'ont_model' => is_array($found) ? (string)($found['model'] ?? ($found['product_class'] ?? '')) : '',
            'rx_power' => is_array($found) ? ($found['rx_power'] ?? null) : null,
            'rx_path' => is_array($found) ? (string)($found['rx_path'] ?? '') : '',
            'acs_found' => is_array($found)
        ];
    }
    $indexEntries = count($index);
    $matchStatus = $matched === count($usernames)
        ? 'Semua username PPP cocok dengan GenieACS.'
        : ($matched > 0
            ? 'Sebagian username PPP cocok dengan GenieACS.'
            : 'Belum ada username PPP yang cocok. Periksa VirtualParameters.pppUsername / WANPPPConnection.Username pada perangkat.');
    pppoe_enrich_json([
        'ok'=>true,
        'items'=>$items,
        'matched_count'=>$matched,
        'requested_count'=>count($usernames),
        'index_entries'=>$indexEntries,
        'status'=>$matchStatus,
        'stale'=>(bool)$cached['stale'],
        'cache_age_seconds'=>(int)$cached['age_seconds'],
        'warning'=>$cached['warning'] ?? null
    ]);
} catch (Throwable $e) {
    pppoe_enrich_json(['ok'=>false,'error'=>$e->getMessage()], 502);
}
