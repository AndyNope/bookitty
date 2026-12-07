<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/activity_lib.php';
require_once __DIR__ . '/webhook_lib.php';

set_cors_headers();

$userId = effective_uid();
$actorId = (int) get_auth_payload()['sub'];
$pdo    = get_db();
$method = $_SERVER['REQUEST_METHOD'];

// ─── Helpers ──────────────────────────────────────────────────────────────────
function row_to_invoice(array $row): array {
    return [
        'id'             => $row['id'],
        'number'         => $row['number'],
        'date'           => $row['date'],
        'dueDate'        => $row['due_date'],
        'status'         => $row['status'],
        'contactId'      => $row['contact_id'] ?? null,
        'contactName'    => $row['contact_name'],
        'contactCompany' => $row['contact_company'] ?? null,
        'contactStreet'  => $row['contact_street']  ?? null,
        'contactZip'     => $row['contact_zip']     ?? null,
        'contactCity'    => $row['contact_city']    ?? null,
        'contactCountry' => $row['contact_country'],
        'contactEmail'   => $row['contact_email']   ?? null,
        'iban'           => $row['iban']             ?? null,
        'reference'      => $row['reference']        ?? null,
        'items'          => json_decode($row['items_json'] ?? '[]', true),
        'currency'       => $row['currency'],
        'vatIncluded'    => (bool) ($row['vat_included'] ?? false),
        'templateId'     => $row['template_id'] ?? null,
        'notes'          => $row['notes']            ?? null,
    ];
}

function webhook_invoice_data(PDO $pdo, int $companyId, string $id): array {
    $stmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? AND user_id = ?');
    $stmt->execute([$id, $companyId]);
    $row = $stmt->fetch();
    return $row ? integration_invoice_shape($row) : ['id' => $id];
}

// ─── GET – list invoices ──────────────────────────────────────────────────────
if ($method === 'GET') {
    $stmt = $pdo->prepare('SELECT * FROM invoices WHERE user_id = ? ORDER BY date DESC, created_at DESC');
    $stmt->execute([$userId]);
    echo json_encode(array_map('row_to_invoice', $stmt->fetchAll()));

// ─── POST – create invoice ────────────────────────────────────────────────────
} elseif ($method === 'POST') {
    $d  = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = $d['id'] ?? bin2hex(random_bytes(16));

    if (empty(trim($d['contactName'] ?? ''))) {
        http_response_code(400);
        echo json_encode(['error' => 'Empfängername ist erforderlich']);
        exit;
    }

    $pdo->beginTransaction();
    $pdo->prepare(
        'INSERT INTO invoices
             (id, user_id, number, date, due_date, status, contact_id, contact_name,
              contact_company, contact_street, contact_zip, contact_city, contact_country,
                    contact_email, iban, reference, items_json, currency, vat_included, template_id, notes)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $id, $userId,
        $d['number']         ?? '',
        $d['date']           ?? date('Y-m-d'),
        $d['dueDate']        ?? date('Y-m-d', strtotime('+30 days')),
        $d['status']         ?? 'Entwurf',
        $d['contactId']      ?? null,
        $d['contactName']    ?? '',
        $d['contactCompany'] ?? null,
        $d['contactStreet']  ?? null,
        $d['contactZip']     ?? null,
        $d['contactCity']    ?? null,
        $d['contactCountry'] ?? 'CH',
        $d['contactEmail']   ?? null,
        $d['iban']           ?? null,
        $d['reference']      ?? null,
        json_encode($d['items'] ?? []),
        $d['currency']       ?? 'CHF',
        !empty($d['vatIncluded']) ? 1 : 0,
        $d['templateId']     ?? null,
        $d['notes']          ?? null,
    ]);
    log_company_activity($pdo, $userId, $actorId, 'invoice_created', 'invoice', (string) $id);
    $pdo->commit();
    webhook_queue($pdo, $userId, 'invoice.created', webhook_invoice_data($pdo, $userId, (string) $id));
    echo json_encode(['ok' => true, 'id' => $id]);

// ─── PUT – update invoice ─────────────────────────────────────────────────────
} elseif ($method === 'PUT') {
    $d  = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = $d['id'] ?? '';

    if ($id === '') {
        http_response_code(400);
        echo json_encode(['error' => 'ID erforderlich']);
        exit;
    }

    $pdo->beginTransaction();
    $check = $pdo->prepare('SELECT status FROM invoices WHERE id = ? AND user_id = ? FOR UPDATE');
    $check->execute([$id, $userId]);
    $previousStatus = $check->fetchColumn();
    if ($previousStatus === false) { $pdo->rollBack(); http_response_code(404); echo json_encode(['error' => 'Rechnung nicht gefunden']); exit; }
    $pdo->prepare(
        'UPDATE invoices
            SET number=?, date=?, due_date=?, status=?, contact_id=?, contact_name=?,
                contact_company=?, contact_street=?, contact_zip=?, contact_city=?,
                contact_country=?, contact_email=?, iban=?, reference=?,
                items_json=?, currency=?, vat_included=?, template_id=?, notes=?
          WHERE id=? AND user_id=?'
    )->execute([
        $d['number']         ?? '',
        $d['date']           ?? date('Y-m-d'),
        $d['dueDate']        ?? date('Y-m-d', strtotime('+30 days')),
        $d['status']         ?? 'Entwurf',
        $d['contactId']      ?? null,
        $d['contactName']    ?? '',
        $d['contactCompany'] ?? null,
        $d['contactStreet']  ?? null,
        $d['contactZip']     ?? null,
        $d['contactCity']    ?? null,
        $d['contactCountry'] ?? 'CH',
        $d['contactEmail']   ?? null,
        $d['iban']           ?? null,
        $d['reference']      ?? null,
        json_encode($d['items'] ?? []),
        $d['currency']       ?? 'CHF',
        !empty($d['vatIncluded']) ? 1 : 0,
        $d['templateId']     ?? null,
        $d['notes']          ?? null,
        $id, $userId,
    ]);
    log_company_activity($pdo, $userId, $actorId, 'invoice_changed', 'invoice', (string) $id);
    $pdo->commit();
    if ($previousStatus !== 'Bezahlt' && ($d['status'] ?? '') === 'Bezahlt') {
        webhook_queue($pdo, $userId, 'invoice.paid', webhook_invoice_data($pdo, $userId, (string) $id));
    }
    echo json_encode(['ok' => true]);

// ─── DELETE – remove invoice ──────────────────────────────────────────────────
} elseif ($method === 'DELETE') {
    $d  = json_decode(file_get_contents('php://input'), true) ?? [];
    $id = $d['id'] ?? '';

    if ($id === '') {
        http_response_code(400);
        echo json_encode(['error' => 'ID erforderlich']);
        exit;
    }

    $pdo->beginTransaction();
    $delete = $pdo->prepare('DELETE FROM invoices WHERE id=? AND user_id=?');
    $delete->execute([$id, $userId]);
    if (!$delete->rowCount()) { $pdo->rollBack(); http_response_code(404); echo json_encode(['error' => 'Rechnung nicht gefunden']); exit; }
    log_company_activity($pdo, $userId, $actorId, 'invoice_deleted', 'invoice', (string) $id);
    $pdo->commit();
    echo json_encode(['ok' => true]);
}
