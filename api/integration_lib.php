<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/auth_rate_limit.php';
require_once __DIR__ . '/activity_lib.php';
require_once __DIR__ . '/integration_core.php';
require_once __DIR__ . '/webhook_lib.php';

const INTEGRATION_RATE_LIMIT_PER_MINUTE = 120;
const INTEGRATION_MAX_BODY_BYTES = 1000000;
const INTEGRATION_JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

function integration_respond(int $status, array $body, array $headers = []): never {
    http_response_code($status);
    foreach ($headers as $header) header($header);
    echo json_encode($body, INTEGRATION_JSON_FLAGS);
    exit;
}

function integration_error(int $status, string $code, string $message, array $details = [], array $headers = []): never {
    $error = ['code' => $code, 'message' => $message];
    if ($details) $error['details'] = $details;
    integration_respond($status, ['error' => $error], $headers);
}

/** Authenticates the Bearer API key, enforces subscription and rate limit and returns the key context. */
function integration_authenticate(PDO $pdo): array {
    $token = _get_bearer_token();
    auth_rate_check($pdo, 'api-key');
    $row = null;
    if (integration_key_format_valid($token)) {
        $stmt = $pdo->prepare('SELECT id, company_id, name, scopes_json, settings_json FROM api_keys WHERE key_hash = ? AND revoked_at IS NULL');
        $stmt->execute([integration_hash_key($token)]);
        $row = $stmt->fetch() ?: null;
    }
    if (!$row) {
        auth_rate_failure($pdo, 'api-key');
        integration_error(401, 'invalid_api_key', 'API-Schlüssel fehlt, ist ungültig oder wurde widerrufen.', [], ['WWW-Authenticate: Bearer']);
    }
    $billing = $pdo->prepare('SELECT plan_code, subscription_status FROM billing_accounts WHERE company_id = ?');
    $billing->execute([$row['company_id']]);
    $subscription = $billing->fetch();
    if (!subscription_has_access($subscription['plan_code'] ?? null, $subscription['subscription_status'] ?? null)) {
        integration_error(402, 'subscription_required', 'Für diese Firma ist ein aktives Abo ab Solo erforderlich.');
    }
    $minute = intdiv(time(), 60);
    $pdo->prepare('INSERT INTO api_request_counters (api_key_id, window_minute, requests) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE requests = requests + 1')
        ->execute([$row['id'], $minute]);
    $count = $pdo->prepare('SELECT requests FROM api_request_counters WHERE api_key_id = ? AND window_minute = ?');
    $count->execute([$row['id'], $minute]);
    if ((int) $count->fetchColumn() > INTEGRATION_RATE_LIMIT_PER_MINUTE) {
        integration_error(429, 'rate_limited', 'Zu viele Anfragen. Limit: ' . INTEGRATION_RATE_LIMIT_PER_MINUTE . ' pro Minute.', [], ['Retry-After: ' . (60 - time() % 60)]);
    }
    if (random_int(1, 200) === 1) $pdo->prepare('DELETE FROM api_request_counters WHERE window_minute < ?')->execute([$minute - 60]);
    $pdo->prepare('UPDATE api_keys SET last_used_at = NOW() WHERE id = ? AND (last_used_at IS NULL OR last_used_at < DATE_SUB(NOW(), INTERVAL 1 MINUTE))')
        ->execute([$row['id']]);
    return [
        'id' => (int) $row['id'], 'companyId' => (int) $row['company_id'], 'name' => $row['name'],
        'scopes' => json_decode($row['scopes_json'], true) ?: [],
        'settings' => array_merge(integration_default_settings(), json_decode($row['settings_json'], true) ?: []),
    ];
}

function integration_require_scope(array $key, string $scope): void {
    if (!in_array($scope, $key['scopes'], true)) {
        integration_error(403, 'insufficient_scope', "Dieser API-Schlüssel hat den Bereich $scope nicht.");
    }
}

function integration_read_body(bool $allowEmpty = false): array {
    $raw = file_get_contents('php://input', false, null, 0, INTEGRATION_MAX_BODY_BYTES + 1);
    if ($raw === false || strlen($raw) > INTEGRATION_MAX_BODY_BYTES) integration_error(413, 'payload_too_large', 'Anfrage darf höchstens 1 MB gross sein.');
    if ($allowEmpty && trim($raw) === '') return [];
    $body = json_decode($raw, true);
    if (!is_array($body) || $body !== [] && array_is_list($body)) integration_error(400, 'invalid_json', 'Der Body muss ein JSON-Objekt sein.');
    return $body;
}

/**
 * Reserves an external ID inside the caller's transaction.
 * Returns null when the ID is new, otherwise the existing record (idempotent replay or conflict).
 */
function integration_claim(PDO $pdo, int $companyId, int $keyId, string $resource, string $externalId, string $hash): ?array {
    try {
        $pdo->prepare('INSERT INTO integration_records (company_id, api_key_id, resource, external_id, payload_hash) VALUES (?, ?, ?, ?, ?)')
            ->execute([$companyId, $keyId, $resource, $externalId, $hash]);
        return null;
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? 0) !== 1062) throw $error;
    }
    return integration_find_record($pdo, $companyId, $resource, $externalId);
}

function integration_find_record(PDO $pdo, int $companyId, string $resource, string $externalId): ?array {
    $stmt = $pdo->prepare('SELECT id, internal_id, payload_hash, response_json FROM integration_records WHERE company_id = ? AND resource = ? AND external_id = ?');
    $stmt->execute([$companyId, $resource, $externalId]);
    return $stmt->fetch() ?: null;
}

/** Replays the stored response for an identical request or rejects a reused ID with different content. */
function integration_replay_or_conflict(array $record, string $hash): never {
    if (!hash_equals($record['payload_hash'], $hash)) {
        integration_error(409, 'idempotency_conflict', 'Diese externalId wurde bereits mit anderen Daten verwendet.');
    }
    $stored = json_decode($record['response_json'] ?? '', true);
    if (!is_array($stored)) integration_error(409, 'in_progress', 'Die Anfrage wird noch verarbeitet. Bitte kurz warten und erneut senden.');
    integration_respond(200, ['duplicate' => true] + $stored);
}

function integration_insert_bookings(PDO $pdo, int $companyId, array $drafts): array {
    $insert = $pdo->prepare('INSERT INTO bookings (id, user_id, date, description, account, contra_account, category, amount, vat_amount, vat_rate, currency, payment_status, type, pdf_url, due_date)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $ids = [];
    foreach ($drafts as $draft) {
        $id = bin2hex(random_bytes(16));
        $insert->execute([
            $id, $companyId, $draft['date'], $draft['description'], $draft['account'], $draft['contraAccount'], $draft['category'],
            $draft['amount'], $draft['vatAmount'], $draft['vatRate'], $draft['currency'], $draft['paymentStatus'], $draft['type'], null, $draft['dueDate'],
        ]);
        $ids[] = $id;
    }
    return $ids;
}
