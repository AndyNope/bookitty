<?php
/**
 * GET    /api/api_keys.php – list API keys of the company
 * POST   /api/api_keys.php – create a key (the secret is returned exactly once)
 * DELETE /api/api_keys.php – revoke a key
 *
 * Only the company owner can manage API keys.
 */
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/activity_lib.php';
require_once __DIR__ . '/integration_core.php';

set_cors_headers();
$payload = get_auth_payload();
$userId = (int) $payload['sub'];
$companyId = isset($payload['company_id']) ? (int) $payload['company_id'] : $userId;
if ($userId !== $companyId || $payload['role'] !== 'admin') {
    http_response_code(403); echo json_encode(['error' => 'Nur der Firmeninhaber kann API-Schlüssel verwalten.']); exit;
}
$pdo = get_db();
$method = $_SERVER['REQUEST_METHOD'];

function api_key_row(array $row): array {
    return [
        'id' => (int) $row['id'], 'name' => $row['name'], 'prefix' => $row['key_prefix'],
        'scopes' => json_decode($row['scopes_json'], true) ?: [],
        'settings' => array_merge(integration_default_settings(), json_decode($row['settings_json'], true) ?: []),
        'lastUsedAt' => $row['last_used_at'], 'createdAt' => $row['created_at'],
    ];
}

if ($method === 'GET') {
    $stmt = $pdo->prepare('SELECT id, name, key_prefix, scopes_json, settings_json, last_used_at, created_at FROM api_keys WHERE company_id = ? AND revoked_at IS NULL ORDER BY id DESC');
    $stmt->execute([$companyId]);
    echo json_encode(array_map('api_key_row', $stmt->fetchAll()));
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) { http_response_code(400); echo json_encode(['error' => 'Ungültige Anfrage.']); exit; }

if ($method === 'POST') {
    $name = trim((string) ($body['name'] ?? ''));
    [$scopes, $scopeErrors] = integration_normalize_scopes($body['scopes'] ?? null);
    [$settings, $settingErrors] = integration_normalize_settings($body['settings'] ?? null);
    $errors = array_merge($scopeErrors, $settingErrors);
    if ($name === '' || mb_strlen($name) > 80) $errors[] = ['field' => 'name', 'message' => 'Name erforderlich (max. 80 Zeichen).'];
    if ($errors) { http_response_code(400); echo json_encode(['error' => $errors[0]['message'], 'details' => $errors]); exit; }
    $pdo->beginTransaction();
    $count = $pdo->prepare('SELECT COUNT(*) FROM api_keys WHERE company_id = ? AND revoked_at IS NULL FOR UPDATE');
    $count->execute([$companyId]);
    if ((int) $count->fetchColumn() >= 10) {
        $pdo->rollBack(); http_response_code(409); echo json_encode(['error' => 'Es sind höchstens 10 aktive API-Schlüssel möglich.']); exit;
    }
    $generated = integration_generate_key();
    $pdo->prepare('INSERT INTO api_keys (company_id, name, key_prefix, key_hash, scopes_json, settings_json, created_by) VALUES (?,?,?,?,?,?,?)')
        ->execute([$companyId, $name, $generated['prefix'], $generated['hash'], json_encode($scopes), json_encode($settings), $userId]);
    $id = (int) $pdo->lastInsertId();
    log_company_activity($pdo, $companyId, $userId, 'api_key_created', 'api_key', (string) $id);
    $pdo->commit();
    echo json_encode(['ok' => true, 'id' => $id, 'key' => $generated['key']]);
} elseif ($method === 'DELETE') {
    $id = (int) ($body['id'] ?? 0);
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('UPDATE api_keys SET revoked_at = NOW() WHERE id = ? AND company_id = ? AND revoked_at IS NULL');
    $stmt->execute([$id, $companyId]);
    if (!$stmt->rowCount()) { $pdo->rollBack(); http_response_code(404); echo json_encode(['error' => 'API-Schlüssel nicht gefunden.']); exit; }
    log_company_activity($pdo, $companyId, $userId, 'api_key_revoked', 'api_key', (string) $id);
    $pdo->commit();
    echo json_encode(['ok' => true]);
} else {
    http_response_code(405); echo json_encode(['error' => 'Method Not Allowed']);
}
