<?php
/**
 * Pure helpers for the external integration API (no database or config access).
 * Validation, VAT grouping and booking drafts are kept here so they can be tested in isolation.
 */

const INTEGRATION_SCOPES = ['invoices:write', 'invoices:read', 'bookings:write', 'bookings:read'];
const INTEGRATION_VAT_RATES = [0.0, 2.6, 3.8, 8.1];
const INTEGRATION_LEGACY_VAT_RATES = [2.5, 3.7, 7.7];
const INTEGRATION_INVOICE_STATUSES = ['Entwurf', 'Versendet', 'Bezahlt'];

function integration_generate_key(): array {
    $key = 'bk_live_' . bin2hex(random_bytes(24));
    return ['key' => $key, 'prefix' => substr($key, 0, 14), 'hash' => integration_hash_key($key)];
}

function integration_hash_key(string $key): string {
    return hash('sha256', $key);
}

function integration_key_format_valid(string $key): bool {
    return preg_match('/^bk_live_[a-f0-9]{48}$/', $key) === 1;
}

function integration_default_settings(): array {
    return [
        'autoBook' => true,
        'bookingStartDate' => null,
        'receivableAccount' => '1100 FLL Debitoren',
        'bankAccount' => '1020 Bankguthaben',
        'revenueAccount' => '3200 Handelserlöse',
    ];
}

function integration_valid_date(mixed $value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return false;
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value && $value >= '2000-01-01' && $value <= '2100-12-31';
}

function integration_valid_account(mixed $value): bool {
    return is_string($value) && preg_match('/^\d{4}( \S.{0,99})?$/u', $value) === 1;
}

/** @return array{0: array, 1: list<array{field: string, message: string}>} */
function integration_normalize_settings(mixed $input): array {
    $settings = integration_default_settings();
    $errors = [];
    if ($input === null) return [$settings, $errors];
    if (!is_array($input) || array_is_list($input) && $input !== []) return [$settings, [['field' => 'settings', 'message' => 'Muss ein Objekt sein.']]];
    foreach ($input as $name => $value) {
        if (!array_key_exists($name, $settings)) { $errors[] = ['field' => "settings.$name", 'message' => 'Unbekannte Einstellung.']; continue; }
        if ($name === 'autoBook') {
            if (!is_bool($value)) $errors[] = ['field' => 'settings.autoBook', 'message' => 'Muss true oder false sein.'];
            else $settings[$name] = $value;
        } elseif ($name === 'bookingStartDate') {
            if ($value !== null && !integration_valid_date($value)) $errors[] = ['field' => 'settings.bookingStartDate', 'message' => 'Datum im Format JJJJ-MM-TT erforderlich.'];
            else $settings[$name] = $value;
        } elseif (!integration_valid_account($value)) {
            $errors[] = ['field' => "settings.$name", 'message' => 'Konto im Format "1020 Bankguthaben" erforderlich.'];
        } else {
            $settings[$name] = $value;
        }
    }
    return [$settings, $errors];
}

/** @return array{0: list<string>, 1: list<array{field: string, message: string}>} */
function integration_normalize_scopes(mixed $input): array {
    if (!is_array($input) || !array_is_list($input) || $input === [] ||
        count(array_filter($input, fn($scope) => !is_string($scope) || !in_array($scope, INTEGRATION_SCOPES, true))) > 0) {
        return [[], [['field' => 'scopes', 'message' => 'Mindestens ein gültiger Bereich erforderlich: ' . implode(', ', INTEGRATION_SCOPES)]]];
    }
    return [array_values(array_unique($input)), []];
}

function integration_vat_rate_allowed(float $rate, string $date): bool {
    $allowed = INTEGRATION_VAT_RATES;
    if ($date < '2024-01-01') $allowed = array_merge($allowed, INTEGRATION_LEGACY_VAT_RATES);
    foreach ($allowed as $candidate) {
        if (abs($candidate - $rate) < 0.0001) return true;
    }
    return false;
}

function integration_money(float $value): float {
    return round(round($value, 8), 2);
}

function integration_external_id_valid(mixed $value): bool {
    return is_string($value) && preg_match('/^[A-Za-z0-9._:\-]{1,100}$/', $value) === 1;
}

function integration_is_number(mixed $value): bool {
    return (is_int($value) || is_float($value)) && is_finite((float) $value);
}

