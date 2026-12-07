# Bookitty Integrations-API

Mit der Integrations-API übernehmen andere Systeme (z. B. ein Buchungs- oder Shopsystem) Rechnungen und Buchungen automatisch in Bookitty. Über Webhooks meldet Bookitty Ereignisse an andere Systeme zurück.

Einrichtung: **Einstellungen → Integrationen** (nur Firmeninhaber). Voraussetzung ist ein aktives Abo. Vor dem ersten Einsatz muss die Datenbankmigration `api/migrate.php` ausgeführt sein.

## Grundlagen

- Basis-URL: `https://<bookitty-domain>/api/v1`
- Authentifizierung: `Authorization: Bearer bk_live_…` (API-Schlüssel). Schlüssel nur serverseitig verwenden, nie im Browser. Sie werden nur als Hash gespeichert und einmal angezeigt; Widerruf wirkt sofort.
- Format: JSON (`Content-Type: application/json`), Beträge sind JSON-Zahlen (keine Texte), Daten `JJJJ-MM-TT`.
- Bisherige URLs mit `/api/v1.php` bleiben nutzbar, einschliesslich des Pfad-Fallbacks `/api/v1.php?path=invoices/ER-1`.
- Limit: 120 Anfragen pro Minute und Schlüssel (`429`, Header `Retry-After`). Body höchstens 1 MB.
- Fehler: `{"error": {"code": "...", "message": "...", "details": [{"field": "...", "message": "..."}]}}`

| Status | Code | Bedeutung |
|---|---|---|
| 401 | `invalid_api_key` | Schlüssel fehlt, ungültig oder widerrufen |
| 402 | `subscription_required` | Kein aktives Abo |
| 403 | `insufficient_scope` | Schlüssel hat den Bereich nicht |
| 409 | `idempotency_conflict` | `externalId` bereits mit anderen Daten verwendet |
| 409 | `duplicate_invoice_number` | Rechnungsnummer existiert bereits |
| 422 | `validation_failed` | Ungültige Daten (siehe `details`) |
| 422 | `partial_payment_unsupported` | Nur vollständige Zahlungen |

## Berechtigungen (Scopes)

`invoices:write`, `invoices:read`, `bookings:write`, `bookings:read`. Pro Schlüssel lassen sich zusätzlich Konten, ein **Buchungsstart** (z. B. `2027-01-01`) und das automatische Verbuchen festlegen.

## Idempotenz

Jede Rechnung und Buchung trägt eine eigene `externalId` (1–100 Zeichen: `A–Z a–z 0–9 . _ : -`), z. B. die Rechnungs-ID des Quellsystems. Wiederholt das Quellsystem eine Anfrage (Timeout, Neustart), antwortet Bookitty mit `200` und `"duplicate": true`, ohne etwas doppelt zu buchen. Dieselbe `externalId` mit anderem Inhalt wird mit `409` abgelehnt.

## Endpunkte

### `GET /ping`
Prüft den Schlüssel und liefert Bereiche und Einstellungen.

### `POST /invoices` (`invoices:write`)
Legt eine Rechnung an und verbucht sie je nach Einstellung.

```bash
curl -X POST https://<bookitty-domain>/api/v1/invoices \
  -H "Authorization: Bearer $BOOKITTY_KEY" -H "Content-Type: application/json" \
  -d '{
    "externalId": "ER-2027-0001",
    "number": "RE-2027-0001",
    "date": "2027-01-15",
    "dueDate": "2027-02-14",
    "status": "Versendet",
    "currency": "CHF",
    "vatIncluded": false,
    "customer": { "name": "Anna Muster", "street": "Musterweg 1", "zip": "8000", "city": "Zürich", "country": "CH", "email": "anna@example.ch" },
    "items": [
      { "description": "Kurs", "quantity": 2, "unit": "Stk", "unitPrice": 100, "vatRate": 8.1 },
      { "description": "Buch", "quantity": 1, "unitPrice": 20, "vatRate": 2.6, "revenueAccount": "3201 Bucherlöse" }
    ]
  }'
```

- `status`: `Entwurf` (wird nie gebucht), `Versendet` (Standard) oder `Bezahlt`.
- `vatIncluded`: `true`, wenn `unitPrice` die MWST bereits enthält.
- `vatRate`: `0`, `2.6`, `3.8`, `8.1` (für Daten vor 2024 zusätzlich `2.5`, `3.7`, `7.7`).
- `book`: überschreibt das automatische Verbuchen des Schlüssels (`false` = nur speichern).
- Verbuchung: pro MWST-Satz und Ertragskonto entsteht eine Einnahme-Buchung mit Bruttobetrag und MWST-Anteil (Rundung je Satz). Offene Rechnungen werden dem Debitorenkonto, bezahlte dem Bankkonto belastet. Das Buchungsdatum ist das Rechnungsdatum.
- Abgelehnt werden: Rechnungsdatum vor dem Buchungsstart, automatisch zu buchende Rechnungen in anderen Währungen als CHF (mit `"book": false` übermitteln), negative Beträge (Gutschriften werden nicht unterstützt) und unbekannte Felder.

