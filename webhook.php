<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ── Configurações Facebook CAPI ──
define('FB_PIXEL_ID',      '2469399126823736');
define('FB_ACCESS_TOKEN',  'EAAh28UXlnF0BRYlXxmIarG4hFmJ8Ymwf4gdupI6jBJ1b7QOdXJ3yRLZCcuZAS5WEkZCMNKdheq75oaP7KlzJK4yYPXvLmR3ZCFjb7kJ9DwD0ZCGKZC33J0xHd07MxDemnM4QgZAVZAQPxONL4U1vpAoZCT6ZBlLW8AZB1Ow2Vj3YLV34nLKanp031ezmLbyXHLROwZDZD');

$storageFile = __DIR__ . '/pix_paid.json';
$sessionFile = __DIR__ . '/pix_sessions.json';

// ── GET: frontend verifica se pagamento foi confirmado ──
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $txId = trim($_GET['check'] ?? '');
    if (!$txId) { echo json_encode(['status' => 'missing_id']); exit; }

    $paid = file_exists($storageFile) ? json_decode(file_get_contents($storageFile), true) : [];
    echo json_encode($paid[$txId] ?? ['status' => 'PENDING']);
    exit;
}

// ── POST ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!$data) { http_response_code(400); echo json_encode(['error' => 'invalid_json']); exit; }

    // ── Ação: salvar sessão do browser (fbp, fbc, email, etc.) ──
    if (($data['action'] ?? '') === 'store_session') {
        $txId = $data['txId'] ?? '';
        if ($txId) {
            $sessions = file_exists($sessionFile) ? json_decode(file_get_contents($sessionFile), true) : [];
            $sessions[$txId] = [
                'fbp'            => $data['fbp']            ?? '',
                'fbc'            => $data['fbc']            ?? '',
                'em'             => $data['em']             ?? '',
                'ph'             => $data['ph']             ?? '',
                'fn'             => $data['fn']             ?? '',
                'ln'             => $data['ln']             ?? '',
                'eventSourceUrl' => $data['eventSourceUrl'] ?? '',
                'storedAt'       => date('c'),
            ];
            file_put_contents($sessionFile, json_encode($sessions), LOCK_EX);
        }
        echo json_encode(['ok' => true]);
        exit;
    }

    // ── Webhook Sigma Payments: pagamento confirmado ──
    $status = $data['status'] ?? '';
    $txId   = $data['transactionId'] ?? ($data['_id']['$oid'] ?? '');

    if ($status === 'COMPLETED' && $txId) {
        // Salva no arquivo de pagos (idempotente)
        $paid = file_exists($storageFile) ? json_decode(file_get_contents($storageFile), true) : [];
        if (!isset($paid[$txId])) {
            $paid[$txId] = ['paidAt' => date('c'), 'amount' => $data['amount'] ?? 0];
            file_put_contents($storageFile, json_encode($paid), LOCK_EX);

            // Recupera dados da sessão do browser
            $sessions = file_exists($sessionFile) ? json_decode(file_get_contents($sessionFile), true) : [];
            $sess     = $sessions[$txId] ?? [];

            // Monta userData (email e telefone precisam de hash SHA256)
            $userData = [];
            if (!empty($sess['em']))  $userData['em']  = hash('sha256', strtolower(trim($sess['em'])));
            if (!empty($sess['ph']))  $userData['ph']  = hash('sha256', preg_replace('/\D/', '', $sess['ph']));
            if (!empty($sess['fn']))  $userData['fn']  = hash('sha256', strtolower(trim($sess['fn'])));
            if (!empty($sess['ln']))  $userData['ln']  = hash('sha256', strtolower(trim($sess['ln'])));
            if (!empty($sess['fbp'])) $userData['fbp'] = $sess['fbp']; // fbp NÃO leva hash
            if (!empty($sess['fbc'])) $userData['fbc'] = $sess['fbc']; // fbc NÃO leva hash

            $amountBRL = ($data['amount'] ?? 0) / 100;

            $event = [
                'event_name'       => 'Purchase',
                'event_time'       => time(),
                'event_source_url' => !empty($sess['eventSourceUrl'])
                                        ? $sess['eventSourceUrl']
                                        : 'https://verificacao-hv.shop/kpjng6jzyq/',
                'action_source'    => 'website',
                'user_data'        => $userData,
                'custom_data'      => [
                    'value'    => $amountBRL,
                    'currency' => 'BRL',
                ],
            ];

            _sendCAPI([$event]);

            // UTMify — pedido pago
            _sendUTMify($txId, $amountBRL, $sess);
        }
    }

    http_response_code(200);
    echo json_encode(['received' => true]);
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'method_not_allowed']);

// ── Envia pedido pago para o UTMify ──
function _sendUTMify(string $orderId, float $value, array $sess): void {
    $nome = trim(($sess['fn'] ?? '') . ' ' . ($sess['ln'] ?? ''));
    $payload = json_encode([
        'orderId'       => $orderId,
        'platform'      => 'other',
        'paymentMethod' => 'pix',
        'status'        => 'paid',
        'value'         => $value,
        'currency'      => 'BRL',
        'customer'      => [
            'name'     => $nome ?: 'Cliente',
            'email'    => $sess['em'] ?? '',
            'phone'    => $sess['ph'] ?? '',
        ],
    ]);
    $ch = curl_init('https://api.utmify.com.br/api-credentials/orders');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-api-token: ZVtKYDuNjBD6q43VvMDrpLUFWynwKJ9Uq5GS'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
    ]);
    curl_exec($ch);
    curl_close($ch);
}

// ── Envia eventos para o Facebook Conversions API ──
function _sendCAPI(array $events): void {
    if (FB_ACCESS_TOKEN === 'COLOQUE_SEU_TOKEN_CAPI_AQUI') return;
    $url     = 'https://graph.facebook.com/v19.0/' . FB_PIXEL_ID . '/events';
    $payload = json_encode(['data' => $events, 'access_token' => FB_ACCESS_TOKEN]);
    $ch      = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
    ]);
    curl_exec($ch);
    curl_close($ch);
}