function integration_text(mixed $value, int $max): ?string {
    if (!is_string($value)) return null;
    $value = trim($value);
    return mb_strlen($value) <= $max ? $value : null;
}

/**
 * Groups invoice lines by VAT rate and revenue account and rounds each group once.
 * @return array{groups: list<array>, net: float, vat: float, gross: float}
 */
function integration_invoice_groups(array $items, bool $vatIncluded, string $defaultAccount = ''): array {
    $sums = [];
    foreach ($items as $item) {
        $rate = (float) ($item['vatRate'] ?? 0);
        $account = (string) ($item['account'] ?? $item['revenueAccount'] ?? '') !== '' ? (string) ($item['account'] ?? $item['revenueAccount']) : $defaultAccount;
        $key = number_format($rate, 2, '.', '') . '|' . $account;
        $sums[$key] ??= ['rate' => $rate, 'account' => $account, 'sum' => 0.0];
        $sums[$key]['sum'] += (float) ($item['quantity'] ?? 1) * (float) ($item['unitPrice'] ?? 0);
    }
    $groups = [];
    $net = $vat = $gross = 0.0;
    foreach ($sums as $group) {
        $sum = integration_money($group['sum']);
        if ($vatIncluded) {
            $groupGross = $sum;
            $groupVat = integration_money($groupGross * $group['rate'] / (100 + $group['rate']));
            $groupNet = integration_money($groupGross - $groupVat);
        } else {
            $groupNet = $sum;
            $groupVat = integration_money($groupNet * $group['rate'] / 100);
            $groupGross = integration_money($groupNet + $groupVat);
        }
        $groups[] = ['rate' => $group['rate'], 'account' => $group['account'], 'net' => $groupNet, 'vat' => $groupVat, 'gross' => $groupGross];
        $net += $groupNet; $vat += $groupVat; $gross += $groupGross;
    }
    return ['groups' => $groups, 'net' => integration_money($net), 'vat' => integration_money($vat), 'gross' => integration_money($gross)];
}