Antwort `201`:

```json
{ "ok": true, "duplicate": false, "id": "…", "externalId": "ER-2027-0001", "status": "Versendet", "booked": true,
  "bookingIds": ["…", "…"],
  "totals": { "net": 220.0, "vat": 16.72, "gross": 236.72, "currency": "CHF" },
  "vatBreakdown": [ { "rate": 8.1, "net": 200.0, "vat": 16.2, "gross": 216.2 }, { "rate": 2.6, "net": 20.0, "vat": 0.52, "gross": 20.52 } ] }
```

### `POST /invoices/{externalId}/payment` (`invoices:write`)
Markiert eine versendete Rechnung als bezahlt, optional mit `{"amount": 236.72}` zur Kontrolle gegen das Rechnungstotal. Teilzahlungen werden abgelehnt. Die zugehörigen Buchungen erhalten den Zahlungsstatus `Bezahlt`; die Kontierung bleibt unverändert (gleich wie beim Bankabgleich in Bookitty).

### `GET /invoices/{externalId}` (`invoices:read`)
Status, Totals und Buchungs-IDs.

### `POST /bookings` (`bookings:write`)
Einzelbuchung. Pflicht: `externalId`, `date`, `description`, `account`, `contraAccount`, `type` (`Einnahme`/`Ausgabe`), `amount` (Brutto), `vatRate`. Optional: `vatAmount` (wird sonst berechnet und bei Abweichung abgelehnt), `category`, `paymentStatus` (`Offen`/`Bezahlt`), `dueDate`. Nur CHF.

### `GET /bookings/{externalId}` (`bookings:read`)

## Webhooks

Ereignisse: `invoice.created`, `invoice.paid`, `booking.created`, `booking.updated`, `booking.deleted`, `booking.batch_created` (Sammelimporte mit mehr als 25 Buchungen) sowie `ping` (Test). Sie entstehen bei Änderungen in der App und über die API (`"source": "app"` oder `"api"`, zur Vermeidung von Schleifen).

```json
{ "id": "9a3b32fe-…", "type": "invoice.paid", "createdAt": "2027-01-20T10:00:00+00:00", "source": "api", "data": { "id": "…", "number": "RE-2027-0001", "status": "Bezahlt", "totals": { "net": 220.0, "vat": 16.72, "gross": 236.72 } } }
```

Header: `X-Bookitty-Event`, `X-Bookitty-Delivery` (Ereignis-ID), `X-Bookitty-Timestamp`, `X-Bookitty-Signature: v1=<hex>`. Die Signatur ist `HMAC-SHA256(signing_secret, Timestamp + "." + Body)`. Zeitstempel prüfen (z. B. höchstens 5 Minuten alt) und den Body vor dem JSON-Parsen unverändert signieren:

```php
$expected = 'v1=' . hash_hmac('sha256', $_SERVER['HTTP_X_BOOKITTY_TIMESTAMP'] . '.' . $rawBody, $signingSecret);
$valid = hash_equals($expected, $_SERVER['HTTP_X_BOOKITTY_SIGNATURE'] ?? '');
```

Regeln:
- Nur öffentliche HTTPS-Adressen; Weiterleitungen werden nicht verfolgt. Antwort `2xx` innerhalb von 5 Sekunden gilt als zugestellt.
- Es gibt **keine automatische Wiederholung**. Fehlgeschlagene Zustellungen sind in Einstellungen sichtbar und können erneut gesendet werden (gleiche Ereignis-ID). Empfänger sollten die Ereignis-ID zur Deduplizierung nutzen.
- Nach 25 Fehlschlägen in Folge wird der Webhook deaktiviert.
- Je nach PHP-Hosting (ohne PHP-FPM) kann die Zustellung die Antwortzeit der auslösenden Anfrage um bis zu 5 Sekunden pro Ziel verlängern.

## Grenzen und Hinweise

- Nicht unterstützt: Gutschriften, Stornos, Teilzahlungen, Fremdwährungsbuchungen, Änderungen bestehender Rechnungen. Solche Fälle in Bookitty von Hand bearbeiten.
- Offene Posten: Die Zahlung ändert nur den Zahlungsstatus, nicht das Debitorenkonto (wie bei den übrigen Bookitty-Funktionen).
- Die MWST-Auswertung in Bookitty ist ein Arbeitsentwurf und ersetzt keine ESTV-Abrechnung. Kontenplan, Steuersätze, Vorsteuer und Abgrenzungen vor dem Produktivbetrieb mit einer Treuhandstelle prüfen. Die automatische Verbuchung folgt der vereinbarten Methode (Buchung zum Rechnungsdatum).
- Für lokale Tests lassen sich nicht öffentliche Webhook-Ziele mit `define('WEBHOOK_ALLOW_PRIVATE_TARGETS', true);` in der lokalen `api/config.php` freischalten. Nie produktiv.
