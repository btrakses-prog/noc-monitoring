<?php
require dirname(__DIR__,2).'/app/bootstrap.php';
require_login();
require BASE_PATH.'/app/TicketService.php';
require_once BASE_PATH.'/app/WhatsAppGatewayClient.php';

header('Content-Type: application/json; charset=utf-8');

function wa_api_json(array $payload, int $status=200): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') wa_api_json(['ok'=>false,'error'=>'Metode request tidak diizinkan.'],405);
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) $payload = [];
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($payload['csrf'] ?? ''))) {
        wa_api_json(['ok'=>false,'error'=>'Sesi keamanan kedaluwarsa. Muat ulang halaman dan coba kembali.'],419);
    }

    $base = ticket_setting($pdo,'wa_server_url');
    $sender = ticket_setting($pdo,'wa_sender');
    $password = ticket_setting($pdo,'wa_auth_basic_password');
    if ($base==='' || $sender==='' || $password==='') {
        wa_api_json(['ok'=>false,'error'=>'Lengkapi Server URL, Sender, dan Auth Basic Password lalu klik Simpan Semua Pengaturan terlebih dahulu.'],422);
    }

    $client = new WhatsAppGatewayClient($base,$sender,$password,8,120);
    $action = (string)($payload['action'] ?? '');
    if ($action === 'qr') {
        wa_api_json($client->requestPairing(false));
    }
    if ($action === 'pair') {
        wa_api_json($client->requestPairing(true));
    }
    if ($action === 'status') {
        $result = $client->requestPairing(false);
        if ($result['connected']) {
            $result['message'] = $result['message'] ?: 'WhatsApp sudah terhubung.';
        } elseif ($result['paircode'] !== null) {
            $result['message'] = $result['message'] ?: 'Gateway belum terhubung. Pair Code tersedia.';
        } elseif ($result['qr_payload'] !== null || $result['qr_image'] !== null) {
            $result['message'] = $result['message'] ?: 'WhatsApp belum terhubung. QR Code tersedia untuk dipindai.';
        } else {
            $result['message'] = $result['message'] ?: 'Gateway merespons, tetapi status koneksi belum dapat dipastikan.';
        }
        wa_api_json($result);
    }
    wa_api_json(['ok'=>false,'error'=>'Aksi WhatsApp Gateway tidak dikenal.'],400);
} catch (Throwable $e) {
    wa_api_json(['ok'=>false,'error'=>$e->getMessage()],500);
}
