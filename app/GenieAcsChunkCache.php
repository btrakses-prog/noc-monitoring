<?php
declare(strict_types=1);

require_once __DIR__ . '/MonitoringCache.php';
require_once __DIR__ . '/GenieAcsClient.php';

/**
 * Small, independent GenieACS inventory chunks.
 *
 * The visible page still contains 20/50/100 devices. To avoid refetching every
 * page separately, two 20-row pages share one 40-device chunk; 50/100-row views
 * use 100-device chunks. Every server + filter + chunk has its own cache file
 * and lock, so a slow chunk does not block other chunks or ACS servers.
 */
function noc_genieacs_chunk_projection(): array {
    // Empty by design. The proven legacy integration fetched complete device
    // documents successfully. We retain bounded limit/skip batches instead of
    // requesting a broad multi-branch projection that caused compatibility issues.
    return [];
}

function noc_genieacs_chunk_size(int $perPage): int {
    return $perPage === 20 ? 40 : 100;
}

/** Remove only expired NOC GenieACS chunk files; never touches other cache data. */
function noc_genieacs_prune_expired_chunks(int $maxAgeSeconds = 86400): void {
    $dir = BASE_PATH . '/storage/cache';
    if (!is_dir($dir)) return;

    $marker = $dir . '/acs-chunk-prune.stamp';
    if (is_file($marker) && (time() - (int)@filemtime($marker)) < 3600) return;

    $lock = @fopen($dir . '/acs-chunk-prune.lock', 'c');
    if ($lock === false) return;
    if (!@flock($lock, LOCK_EX | LOCK_NB)) {
        @fclose($lock);
        return;
    }
    try {
        if (is_file($marker) && (time() - (int)@filemtime($marker)) < 3600) return;
        $now = time();
        $expired = array_merge(
            glob($dir . '/acs-chunk-*.json') ?: [],
            glob($dir . '/acs-page-*.json') ?: [] // obsolete v1.2.13 per-page cache
        );
        foreach ($expired as $file) {
            $mtime = (int)@filemtime($file);
            if ($mtime <= 0 || ($now - $mtime) <= $maxAgeSeconds) continue;
            // Never remove a cache file while another request is refreshing it.
            $chunkLock = @fopen($file . '.lock', 'c');
            if ($chunkLock === false) continue;
            if (@flock($chunkLock, LOCK_EX | LOCK_NB)) {
                $mtime = (int)@filemtime($file);
                if ($mtime > 0 && ($now - $mtime) > $maxAgeSeconds) @unlink($file);
                @flock($chunkLock, LOCK_UN);
            }
            @fclose($chunkLock);
        }
        @touch($marker);
    } finally {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}

/**
 * Return one UI page backed by a small cached chunk.
 * $fetcher is an optional test seam; production callers leave it null.
 */
function noc_genieacs_cached_device_page(
    array $server,
    ?array $query,
    int $page,
    int $perPage,
    bool $force = false,
    ?callable $fetcher = null
): array {
    $serverId = (int)($server['id'] ?? 0);
    if ($serverId < 1) throw new RuntimeException('ID server GenieACS tidak valid.');

    $page = max(1, $page);
    $perPage = in_array($perPage, [20, 50, 100], true) ? $perPage : 20;
    $chunkSize = noc_genieacs_chunk_size($perPage);
    $absoluteOffset = ($page - 1) * $perPage;
    $chunkIndex = intdiv($absoluteOffset, $chunkSize);
    $offsetInChunk = $absoluteOffset - ($chunkIndex * $chunkSize);
    $chunkOffset = $chunkIndex * $chunkSize;

    $queryJson = json_encode($query ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($queryJson)) $queryJson = '[]';
    $cacheHash = substr(hash('sha256', 'inventory-chunk-v2|' . $queryJson . '|' . $chunkSize . '|' . $chunkIndex), 0, 28);
    $cacheKey = 'acs-chunk-' . $serverId . '-' . $cacheHash;

    noc_genieacs_prune_expired_chunks();

    $cache = noc_monitor_cached($cacheKey, $force ? -1 : 55, 600, static function () use (
        $server, $query, $chunkSize, $chunkOffset, $fetcher, $chunkIndex
    ): array {
        // Compatibility mode based on the previously proven NOC project:
        // query={} and full device documents, but only one bounded chunk at a time.
        // The former wide projection/sort request was the point of divergence.
        // Limit/skip still bound each response to a small number of ONTs.
        $projection = [];
        $sort = [];
        if ($fetcher !== null) {
            $raw = $fetcher($query, $projection, $chunkSize + 1, $chunkOffset, $sort);
        } else {
            $client = new GenieAcsClient($server, 20);
            $raw = $client->devices($query, null, $chunkSize + 1, $chunkOffset, null);
        }
        if (!is_array($raw)) throw new RuntimeException('Respons GenieACS untuk cache chunk bukan daftar perangkat.');

        $hasMoreAfterChunk = count($raw) > $chunkSize;
        if ($hasMoreAfterChunk) array_pop($raw); // sentinel row; never stored in the chunk

        $items = [];
        foreach ($raw as $device) {
            if (!is_array($device)) continue;
            $item = GenieAcsClient::extractDevice($device);
            $item['tags'] = array_values(array_filter((array)($device['_tags'] ?? []), 'is_string'));
            $items[] = $item;
        }

        return [
            'items' => $items,
            'has_more_after_chunk' => $hasMoreAfterChunk,
            'chunk_size' => $chunkSize,
            'chunk_index' => $chunkIndex,
            'fetched_at' => date('Y-m-d H:i:s')
        ];
    });

    $chunkData = (array)($cache['data'] ?? []);
    $chunkItems = (array)($chunkData['items'] ?? []);
    $pageItems = array_slice($chunkItems, $offsetInChunk, $perPage);
    $pageEnd = $offsetInChunk + $perPage;

    if (count($chunkItems) > $pageEnd) {
        $hasMore = true;
    } elseif (count($chunkItems) < $chunkSize) {
        // A partial chunk is the end of the filtered result set.
        $hasMore = false;
    } else {
        $hasMore = (bool)($chunkData['has_more_after_chunk'] ?? false);
    }

    return [
        'data' => [
            'items' => $pageItems,
            'has_more' => $hasMore,
            'chunk_size' => (int)($chunkData['chunk_size'] ?? $chunkSize),
            'chunk_index' => (int)($chunkData['chunk_index'] ?? $chunkIndex),
            'fetched_at' => (string)($chunkData['fetched_at'] ?? '')
        ],
        'stale' => (bool)($cache['stale'] ?? false),
        'age_seconds' => (int)($cache['age_seconds'] ?? 0),
        'warning' => $cache['warning'] ?? null,
        'chunk_size' => $chunkSize,
        'chunk_number' => $chunkIndex + 1,
        'offset_in_chunk' => $offsetInChunk
    ];
}
