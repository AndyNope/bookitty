# Bookitty Integrations-API

Mit der Integrations-API übernehmen andere Systeme (z. B. ein Buchungs- oder Shopsystem) Rechnungen und Buchungen automatisch in Bookitty. Über Webhooks meldet Bookitty Ereignisse an andere Systeme zurück.

Einrichtung: **Einstellungen → Integrationen** (nur Firmeninhaber). Voraussetzung ist ein aktives Abo. Vor dem ersten Einsatz muss die Datenbankmigration `api/migrate.php` ausgeführt sein.

## Schritt für Schritt: Rechnungen übernehmen

Die API ist der Weg **vom Fremdsystem zu Bookitty**. Ein Schlüssel allein überträgt noch nichts: Das Fremdsystem oder ein Automatisierungsdienst muss die unten beschriebenen HTTPS-Anfragen serverseitig senden können. Bei einer Eigenentwicklung setzt das die verantwortliche Entwicklerperson um. Ein Webhook ist für den Import nicht nötig.

1. In Bookitty unter **Einstellungen → Integrationen** einen API-Schlüssel mit mindestens «Rechnungen erstellen und als bezahlt markieren» erstellen. «Rechnungen lesen» zusätzlich auswählen, falls das Fremdsystem den Status abrufen soll.
2. Konten und automatisches Verbuchen prüfen. Ein optionaler Buchungsstart verhindert automatische Buchungen vor diesem Datum; Rechnungen, die ohne Buchung gespeichert werden, können trotzdem früher datiert sein. Bei direkten Buchungen gilt der Buchungsstart ebenfalls.
3. Den Schlüssel einmalig kopieren und sicher auf dem Server des Fremdsystems hinterlegen. Er gehört nicht in Browser-Code, URLs, Git, Protokolle oder Support-Nachrichten.
4. Bei jeder neu erstellten Rechnung `POST /invoices` senden (Beispiel unten). Das Fremdsystem muss dessen Felder mit den eigenen Rechnungsdaten füllen. Für jede Rechnung eine dauerhaft eindeutige `externalId` wählen und dieselbe Anfrage bei Wiederholungen unverändert senden.
5. Bei einer vollständigen Zahlung `POST /invoices/{externalId}/payment` senden. Fehlerantworten im Fremdsystem sichtbar machen und bearbeiten; bei Verbindungsfehlern dieselbe Anfrage erneut senden.
6. Im Testsystem Ergebnis, Konten und MWST prüfen, bevor die automatische Verbuchung produktiv verwendet wird. Nicht zusätzlich für dieselbe Rechnung eine Buchung über `/bookings` senden, wenn sie bereits durch den Rechnungsimport verbucht wurde.

### Verbindung testen

Im Terminal auf dem Server oder Entwicklungsrechner den Schlüssel verdeckt eingeben und den Verbindungstest ausführen. Die Befehle gelten für Bash oder Zsh; der Schlüssel bleibt für die aktuelle Shell als Umgebungsvariable verfügbar. Anschliessend mit `unset BOOKITTY_KEY` entfernen.

```bash
printf 'API-Schlüssel: '; read -rs BOOKITTY_KEY; echo
export BOOKITTY_KEY
curl -i https://bookitty.ch/api/v1/ping \
  -H "Authorization: Bearer $BOOKITTY_KEY"
```

HTTP `200` mit `"ok": true` bestätigt den Zugriff; dieser Test erstellt keine Daten. Bei `401` den Schlüssel prüfen, bei `402` das Abo. Den Schlüssel nicht in Screenshots oder Logs weitergeben.

Für einen ersten Schreibtest das Rechnungsbeispiel unten in einer **Testfirma** verwenden und `"status": "Entwurf"` sowie `"book": false` setzen. Das erstellt eine echte Rechnung, aber keine Buchung; eindeutige Testnummer und `externalId` wählen. `201` bedeutet neu erstellt, `200` mit `"duplicate": true` bereits verarbeitet. Es gibt keinen gesonderten Sandbox-Modus der Integrations-API. Vor einem produktiven Import müssen die Testdaten und die fachliche Kontierung geprüft werden.

### Zahlung melden

Nachdem die Rechnung als `Versendet` importiert und vollständig bezahlt wurde:

