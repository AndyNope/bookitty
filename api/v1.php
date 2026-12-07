<?php
/**
 * Bookitty Integration API v1 (server-to-server, authenticated with an API key).
 *
 *   GET  /api/v1.php/ping
 *   POST /api/v1.php/invoices                       – create invoice (+ bookings), idempotent by externalId
 *   GET  /api/v1.php/invoices/{externalId}
 *   POST /api/v1.php/invoices/{externalId}/payment  – mark invoice as paid
 *   POST /api/v1.php/bookings                       – create booking, idempotent by externalId
 *   GET  /api/v1.php/bookings/{externalId}
 *
 * Fallback without PATH_INFO support: /api/v1.php?path=invoices/{externalId}
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/integration_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
set_exception_handler(function (Throwable $error): void {
    error_log('Integration API: ' . $error->getMessage() . ' @ ' . $error->getFile() . ':' . $error->getLine());
    if (!headers_sent()) http_response_code(500);
    echo json_encode(['error' => ['code' => 'internal_error', 'message' => 'Interner Fehler. Bitte später erneut versuchen.']]);
});

$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'OPTIONS') { http_response_code(204); exit; }
$segments = array_values(array_filter(explode('/', trim((string) ($_SERVER['PATH_INFO'] ?? $_GET['path'] ?? ''), '/')), fn($part) => $part !== ''));
$resource = $segments[0] ?? 'ping';
$externalId = $segments[1] ?? null;
$action = $segments[2] ?? null;
if ($externalId !== null && !integration_external_id_valid($externalId) || count($segments) > 3) {
    integration_error(404, 'not_found', 'Unbekannter Pfad.');
}

$pdo = get_db();
$key = integration_authenticate($pdo);
$companyId = $key['companyId'];
$settings = $key['settings'];

if ($resource === 'ping' && $externalId === null && $method === 'GET') {
    integration_respond(200, ['ok' => true, 'apiVersion' => 1, 'key' => ['name' => $key['name'], 'scopes' => $key['scopes']], 'settings' => $settings]);
}

// ─── Invoices ────────────────────────────────────────────────────────────────
if ($resource === 'invoices' && $externalId === null && $method === 'POST') {
    integration_require_scope($key, 'invoices:write');
    $body = integration_read_body();
    $hash = integration_canonical_hash($body);
    [$invoice, $errors] = integration_normalize_invoice($body, $settings);
    if ($errors) {
        $existing = integration_external_id_valid($body['externalId'] ?? null) ? integration_find_record($pdo, $companyId, 'invoice', $body['externalId']) : null;
        if ($existing) integration_replay_or_conflict($existing, $hash);
        integration_error(422, 'validation_failed', 'Die Rechnung ist ungültig.', $errors);
    }

    $pdo->beginTransaction();
    // Serialises invoice creation per company so the number check below cannot race.
    $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$companyId]);
    $record = integration_claim($pdo, $companyId, $key['id'], 'invoice', $invoice['externalId'], $hash);
    if ($record) { $pdo->rollBack(); integration_replay_or_conflict($record, $hash); }
    $number = $pdo->prepare('SELECT 1 FROM invoices WHERE user_id = ? AND number = ? LIMIT 1');
    $number->execute([$companyId, $invoice['number']]);
    if ($number->fetchColumn()) {
        $pdo->rollBack();
        integration_error(409, 'duplicate_invoice_number', 'Eine Rechnung mit dieser Nummer existiert bereits.');
    }

    $totals = integration_invoice_groups($invoice['items'], $invoice['vatIncluded'], $settings['revenueAccount']);
    $drafts = $invoice['book'] ? integration_booking_drafts($invoice, $settings) : [];
    $invoiceId = bin2hex(random_bytes(16));
    $customer = $invoice['customer'];
    $pdo->prepare('INSERT INTO invoices (id, user_id, number, date, due_date, status, contact_name, contact_company, contact_street, contact_zip, contact_city,
            contact_country, contact_email, iban, reference, items_json, currency, vat_included, notes)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
        $invoiceId, $companyId, $invoice['number'], $invoice['date'], $invoice['dueDate'], $invoice['status'], $customer['name'], $customer['company'],
        $customer['street'], $customer['zip'], $customer['city'], $customer['country'], $customer['email'], $invoice['iban'], $invoice['reference'],
        json_encode(array_map(fn($item) => ['description' => $item['description'], 'quantity' => $item['quantity'], 'unit' => $item['unit'],
            'unitPrice' => $item['unitPrice'], 'vatRate' => $item['vatRate'], 'revenueAccount' => $item['account'] ?? $settings['revenueAccount']], $invoice['items'])),
        $invoice['currency'], $invoice['vatIncluded'] ? 1 : 0, $invoice['notes'],
    ]);
    $bookingIds = integration_insert_bookings($pdo, $companyId, $drafts);
    log_company_activity($pdo, $companyId, null, 'api_invoice_created', 'invoice', $invoiceId);
    foreach ($bookingIds as $bookingId) log_company_activity($pdo, $companyId, null, 'api_booking_created', 'booking', $bookingId);
    $response = [
        'ok' => true, 'duplicate' => false, 'id' => $invoiceId, 'externalId' => $invoice['externalId'], 'status' => $invoice['status'],
        'booked' => count($bookingIds) > 0, 'bookingIds' => $bookingIds,
        'totals' => ['net' => $totals['net'], 'vat' => $totals['vat'], 'gross' => $totals['gross'], 'currency' => $invoice['currency']],
        'vatBreakdown' => array_map(fn($g) => ['rate' => $g['rate'], 'net' => $g['net'], 'vat' => $g['vat'], 'gross' => $g['gross']], $totals['groups']),
    ];
    $pdo->prepare('UPDATE integration_records SET internal_id = ?, response_json = ? WHERE company_id = ? AND resource = ? AND external_id = ?')
        ->execute([$invoiceId, json_encode(['duplicate' => false] + $response, INTEGRATION_JSON_FLAGS), $companyId, 'invoice', $invoice['externalId']]);
    $pdo->commit();

    $row = $pdo->prepare('SELECT * FROM invoices WHERE id = ?');
    $row->execute([$invoiceId]);
    webhook_queue($pdo, $companyId, 'invoice.created', integration_invoice_shape($row->fetch()) + ['externalId' => $invoice['externalId']], 'api');
    webhook_queue_bookings($pdo, $companyId, $bookingIds, 'api');
    integration_respond(201, $response);
}

if ($resource === 'invoices' && $externalId !== null && $action === null && $method === 'GET') {
    integration_require_scope($key, 'invoices:read');
    $record = integration_find_record($pdo, $companyId, 'invoice', $externalId);
    $stored = json_decode($record['response_json'] ?? '', true);
    $row = $pdo->prepare('SELECT * FROM invoices WHERE id = ? AND user_id = ?');
    $row->execute([$record['internal_id'] ?? '', $companyId]);
    $invoice = $row->fetch();
    if (!$invoice) integration_error(404, 'not_found', 'Rechnung nicht gefunden.');
    integration_respond(200, ['externalId' => $externalId, 'bookingIds' => $stored['bookingIds'] ?? []] + integration_invoice_shape($invoice));
}

if ($resource === 'invoices' && $externalId !== null && $action === 'payment' && $method === 'POST') {
    integration_require_scope($key, 'invoices:write');
    $body = integration_read_body(true);
    foreach (array_diff(array_keys($body), ['amount']) as $unknown) {
        integration_error(422, 'validation_failed', 'Unbekanntes Feld.', [['field' => (string) $unknown, 'message' => 'Unbekanntes Feld.']]);
    }
    $record = integration_find_record($pdo, $companyId, 'invoice', $externalId);
    if (!$record) integration_error(404, 'not_found', 'Rechnung nicht gefunden.');
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT * FROM invoices WHERE id = ? AND user_id = ? FOR UPDATE');
    $stmt->execute([$record['internal_id'], $companyId]);
    $row = $stmt->fetch();
    if (!$row) { $pdo->rollBack(); integration_error(404, 'not_found', 'Rechnung nicht gefunden.'); }
    $shape = integration_invoice_shape($row);
    if ($row['status'] === 'Bezahlt') {
        $pdo->rollBack();
        integration_respond(200, ['ok' => true, 'duplicate' => true, 'externalId' => $externalId, 'status' => 'Bezahlt']);
    }
    if (!in_array($row['status'], ['Versendet', 'Überfällig'], true)) {
        $pdo->rollBack();
        integration_error(409, 'invalid_status', 'Nur versendete Rechnungen können als bezahlt markiert werden (aktuell: ' . $row['status'] . ').');
    }
    if (array_key_exists('amount', $body) && (!integration_is_number($body['amount']) || abs((float) $body['amount'] - $shape['totals']['gross']) > 0.005)) {
        $pdo->rollBack();
        integration_error(422, 'partial_payment_unsupported', 'Nur vollständige Zahlungen werden unterstützt (Rechnungstotal ' . $shape['totals']['gross'] . ').');
    }
    $pdo->prepare('UPDATE invoices SET status = ? WHERE id = ? AND user_id = ?')->execute(['Bezahlt', $row['id'], $companyId]);
    $stored = json_decode($record['response_json'] ?? '', true);
    $bookingIds = array_values(array_filter($stored['bookingIds'] ?? [], 'is_string'));
    if ($bookingIds) {
        $marks = implode(',', array_fill(0, count($bookingIds), '?'));
        $pdo->prepare("UPDATE bookings SET payment_status = 'Bezahlt' WHERE user_id = ? AND id IN ($marks)")->execute([$companyId, ...$bookingIds]);
    }
    log_company_activity($pdo, $companyId, null, 'api_invoice_paid', 'invoice', $row['id']);
    $pdo->commit();
    $shape['status'] = 'Bezahlt';
    webhook_queue($pdo, $companyId, 'invoice.paid', $shape + ['externalId' => $externalId], 'api');
    integration_respond(200, ['ok' => true, 'duplicate' => false, 'externalId' => $externalId, 'status' => 'Bezahlt', 'bookingIds' => $bookingIds]);
}

// ─── Bookings ────────────────────────────────────────────────────────────────
if ($resource === 'bookings' && $externalId === null && $method === 'POST') {
    integration_require_scope($key, 'bookings:write');
    $body = integration_read_body();
    $hash = integration_canonical_hash($body);
    [$booking, $errors] = integration_normalize_booking($body, $settings);
    if ($errors) {
        $existing = integration_external_id_valid($body['externalId'] ?? null) ? integration_find_record($pdo, $companyId, 'booking', $body['externalId']) : null;
        if ($existing) integration_replay_or_conflict($existing, $hash);
        integration_error(422, 'validation_failed', 'Die Buchung ist ungültig.', $errors);
    }
    $pdo->beginTransaction();
    $record = integration_claim($pdo, $companyId, $key['id'], 'booking', $booking['externalId'], $hash);
    if ($record) { $pdo->rollBack(); integration_replay_or_conflict($record, $hash); }
    [$bookingId] = integration_insert_bookings($pdo, $companyId, [$booking]);
    log_company_activity($pdo, $companyId, null, 'api_booking_created', 'booking', $bookingId);
    $response = ['ok' => true, 'duplicate' => false, 'id' => $bookingId, 'externalId' => $booking['externalId']];
    $pdo->prepare('UPDATE integration_records SET internal_id = ?, response_json = ? WHERE company_id = ? AND resource = ? AND external_id = ?')
        ->execute([$bookingId, json_encode($response, INTEGRATION_JSON_FLAGS), $companyId, 'booking', $booking['externalId']]);
    $pdo->commit();
    webhook_queue_bookings($pdo, $companyId, [$bookingId], 'api');
    integration_respond(201, $response);
}

if ($resource === 'bookings' && $externalId !== null && $action === null && $method === 'GET') {
    integration_require_scope($key, 'bookings:read');
    $record = integration_find_record($pdo, $companyId, 'booking', $externalId);
    $row = $pdo->prepare('SELECT * FROM bookings WHERE id = ? AND user_id = ?');
    $row->execute([$record['internal_id'] ?? '', $companyId]);
    $booking = $row->fetch();
    if (!$booking) integration_error(404, 'not_found', 'Buchung nicht gefunden.');
    integration_respond(200, ['externalId' => $externalId] + integration_booking_shape($booking));
}

if (in_array($resource, ['ping', 'invoices', 'bookings'], true)) {
    integration_error(405, 'method_not_allowed', 'Methode für diesen Pfad nicht erlaubt.');
}
integration_error(404, 'not_found', 'Unbekannter Pfad.');