/** @return array{0: array, 1: list<array{field: string, message: string}>} */
function integration_normalize_invoice(array $body, array $settings): array {
    $errors = [];
    $fail = function (string $field, string $message) use (&$errors): void { $errors[] = ['field' => $field, 'message' => $message]; };
    $allowed = ['externalId', 'number', 'date', 'dueDate', 'status', 'currency', 'vatIncluded', 'customer', 'items', 'iban', 'reference', 'notes', 'book'];
    foreach (array_diff(array_keys($body), $allowed) as $unknown) $fail((string) $unknown, 'Unbekanntes Feld.');

    $invoice = [];
    if (!integration_external_id_valid($body['externalId'] ?? null)) $fail('externalId', 'Erforderlich: 1–100 Zeichen aus A–Z, a–z, 0–9, . _ : -');
    $invoice['externalId'] = (string) ($body['externalId'] ?? '');

    $number = integration_text($body['number'] ?? null, 50);
    if ($number === null || $number === '') $fail('number', 'Rechnungsnummer erforderlich (max. 50 Zeichen).');
    $invoice['number'] = (string) $number;

    if (!integration_valid_date($body['date'] ?? null)) $fail('date', 'Datum im Format JJJJ-MM-TT erforderlich.');
    $invoice['date'] = (string) ($body['date'] ?? '');
    if (array_key_exists('dueDate', $body)) {
        if (!integration_valid_date($body['dueDate'])) $fail('dueDate', 'Datum im Format JJJJ-MM-TT erforderlich.');
        elseif (integration_valid_date($invoice['date']) && $body['dueDate'] < $invoice['date']) $fail('dueDate', 'Darf nicht vor dem Rechnungsdatum liegen.');
        $invoice['dueDate'] = (string) $body['dueDate'];
    } else {
        $invoice['dueDate'] = integration_valid_date($invoice['date']) ? date('Y-m-d', strtotime($invoice['date'] . ' +30 days')) : '';
    }

    $invoice['status'] = $body['status'] ?? 'Versendet';
    if (!is_string($invoice['status']) || !in_array($invoice['status'], INTEGRATION_INVOICE_STATUSES, true)) {
        $fail('status', 'Erlaubt: ' . implode(', ', INTEGRATION_INVOICE_STATUSES));
        $invoice['status'] = 'Versendet';
    }
    $invoice['currency'] = $body['currency'] ?? 'CHF';
    if (!is_string($invoice['currency']) || !preg_match('/^[A-Z]{3}$/', $invoice['currency'])) { $fail('currency', 'ISO-4217-Code erforderlich, z. B. CHF.'); $invoice['currency'] = 'CHF'; }
    $invoice['vatIncluded'] = $body['vatIncluded'] ?? false;
    if (!is_bool($invoice['vatIncluded'])) { $fail('vatIncluded', 'Muss true oder false sein.'); $invoice['vatIncluded'] = false; }

    $customer = $body['customer'] ?? null;
    if (!is_array($customer) || array_is_list($customer)) {
        $fail('customer', 'Objekt mit mindestens name oder company erforderlich.');
        $customer = [];
    }
    $limits = ['name' => 255, 'company' => 255, 'street' => 255, 'zip' => 20, 'city' => 100, 'country' => 2, 'email' => 255];
    foreach (array_diff(array_keys($customer), array_keys($limits)) as $unknown) $fail("customer.$unknown", 'Unbekanntes Feld.');
    $contact = [];
    foreach ($limits as $field => $max) {
        if (!array_key_exists($field, $customer) || $customer[$field] === null) { $contact[$field] = null; continue; }
        $text = integration_text($customer[$field], $max);
        if ($text === null) { $fail("customer.$field", "Text mit höchstens $max Zeichen erforderlich."); $contact[$field] = null; continue; }
        $contact[$field] = $text === '' ? null : $text;
    }
    if ($contact['email'] !== null && !filter_var($contact['email'], FILTER_VALIDATE_EMAIL)) $fail('customer.email', 'Ungültige E-Mail-Adresse.');
    if ($contact['country'] !== null && !preg_match('/^[A-Za-z]{2}$/', $contact['country'])) $fail('customer.country', 'ISO-3166-Alpha-2-Code erforderlich, z. B. CH.');
    $contact['country'] = strtoupper($contact['country'] ?? 'CH');
    $contact['name'] = $contact['name'] ?? $contact['company'];
    if ($contact['name'] === null) $fail('customer.name', 'name oder company erforderlich.');
    $invoice['customer'] = $contact;

    $invoice['items'] = [];
    $items = $body['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 200) {
        $fail('items', '1 bis 200 Positionen erforderlich.');
    } else {
        foreach ($items as $index => $item) {
            $path = "items[$index]";
            if (!is_array($item) || array_is_list($item)) { $fail($path, 'Objekt erforderlich.'); continue; }
            foreach (array_diff(array_keys($item), ['description', 'quantity', 'unit', 'unitPrice', 'vatRate', 'revenueAccount']) as $unknown) $fail("$path.$unknown", 'Unbekanntes Feld.');
            $description = integration_text($item['description'] ?? null, 500);
            if ($description === null || $description === '') $fail("$path.description", 'Beschreibung erforderlich (max. 500 Zeichen).');
            $quantity = $item['quantity'] ?? 1;
            if (!integration_is_number($quantity) || $quantity <= 0 || $quantity > 1000000) $fail("$path.quantity", 'Zahl grösser 0 erforderlich.');
            $unit = array_key_exists('unit', $item) ? integration_text($item['unit'], 20) : 'Stk';
            if ($unit === null) $fail("$path.unit", 'Text mit höchstens 20 Zeichen erforderlich.');
            $unitPrice = $item['unitPrice'] ?? null;
            if (!integration_is_number($unitPrice) || $unitPrice < 0 || $unitPrice > 1000000000) $fail("$path.unitPrice", 'Zahl ab 0 erforderlich (Gutschriften werden nicht unterstützt).');
            $rate = $item['vatRate'] ?? null;
            if (!integration_is_number($rate) || !integration_vat_rate_allowed((float) $rate, $invoice['date'])) {
                $fail("$path.vatRate", 'Erlaubte Sätze: 0, 2.6, 3.8, 8.1 (vor 2024 zusätzlich 2.5, 3.7, 7.7).');
            }
            $account = $item['revenueAccount'] ?? null;
            if ($account !== null && !integration_valid_account($account)) $fail("$path.revenueAccount", 'Konto im Format "3200 Handelserlöse" erforderlich.');
            $invoice['items'][] = [
                'description' => (string) $description, 'quantity' => (float) $quantity, 'unit' => (string) ($unit ?? 'Stk'),
                'unitPrice' => (float) ($unitPrice ?? 0), 'vatRate' => (float) ($rate ?? 0), 'account' => $account,
            ];
        }
    }

    foreach (['iban' => 50, 'reference' => 100, 'notes' => 5000] as $field => $max) {
        $text = array_key_exists($field, $body) && $body[$field] !== null ? integration_text($body[$field], $max) : null;
        if (array_key_exists($field, $body) && $body[$field] !== null && $text === null) $fail($field, "Text mit höchstens $max Zeichen erforderlich.");
        $invoice[$field] = $text === '' ? null : $text;
    }

    $book = $body['book'] ?? $settings['autoBook'];
    if (!is_bool($book)) { $fail('book', 'Muss true oder false sein.'); $book = false; }
    $invoice['book'] = $book && $invoice['status'] !== 'Entwurf';

    if (!$errors && $invoice['book']) {
        if ($invoice['currency'] !== 'CHF') {
            $fail('currency', 'Automatisches Buchen ist nur für CHF möglich. Mit "book": false übermitteln.');
        }
        if ($settings['bookingStartDate'] !== null && $invoice['date'] < $settings['bookingStartDate']) {
            $fail('date', 'Rechnungsdatum liegt vor dem Buchungsstart (' . $settings['bookingStartDate'] . ').');
        }
    }
    return [$invoice, $errors];
}

