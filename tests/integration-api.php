<?php
define('JWT_SECRET', 'integration-test-secret-integration-test-secret');
require __DIR__ . '/../api/integration_core.php';
require __DIR__ . '/../api/webhook_lib.php';

function expect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$settings = integration_default_settings();
$settings['bookingStartDate'] = '2027-01-01';
$valid = [
    'externalId' => 'ER-2027-0001', 'number' => 'RE-2027-0001', 'date' => '2027-01-15', 'status' => 'Versendet',
    'customer' => ['name' => 'Anna Muster', 'email' => 'anna@example.test'],
    'items' => [
        ['description' => 'Kurs', 'quantity' => 2, 'unitPrice' => 100, 'vatRate' => 8.1],
        ['description' => 'Buch', 'quantity' => 1, 'unitPrice' => 20, 'vatRate' => 2.6],
        ['description' => 'Spende', 'quantity' => 1, 'unitPrice' => 10, 'vatRate' => 0],
    ],
];

// VAT is grouped per rate and booked as gross amount with its VAT share.
[$invoice, $errors] = integration_normalize_invoice($valid, $settings);
expect($errors === [], 'Gültige Rechnung wurde abgelehnt: ' . json_encode($errors));
$drafts = integration_booking_drafts($invoice, $settings);
expect(count($drafts) === 3, 'Pro Steuersatz muss eine Buchung entstehen');
$byRate = [];
foreach ($drafts as $draft) $byRate[(string) $draft['vatRate']] = $draft;
expect($byRate['8.1']['amount'] === 216.2 && $byRate['8.1']['vatAmount'] === 16.2, 'Satz 8.1 falsch berechnet');
expect($byRate['2.6']['amount'] === 20.52 && $byRate['2.6']['vatAmount'] === 0.52, 'Satz 2.6 falsch berechnet');
expect($byRate['0']['amount'] === 10.0 && $byRate['0']['vatAmount'] === 0.0, 'Satz 0 falsch berechnet');
expect($drafts[0]['account'] === '1100 FLL Debitoren' && $drafts[0]['paymentStatus'] === 'Offen' && $drafts[0]['type'] === 'Einnahme', 'Offene Rechnung falsch kontiert');

// Totals recomputed from stored items (with their revenue accounts) match the booked amounts.
$split = $valid;
$split['items'] = [
    ['description' => 'A', 'quantity' => 1, 'unitPrice' => 10.05, 'vatRate' => 8.1, 'revenueAccount' => '3200 Handelserlöse'],
    ['description' => 'B', 'quantity' => 1, 'unitPrice' => 10.05, 'vatRate' => 8.1, 'revenueAccount' => '3400 Dienstleistungen'],
];
[$invoice] = integration_normalize_invoice($split, $settings);
$booked = integration_invoice_groups($invoice['items'], false, $settings['revenueAccount']);
$stored = array_map(fn($item) => ['quantity' => $item['quantity'], 'unitPrice' => $item['unitPrice'], 'vatRate' => $item['vatRate'], 'revenueAccount' => $item['account']], $invoice['items']);
expect($booked['gross'] === 21.72 && integration_invoice_groups($stored, false)['gross'] === 21.72, 'Totals aus gespeicherten Positionen weichen von den Buchungen ab');

// Prices including VAT: VAT is extracted from the gross amount.
$inclusive = $valid;
$inclusive['vatIncluded'] = true;
$inclusive['items'] = [['description' => 'Kurs', 'quantity' => 1, 'unitPrice' => 108.10, 'vatRate' => 8.1]];
[$invoice] = integration_normalize_invoice($inclusive, $settings);
$totals = integration_invoice_groups($invoice['items'], true);
expect($totals['gross'] === 108.1 && $totals['vat'] === 8.1 && $totals['net'] === 100.0, 'Inklusive MWST falsch berechnet');

// Paid invoices are booked to the bank account.
$paid = $valid;
$paid['status'] = 'Bezahlt';
[$invoice] = integration_normalize_invoice($paid, $settings);
expect(integration_booking_drafts($invoice, $settings)[0]['account'] === '1020 Bankguthaben', 'Bezahlte Rechnung nicht auf Bank gebucht');

