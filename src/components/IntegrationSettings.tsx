import { useCallback, useEffect, useState } from 'react';
import {
  api, type ApiKey, type ApiKeySettings, type IntegrationScope, type WebhookEndpoint, type WebhookEvent,
} from '../services/api';
import integrationDocumentation from '../../docs/integration-api.md?raw';
import { LoadingIndicator } from './LogoLoader';

const SCOPES: { id: IntegrationScope; label: string }[] = [
  { id: 'invoices:write', label: 'Rechnungen erstellen und als bezahlt markieren' },
  { id: 'invoices:read', label: 'Rechnungen lesen' },
  { id: 'bookings:write', label: 'Buchungen erstellen' },
  { id: 'bookings:read', label: 'Buchungen lesen' },
];

const EVENTS: { id: WebhookEvent; label: string }[] = [
  { id: 'invoice.created', label: 'Rechnung erstellt' },
  { id: 'invoice.paid', label: 'Rechnung bezahlt' },
  { id: 'booking.created', label: 'Buchung erstellt' },
  { id: 'booking.updated', label: 'Buchung geändert' },
  { id: 'booking.deleted', label: 'Buchung gelöscht' },
  { id: 'booking.batch_created', label: 'Sammelimport (mehr als 25 Buchungen)' },
];

const DEFAULT_SETTINGS: ApiKeySettings = {
  autoBook: true, bookingStartDate: null,
  receivableAccount: '1100 FLL Debitoren', bankAccount: '1020 Bankguthaben', revenueAccount: '3200 Handelserlöse',
};

const inputClass = 'mt-1 w-full rounded-md border border-slate-200 px-3 py-2 text-sm text-slate-900';
const apiBase = () => `${window.location.origin}/api/v1`;

function Secret({ title, value, hint, onClose }: { title: string; value: string; hint: string; onClose: () => void }) {
  const [copied, setCopied] = useState(false);
  return (
    <div role="status" className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
      <p className="font-semibold">{title}</p>
      <p className="mt-1 text-xs">{hint}</p>
      <code className="mt-2 block break-all rounded bg-white px-3 py-2 font-mono text-xs text-slate-900">{value}</code>
      <div className="mt-3 flex gap-2">
        <button type="button" className="rounded-md bg-slate-900 px-3 py-1.5 text-xs font-medium text-white"
          onClick={() => { void navigator.clipboard.writeText(value).then(() => setCopied(true)); }}>{copied ? 'Kopiert' : 'Kopieren'}</button>
        <button type="button" className="rounded-md border border-amber-300 px-3 py-1.5 text-xs" onClick={onClose}>Gespeichert, schliessen</button>
      </div>
    </div>
  );
}