/** @return list<array> Booking drafts in the shape stored by bookings.php (one per VAT rate and revenue account). */
function integration_booking_drafts(array $invoice, array $settings): array {
    $totals = integration_invoice_groups($invoice['items'], $invoice['vatIncluded'], $settings['revenueAccount']);
    $paid = $invoice['status'] === 'Bezahlt';
    $multiple = count($totals['groups']) > 1;
    $drafts = [];
    foreach ($totals['groups'] as $group) {
        if ($group['gross'] <= 0) continue;
        $description = 'Rechnung ' . $invoice['number'] . ' · ' . $invoice['customer']['name'];
        if ($multiple) $description .= ' (' . rtrim(rtrim(number_format($group['rate'], 2, '.', ''), '0'), '.') . ' % MWST)';
        $drafts[] = [
            'date' => $invoice['date'], 'description' => mb_substr($description, 0, 500),
            'account' => $paid ? $settings['bankAccount'] : $settings['receivableAccount'], 'contraAccount' => $group['account'],
            'category' => 'Ertrag', 'amount' => $group['gross'], 'vatAmount' => $group['vat'], 'vatRate' => $group['rate'],
            'currency' => 'CHF', 'paymentStatus' => $paid ? 'Bezahlt' : 'Offen', 'type' => 'Einnahme', 'dueDate' => $invoice['dueDate'],
        ];
    }
    return $drafts;
}

