<?php
declare(strict_types=1);

final class GenieAcsClient {
    private string $baseUrl;
    private string $apiPath;
    private ?string $username;
    private ?string $password;
    private int $timeout;

    public function __construct(array $server, int $timeout=15) {
        $this->baseUrl=rtrim((string)($server['base_url']??''),'/');
        $this->apiPath='/'.ltrim((string)($server['api_path']?:'/devices/'),'/');
        if(!str_ends_with($this->apiPath,'/')) $this->apiPath.='/';
        $this->username=trim((string)($server['username']??'')) ?: null;
        $this->password=!empty($server['password_enc']) ? decrypt_secret($server['password_enc']) : null;
        $this->timeout=max(3,min(30,$timeout));
        if($this->baseUrl==='') throw new RuntimeException('Base URL GenieACS belum diisi.');
    }

    /**
     * Read GenieACS NBI using the same compatible HTTP flow as the proven
     * standalone NOC project: explicit query={} and PHP stream transport first.
     * Some NBI/reverse-proxy combinations behaved differently with the former
     * cURL + multi-field projection request. cURL remains a fallback when PHP
     * URL streams are disabled by hosting policy.
     */
    private function getJson(string $path, array $query=[]): array {
        $url=$this->baseUrl.'/'.ltrim($path,'/');
        if($query) $url.='?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);

        $headers=[
            'Accept: application/json',
            'User-Agent: NOC-Monitor-GenieACS/1.2.16'
        ];
        if($this->username!==null) {
            $headers[]='Authorization: Basic '.base64_encode($this->username.':'.($this->password??''));
        }

        $body=false;
        $status=0;
        $transportError='';

        // Match the known-working project's file_get_contents() transport.
        $context=stream_context_create([
            'http'=>[
                'method'=>'GET',
                'header'=>implode("\r\n",$headers)."\r\n",
                'timeout'=>$this->timeout,
                'ignore_errors'=>true,
                'follow_location'=>1,
                'max_redirects'=>4
            ]
        ]);
        $body=@file_get_contents($url,false,$context);
        foreach(($http_response_header??[]) as $header) {
            if(preg_match('/^HTTP\/\S+\s+(\d+)/i',$header,$match)) {
                $status=(int)$match[1];
            }
        }

        // Fallback for installations where allow_url_fopen is disabled.
        if($body===false && function_exists('curl_init')) {
            $ch=curl_init($url);
            curl_setopt_array($ch,[
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>min(5,$this->timeout),
                CURLOPT_TIMEOUT=>$this->timeout,
                CURLOPT_HTTPHEADER=>$headers,
                CURLOPT_FOLLOWLOCATION=>true,
                CURLOPT_MAXREDIRS=>4,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2
            ]);
            $curlBody=curl_exec($ch);
            $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
            $transportError=curl_error($ch);
            curl_close($ch);
            if($curlBody!==false) $body=$curlBody;
        }

        if($body===false) {
            $detail=$transportError!==''?$transportError:'PHP stream tidak dapat membuka URL NBI (periksa allow_url_fopen, DNS, dan jaringan container).';
            throw new RuntimeException('Koneksi GenieACS gagal: '.$detail);
        }

        if($status<200||$status>=300) {
            $reason=match($status) {
                401,403=>'Autentikasi atau izin NBI ditolak.',
                404=>'Endpoint NBI tidak ditemukan. Periksa Base URL dan API Path (umumnya /devices/).',
                500=>'GenieACS NBI mengembalikan kesalahan internal.',
                default=>'Periksa endpoint, port NBI, serta firewall.'
            };
            // Log a short, bounded response sample to make upstream 500 errors diagnosable.
            $sample=trim(preg_replace('/\s+/',' ',substr((string)$body,0,600)));
            if($sample!=='') error_log('[NOC GenieACS NBI HTTP '.$status.'] '.$sample);
            throw new RuntimeException("GenieACS HTTP {$status}. {$reason}");
        }

        $decoded=json_decode((string)$body,true);
        if(!is_array($decoded)) {
            $sample=trim(preg_replace('/\s+/',' ',substr((string)$body,0,300)));
            error_log('[NOC GenieACS NBI] Invalid JSON response: '.$sample);
            throw new RuntimeException('Respons GenieACS bukan JSON yang valid.');
        }
        return (array_values($decoded)===$decoded)?$decoded:[$decoded];
    }

