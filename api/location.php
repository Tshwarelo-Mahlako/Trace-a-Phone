<?php
require dirname(__DIR__, 2) . '/app/bootstrap.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = [];
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $payload = $decoded;
    }
}
if (!$payload) {
    $payload = $_POST;
}

$token = '';
$authHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
if (preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $matches)) {
    $token = $matches[1];
} elseif (!empty($payload['token']) && is_string($payload['token'])) {
    $token = trim($payload['token']);
}

if ($token === '') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Missing device Bearer token.']);
    exit;
}

$tokenHash = hash_hmac('sha256', $token, IMEI_HMAC_KEY, true);
$stmt = $pdo->prepare(
    'SELECT ed.*, u.account_status
     FROM enrolled_devices ed
     JOIN users u ON u.id = ed.user_id
     WHERE ed.token_hash = ? AND ed.active = 1'
);
$stmt->execute([$tokenHash]);
$enrolled = $stmt->fetch();

if (!$enrolled || $enrolled['account_status'] !== 'active') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Invalid or revoked device token.']);
    exit;
}

if (!(bool) $enrolled['location_consent']) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Location permission is paused for this device.']);
    exit;
}

$coordCheck = validate_coordinates(
    $payload['latitude'] ?? '',
    $payload['longitude'] ?? '',
    $payload['accuracy_meters'] ?? ($payload['accuracy'] ?? '')
);

if (!$coordCheck['provided'] || !$coordCheck['ok']) {
    http_response_code(422);
    echo json_encode([
        'ok' => false,
        'error' => $coordCheck['ok'] ? 'latitude and longitude are required.' : $coordCheck['error'],
    ]);
    exit;
}

$battery = isset($payload['battery_percent']) && is_numeric($payload['battery_percent'])
    ? (int) $payload['battery_percent']
    : (isset($payload['battery']) && is_numeric($payload['battery']) ? (int) $payload['battery'] : null);

$res = record_enrolled_device_ping(
    $pdo,
    (int) $enrolled['id'],
    $coordCheck['latitude'],
    $coordCheck['longitude'],
    $coordCheck['accuracy_meters'],
    $battery,
    isset($payload['label']) ? (string) $payload['label'] : null,
    isset($payload['notes']) ? (string) $payload['notes'] : null,
    (int) $enrolled['user_id']
);

echo json_encode([
    'ok' => true,
    'enrolled_device_id' => (int) $enrolled['id'],
    'location_id' => $res['location_id'],
    'linked_report_id' => $res['report_id'],
]);
