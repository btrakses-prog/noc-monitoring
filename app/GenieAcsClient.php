<?php
declare(strict_types=1);

final class GenieAcsClient {
    private string $baseUrl;
    private string $apiPath;
    private ?string $username;
    private ?string $password;
    private int $timeout;

    public function __construct(array $server, int $timeout=8) {
        $this->baseUrl=rtrim((string)($server['base_url']??''),'/');
        $this->apiPath='/'.ltrim((string)($server['api_path']?:'/devices/'),'/');
        if(!str_ends_with($this->apiPath,'/')) $this->apiPath.='/';
        $this->username=trim((string)($server['username']??'')) ?: null;
        $this->password=!empty($server['password_enc']) ? decrypt_secret($server['password_enc']) : null;
        $this->timeout=max(3,min(30,$timeout));
        if($this->baseUrl==='') throw new RuntimeException('Base URL GenieACS belum diisi.');
    }

    private function getJson(string $path, array $query=[]): array {
        $url=$this->baseUrl.'/'.ltrim($path,'/');
        if($query) $url.='?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
        $headers=['Accept: application/json'];
        if($this->username!==null) {
            $headers[]='Authorization: Basic '.base64_encode($this->username.':'.($this->password??''));
        }

        if(function_exists('curl_init')) {
            $ch=curl_init($url);
            curl_setopt_array($ch,[
                CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_CONNECTTIMEOUT=>$this->timeout,
                CURLOPT_TIMEOUT=>$this->timeout,
                CURLOPT_HTTPHEADER=>$headers,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2
            ]);
            $body=curl_exec($ch);
            $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
            $error=curl_error($ch);
            curl_close($ch);
            if($body===false) throw new RuntimeException('Koneksi GenieACS gagal: '.$error);
        } else {
            $context=stream_context_create(['http'=>[
                'method'=>'GET',
                'timeout'=>$this->timeout,
                'ignore_errors'=>true,
                'header'=>implode("\r\n",$headers)."\r\n"
            ]]);
            $body=@file_get_contents($url,false,$context);
            $status=0;
            foreach(($http_response_header??[]) as $header) {
                if(preg_match('/^HTTP\/\S+\s+(\d+)/',$header,$match)) $status=(int)$match[1];
            }
            if($body===false) throw new RuntimeException('Tidak dapat mengakses GenieACS NBI. Periksa URL, DNS, firewall, dan koneksi container.');
        }

        if($status<200||$status>=300) {
            $reason=match($status) {
                401,403=>'Autentikasi atau izin NBI ditolak.',
                404=>'Endpoint NBI tidak ditemukan. Periksa API Path (umumnya /devices/).',
                500=>'GenieACS NBI mengembalikan kesalahan internal.',
                default=>'Periksa endpoint, port NBI, serta firewall.'
            };
            throw new RuntimeException("GenieACS HTTP {$status}. {$reason}");
        }
        $decoded=json_decode((string)$body,true);
        if(!is_array($decoded)) throw new RuntimeException('Respons GenieACS bukan JSON yang valid.');
        return (array_values($decoded)===$decoded)?$decoded:[$decoded];
    }