/** @return array{0: array, 1: list<array{field: string, message: string}>} */
function integration_normalize_booking(array $body, array $settings): array {
    $errors = [];
    $fail = function (string $field, string $message) use (&$errors): void { $errors[] = ['field' => $field, 'message' => $message]; };
    $allowed = ['externalId', 'date', 'description', 'account', 'contraAccount', 'category', 'amount', 'vatRate', 'vatAmount', 'currency', 'paymentStatus', 'type', 'dueDate'];
    foreach (array_diff(array_keys($body), $allowed) as $unknown) $fail((string) $unknown, 'Unbekanntes Feld.');

    if (!integration_external_id_valid($body['externalId'] ?? null)) $fail('externalId', 'Erforderlich: 1–100 Zeichen aus A–Z, a–z, 0–9, . _ : -');
    if (!integration_valid_date($body['date'] ?? null)) $fail('date', 'Datum im Format JJJJ-MM-TT erforderlich.');
    $date = (string) ($body['date'] ?? '');
    $description = integration_text($body['description'] ?? null, 500);
    if ($description === null || $description === '') $fail('description', 'Beschreibung erforderlich (max. 500 Zeichen).');
    foreach (['account', 'contraAccount'] as $field) {
        if (!integration_valid_account($body[$field] ?? null)) $fail($field, 'Konto im Format "1020 Bankguthaben" erforderlich.');
    }
    $type = $body['type'] ?? null;
    if (!in_array($type, ['Einnahme', 'Ausgabe'], true)) $fail('type', 'Erlaubt: Einnahme, Ausgabe.');
    $status = $body['paymentStatus'] ?? 'Offen';
    if (!in_array($status, ['Offen', 'Bezahlt'], true)) $fail('paymentStatus', 'Erlaubt: Offen, Bezahlt.');
    $currency = $body['currency'] ?? 'CHF';
    if ($currency !== 'CHF') $fail('currency', 'Über die API werden nur CHF-Buchungen unterstützt.');
    $category = array_key_exists('category', $body) ? integration_text($body['category'], 100) : '';
    if ($category === null) $fail('category', 'Text mit höchstens 100 Zeichen erforderlich.');
    $amount = $body['amount'] ?? null;
    if (!integration_is_number($amount) || $amount <= 0 || $amount > 1000000000) $fail('amount', 'Bruttobetrag grösser 0 erforderlich.');
    $rate = $body['vatRate'] ?? null;
    if (!integration_is_number($rate) || !integration_vat_rate_allowed((float) $rate, $date)) $fail('vatRate', 'Erlaubte Sätze: 0, 2.6, 3.8, 8.1 (vor 2024 zusätzlich 2.5, 3.7, 7.7).');
    $due = $body['dueDate'] ?? null;
    if ($due !== null && !integration_valid_date($due)) $fail('dueDate', 'Datum im Format JJJJ-MM-TT erforderlich.');

    $vatAmount = null;
    if (!$errors) {
        $expected = integration_money((float) $amount * (float) $rate / (100 + (float) $rate));
        $vatAmount = $body['vatAmount'] ?? $expected;
        if (!integration_is_number($vatAmount) || abs((float) $vatAmount - $expected) > 0.02) {
            $fail('vatAmount', "Passt nicht zu Betrag und Satz (erwartet $expected, Bruttobetrag inkl. MWST).");
        }
        if ($settings['bookingStartDate'] !== null && $date < $settings['bookingStartDate']) {
            $fail('date', 'Buchungsdatum liegt vor dem Buchungsstart (' . $settings['bookingStartDate'] . ').');
        }
    }
    return [[
        'externalId' => (string) ($body['externalId'] ?? ''), 'date' => $date, 'description' => (string) $description,
        'account' => (string) ($body['account'] ?? ''), 'contraAccount' => (string) ($body['contraAccount'] ?? ''),
        'category' => (string) $category, 'amount' => integration_money((float) $amount), 'vatAmount' => $vatAmount !== null ? integration_money((float) $vatAmount) : null,
        'vatRate' => (float) $rate, 'currency' => 'CHF', 'paymentStatus' => (string) $status, 'type' => (string) $type, 'dueDate' => $due,
    ], $errors];
}

function integration_canonical_hash(array $body): string {
    $sort = function (mixed $value) use (&$sort): mixed {
        if (!is_array($value)) return $value;
        $value = array_map($sort, $value);
        if (!array_is_list($value)) ksort($value);
        return $value;
    };
    return hash('sha256', json_encode($sort($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
}

function integration_booking_shape(array $row): array {
    return [
        'id' => $row['id'], 'date' => $row['date'], 'description' => $row['description'], 'account' => $row['account'],
        'contraAccount' => $row['contra_account'], 'category' => $row['category'] ?? '', 'amount' => (float) $row['amount'],
        'vatAmount' => $row['vat_amount'] !== null ? (float) $row['vat_amount'] : null, 'vatRate' => (float) $row['vat_rate'],
        'currency' => $row['currency'], 'paymentStatus' => $row['payment_status'], 'type' => $row['type'], 'dueDate' => $row['due_date'] ?? null,
    ];
}

function integration_invoice_shape(array $row): array {
    $items = json_decode($row['items_json'] ?? '[]', true) ?: [];
    $totals = integration_invoice_groups($items, (bool) ($row['vat_included'] ?? false));
    return [
        'id' => $row['id'], 'number' => $row['number'], 'date' => $row['date'], 'dueDate' => $row['due_date'], 'status' => $row['status'],
        'currency' => $row['currency'], 'vatIncluded' => (bool) ($row['vat_included'] ?? false), 'contactName' => $row['contact_name'],
        'totals' => ['net' => $totals['net'], 'vat' => $totals['vat'], 'gross' => $totals['gross']],
        'vatBreakdown' => array_map(fn($g) => ['rate' => $g['rate'], 'net' => $g['net'], 'vat' => $g['vat'], 'gross' => $g['gross']], $totals['groups']),
    ];
}