function ApiKeys() {
  const [keys, setKeys] = useState<ApiKey[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [name, setName] = useState('');
  const [scopes, setScopes] = useState<IntegrationScope[]>(['invoices:write', 'invoices:read']);
  const [settings, setSettings] = useState<ApiKeySettings>(DEFAULT_SETTINGS);
  const [created, setCreated] = useState('');

  const refresh = useCallback(async () => {
    try { setKeys(await api.apiKeys.list()); setError(''); }
    catch (err) { setError((err as Error).message); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void refresh(); }, [refresh]);

  const create = async () => {
    setBusy(true); setError('');
    try {
      const result = await api.apiKeys.create({ name: name.trim(), scopes, settings });
      setCreated(result.key); setName('');
      await refresh();
      window.dispatchEvent(new Event('bookitty:company-activity'));
    } catch (err) { setError((err as Error).message); }
    finally { setBusy(false); }
  };
  const revoke = async (key: ApiKey) => {
    if (!window.confirm(`API-Schlüssel „${key.name}“ widerrufen? Angebundene Systeme verlieren sofort den Zugriff.`)) return;
    setBusy(true); setError('');
    try { await api.apiKeys.revoke(key.id); await refresh(); window.dispatchEvent(new Event('bookitty:company-activity')); }
    catch (err) { setError((err as Error).message); }
    finally { setBusy(false); }
  };
  const setAccount = (field: 'receivableAccount' | 'bankAccount' | 'revenueAccount') => (event: React.ChangeEvent<HTMLInputElement>) =>
    setSettings((current) => ({ ...current, [field]: event.target.value }));

  return (
    <div>
      <h4 className="text-sm font-semibold text-slate-900">API-Schlüssel</h4>
      <p className="mt-1 text-xs text-slate-500">
        Externe Systeme (z. B. Buchungs- oder Shopsysteme) übermitteln Rechnungen und Buchungen an <code className="font-mono">{apiBase()}</code>.
        Ein Schlüssel wird nur einmal angezeigt und gehört ausschliesslich in die Serverkonfiguration des anderen Systems, nie in Browser-Code.
      </p>
      {loading ? <div className="mt-3"><LoadingIndicator text="Schlüssel werden geladen…" size="small" /></div> : keys.length === 0 ? (
        <p className="mt-3 text-sm text-slate-500">Noch keine API-Schlüssel.</p>
      ) : (
        <ul className="mt-3 divide-y divide-slate-100">
          {keys.map((key) => (
            <li key={key.id} className="flex flex-wrap items-center gap-2 py-2 text-sm">
              <div className="min-w-0 flex-1">
                <span className="font-medium text-slate-800">{key.name}</span>
                <span className="ml-2 font-mono text-xs text-slate-400">{key.prefix}…</span>
                <p className="text-xs text-slate-500">
                  {key.scopes.join(', ')} · {key.settings.autoBook ? 'bucht automatisch' : 'speichert ohne Buchung'}
                  {key.settings.bookingStartDate ? ` ab ${key.settings.bookingStartDate}` : ''} · zuletzt verwendet: {key.lastUsedAt ?? 'nie'}
                </p>
              </div>
              <button type="button" disabled={busy} onClick={() => void revoke(key)} className="text-xs text-red-700 underline">Widerrufen</button>
            </li>
          ))}
        </ul>
      )}
      {created && <Secret title="Neuer API-Schlüssel" value={created} hint="Jetzt kopieren und sicher ablegen. Er kann später nicht mehr angezeigt werden." onClose={() => setCreated('')} />}

      <div className="mt-4 grid gap-3 sm:grid-cols-2">
        <label className="text-sm text-slate-600">Bezeichnung
          <input value={name} maxLength={80} onChange={(event) => setName(event.target.value)} placeholder="z. B. Onlineshop" className={inputClass} />
        </label>
        <label className="text-sm text-slate-600">Buchungen erst ab (optional)
          <input type="date" value={settings.bookingStartDate ?? ''} onChange={(event) => setSettings((current) => ({ ...current, bookingStartDate: event.target.value || null }))} className={inputClass} />
        </label>
        <label className="text-sm text-slate-600">Debitorenkonto (offene Rechnungen)
          <input value={settings.receivableAccount} onChange={setAccount('receivableAccount')} className={inputClass} />
        </label>
        <label className="text-sm text-slate-600">Bankkonto (bezahlte Rechnungen)
          <input value={settings.bankAccount} onChange={setAccount('bankAccount')} className={inputClass} />
        </label>
        <label className="text-sm text-slate-600">Standard-Ertragskonto
          <input value={settings.revenueAccount} onChange={setAccount('revenueAccount')} className={inputClass} />
        </label>
        <label className="flex items-center gap-2 self-end pb-2 text-sm text-slate-700">
          <input type="checkbox" checked={settings.autoBook} onChange={(event) => setSettings((current) => ({ ...current, autoBook: event.target.checked }))} />
          Rechnungen automatisch verbuchen (inkl. MWST)
        </label>
      </div>
      <fieldset className="mt-3 grid gap-2 sm:grid-cols-2">
        <legend className="mb-1 text-sm font-medium text-slate-700">Berechtigungen</legend>
        {SCOPES.map((scope) => (
          <label key={scope.id} className="flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" checked={scopes.includes(scope.id)}
              onChange={(event) => setScopes((current) => event.target.checked ? [...current, scope.id] : current.filter((item) => item !== scope.id))} />
            {scope.label}
          </label>
        ))}
      </fieldset>
      <p className="mt-2 text-xs text-slate-500">
        Automatische Buchungen betreffen nur CHF-Rechnungen. Die MWST-Auswertung bleibt ein Arbeitsentwurf; Kontierung und MWST-Zuordnung vor Produktivbetrieb mit der Treuhandstelle prüfen.
      </p>
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
      <button type="button" disabled={busy || !name.trim() || scopes.length === 0} onClick={() => void create()}
        className="mt-3 rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-40">API-Schlüssel erstellen</button>
    </div>
  );
}

function Webhooks() {
  const [endpoints, setEndpoints] = useState<WebhookEndpoint[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const [url, setUrl] = useState('');
  const [events, setEvents] = useState<WebhookEvent[]>(['invoice.created', 'invoice.paid']);
  const [secret, setSecret] = useState('');

  const refresh = useCallback(async () => {
    try { setEndpoints(await api.webhooks.list()); setError(''); }
    catch (err) { setError((err as Error).message); }
    finally { setLoading(false); }
  }, []);
  useEffect(() => { void refresh(); }, [refresh]);

  const run = async (action: () => Promise<void>) => {
    setBusy(true); setError(''); setNotice('');
    try { await action(); await refresh(); window.dispatchEvent(new Event('bookitty:company-activity')); }
    catch (err) { setError((err as Error).message); }
    finally { setBusy(false); }
  };
  const describe = (result: { success: boolean; status: number | null; error: string | null }) =>
    setNotice(result.success ? `Zustellung erfolgreich (HTTP ${result.status}).` : `Zustellung fehlgeschlagen: ${result.error ?? 'Unbekannter Fehler'}`);

  return (
    <div className="mt-8 border-t border-slate-100 pt-6">
      <h4 className="text-sm font-semibold text-slate-900">Webhooks</h4>
      <p className="mt-1 text-xs text-slate-500">
        Bookitty sendet signierte JSON-Ereignisse an eine HTTPS-Adresse. Prüfe den Header <code className="font-mono">X-Bookitty-Signature</code> (HMAC-SHA256 über „Zeitstempel.Body“) mit dem Signaturschlüssel
        und verarbeite Ereignisse über die Ereignis-ID idempotent: Bei Fehlern wird nicht automatisch wiederholt.
      </p>
      {loading ? <div className="mt-3"><LoadingIndicator text="Webhooks werden geladen…" size="small" /></div> : endpoints.length === 0 ? (
        <p className="mt-3 text-sm text-slate-500">Noch keine Webhooks.</p>
      ) : (
        <ul className="mt-3 space-y-3">
          {endpoints.map((endpoint) => (
            <li key={endpoint.id} className="rounded-xl border border-slate-200 p-3 text-sm">
              <div className="flex flex-wrap items-center gap-2">
                <span className="min-w-0 flex-1 break-all font-mono text-xs text-slate-800">{endpoint.url}</span>
                <span className={`rounded-full px-2 py-0.5 text-xs ${endpoint.active ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700'}`}>
                  {endpoint.active ? 'aktiv' : 'deaktiviert'}
                </span>
              </div>
              <p className="mt-1 text-xs text-slate-500">{endpoint.events.join(', ')}</p>
              {!endpoint.active && endpoint.failureCount > 0 && <p className="mt-1 text-xs text-red-700">Wegen wiederholter Fehler deaktiviert. Nach Behebung wieder aktivieren.</p>}
              <div className="mt-2 flex flex-wrap gap-3 text-xs">
                <button type="button" disabled={busy} className="underline" onClick={() => void run(async () => describe(await api.webhooks.test(endpoint.id)))}>Test senden</button>
                <button type="button" disabled={busy} className="underline" onClick={() => void run(async () => { await api.webhooks.update(endpoint.id, { active: !endpoint.active }); })}>{endpoint.active ? 'Deaktivieren' : 'Aktivieren'}</button>
                <button type="button" disabled={busy} className="text-red-700 underline" onClick={() => { if (window.confirm('Webhook löschen?')) void run(async () => { await api.webhooks.remove(endpoint.id); }); }}>Löschen</button>
              </div>
              {endpoint.deliveries.length > 0 && (
                <ul className="mt-2 divide-y divide-slate-100 text-xs">
                  {endpoint.deliveries.map((delivery) => (
                    <li key={delivery.id} className="flex flex-wrap items-center gap-2 py-1">
                      <span className={delivery.success ? 'text-emerald-700' : 'text-red-700'}>{delivery.success ? 'OK' : 'Fehler'}</span>
                      <span className="font-mono">{delivery.eventType}</span>
                      <span className="flex-1 text-slate-500">{delivery.error ?? `HTTP ${delivery.httpStatus}`} · {delivery.createdAt}</span>
                      {!delivery.success && <button type="button" disabled={busy} className="underline" onClick={() => void run(async () => describe(await api.webhooks.redeliver(delivery.id)))}>Erneut senden</button>}
                    </li>
                  ))}
                </ul>
              )}
            </li>
          ))}
        </ul>
      )}
      {secret && <Secret title="Signaturschlüssel" value={secret} hint="Jetzt kopieren und sicher ablegen. Er kann später nicht mehr angezeigt werden." onClose={() => setSecret('')} />}

      <div className="mt-4">
        <label className="text-sm text-slate-600">Ziel-URL (HTTPS)
          <input value={url} maxLength={500} onChange={(event) => setUrl(event.target.value)} placeholder="https://example.ch/hooks/bookitty" className={inputClass} />
        </label>
        <fieldset className="mt-3 grid gap-2 sm:grid-cols-2">
          <legend className="mb-1 text-sm font-medium text-slate-700">Ereignisse</legend>
          {EVENTS.map((event) => (
            <label key={event.id} className="flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={events.includes(event.id)}
                onChange={(change) => setEvents((current) => change.target.checked ? [...current, event.id] : current.filter((item) => item !== event.id))} />
              {event.label}
            </label>
          ))}
        </fieldset>
      </div>
      {notice && <p role="status" className="mt-3 text-sm text-slate-700">{notice}</p>}
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
      <button type="button" disabled={busy || !url.trim() || events.length === 0}
        onClick={() => void run(async () => { const result = await api.webhooks.create(url.trim(), events); setSecret(result.secret); setUrl(''); })}
        className="mt-3 rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-40">Webhook hinzufügen</button>
    </div>
  );
}

function IntegrationGuide() {
  const base = apiBase();
  const keyTest = `printf 'API-Schlüssel: '; read -rs BOOKITTY_KEY; echo
curl -i "${base}/ping" -H "Authorization: Bearer $BOOKITTY_KEY"`;
  const invoiceTest = `curl -i -X POST "${base}/invoices" \\
  -H "Authorization: Bearer $BOOKITTY_KEY" \\
  -H "Content-Type: application/json" \\
  -d '{
    "externalId": "test-2027-001",
    "number": "TEST-2027-001",
    "date": "2027-01-15",
    "status": "Entwurf",
    "book": false,
    "customer": { "name": "Testkunde" },
    "items": [{ "description": "Testleistung", "unitPrice": 100, "vatRate": 8.1 }]
  }'`;

  return (
    <details className="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm text-slate-700">
      <summary className="cursor-pointer font-semibold text-slate-900">Anleitung: API und Webhooks verbinden</summary>
      <div className="mt-3 space-y-4">
        <p><strong>Der Unterschied:</strong> Über die API sendet dein anderes System Rechnungen oder Buchungen an Bookitty.
          Ein Webhook meldet umgekehrt ein Ereignis aus Bookitty an dein anderes System. Für den Rechnungsimport allein brauchst du keinen Webhook.</p>
        <p>Die Verbindung entsteht nicht automatisch: Das andere System muss API-Anfragen senden bzw. Webhooks empfangen können.
          Falls es keine passende Einstellung bietet, braucht es eine individuelle Anbindung durch dessen Entwickler oder einen geeigneten Automatisierungsdienst.</p>
        <div>
          <h5 className="font-semibold text-slate-900">1. Rechnungen per API übernehmen</h5>
          <ol className="mt-2 list-decimal space-y-1 pl-5">
            <li>Unten einen API-Schlüssel erstellen. Für Rechnungen «Rechnungen erstellen» und bei Bedarf «Rechnungen lesen» auswählen.</li>
            <li>Konten, automatische Verbuchung und optional den Buchungsstart festlegen. Der Start verhindert frühere automatische Buchungen, nicht aber das Speichern von Entwürfen oder Rechnungen ohne Buchung.</li>
            <li>Den einmal angezeigten Schlüssel sicher in der <strong>Serverkonfiguration</strong> des Fremdsystems hinterlegen, nie im Browser oder öffentlich teilen.</li>
            <li>Das Fremdsystem muss bei jeder neuen Rechnung einen POST an <code>{base}/invoices</code> senden. Es übermittelt dabei den Schlüssel als Bearer-Token und die Rechnungsdaten als JSON.</li>
            <li>Für jede Rechnung eine feste, eindeutige <code>externalId</code> verwenden. Bei Wiederholungen dieselben Daten senden: So werden Doppelbuchungen vermieden. Fehlerantworten protokollieren und bearbeiten.</li>
          </ol>
          <p className="mt-2">Verbindung im Terminal testen (Schlüssel wird bei der Eingabe nicht angezeigt; kein Buchungseintrag wird erstellt):</p>
          <pre className="mt-2 overflow-x-auto rounded-lg bg-slate-900 p-3 text-xs text-white"><code>{keyTest}</code></pre>
          <p className="mt-2">HTTP 200 bedeutet, dass der Schlüssel funktioniert. Mit diesem Beispiel eine Rechnung ohne Buchung testen:</p>
          <pre className="mt-2 overflow-x-auto rounded-lg bg-slate-900 p-3 text-xs text-white"><code>{invoiceTest}</code></pre>
          <p className="mt-2">Achtung: Auch dieser Test legt einen <strong>echten Rechnungsentwurf</strong> in der gewählten Firma an. Nur in einer Testfirma ausführen und eindeutige Testnummern verwenden.
            HTTP 201 bedeutet erstellt; HTTP 200 mit <code>duplicate: true</code> bedeutet bereits vorhanden. Für echte Rechnungen muss das Fremdsystem die Beispieldaten ersetzen.
            Eine Zahlung wird separat über <code>POST /invoices/&#123;externalId&#125;/payment</code> gemeldet.</p>
          <p className="mt-2">Direkte Buchungen sind über <code>POST /bookings</code> mit entsprechender Berechtigung möglich. Nicht zusätzlich dieselbe Rechnung als Buchung senden, wenn sie bereits automatisch verbucht wurde.</p>
        </div>
        <div>
          <h5 className="font-semibold text-slate-900">2. Ereignisse mit Webhooks empfangen (optional)</h5>
          <ol className="mt-2 list-decimal space-y-1 pl-5">
            <li>Im Fremdsystem eine öffentlich erreichbare HTTPS-Empfangsadresse einrichten lassen, die POST-Anfragen mit JSON annimmt.</li>
            <li>Diese Ziel-URL unten eintragen, gewünschte Ereignisse auswählen und den Webhook hinzufügen. Den einmal angezeigten Signaturschlüssel sicher auf dem empfangenden Server hinterlegen.</li>
            <li>Der Empfänger muss Zeitstempel und HMAC-Signatur anhand des unveränderten Anfrageinhalts prüfen, Ereignis-IDs gegen doppelte Verarbeitung speichern und innerhalb von 5 Sekunden mit HTTP 2xx antworten.</li>
            <li>«Test senden» wählen und das Ergebnis beim Webhook prüfen. Fehlgeschlagene Zustellungen müssen nach Behebung manuell erneut gesendet werden; es gibt keine automatische Wiederholung.</li>
          </ol>
          <p className="mt-2">Der Webhook-Signaturschlüssel ist nicht der API-Schlüssel. Ein Webhook allein importiert keine Rechnungen in Bookitty.</p>
        </div>
        <p>Vor dem Produktivbetrieb Kontierung und MWST mit der Treuhandstelle prüfen. Die MWST-Auswertung ist ein Arbeitsentwurf, keine fertige ESTV-Abrechnung.</p>
        <p><a className="font-medium text-slate-900 underline" href={`data:text/markdown;charset=utf-8,${encodeURIComponent(integrationDocumentation)}`} download="bookitty-integrations-api.md">
          Technische Anleitung herunterladen
        </a> und an die für das Fremdsystem verantwortliche Person weitergeben. Sie enthält alle Felder, Ereignisse und Hinweise zur Signaturprüfung.</p>
      </div>
    </details>
  );
}

export default function IntegrationSettings() {
  return (
    <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
      <h3 className="text-base font-semibold text-slate-900">Integrationen</h3>
      <p className="mt-1 text-xs text-slate-500">Rechnungen und Buchungen aus anderen Systemen automatisch übernehmen und Ereignisse an andere Systeme melden.</p>
      <IntegrationGuide />
      <div className="mt-5"><ApiKeys /></div>
      <Webhooks />
    </section>
  );
}
