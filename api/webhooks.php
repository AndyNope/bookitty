<?php
/**
 * GET    /api/webhooks.php                – list endpoints with the latest deliveries
 * POST   /api/webhooks.php                – create endpoint (signing secret is returned exactly once)
 * PUT    /api/webhooks.php                – {id, active?, events?} or {id, action: 'test'} or {action: 'redeliver', deliveryId}
 * DELETE /api/webhooks.php                – delete endpoint
 *
 * Only the company owner can manage webhooks.
 */
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/activity_lib.php';
require_once __DIR__ . '/webhook_lib.php';

set_cors_headers();
$payload = get_auth_payload();
$userId = (int) $payload['sub'];
$companyId = isset($payload['company_id']) ? (int) $payload['company_id'] : $userId;
if ($userId !== $companyId || $payload['role'] !== 'admin') {
    http_response_code(403); echo json_encode(['error' => 'Nur der Firmeninhaber kann Webhooks verwalten.']); exit;
}
$pdo = get_db();
$method = $_SERVER['REQUEST_METHOD'];

function webhook_fail(int $status, string $message): never {
    http_response_code($status); echo json_encode(['error' => $message]); exit;
}

function webhook_events_valid(mixed $events): bool {
    return is_array($events) && array_is_list($events) && $events !== [] &&
        count(array_filter($events, fn($event) => !is_string($event) || !in_array($event, WEBHOOK_EVENTS, true))) === 0;
}

function webhook_load(PDO $pdo, int $companyId, int $id): array {
    $stmt = $pdo->prepare('SELECT * FROM webhook_endpoints WHERE id = ? AND company_id = ?');
    $stmt->execute([$id, $companyId]);
    return $stmt->fetch() ?: webhook_fail(404, 'Webhook nicht gefunden.');
}

if ($method === 'GET') {
    $stmt = $pdo->prepare('SELECT id, url, events_json, active, failure_count, created_at FROM webhook_endpoints WHERE company_id = ? ORDER BY id DESC');
    $stmt->execute([$companyId]);
    $deliveries = $pdo->prepare('SELECT id, event_id, event_type, success, http_status, error, created_at FROM webhook_deliveries WHERE endpoint_id = ? ORDER BY id DESC LIMIT 10');
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $deliveries->execute([$row['id']]);
        $out[] = [
            'id' => (int) $row['id'], 'url' => $row['url'], 'events' => json_decode($row['events_json'], true) ?: [],
            'active' => (bool) $row['active'], 'failureCount' => (int) $row['failure_count'], 'createdAt' => $row['created_at'],
            'deliveries' => array_map(fn($d) => [
                'id' => (int) $d['id'], 'eventId' => $d['event_id'], 'eventType' => $d['event_type'], 'success' => (bool) $d['success'],
                'httpStatus' => $d['http_status'] !== null ? (int) $d['http_status'] : null, 'error' => $d['error'], 'createdAt' => $d['created_at'],
            ], $deliveries->fetchAll()),
        ];
    }
    echo json_encode($out);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) webhook_fail(400, 'Ungültige Anfrage.');

if ($method === 'POST') {
    $url = trim((string) ($body['url'] ?? ''));
    if (!webhook_events_valid($body['events'] ?? null)) webhook_fail(400, 'Mindestens ein gültiges Ereignis erforderlich: ' . implode(', ', WEBHOOK_EVENTS));
    [$error] = webhook_validate_url($url);
    if ($error !== null) webhook_fail(400, $error);
    $count = $pdo->prepare('SELECT COUNT(*) FROM webhook_endpoints WHERE company_id = ?');
    $count->execute([$companyId]);
    if ((int) $count->fetchColumn() >= 10) webhook_fail(409, 'Es sind höchstens 10 Webhooks möglich.');
    $secret = webhook_generate_secret();
    $pdo->prepare('INSERT INTO webhook_endpoints (company_id, url, secret_enc, events_json) VALUES (?,?,?,?)')
        ->execute([$companyId, $url, webhook_encrypt_secret($secret), json_encode(array_values(array_unique($body['events'])))]);
    $id = (int) $pdo->lastInsertId();
    log_company_activity($pdo, $companyId, $userId, 'webhook_created', 'webhook', (string) $id);
    echo json_encode(['ok' => true, 'id' => $id, 'secret' => $secret]);
} elseif ($method === 'PUT') {
    if (($body['action'] ?? '') === 'redeliver') {
        $stmt = $pdo->prepare('SELECT d.event_id, d.event_type, d.payload_json, e.* FROM webhook_deliveries d JOIN webhook_endpoints e ON e.id = d.endpoint_id WHERE d.id = ? AND e.company_id = ?');
        $stmt->execute([(int) ($body['deliveryId'] ?? 0), $companyId]);
        $row = $stmt->fetch() ?: webhook_fail(404, 'Zustellung nicht gefunden.');
        echo json_encode(['ok' => true] + webhook_deliver($pdo, $row, $row['event_id'], $row['event_type'], $row['payload_json']));
        exit;
    }
    $endpoint = webhook_load($pdo, $companyId, (int) ($body['id'] ?? 0));
    if (($body['action'] ?? '') === 'test') {
        $eventId = webhook_uuid();
        $result = webhook_deliver($pdo, $endpoint, $eventId, 'ping', webhook_event_payload($eventId, 'ping', 'app', ['message' => 'Testereignis von Bookitty']));
        echo json_encode(['ok' => true] + $result);
        exit;
    }
    $events = array_key_exists('events', $body) ? $body['events'] : json_decode($endpoint['events_json'], true);
    if (!webhook_events_valid($events)) webhook_fail(400, 'Mindestens ein gültiges Ereignis erforderlich.');
    $active = array_key_exists('active', $body) ? (bool) $body['active'] : (bool) $endpoint['active'];
    $pdo->prepare('UPDATE webhook_endpoints SET events_json = ?, active = ?, failure_count = IF(? = 1, 0, failure_count) WHERE id = ? AND company_id = ?')
        ->execute([json_encode(array_values(array_unique($events))), $active ? 1 : 0, $active ? 1 : 0, $endpoint['id'], $companyId]);
    echo json_encode(['ok' => true]);
} elseif ($method === 'DELETE') {
    $endpoint = webhook_load($pdo, $companyId, (int) ($body['id'] ?? 0));
    $pdo->prepare('DELETE FROM webhook_endpoints WHERE id = ? AND company_id = ?')->execute([$endpoint['id'], $companyId]);
    log_company_activity($pdo, $companyId, $userId, 'webhook_deleted', 'webhook', (string) $endpoint['id']);
    echo json_encode(['ok' => true]);
} else {
    webhook_fail(405, 'Method Not Allowed');
}
