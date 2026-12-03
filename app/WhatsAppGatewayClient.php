<?php
declare(strict_types=1);

/**
 * Client for the PHPNuxBill-compatible WhatsApp Gateway.
 * Endpoints and form fields follow the upstream PHPNuxBill plugin:
 * GET /auth, POST /login, POST /login/pair, POST /send/text.
 */
final class WhatsAppGatewayClient {
    private string $baseUrl;
    private string $sender;
    private string $password;
    private int $connectTimeout;
    private int $requestTimeout;

    public function __construct(string $baseUrl, string $sender, string $storedPassword, int $connectTimeout=8, int $requestTimeout=120) {
        $this->baseUrl = rtrim(trim($baseUrl), '/');
        $this->sender = trim($sender);
        $this->password = self::decodeStoredPassword($storedPassword);
        $this->connectTimeout = max(3, min(20, $connectTimeout));
        $this->requestTimeout = max($this->connectTimeout, min(120, $requestTimeout));

        if ($this->baseUrl === '') throw new RuntimeException('Server URL WhatsApp Gateway belum diisi.');
        if (!filter_var($this->baseUrl, FILTER_VALIDATE_URL)) throw new RuntimeException('Server URL WhatsApp Gateway tidak valid.');
        if ($this->sender === '') throw new RuntimeException('Sender WhatsApp Gateway belum diisi.');
        if ($this->password === '') throw new RuntimeException('Auth Basic Password WhatsApp Gateway belum diisi.');
    }

    private static function decodeStoredPassword(string $value): string {
        // New installations store encrypted secrets with a version prefix.
        // Legacy plaintext values remain readable until they are replaced in settings.
        if (str_starts_with($value, 'enc:v1:')) {
            if (!function_exists('decrypt_secret')) throw new RuntimeException('Fungsi dekripsi konfigurasi tidak tersedia.');
            return decrypt_secret(substr($value, 7));
        }
        return $value;
    }

    /** @return array{body:string|false,error:string,status:int,json:array|null} */
    private function request(string $path, string $method, array $headers=[], string|array|null $body=null, ?int $timeout=null): array {
        if (!function_exists('curl_init')) throw new RuntimeException('Ekstensi PHP cURL belum tersedia pada container.');
        $url = $this->baseUrl . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $timeout ?? $this->requestTimeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $json = is_string($response) ? json_decode($response, true) : null;
        return [
            'body' => $response,
            'error' => $error,
            'status' => $status,
            'json' => is_array($json) ? $json : null,
        ];
    }

    /**
     * Gateway responses use either numeric status=200 or boolean status=true
     * plus code=200. Do not cast boolean true to integer 1 and mark it failed.
     */
    private static function authBodySuccess(?array $json): bool {
        if ($json === null) return true;

        if (array_key_exists('status', $json)) {
            $status = $json['status'];
            if (is_bool($status) && !$status) return false;
            if (is_numeric($status)) {
                $numericStatus = (int)$status;
                if ($numericStatus < 200 || $numericStatus >= 300) return false;
            } elseif (is_string($status)) {
                $statusText = strtolower(trim($status));
                if (in_array($statusText, ['false','0','error','failed','fail'], true)) return false;
            }
        }

        if (isset($json['code']) && is_numeric($json['code'])) {
            $code = (int)$json['code'];
            if ($code < 200 || $code >= 300) return false;
        }
        return true;
    }

    public function authenticate(): string {
        $basic = base64_encode($this->sender . ':' . $this->password);
        $response = $this->request('/auth', 'GET', [
            'Accept: application/json',
            'Authorization: Basic ' . $basic,
        ], null, 25);

        $json = $response['json'];
        $token = null;
        if (is_array($json)) {
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $token = $data['token'] ?? $json['token'] ?? $json['access_token'] ?? $data['access_token'] ?? null;
        }

        $httpOk = $response['status'] >= 200 && $response['status'] < 300;
        $bodyOk = self::authBodySuccess($json);

        if (!$httpOk || !$bodyOk || !is_string($token) || trim($token) === '') {
            $message = is_array($json) ? (string)($json['message'] ?? '') : '';
            $detail = $response['error'] ?: ($message !== '' ? $message : ('HTTP ' . $response['status'] . ' - ' . self::safeBody($response['body'])));
            if ($httpOk && $bodyOk && (!is_string($token) || trim($token) === '')) {
                $detail = 'Gateway menyatakan autentikasi berhasil, tetapi token JWT tidak ditemukan pada data.token.';
            }
            throw new RuntimeException('Autentikasi WhatsApp Gateway gagal: ' . $detail);
        }
        return trim($token);
    }