// Booking start date, drafts, currencies and unsupported VAT rates are rejected.
$early = $valid;
$early['date'] = '2026-12-31';
expect(integration_normalize_invoice($early, $settings)[1] !== [], 'Datum vor Buchungsstart wurde akzeptiert');
$early['book'] = false;
expect(integration_normalize_invoice($early, $settings)[1] === [], 'Ohne Buchung darf das Startdatum nicht blockieren');
$sketch = $valid;
$sketch['status'] = 'Entwurf';
expect(integration_normalize_invoice($sketch, $settings)[0]['book'] === false, 'Entwurf darf nicht gebucht werden');
$eur = $valid;
$eur['currency'] = 'EUR';
expect(integration_normalize_invoice($eur, $settings)[1] !== [], 'EUR-Rechnung wurde automatisch gebucht');
$badRate = $valid;
$badRate['items'][0]['vatRate'] = 7.7;
expect(integration_normalize_invoice($badRate, $settings)[1] !== [], 'Veralteter Satz 7.7 wurde 2027 akzeptiert');
$stringPrice = $valid;
$stringPrice['items'][0]['unitPrice'] = '100';
expect(integration_normalize_invoice($stringPrice, $settings)[1] !== [], 'Betrag als Text wurde akzeptiert');
$negative = $valid;
$negative['items'][0]['unitPrice'] = -5;
expect(integration_normalize_invoice($negative, $settings)[1] !== [], 'Negativer Betrag wurde akzeptiert');
$unknown = $valid;
$unknown['surprise'] = true;
expect(integration_normalize_invoice($unknown, $settings)[1] !== [], 'Unbekanntes Feld wurde akzeptiert');

// Direct bookings validate VAT consistency.
$booking = ['externalId' => 'B-1', 'date' => '2027-02-01', 'description' => 'Miete', 'account' => '6000 Raumaufwand', 'contraAccount' => '1020 Bankguthaben',
    'type' => 'Ausgabe', 'amount' => 1081, 'vatRate' => 8.1, 'paymentStatus' => 'Bezahlt'];
[$normalized, $errors] = integration_normalize_booking($booking, $settings);
expect($errors === [] && $normalized['vatAmount'] === 81.0, 'MWST-Anteil der Buchung falsch berechnet');
$booking['vatAmount'] = 10;
expect(integration_normalize_booking($booking, $settings)[1] !== [], 'Falscher MWST-Betrag wurde akzeptiert');

// Idempotency hash ignores key order but not content.
expect(integration_canonical_hash(['a' => 1, 'b' => ['x' => 1, 'y' => 2]]) === integration_canonical_hash(['b' => ['y' => 2, 'x' => 1], 'a' => 1]), 'Hash hängt von Schlüsselreihenfolge ab');
expect(integration_canonical_hash(['a' => 1]) !== integration_canonical_hash(['a' => 2]), 'Hash ignoriert Inhalt');

// API keys: format, hashing.
$generated = integration_generate_key();
expect(integration_key_format_valid($generated['key']) && $generated['hash'] === integration_hash_key($generated['key']) && !str_contains($generated['hash'], $generated['key']), 'API-Schlüssel ungültig');

// Webhooks: signatures, encrypted secrets and SSRF protection.
$secret = webhook_generate_secret();
expect(webhook_decrypt_secret(webhook_encrypt_secret($secret)) === $secret, 'Webhook-Geheimnis nicht entschlüsselbar');
expect(webhook_signature($secret, 100, '{}') === 'v1=' . hash_hmac('sha256', '100.{}', $secret), 'Signatur falsch');
$public = fn() => ['93.184.216.34'];
expect(webhook_validate_url('https://example.test/hook', $public)[0] === null, 'Öffentliche URL abgelehnt');
foreach (['http://example.test/hook', 'https://user:pw@example.test/hook', 'ftp://example.test/hook', 'https:///hook'] as $url) {
    expect(webhook_validate_url($url, $public)[0] !== null, "URL wurde akzeptiert: $url");
}
foreach (['127.0.0.1', '10.0.0.5', '192.168.1.1', '169.254.169.254', '::1', '::ffff:127.0.0.1', 'fd00::1', 'fe80::1'] as $ip) {
    expect(webhook_validate_url('https://example.test/hook', fn() => [$ip])[0] !== null, "Interne Adresse wurde akzeptiert: $ip");
}
expect(webhook_validate_url('https://example.test/hook', fn() => ['93.184.216.34', '10.0.0.1'])[0] !== null, 'Gemischte Auflösung wurde akzeptiert');
echo "Integrations-API: MWST-Gruppen, Validierung, Idempotenz und Webhook-Schutz erfolgreich.\n";