```bash
curl -i -X POST https://bookitty.ch/api/v1/invoices/ER-2027-0001/payment \
  -H "Authorization: Bearer $BOOKITTY_KEY" -H "Content-Type: application/json" \
  -d '{"amount": 236.72}'
```

`ER-2027-0001` durch die ursprüngliche `externalId` und `amount` durch das vollständige Rechnungstotal ersetzen; `amount` kann auch weggelassen werden (`{}`). Der Status der zugehörigen Buchungen ändert sich, das Debitorenkonto wird dabei nicht umgebucht.

## Grundlagen

- Basis-URL: `https://bookitty.ch/api/v1` (bei eigener Installation entsprechend anpassen)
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
curl -X POST https://bookitty.ch/api/v1/invoices \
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
- Abgelehnt werden: automatisch zu buchende Rechnungen vor dem Buchungsstart oder in anderen Währungen als CHF (mit `"book": false` ohne Buchung speichern), negative Beträge (Gutschriften werden nicht unterstützt) und unbekannte Felder.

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

Ein Webhook ist der umgekehrte Weg: **Bookitty sendet** eine Nachricht an das Fremdsystem. Er ist optional und importiert selbst keine Rechnungen. Der Empfänger muss eigens eingerichtet werden; eine beliebige Website-URL genügt nicht.

1. Im Fremdsystem einen öffentlich erreichbaren HTTPS-Endpunkt einrichten, der POST-Anfragen mit JSON annimmt.
2. In Bookitty unter **Einstellungen → Integrationen** die Ziel-URL eingeben und die gewünschten Ereignisse auswählen. Den Webhook hinzufügen.
3. Den einmal angezeigten Signaturschlüssel sicher auf dem Server des Empfängers hinterlegen. Er ist unabhängig vom API-Schlüssel und darf nicht öffentlich sein. Geht er verloren, einen neuen Webhook erstellen.
4. Den Empfänger so implementieren, dass er die Signatur und den Zeitstempel prüft, die Ereignis-ID dauerhaft dedupliziert und nur nach erfolgreicher sicherer Entgegennahme innerhalb von 5 Sekunden HTTP `2xx` antwortet. Verarbeitung und Deduplizierung sollten zuverlässig zusammen erfolgen; bei Fehlern einen Nicht-`2xx`-Status zurückgeben.
5. In Bookitty **Test senden** wählen. Das Testereignis heisst `ping`; HTTP `2xx` und «Zustellung erfolgreich» zeigen die Annahme. Der Empfänger muss auch `ping` verarbeiten können. Fehlgeschlagene Zustellungen in Bookitty nach Fehlerbehebung manuell erneut senden.

Ereignisse: `invoice.created`, `invoice.paid`, `booking.created`, `booking.updated`, `booking.deleted`, `booking.batch_created` (Sammelimporte mit mehr als 25 Buchungen) sowie `ping` (Test). Sie entstehen bei Änderungen in der App und über die API (`"source": "app"` oder `"api"`, zur Vermeidung von Schleifen).

```json
{ "id": "9a3b32fe-…", "type": "invoice.paid", "createdAt": "2027-01-20T10:00:00+00:00", "source": "api", "data": { "id": "…", "number": "RE-2027-0001", "status": "Bezahlt", "totals": { "net": 220.0, "vat": 16.72, "gross": 236.72 } } }
```

Header: `X-Bookitty-Event`, `X-Bookitty-Delivery` (Ereignis-ID), `X-Bookitty-Timestamp`, `X-Bookitty-Signature: v1=<hex>`. Die Signatur ist `HMAC-SHA256(signing_secret, Timestamp + "." + Body)`. Zeitstempel prüfen (z. B. höchstens 5 Minuten alt) und den Body vor dem JSON-Parsen unverändert signieren:

```php
$timestamp = $_SERVER['HTTP_X_BOOKITTY_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_X_BOOKITTY_SIGNATURE'] ?? '';
$rawBody = file_get_contents('php://input');
// $signingSecret aus der sicheren Serverkonfiguration laden.
$expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $signingSecret);
$valid = ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300
    && hash_equals($expected, $signature);
```

Dies ist nur die Signaturprüfung, kein vollständiger Empfänger: Ungültige Anfragen abweisen und erst danach JSON prüfen und Ereignisse zuverlässig deduplizieren und verarbeiten. Bei manueller erneuter Zustellung bleiben Body und Ereignis-ID gleich; Zeitstempel und Signatur werden neu erstellt.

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