    /**
     * GET /devices/?query=...&projection=...
     * GenieACS NBI supports MongoDB-style query and comma-separated projection.
     */
    public function devices(?array $query=null, ?array $projection=null, int $limit=0, int $skip=0, ?array $sort=null): array {
        $params=[];
        $params['query']=json_encode($query ?? new stdClass(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($projection) $params['projection']=implode(',',array_values(array_unique($projection)));
        if($sort) $params['sort']=json_encode($sort,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($limit>0) $params['limit']=(string)max(1,min(1000,$limit));
        if($skip>0) $params['skip']=(string)$skip;
        return $this->getJson($this->apiPath,$params);
    }

    /**
     * Load a lightweight ONT inventory in pages. A full GenieACS device document
     * can contain hundreds of KB of TR-069 parameters; loading every full tree
     * in one response can exhaust PHP memory on larger deployments.
     */
    public function deviceInventory(int $pageSize=100, int $maxDevices=50000): array {
        // Use the same full-document, query={} retrieval as the earlier working NOC project.
        // Retrieve only 100 devices per NBI call to keep each response bounded.
        $pageSize=max(25,min(250,$pageSize));
        $maxDevices=max($pageSize,min(50000,$maxDevices));
        $result=[];
        for($skip=0; $skip<$maxDevices; $skip+=$pageSize) {
            $batch=$this->devices(null,null,$pageSize,$skip,null);
            foreach($batch as $raw) {
                if(!is_array($raw)) continue;
                $item=self::extractDevice($raw);
                $item['tags']=array_values(array_filter((array)($raw['_tags']??[]),'is_string'));
                $result[]=$item;
            }
            if(count($batch)<$pageSize) return $result;
        }
        // There may be more than maxDevices; fail clearly rather than silently
        // report a partial inventory as if it were complete.
        $next=$this->devices(null,['_id'],$pageSize,$maxDevices);
        if(count($next)>0) throw new RuntimeException('Jumlah ONT melebihi batas aman pemuatan 50.000 perangkat. Persempit inventaris atau naikkan batas melalui pengaturan server.');
        return $result;
    }

    public function countDevices(?array $query=null, int $pageSize=1000): int {
        // Count only lightweight IDs and paginate; never fetch full parameter trees.
        $total=0;
        $pageSize=max(100,min(1000,$pageSize));
        $baseQuery=$query ?? [];
        if($baseQuery===[]) {
            $baseQuery=['_id'=>['$exists'=>true]];
        } elseif(!array_key_exists('_id',$baseQuery)) {
            $baseQuery=['$and'=>[$baseQuery,['_id'=>['$exists'=>true]]]];
        }
        for($skip=0; $skip<1000000; $skip+=$pageSize) {
            $batch=$this->devices($baseQuery,['_id'],$pageSize,$skip,['_id'=>1]);
            $total+=count($batch);
            if(count($batch)<$pageSize) return $total;
        }
        throw new RuntimeException('Penghitungan perangkat melebihi batas aman 1.000.000 perangkat.');
    }

    public function testConnection(): array {
        return ['ok'=>true,'device_count'=>$this->countDevices()];
    }

    /** Flatten GenieACS parameters using the same proven legacy NOC rules. */
    private static function flattenLegacy(mixed $value, string $prefix='', array &$out=[]): array {
        if (!is_array($value)) {
            if ($prefix !== '') $out[$prefix] = $value;
            return $out;
        }
        foreach ($value as $key => $child) {
            $path = $prefix === '' ? (string)$key : $prefix.'.'.(string)$key;
            if (is_array($child) && array_key_exists('_value', $child)) {
                $out[$path] = $child['_value'];
            } elseif (is_array($child) && array_key_exists('value', $child) && count($child) <= 3) {
                $out[$path] = $child['value'];
            } else {
                self::flattenLegacy($child, $path, $out);
            }
        }
        return $out;
    }

    private static function pickLegacy(array $flat, array $exact, string $pattern=''): string {
        $lowerMap = [];
        foreach ($flat as $path => $value) {
            $lowerMap[strtolower((string)$path)] = $value;
        }
        foreach ($exact as $path) {
            $key = strtolower((string)$path);
            if (array_key_exists($key, $lowerMap) && is_scalar($lowerMap[$key]) && trim((string)$lowerMap[$key]) !== '') {
                return trim((string)$lowerMap[$key]);
            }
        }
        if ($pattern !== '') {
            foreach ($flat as $path => $value) {
                if (@preg_match($pattern, (string)$path) && is_scalar($value) && trim((string)$value) !== '') {
                    return trim((string)$value);
                }
            }
        }
        return '';
    }

    private static function pickLegacyVirtual(array $flat, string $leafPattern): array {
        foreach ($flat as $path => $value) {
            if (stripos((string)$path, 'VirtualParameters.') !== 0) continue;
            $leaf = substr((string)$path, strlen('VirtualParameters.'));
            if (@preg_match($leafPattern, $leaf) && is_scalar($value) && trim((string)$value) !== '') {
                return [trim((string)$value), (string)$path];
            }
        }
        return ['', ''];
    }

    private static function dateValue(mixed $value): ?string {
        if (!is_scalar($value) || trim((string)$value) === '') return null;
        try {
            return (new DateTimeImmutable((string)$value))->format('Y-m-d H:i:s');
        } catch (Throwable $ignored) {
            return null;
        }
    }

    private static function parseLegacyRx(mixed $raw): ?float {
        if (!is_scalar($raw)) return null;
        $raw = trim((string)$raw);
        if ($raw === '' || strcasecmp($raw, 'N/A') === 0 || $raw === '-') return null;
        if (!preg_match('/-?\d+(?:\.\d+)?/', $raw, $match)) return null;
        $value = (float)$match[0];
        // The legacy project treated GenieACS VirtualParameters as normalized dBm.
        if ($value >= 0 || $value < -50) return null;
        return round($value, 2);
    }

    public static function normalizePppUsername(string $username): string {
        $username = trim($username);
        // Some customer provisioning templates URL-encode @ or other characters.
        // Decode only when an actual percent-escape is present; don't alter '+' signs.
        if (preg_match('/%[0-9a-f]{2}/i', $username)) $username = rawurldecode($username);
        if (function_exists('mb_strtolower')) return mb_strtolower($username, 'UTF-8');
        return strtolower($username);
    }

    public static function extractDevice(array $device): array {
        $flat = self::flattenLegacy($device);

        // Match the old, known-working integration's exact priority order.
        $serial = self::pickLegacy($flat, [
            '_deviceId._SerialNumber',
            '_deviceId.SerialNumber',
            'InternetGatewayDevice.DeviceInfo.SerialNumber',
            'Device.DeviceInfo.SerialNumber'
        ], '/(^|\\.)SerialNumber$/i');

        $manufacturer = self::pickLegacy($flat, [
            'InternetGatewayDevice.DeviceInfo.Manufacturer',
            'Device.DeviceInfo.Manufacturer',
            '_deviceId.Manufacturer'
        ], '/(^|\\.)Manufacturer$/i');

        $model = self::pickLegacy($flat, [
            'InternetGatewayDevice.DeviceInfo.ModelName',
            'Device.DeviceInfo.ModelName',
            '_deviceId._ProductClass',
            '_deviceId.ProductClass'
        ], '/(ModelName|ProductClass)$/i');

        $productClass = self::pickLegacy($flat, [
            '_deviceId._ProductClass',
            '_deviceId.ProductClass',
            'InternetGatewayDevice.DeviceInfo.ProductClass',
            'Device.DeviceInfo.ProductClass'
        ], '/(^|\\.)ProductClass$/i');

        $hardwareVersion = self::pickLegacy($flat, [
            'InternetGatewayDevice.DeviceInfo.HardwareVersion',
            'Device.DeviceInfo.HardwareVersion'
        ], '/(^|\\.)HardwareVersion$/i');
        $softwareVersion = self::pickLegacy($flat, [
            'InternetGatewayDevice.DeviceInfo.SoftwareVersion',
            'Device.DeviceInfo.SoftwareVersion'
        ], '/(^|\\.)SoftwareVersion$/i');

        // Prefer the exact VirtualParameters used by the old application.
        $preferredUsername = self::pickLegacy($flat, [
            'VirtualParameters.pppUsername',
            'VirtualParameters.PPPUsername'
        ], '/^VirtualParameters\\..*pppUsername$/i');

        // Fall back to common TR-098 and TR-181 WAN PPP username fields.
        $fallbackUsername = self::pickLegacy($flat, [
            'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.2.Username',
            'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1.Username',
            'Device.PPP.Interface.1.Username'
        ], '~(^|\\.)WANPPPConnection\\.\\d+\\.Username$|(^|\\.)PPP\\.Interface\\.\\d+\\.Username$~i');

        // Keep one authoritative PPP username per ONT, following the legacy
        // implementation's precedence. This avoids indexing IPTV/VoIP PPP rows
        // or an unrelated secondary WAN account as the customer's Internet PPP.
        $username = $preferredUsername !== '' ? $preferredUsername : $fallbackUsername;
        $usernames = ($username !== '' && strlen($username) <= 120 && !filter_var($username, FILTER_VALIDATE_IP))
            ? [$username]
            : [];

        // Exact legacy VirtualParameters RX lookup first, then vendor/TR-181 fallbacks.
        [$rxRaw, $rxPath] = self::pickLegacyVirtual($flat, '/(rx|receive)/i');
        if ($rxRaw === '') {
            $rxRaw = self::pickLegacy($flat, [], '/(RxPower|RXPower|Optical.*(Power|Receive)|Receive.*Power|PON.*Rx)/i');
            $rxPath = '';
            if ($rxRaw !== '') {
                foreach ($flat as $path => $value) {
                    if (preg_match('/(RxPower|RXPower|Optical.*(Power|Receive)|Receive.*Power|PON.*Rx)/i', (string)$path) && is_scalar($value) && trim((string)$value) !== '') {
                        $rxPath = (string)$path;
                        break;
                    }
                }
            }
        }
        $rxPower = self::parseLegacyRx($rxRaw);

        $deviceId = (string)($device['_id'] ?? '');
        if ($serial === '' && $deviceId !== '') {
            $parts = explode('-', rawurldecode($deviceId));
            $serial = trim((string)end($parts));
        }

        $lastInform = self::dateValue($device['_lastInform'] ?? null);
        $online = false;
        if ($lastInform !== null) {
            try {
                $last = new DateTimeImmutable($lastInform);
                $online = (time() - $last->getTimestamp()) <= 900;
            } catch (Throwable $ignored) {}
        }

        return [
            'device_id' => $deviceId,
            'serial_number' => $serial,
            'manufacturer' => $manufacturer,
            'model' => $model,
            'product_class' => $productClass,
            'hardware_version' => $hardwareVersion,
            'software_version' => $softwareVersion,
            'rx_power' => $rxPower,
            'rx_path' => $rxPath,
            'ppp_username' => $usernames[0] ?? '',
            'ppp_usernames' => $usernames,
            'last_inform' => $lastInform,
            'connection_status' => $online ? 'Online' : 'Tidak aktif'
        ];
    }

    public static function indexByPppUsername(array $devices): array {
        $index = [];
        foreach ($devices as $device) {
            if (!is_array($device)) continue;
            $info = isset($device['device_id']) ? $device : self::extractDevice($device);
            $usernames = (array)($info['ppp_usernames'] ?? []);
            if (!$usernames && !empty($info['ppp_username'])) $usernames[] = $info['ppp_username'];
            foreach ($usernames as $username) {
                if (!is_scalar($username)) continue;
                $key = self::normalizePppUsername((string)$username);
                if ($key === '') continue;
                // Prefer the device with the most recent Inform if duplicate PPP
                // usernames exist in GenieACS; this avoids random overwrite order.
                $existing = $index[$key] ?? null;
                $newTime = strtotime((string)($info['last_inform'] ?? '')) ?: 0;
                $oldTime = is_array($existing) ? (strtotime((string)($existing['last_inform'] ?? '')) ?: 0) : -1;
                if (!is_array($existing) || $newTime >= $oldTime) $index[$key] = $info;
            }
        }
        return $index;
    }

}