    /**
     * GET /devices/?query=...&projection=...
     * GenieACS NBI supports MongoDB-style query and comma-separated projection.
     */
    public function devices(?array $query=null, ?array $projection=null): array {
        $params=[];
        if($query!==null) $params['query']=json_encode($query,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        if($projection) $params['projection']=implode(',',array_values(array_unique($projection)));
        return $this->getJson($this->apiPath,$params);
    }

    public function testConnection(): array {
        $devices=$this->devices(['_id'=>['$exists'=>true]],['_id']);
        return ['ok'=>true,'device_count'=>count($devices)];
    }

    private static function walk(mixed $node, callable $callback, string $path=''): void {
        if(!is_array($node)) return;
        foreach($node as $key=>$value) {
            $keyStr=(string)$key;
            $next=$path===''?$keyStr:$path.'.'.$keyStr;
            if(is_array($value)&&array_key_exists('_value',$value)) {
                $callback($keyStr,$value['_value'],$next);
            } elseif(!is_array($value)) {
                $callback($keyStr,$value,$next);
            }
            if(is_array($value)) self::walk($value,$callback,$next);
        }
    }

    private static function dateValue(mixed $value): ?string {
        if(!is_scalar($value) || trim((string)$value)==='') return null;
        try {
            $date=new DateTimeImmutable((string)$value);
            return $date->format('Y-m-d H:i:s');
        } catch(Throwable $e) {
            return null;
        }
    }

    public static function extractDevice(array $device): array {
        $fields=[
            'serial_number'=>'',
            'manufacturer'=>'',
            'model'=>'',
            'product_class'=>'',
            'hardware_version'=>'',
            'software_version'=>'',
            'rx_power'=>null,
            'rx_path'=>'',
            'ppp_usernames'=>[],
        ];

        self::walk($device,function($key,$value,$path) use (&$fields) {
            if(!is_scalar($value)) return;
            $name=strtolower((string)$key);
            $pathLower=strtolower((string)$path);
            $text=trim((string)$value);
            if($text==='') return;

            if($fields['serial_number']==='' && (in_array($name,['serialnumber','serial_number','serialno'],true) || str_ends_with($name,'serialnumber'))) {
                $fields['serial_number']=$text;
            }
            if($fields['manufacturer']==='' && ($name==='manufacturer' || str_ends_with($name,'.manufacturer'))) $fields['manufacturer']=$text;
            if($fields['model']==='' && in_array($name,['modelname','model','model_name'],true)) $fields['model']=$text;
            if($fields['product_class']==='' && in_array($name,['productclass','product_class'],true)) $fields['product_class']=$text;
            if($fields['hardware_version']==='' && in_array($name,['hardwareversion','hardware_version'],true)) $fields['hardware_version']=$text;
            if($fields['software_version']==='' && in_array($name,['softwareversion','software_version'],true)) $fields['software_version']=$text;

            if(str_contains($name,'username') && !preg_match('/(acs|admin|userinterface|connectionrequest)/i',$pathLower)) {
                if(strlen($text)<=120 && !filter_var($text,FILTER_VALIDATE_IP)) $fields['ppp_usernames'][]=$text;
            }

            $isRxName=preg_match('/rx.?power|receive.?power|optical.*(rx|power)|(rx|power).*optical/i',(string)$key);
            if($isRxName && !preg_match('/tx|transmit/i',(string)$key) && is_numeric($text)) {
                $fields['rx_power']=(float)$text;
                $fields['rx_path']=(string)$path;
            }
        });

        $deviceId=(string)($device['_id']??'');
        if($fields['serial_number']==='' && $deviceId!=='') {
            $parts=explode('-', $deviceId);
            $last=(string)end($parts);
            if($last!=='') $fields['serial_number']=$last;
        }
        $lastInform=self::dateValue($device['_lastInform']??null);
        $isOnline=false;
        if($lastInform!==null) {
            try {
                $then=new DateTimeImmutable($lastInform);
                $isOnline=(time()-$then->getTimestamp())<=900;
            } catch(Throwable $e) {}
        }

        return [
            'device_id'=>$deviceId,
            'serial_number'=>$fields['serial_number'],
            'manufacturer'=>$fields['manufacturer'],
            'model'=>$fields['model'],
            'product_class'=>$fields['product_class'],
            'hardware_version'=>$fields['hardware_version'],
            'software_version'=>$fields['software_version'],
            'rx_power'=>$fields['rx_power'],
            'rx_path'=>$fields['rx_path'],
            'ppp_usernames'=>array_values(array_unique($fields['ppp_usernames'])),
            'last_inform'=>$lastInform,
            'connection_status'=>$isOnline?'Online':'Tidak aktif'
        ];
    }

    public static function indexByPppUsername(array $devices): array {
        $index=[];
        foreach($devices as $device) {
            if(!is_array($device)) continue;
            $info=self::extractDevice($device);
            foreach($info['ppp_usernames'] as $username) {
                $index[strtolower(trim($username))]=$info;
            }
        }
        return $index;
    }
}
