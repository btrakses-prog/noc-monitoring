<?php
declare(strict_types=1);

/**
 * File cache with non-blocking per-key refresh locks and stale-if-error behavior.
 * Prevents concurrent AJAX requests from flooding the same router/ACS endpoint.
 */
function noc_monitor_cache_path(string $key): string {
    $dir = BASE_PATH . '/storage/cache';
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
        throw new RuntimeException('Direktori cache tidak dapat dibuat. Periksa izin tulis storage/cache.');
    }
    $safe = preg_replace('/[^a-zA-Z0-9_.-]/', '_', $key);
    return $dir . '/' . $safe . '.json';
}

function noc_monitor_cache_read(string $file): ?array {
    if (!is_file($file)) return null;
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') return null;
    $data = json_decode($raw, true);
    if (!is_array($data)) return null;
    return ['data'=>$data, 'age_seconds'=>max(0, time() - (int)@filemtime($file))];
}

function noc_monitor_cached(string $key, int $ttlSeconds, int $maxStaleSeconds, callable $loader): array {
    $file = noc_monitor_cache_path($key);
    $old = noc_monitor_cache_read($file);
    if ($old !== null && $old['age_seconds'] <= $ttlSeconds) {
        return ['data'=>$old['data'], 'stale'=>false, 'age_seconds'=>$old['age_seconds'], 'warning'=>null];
    }

    $lock = @fopen($file . '.lock', 'c');
    if ($lock !== false && @flock($lock, LOCK_EX | LOCK_NB)) {
        try {
            // Another request may have refreshed while this request opened the lock.
            $old = noc_monitor_cache_read($file);
            if ($old !== null && $old['age_seconds'] <= $ttlSeconds) {
                return ['data'=>$old['data'], 'stale'=>false, 'age_seconds'=>$old['age_seconds'], 'warning'=>null];
            }
            try {
                $data = $loader();
                if (!is_array($data)) throw new RuntimeException('Loader cache mengembalikan format data yang tidak valid.');
                $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
                if (!is_string($json)) throw new RuntimeException('Gagal mengubah data monitoring menjadi JSON.');
                $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
                if (@file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $file)) {
                    @unlink($tmp);
                    throw new RuntimeException('Gagal menyimpan cache monitoring. Periksa izin tulis storage/cache.');
                }
                return ['data'=>$data, 'stale'=>false, 'age_seconds'=>0, 'warning'=>null];
            } catch (Throwable $error) {
                if ($old !== null && $old['age_seconds'] <= $maxStaleSeconds) {
                    return ['data'=>$old['data'], 'stale'=>true, 'age_seconds'=>$old['age_seconds'], 'warning'=>$error->getMessage()];
                }
                throw $error;
            }
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }
    if (is_resource($lock)) @fclose($lock);

    // If another request is refreshing, briefly wait for its first snapshot.
    for ($i = 0; $i < 8; $i++) {
        usleep(125000);
        $fresh = noc_monitor_cache_read($file);
        if ($fresh !== null && $fresh['age_seconds'] <= $ttlSeconds) {
            return ['data'=>$fresh['data'], 'stale'=>false, 'age_seconds'=>$fresh['age_seconds'], 'warning'=>null];
        }
    }
    $old = noc_monitor_cache_read($file);
    if ($old !== null && $old['age_seconds'] <= $maxStaleSeconds) {
        return ['data'=>$old['data'], 'stale'=>true, 'age_seconds'=>$old['age_seconds'], 'warning'=>'Pembaruan sedang dilakukan oleh request lain.'];
    }
    throw new RuntimeException('Data sedang diperbarui oleh request lain. Coba refresh kembali beberapa saat lagi.');
}

function noc_cached_genieacs_devices(array $server, int $ttlSeconds = 60): array {
    require_once BASE_PATH . '/app/GenieAcsClient.php';
    $id = (int)($server['id'] ?? 0);
    if ($id < 1) throw new RuntimeException('ID server GenieACS tidak valid.');
    return noc_monitor_cached('acs-devices-legacy-map-v2-' . $id, $ttlSeconds, 600, static function () use ($server): array {
        $client = new GenieAcsClient($server, 20);
        return $client->deviceInventory();
    });
}

function noc_cached_genieacs_device_count(array $server, int $ttlSeconds = 60): array {
    require_once BASE_PATH . '/app/GenieAcsClient.php';
    $id = (int)($server['id'] ?? 0);
    if ($id < 1) throw new RuntimeException('ID server GenieACS tidak valid.');
    return noc_monitor_cached('acs-count-' . $id, $ttlSeconds, 600, static function () use ($server): array {
        $client = new GenieAcsClient($server, 15);
        return ['count'=>$client->countDevices()];
    });
}

function noc_cached_genieacs_index(array $server, int $ttlSeconds = 60): array {
    require_once BASE_PATH . '/app/GenieAcsClient.php';
    $id = (int)($server['id'] ?? 0);
    if ($id < 1) throw new RuntimeException('ID server GenieACS tidak valid.');
    return noc_monitor_cached('acs-index-legacy-map-v2-' . $id, $ttlSeconds, 600, static function () use ($server): array {
        $devices = noc_cached_genieacs_devices($server, 60);
        return [
            'index'=>GenieAcsClient::indexByPppUsername($devices['data']),
            'devices_stale'=>(bool)$devices['stale'],
            'devices_cache_age'=>(int)$devices['age_seconds'],
            'devices_warning'=>$devices['warning']
        ];
    });
}