    /** Calls /login or /login/pair and returns a normalized, UI-safe payload. */
    public function requestPairing(bool $usePairCode=false): array {
        $token = $this->authenticate();
        $path = $usePairCode ? '/login/pair' : '/login';
        // The PHPNuxBill plugin sends an empty x-www-form-urlencoded POST body.
        $response = $this->request($path, 'POST', [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Bearer ' . $token,
        ], '=', 120);

        if ($response['body'] === false || $response['status'] < 200 || $response['status'] >= 300) {
            $detail = $response['error'] ?: ('HTTP ' . $response['status'] . ' - ' . self::safeBody($response['body']));
            throw new RuntimeException('Permintaan pairing WhatsApp gagal: ' . $detail);
        }

        $json = $response['json'];
        $message = '';
        $pairCode = null;
        $timeout = null;
        $qrPayload = null;
        $qrImage = null;
        $connected = false;

        if (is_array($json)) {
            $message = (string)($json['message'] ?? $json['msg'] ?? '');
            $data = is_array($json['data'] ?? null) ? $json['data'] : $json;
            $pairCode = self::firstScalar($data, ['paircode', 'pair_code', 'pairCode']);
            $timeout = self::firstScalar($data, ['timeout', 'expires_in', 'expire']);
            [$qrPayload, $qrImage] = self::extractQr($data);
            $statusText = strtolower((string)($data['status'] ?? $json['status_text'] ?? ''));
            $connected = ($message === 'WhatsApp Client is Reconnected')
                || (($data['connected'] ?? null) === true)
                || in_array($statusText, ['connected', 'open', 'logged_in', 'logged in'], true);
            if (isset($json['status']) && $json['status'] === false) {
                throw new RuntimeException('Gateway menolak permintaan pairing: ' . ($message ?: 'status=false'));
            }
            if (isset($json['code']) && is_numeric($json['code']) && (int)$json['code'] >= 400) {
                throw new RuntimeException('Gateway menolak permintaan pairing: ' . ($message ?: ('code ' . $json['code'])));
            }
        } else {
            $rawBody = trim((string)$response['body']);
            $connected = ($rawBody === 'WhatsApp Client is Reconnected');

            // The documented /login endpoint returns an HTML page that embeds
            // the QR image as a Base64 data URI, rather than JSON.
            if (!$connected && $rawBody !== '') {
                if (preg_match('/<img\\b[^>]*\\bsrc\\s*=\\s*(["\\\'])(data:image\\/(?:png|jpe?g|webp);base64,[^"\\\']+)\\1/i', $rawBody, $qrMatch)) {
                    $qrImage = html_entity_decode($qrMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (preg_match('/Timeout\\s+in\\s+(\\d+)\\s+Second/i', $rawBody, $timeoutMatch)) {
                        $timeout = $timeoutMatch[1];
                    }
                    $message = 'QR Code berhasil diterima dari gateway. Silakan pindai sebelum kedaluwarsa.';
                } elseif (preg_match('/<img\\b[^>]*\\bsrc\\s*=\\s*(["\\\'])(https?:[^"\\\']+)\\1/i', $rawBody, $qrMatch)) {
                    $qrImage = html_entity_decode($qrMatch[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if (preg_match('/Timeout\\s+in\\s+(\\d+)\\s+Second/i', $rawBody, $timeoutMatch)) {
                        $timeout = $timeoutMatch[1];
                    }
                    $message = 'QR Code berhasil diterima dari gateway. Silakan pindai sebelum kedaluwarsa.';
                } elseif (strlen($rawBody) > 24 && !str_starts_with($rawBody, '<')) {
                    // Some compatible gateway builds return the QR payload as plain text.
                    $qrPayload = $rawBody;
                    $message = 'QR payload diterima dari gateway.';
                } elseif ($connected) {
                    $message = 'WhatsApp Client sudah terhubung.';
                } else {
                    $message = self::safeBody($rawBody);
                }
            }
        }

        if (!$connected && $pairCode === null && $qrPayload === null && $qrImage === null && $message === '') {
            $message = 'Gateway merespons, tetapi belum mengirim QR Code atau Pair Code. Coba ulangi atau periksa status gateway.';
        }

        return [
            'ok' => true,
            'connected' => $connected,
            'message' => $message,
            'paircode' => $pairCode,
            'timeout' => $timeout,
            'qr_payload' => $qrPayload,
            'qr_image' => $qrImage,
            'http_status' => $response['status'],
        ];
    }

    public function sendText(string $phone, string $message): array {
        $token = $this->authenticate();
        // The gateway documents /send/text as multipart/form-data (msisdn + message).
        // Passing an array lets cURL create the multipart boundary.
        $form = [
            'msisdn' => $phone,
            'message' => $message,
        ];
        $response = $this->request('/send/text', 'POST', [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ], $form, 120);

        $json = $response['json'];
        $httpOk = $response['body'] !== false && $response['status'] >= 200 && $response['status'] < 300;
        $explicitFail = is_array($json) && (
            (($json['success'] ?? null) === false)
            || ((isset($json['status']) && is_numeric($json['status'])) && (int)$json['status'] >= 400)
        );
        $ok = $httpOk && !$explicitFail;
        $messageText = is_array($json) ? (string)($json['message'] ?? '') : '';
        if (!$ok && $messageText === '') {
            $messageText = $response['error'] ?: ('HTTP ' . $response['status'] . ' - ' . self::safeBody($response['body']));
        }
        return [
            'ok' => $ok,
            'message' => $ok ? ($messageText !== '' ? $messageText : 'Pesan berhasil dikirim melalui WhatsApp Gateway.') : $messageText,
            'http_status' => $response['status'],
        ];
    }

    private static function firstScalar(array $data, array $keys): ?string {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $value = trim((string)$data[$key]);
                if ($value !== '') return $value;
            }
        }
        return null;
    }

    /** Return [QR payload, QR image URL/data URI]. */
    private static function extractQr(array $data): array {
        foreach ($data as $key => $value) {
            $keyText = strtolower((string)$key);
            if (!str_contains($keyText, 'qr')) continue;
            if (is_array($value)) {
                foreach (['data','base64','image','url','value','content','text'] as $innerKey) {
                    if (isset($value[$innerKey]) && is_scalar($value[$innerKey])) {
                        $candidate = trim((string)$value[$innerKey]);
                        if ($candidate !== '') {
                            if (preg_match('#^data:image/(png|jpeg|jpg|webp);base64,#i', $candidate)) return [null, $candidate];
                            if (preg_match('#^https?://#i', $candidate)) return [null, $candidate];
                            $decoded = base64_decode($candidate, true);
                            if ($decoded !== false && str_starts_with($decoded, "\x89PNG\r\n\x1a\n")) return [null, 'data:image/png;base64,' . $candidate];
                            return [$candidate, null];
                        }
                    }
                }
                $nested = self::extractQr($value);
                if ($nested[0] !== null || $nested[1] !== null) return $nested;
                continue;
            }
            if (!is_scalar($value)) continue;
            $text = trim((string)$value);
            if ($text === '') continue;

            if (preg_match('#^data:image/(png|jpeg|jpg|webp);base64,#i', $text)) return [null, $text];
            if (preg_match('#^https?://#i', $text)) return [null, $text];
            $decoded = base64_decode($text, true);
            if ($decoded !== false) {
                if (str_starts_with($decoded, "\x89PNG\r\n\x1a\n")) return [null, 'data:image/png;base64,' . $text];
                if (str_starts_with($decoded, "\xff\xd8\xff")) return [null, 'data:image/jpeg;base64,' . $text];
                if (str_starts_with($decoded, 'RIFF') && substr($decoded, 8, 4) === 'WEBP') return [null, 'data:image/webp;base64,' . $text];
            }
            return [$text, null];
        }
        return [null, null];
    }

    private static function safeBody(string|false $body): string {
        if (!is_string($body) || trim($body) === '') return 'Tidak ada detail respons dari gateway.';
        return substr(trim(strip_tags($body)), 0, 300);
    }
}
