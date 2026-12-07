import { useState, useEffect } from 'react';
import { useLocation } from 'react-router-dom';
import SectionHeader from '../components/SectionHeader';
import { getCompany, saveCompany, type CompanyProfile } from '../utils/companyStore';
import { completeOnboardingTask, getOnboardingScope } from '../utils/onboardingProgress';
import { useAuth } from '../store/AuthContext';
import { api, type BillingSummary, type CompanyRole } from '../services/api';
import { accounts as STD_ACCOUNTS, accountCategories, formatAccount } from '../data/chAccounts';
import { useAccounts } from '../hooks/useAccounts';
import { useCurrencySettings } from '../hooks/useCurrencySettings';
import NotificationModal from '../components/NotificationModal';
import { LoadingIndicator, LoadingLogo } from '../components/LogoLoader';
import TwoFactorSettings from '../components/TwoFactorSettings';
import CompanyRoles from '../components/CompanyRoles';
import CompanyActivity from '../components/CompanyActivity';
import IntegrationSettings from '../components/IntegrationSettings';
import type { TeamMember, UserRole } from '../types';
import {
  getNavProfile, saveNavProfile, getHiddenPages, saveHiddenPages,
  NAV_PROFILES, ALL_PAGES, PAGE_LABELS, isPageVisible, type NavProfile,
} from '../utils/navProfileStore';
import { NAV_PROFILE_ICONS } from '../utils/navProfileIcons';
import { getLearningOptIn, setLearningOptIn } from '../utils/importLearner';
import {
  getInvoiceTemplateScope,
  getInvoiceTemplates,
  saveInvoiceTemplates,
  type InvoiceTemplate,
  type InvoiceTemplateLayout,
} from '../utils/invoiceTemplateStore';

type ImapConfig = {
  host: string;
  port: string;
  username: string;
  password: string;
  ssl: boolean;
  folder: string;
};

const Field = ({
  label,
  value,
  onChange,
  placeholder,
  type = 'text',
}: {
  label: string;
  value: string;
  onChange: (v: string) => void;
  placeholder?: string;
  type?: string;
}) => (
  <label className="flex flex-col gap-1 text-sm text-slate-600">
    {label}
    <input
      type={type}
      value={value}
      onChange={(e) => onChange(e.target.value)}
      placeholder={placeholder}
      className="mt-0.5 rounded-lg border border-slate-200 px-3 py-2 text-slate-900 focus:border-slate-400 focus:outline-none"
    />
  </label>
);

const Einstellungen = () => {
  const { user, isReadonly } = useAuth();
  const location = useLocation();
  const isDemo = location.pathname.startsWith('/demo');
  const isAdmin = !isDemo && user?.role === 'admin' && (user.company_id ?? user.id) === user.id;

  const [form, setForm] = useState<CompanyProfile>(getCompany);
  const [saved, setSaved] = useState(false);
  const [learningOptIn, setLearningOptInState] = useState(getLearningOptIn);

  const [imap, setImap] = useState<ImapConfig>({ host: '', port: '993', username: '', password: '', ssl: true, folder: 'INBOX' });
  const [imapSaved, setImapSaved] = useState(false);
  const [imapError, setImapError] = useState('');

  // Custom accounts
  const { customAccounts, upsert: upsertAccount, remove: removeAccount, loadError: acctLoadError, loading: acctLoading } = useAccounts();
  const [acctForm, setAcctForm] = useState({ code: '', name: '', categoryCode: '3' });
  const [acctError, setAcctError] = useState('');
  const [acctSaving, setAcctSaving] = useState(false);
  const currencySettings = useCurrencySettings();
  const [currencySaving, setCurrencySaving] = useState(false);

  // Team management
  const [team,           setTeam]          = useState<TeamMember[]>([]);
  const [inviteEmail,    setInviteEmail]   = useState('');
  const [inviteRole,     setInviteRole]    = useState('buchhalter');
  const [companyRoles,   setCompanyRoles]  = useState<CompanyRole[]>([]);
  const [teamLoading,    setTeamLoading]   = useState(false);
  const [teamError,      setTeamError]     = useState('');

  const [billing, setBilling] = useState<BillingSummary | null>(null);
  const [billingLoading, setBillingLoading] = useState(false);
  const [billingError, setBillingError] = useState('');
  const [checkoutBusy, setCheckoutBusy] = useState('');

  // Treuhänder management
  const [treuEmail,      setTreuEmail]     = useState('');
  const [treuDays,       setTreuDays]      = useState(30);
  const [treuLoading,    setTreuLoading]   = useState(false);
  const [treuError,      setTreuError]     = useState('');

  // Nav profile
  const [navProfile, setNavProfile] = useState<NavProfile>(getNavProfile);
  const [hiddenPages, setHiddenPages] = useState<string[]>(getHiddenPages);
  const invoiceTemplateScope = getInvoiceTemplateScope(user?.id, isDemo);
  const [invoiceTemplates, setInvoiceTemplates] = useState<InvoiceTemplate[]>(() => getInvoiceTemplates(invoiceTemplateScope));
  const [newTemplateName, setNewTemplateName] = useState('');
  const [newTemplateLayout, setNewTemplateLayout] = useState<InvoiceTemplateLayout>('classic');
  const [newTemplateColor, setNewTemplateColor] = useState('#16253d');

  const handleProfileChange = (profile: NavProfile) => {
    if (hiddenPages.length > 0 && !confirm('Deine manuellen Seiteneinstellungen werden zurückgesetzt. Profil trotzdem wechseln?')) return;
    saveNavProfile(profile);
    setNavProfile(profile);
    setHiddenPages([]);
  };

  const handleTogglePage = (kittyId: string, currentlyVisible: boolean) => {
    const newHidden = currentlyVisible
      ? [...hiddenPages, kittyId]
      : hiddenPages.filter((id) => id !== kittyId);
    setHiddenPages(newHidden);
    saveHiddenPages(newHidden);
  };

  const updateInvoiceTemplates = (next: InvoiceTemplate[]) => {
    setInvoiceTemplates(next);
    saveInvoiceTemplates(invoiceTemplateScope, next);
  };

  const patchInvoiceTemplate = (id: string, patch: Partial<InvoiceTemplate>) => {
    updateInvoiceTemplates(invoiceTemplates.map((template) => ({
      ...template,
      ...(template.id === id ? patch : {}),
    })));
  };

  const setDefaultInvoiceTemplate = (id: string) => {
    updateInvoiceTemplates(invoiceTemplates.map((template) => ({ ...template, isDefault: template.id === id })));
  };

  const addInvoiceTemplate = () => {
    const name = newTemplateName.trim();
    if (!name) return;
    const id = typeof crypto !== 'undefined' && crypto.randomUUID
      ? crypto.randomUUID()
      : `invoice-template-${Date.now()}`;
    updateInvoiceTemplates([...invoiceTemplates, {
      id,
      name,
      layout: newTemplateLayout,
      accentColor: newTemplateColor,
      footerText: '',
      isDefault: invoiceTemplates.length === 0,
    }]);
    setNewTemplateName('');
  };

  const [notify, setNotify] = useState<{ open: boolean; type: 'success' | 'error'; title: string; message: string }>({
    open: false, type: 'success', title: '', message: '',
  });
  const showNotify = (type: 'success' | 'error', title: string, message: string) =>
    setNotify({ open: true, type, title, message });

  // Load team members (admin only, not demo)
  useEffect(() => {
    if (!isAdmin) return;
    api.team.list().then(setTeam).catch(() => {});
    api.roles.list().then(setCompanyRoles).catch(() => {});
  }, [isAdmin]);

  useEffect(() => {
    if (!user || isDemo) return;
    setBillingLoading(true);
    api.billing.summary()
      .then(setBilling)
      .catch((error: Error) => setBillingError(error.message))
      .finally(() => setBillingLoading(false));
  }, [user, isDemo]);

  const startCheckout = async (type: 'subscription' | 'tokens' | 'portal', option: string) => {
    const key = `${type}:${option}`;
    setCheckoutBusy(key);
    setBillingError('');
    try {
      const { url } = await api.billing.checkout(type, option);
      window.location.assign(url);
    } catch (error) {
      setBillingError((error as Error).message || 'Checkout konnte nicht gestartet werden.');
    } finally {
      setCheckoutBusy('');
    }
  };

  const handleInvite = async () => {
    setTeamError('');
    if (!inviteEmail.trim()) { setTeamError('E-Mail-Adresse erforderlich'); return; }
    setTeamLoading(true);
    try {
      const selectedRole = companyRoles.find((role) => `custom:${role.id}` === inviteRole);
      await api.team.invite(inviteEmail.trim(), selectedRole?.baseRole ?? inviteRole as UserRole, 0, selectedRole?.id);
      window.dispatchEvent(new Event('bookitty:company-activity'));
      setInviteEmail('');
      showNotify('success', 'Einladung versendet', `Einladung an ${inviteEmail} wurde gesendet.`);
      api.team.list().then(setTeam).catch(() => {});
    } catch (e: unknown) {
      setTeamError((e as Error).message ?? 'Fehler beim Einladen');
    } finally {
      setTeamLoading(false);
    }
  };

  const handleRoleChange = async (id: number, choice: string) => {
    setTeamError('');
    try {
      const selectedRole = companyRoles.find((role) => `custom:${role.id}` === choice);
      const role = selectedRole?.baseRole ?? choice as UserRole;
      await api.team.updateRole(id, role, selectedRole?.id);
      window.dispatchEvent(new Event('bookitty:company-activity'));
      setTeam(prev => prev.map(m => m.id === id ? { ...m, role, custom_role_id: selectedRole?.id ?? null } : m));
    } catch (error) {
      setTeamError((error as Error).message || 'Rolle konnte nicht geändert werden.');
    }
  };

  const handleRemoveMember = async (id: number, name: string) => {
    if (!confirm(`${name} wirklich aus dem Team entfernen?`)) return;
    setTeamError('');
    try {
      await api.team.remove(id);
      window.dispatchEvent(new Event('bookitty:company-activity'));
      setTeam(prev => prev.filter(m => m.id !== id));
      showNotify('success', 'Entfernt', `${name} wurde aus dem Team entfernt.`);
    } catch (error) {
      setTeamError((error as Error).message || 'Zugang konnte nicht entzogen werden.');
    }
  };

  const handleTreuInvite = async () => {
    setTreuError('');
    if (!treuEmail.trim()) { setTreuError('E-Mail-Adresse erforderlich'); return; }
    setTreuLoading(true);
    try {
      await api.team.invite(treuEmail.trim(), 'readonly', treuDays);
      window.dispatchEvent(new Event('bookitty:company-activity'));
      setTreuEmail('');
      showNotify('success', 'Treuhänder eingeladen', `Zeitlich begrenzter Zugang (${treuDays} Tage) wurde an ${treuEmail} gesendet.`);
      api.team.list().then(setTeam).catch(() => {});
    } catch (e: unknown) {
      setTreuError((e as Error).message ?? 'Fehler beim Einladen');
    } finally {
      setTreuLoading(false);
    }
  };

  // Load IMAP config from API when logged in
  useEffect(() => {
    if (!user) return;
    api.imap.get().then((d) => {
      if (d && d.host) {
        setImap({
          host:     d.host ?? '',
          port:     String(d.port ?? 993),
          username: d.username ?? '',
          password: '••••••••',
          ssl:      true,
          folder:   d.folder ?? 'INBOX',
        });
      }
    }).catch(() => {});
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id]);

  const handleImapSave = () => {
    setImapError('');
    api.imap.save({ ...imap, port: Number(imap.port) })
      .then(() => {
        setImapSaved(true);
        setTimeout(() => setImapSaved(false), 2000);
        showNotify('success', 'E-Mail-Empfang gespeichert', 'Die IMAP-Verbindung wurde erfolgreich gespeichert.');
      })
      .catch((e: Error) => {
        setImapError(e.message);
        showNotify('error', 'Speichern fehlgeschlagen', e.message);
      });
  };

  // Load company profile from API when logged in
  useEffect(() => {
    if (isDemo) {
      const profile = getCompany();
      if ([profile.name, profile.street, profile.city, profile.email].every((value) => value?.trim())) {
        completeOnboardingTask('company', 'demo');
      }
      return;
    }
    if (!user) return;
    api.company.get().then((data) => {
      if (data && Object.keys(data).length > 0) {
        const profile = data as unknown as CompanyProfile;
        setForm(profile);
        saveCompany(profile); // keep localStorage in sync
        const scope = getOnboardingScope(user.id, isDemo);
        if (scope && [profile.name, profile.street, profile.city, profile.email].every((value) => value?.trim())) {
          completeOnboardingTask('company', scope);
        }
      }
    }).catch(() => {/* ignore */});
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id, isDemo]);

  useEffect(() => {
    if (saved) {
      const t = setTimeout(() => setSaved(false), 2000);
      return () => clearTimeout(t);
    }
  }, [saved]);

  const patch = (key: keyof CompanyProfile) => (val: string) =>
    setForm((prev) => ({ ...prev, [key]: val }));

  const handleSave = async () => {
    try {
      if (user && !isDemo) await api.company.save(form);
    } catch (error) {
      showNotify('error', 'Speichern fehlgeschlagen', error instanceof Error ? error.message : 'Bitte versuche es erneut.');
      return;
    }
    saveCompany(form);
    const onboardingScope = getOnboardingScope(user?.id, isDemo);
    if (onboardingScope && [form.name, form.street, form.city, form.email].every((value) => value.trim())) {
      completeOnboardingTask('company', onboardingScope);
    }
    setSaved(true);
    showNotify('success', 'Einstellungen gespeichert', 'Das Unternehmensprofil wurde erfolgreich gespeichert.');
  };

  const handleUpsertAccount = async () => {
    const code = acctForm.code.trim();
    const name = acctForm.name.trim();
    if (!code || !name) { setAcctError('Kontonummer und Name sind Pflichtfelder.'); return; }
    if (!/^\d+$/.test(code)) { setAcctError('Kontonummer darf nur Ziffern enthalten.'); return; }
    setAcctError('');
    setAcctSaving(true);
    try {
      await upsertAccount({ code, name, categoryCode: acctForm.categoryCode });
      setAcctForm({ code: '', name: '', categoryCode: '3' });
      showNotify('success', 'Konto gespeichert', `Konto ${code} „${name}“ wurde erfolgreich gespeichert.`);
    } catch (error) {
      setAcctError(error instanceof Error ? error.message : 'Konto konnte nicht gespeichert werden.');
    } finally {
      setAcctSaving(false);
    }
  };

  const handleRemoveAccount = async (code: string) => {
    setAcctError('');
    setAcctSaving(true);
    try {
      await removeAccount(code);
    } catch (error) {
      setAcctError(error instanceof Error ? error.message : 'Konto konnte nicht entfernt werden.');
    } finally {
      setAcctSaving(false);
    }
  };

  if (!isDemo && user?.permissions && !user.permissions.includes('einstellungen')) {
    return <div className="space-y-6"><SectionHeader title="Kontosicherheit" subtitle="Persönliche Sicherheitseinstellungen" /><TwoFactorSettings /></div>;
  }

  return (
    <div className="space-y-6">
      <NotificationModal
        open={notify.open}
        type={notify.type}
        title={notify.title}
        message={notify.message}
        onClose={() => setNotify((n) => ({ ...n, open: false }))}
      />
      <SectionHeader
        title="Einstellungen"
        subtitle="Unternehmensprofil hinterlegen – wird zur Erkennung eigener Rechnungen verwendet."
        action={
          <button
            type="button"
            onClick={handleSave}
            className={`rounded-lg px-4 py-2 text-sm font-semibold text-white transition ${
              saved ? 'bg-emerald-600' : 'bg-slate-900 hover:bg-slate-800'
            }`}
          >
            {saved ? (
              <span className="inline-flex items-center gap-1.5">
                <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={2.5} viewBox="0 0 24 24">
                  <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                </svg>
                Gespeichert
              </span>
            ) : 'Speichern'}
          </button>
        }
      />

      {!isDemo && user && <TwoFactorSettings />}

      <section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h3 className="text-base font-semibold text-slate-900">Währungen</h3>
        <label className="mt-3 flex items-start gap-3 text-sm text-slate-700">
          <input type="checkbox" checked={currencySettings.enabled} disabled={currencySettings.loading || currencySaving || (!isDemo && isReadonly)} onChange={async (event) => {
            setCurrencySaving(true);
            try { await currencySettings.save(event.target.checked); }
            catch (error) { showNotify('error', 'Währungseinstellung nicht gespeichert', (error as Error).message); }
            finally { setCurrencySaving(false); }
          }} className="mt-1" />
          <span>Weitere Währungen für Buchungen und Belege aktivieren</span>
        </label>
        <p className="mt-2 text-xs text-slate-500">Nicht für jede Währung sind Referenzkurse verfügbar. Schweizer QR-Rechnungen unterstützen nur CHF und EUR.</p>
        {currencySettings.error && <p role="alert" className="mt-2 text-xs text-rose-700">{currencySettings.error}</p>}
      </section>

      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h3 className="mb-4 text-base font-semibold text-slate-900">Unternehmensprofil</h3>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field label="Firmenname" value={form.name} onChange={patch('name')} placeholder="Muster GmbH" />
          <Field label="MwSt-Nr. / UID" value={form.vatId} onChange={patch('vatId')} placeholder="CHE-123.456.789 MWST" />
          <Field label="Strasse & Hausnummer" value={form.street} onChange={patch('street')} placeholder="Musterstrasse 1" />
          <Field label="PLZ & Ort" value={form.city} onChange={patch('city')} placeholder="8001 Zürich" />
          <Field label="E-Mail" value={form.email} onChange={patch('email')} placeholder="info@firma.ch" type="email" />
          <Field label="Telefon" value={form.phone} onChange={patch('phone')} placeholder="+41 44 000 00 00" />
          <Field label="IBAN" value={form.iban} onChange={patch('iban')} placeholder="CH56 0483 5012 3456 7800 9" />
        </div>
        {form.name && (
          <div className="mt-6 rounded-xl border border-emerald-100 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <p className="font-semibold">Aktiv: {form.name}</p>
            <p className="mt-0.5 text-xs text-emerald-600">
              Eingehende PDFs mit diesem Namen werden automatisch als <strong>Einnahme</strong> erkannt.
            </p>
          </div>
        )}
      </div>

      {user && !isDemo && (
        <section id="billing" className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <div className="flex flex-wrap items-start justify-between gap-4">
            <div>
              <h3 className="text-base font-semibold text-slate-900">Abo & KI-Guthaben</h3>
              <p className="mt-1 text-xs text-slate-500">
                Alle Tarife enthalten Buchungen, Rechnungen, Belege Scan, Bilanz, MwSt und Kontakte. Die Tarife unterscheiden sich durch Preis und KI-Tokenkontingent; es gibt keine Abrechnung pro Benutzerplatz.
              </p>
            </div>
            {billing && (
              <div className="flex items-center gap-3 text-right text-sm">
                <div>
                  <p className="font-semibold text-slate-900">{billing.plans[billing.plan]?.name ?? billing.plan}</p>
                  <p className="text-xs text-slate-500">Status: {billing.status}</p>
                </div>
                {billing.portalEnabled && (
                  <button
                    type="button"
                    disabled={checkoutBusy !== ''}
                    onClick={() => startCheckout('portal', '')}
                    className="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-40"
                  >
                    {checkoutBusy === 'portal:' && <LoadingLogo />}
                    {checkoutBusy === 'portal:' ? 'Weiter …' : 'Abo verwalten'}
                  </button>
                )}
              </div>
            )}
          </div>

          {billingLoading && <div className="mt-4"><LoadingIndicator text="Guthaben wird geladen…" /></div>}
          {billingError && <p className="mt-4 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">{billingError}</p>}

          {billing && (
            <>
              <div className="mt-5 grid gap-3 sm:grid-cols-2">
                <div className="border-l-2 border-emerald-500 pl-3">
                  <p className="text-xs text-slate-500">Abo-Tokens übrig</p>
                  <p className="mt-1 font-mono text-lg font-semibold text-slate-900">
                    {new Intl.NumberFormat('de-CH').format(billing.monthlyTokens)}
                  </p>
                </div>
                <div className="border-l-2 border-sky-500 pl-3">
                  <p className="text-xs text-slate-500">Gekaufte Tokens übrig</p>
                  <p className="mt-1 font-mono text-lg font-semibold text-slate-900">
                    {new Intl.NumberFormat('de-CH').format(billing.purchasedTokens)}
                  </p>
                </div>
              </div>

              <div className="mt-6 border-t border-slate-100 pt-5">
                <h4 className="text-sm font-semibold text-slate-900">Abo wählen</h4>
                <div className="mt-3 divide-y divide-slate-100">
                  {Object.entries(billing.plans).filter(([code]) => code !== 'starter').map(([code, plan]) => (
                    <div key={code} className="flex flex-wrap items-center justify-between gap-3 py-3">
                      <div>
                        <p className="text-sm font-medium text-slate-800">{plan.name} · CHF {(plan.price / 100).toFixed(2)} / Monat</p>
                        <p className="text-xs text-slate-500">{new Intl.NumberFormat('de-CH').format(plan.monthly_tokens)} KI-Tokens pro Monat</p>
                      </div>
                      <button
                        type="button"
                        disabled={!billing.billingEnabled || checkoutBusy !== '' || (billing.hasSubscription && (!billing.portalEnabled || billing.plan === code))}
                        onClick={() => startCheckout(billing.hasSubscription ? 'portal' : 'subscription', billing.hasSubscription ? '' : code)}
                        className="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40"
                      >
                        {checkoutBusy === `subscription:${code}` && <LoadingLogo />}
                        {checkoutBusy === `subscription:${code}` ? 'Weiter …' : billing.hasSubscription && billing.plan === code ? 'Aktueller Tarif' : !billing.billingEnabled ? 'Derzeit nicht verfügbar' : billing.hasSubscription ? 'Im Aboportal ändern' : 'Zur Kasse'}
                      </button>
                    </div>
                  ))}
                </div>
              </div>

              <div className="mt-5 border-t border-slate-100 pt-5">
                <h4 className="text-sm font-semibold text-slate-900">KI-Tokens nachkaufen</h4>
                <div className="mt-3 divide-y divide-slate-100">
                  {Object.entries(billing.tokenPacks).map(([code, pack]) => (
                    <div key={code} className="flex flex-wrap items-center justify-between gap-3 py-3">
                      <p className="text-sm text-slate-700">
                        {pack.name} · CHF {(pack.price / 100).toFixed(2)}
                      </p>
                      <button
                        type="button"
                        disabled={!billing.tokenPurchasesEnabled || checkoutBusy !== ''}
                        onClick={() => startCheckout('tokens', code)}
                        className="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40"
                      >
                        {checkoutBusy === `tokens:${code}` && <LoadingLogo />}
                        {checkoutBusy === `tokens:${code}` ? 'Weiter …' : billing.tokenPurchasesEnabled ? 'Kaufen' : 'Derzeit nicht verfügbar'}
                      </button>
                    </div>
                  ))}
                </div>
              </div>

              {!billing.billingEnabled && (
                <p className="mt-4 text-xs text-amber-700">
                  Checkout ist noch deaktiviert. Abo-/Tokenpreise, Vertragsbedingungen und Stripe-Webhooks müssen vor dem Livegang freigegeben und eingerichtet werden.
                </p>
              )}
            </>
          )}
        </section>
      )}

      {/* ── IMAP settings – only shown when logged in ── */}
      {user && (
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <div className="flex items-center justify-between">
            <h3 className="text-base font-semibold text-slate-900">E-Mail-Postfach (IMAP)</h3>
            <button
              type="button"
              onClick={handleImapSave}
              className={`rounded-lg px-4 py-2 text-sm font-semibold text-white transition ${
                imapSaved ? 'bg-emerald-600' : 'bg-slate-900 hover:bg-slate-800'
              }`}
            >
              {imapSaved ? (
                <span className="inline-flex items-center gap-1.5">
                  <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={2.5} viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" /></svg>
                  Gespeichert
                </span>
              ) : 'Speichern'}
            </button>
          </div>
          <p className="mt-1 text-xs text-slate-500">
            Verbinde dein Postfach, damit Bookitty automatisch Rechnungs-E-Mails abruft und als Belege importiert.
          </p>
          {imapError && (
            <p className="mt-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">{imapError}</p>
          )}
          <div className="mt-4 grid gap-4 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Field label="IMAP-Server" value={imap.host} onChange={(v) => setImap((p) => ({ ...p, host: v }))} placeholder="merkur.kreativmedia.ch" />
              <p className="mt-1 text-xs text-slate-400">Freigegebener Host: merkur.kreativmedia.ch · SSL-Port 993. Hier den Hostnamen eintragen, nicht die E-Mail-Adresse. Der Benutzername ist die vollständige Postfachadresse; TLS-Zertifikat wird geprüft.</p>
            </div>
            <Field label="Port" value={imap.port} onChange={(v) => setImap((p) => ({ ...p, port: v }))} placeholder="993" />
            <Field label="Benutzername / E-Mail" value={imap.username} onChange={(v) => setImap((p) => ({ ...p, username: v }))} placeholder="rechnung@firma.ch" />
            <Field label="Passwort" value={imap.password} onChange={(v) => setImap((p) => ({ ...p, password: v }))} type="password" />
            <Field label="Ordner" value={imap.folder} onChange={(v) => setImap((p) => ({ ...p, folder: v }))} placeholder="INBOX" />
          </div>
        </div>
      )}

      {/* ── Eigene Kontenbezeichnungen ── */}
      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h3 className="text-base font-semibold text-slate-900">Eigene Kontenbezeichnungen</h3>
        <p className="mt-1 text-xs text-slate-500">
          Passe bestehende Kontonamen an oder füge neue Konten hinzu. Deine Anpassungen werden
          in allen Buchungsformularen und Auswertungen verwendet.
        </p>
        {acctLoadError && <p role="alert" className="mt-3 text-xs text-rose-700">{acctLoadError}</p>}
        {(acctLoading || acctSaving) && <div className="mt-3"><LoadingIndicator text="Konten werden aktualisiert…" size="small" /></div>}

        {/* Existing custom accounts */}
        {customAccounts.length > 0 ? (
          <ul className="mt-4 divide-y divide-slate-100 rounded-xl border border-slate-100 overflow-hidden">
            {customAccounts
              .slice()
              .sort((a, b) => Number(a.code) - Number(b.code))
              .map((acct) => {
                const std = STD_ACCOUNTS.find((s) => s.code === acct.code);
                return (
                  <li key={acct.code} className="flex items-start justify-between gap-3 px-4 py-3 bg-white hover:bg-slate-50">
                    <div className="min-w-0">
                      <p className="text-sm font-medium text-slate-900">
                        <span className="font-mono text-slate-500 mr-1">{acct.code}</span>
                        {acct.name}
                      </p>
                      {std ? (
                        <p className="text-xs text-amber-600 mt-0.5">
                          Überschreibt Standard: «{std.name}»
                        </p>
                      ) : (
                        <p className="text-xs text-emerald-600 mt-0.5">Eigenes Konto</p>
                      )}
                    </div>
                    <button
                      type="button"
                      onClick={() => void handleRemoveAccount(acct.code)}
                      disabled={acctSaving || acctLoading}
                      className="shrink-0 text-xs font-semibold text-rose-500 hover:text-rose-700 disabled:opacity-50"
                    >
                      Entfernen
                    </button>
                  </li>
                );
              })}
          </ul>
        ) : (
          <p className="mt-4 text-sm text-slate-400">
            Noch keine eigenen Konten angelegt. Füge unten ein Konto hinzu.
          </p>
        )}

        {/* Add / override form */}
        <div className="mt-5 border-t border-slate-100 pt-5">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-400 mb-3">
            Konto hinzufügen / überschreiben
          </p>
          {acctError && (
            <p role="alert" className="mb-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{acctError}</p>
          )}
          <div className="grid gap-3 sm:grid-cols-[100px_1fr_1fr_auto]">
            <label className="flex flex-col gap-1 text-xs text-slate-600">
              Kontonr.
              <input
                type="text"
                inputMode="numeric"
                value={acctForm.code}
                onChange={(e) => {
                  const code = e.target.value.replace(/\D/g, '');
                  // Auto-suggest category based on first digit
                  const catCode = code[0] ?? '3';
                  const validCat = accountCategories.some((c) => c.code === catCode) ? catCode : '3';
                  setAcctForm((p) => ({ ...p, code, categoryCode: validCat }));
                }}
                placeholder="3400"
                className="rounded-lg border border-slate-200 px-3 py-2 font-mono text-slate-900 focus:border-slate-400 focus:outline-none"
              />
              {acctForm.code && STD_ACCOUNTS.find((s) => s.code === acctForm.code) && (
                <span className="text-[10px] text-amber-600">
                  Überschreibt: «{STD_ACCOUNTS.find((s) => s.code === acctForm.code)!.name}»
                </span>
              )}
            </label>
            <label className="flex flex-col gap-1 text-xs text-slate-600">
              Kontoname
              <input
                type="text"
                value={acctForm.name}
                onChange={(e) => setAcctForm((p) => ({ ...p, name: e.target.value }))}
                placeholder="z.B. Beratungshonorar"
                className="rounded-lg border border-slate-200 px-3 py-2 text-slate-900 focus:border-slate-400 focus:outline-none"
              />
            </label>
            <label className="flex flex-col gap-1 text-xs text-slate-600">
              Kategorie
              <select
                value={acctForm.categoryCode}
                onChange={(e) => setAcctForm((p) => ({ ...p, categoryCode: e.target.value }))}
                className="rounded-lg border border-slate-200 px-3 py-2 text-slate-900 focus:border-slate-400 focus:outline-none"
              >
                {accountCategories.map((c) => (
                  <option key={c.code} value={c.code}>{c.code} – {c.name.slice(0, 30)}{c.name.length > 30 ? '…' : ''}</option>
                ))}
              </select>
            </label>
            <div className="flex items-end">
              <button
                type="button"
                onClick={handleUpsertAccount}
                disabled={acctSaving || acctLoading}
                className="w-full rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-50"
              >
                Speichern
              </button>
            </div>
          </div>
          {/* Preview of what the merged list looks like for this code */}
          {acctForm.code && acctForm.name && (
            <p className="mt-2 text-xs text-slate-400">
              Vorschau: <span className="font-mono text-slate-600">
                {formatAccount({ code: acctForm.code, name: acctForm.name, categoryCode: acctForm.categoryCode })}
              </span>
            </p>
          )}
        </div>
      </div>

      {isAdmin && <CompanyRoles roles={companyRoles} onChange={setCompanyRoles} />}
      {isAdmin && <IntegrationSettings />}
      {isAdmin && <CompanyActivity />}

      {/* ── Team-Verwaltung (nur Admin, kein Demo) ─────────────────── */}
      {isAdmin && (
        <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
          <h3 className="mb-4 text-base font-semibold text-slate-900">Team-Verwaltung</h3>

          {/* Member list */}
          <div className="mb-6 divide-y divide-slate-100 rounded-xl border border-slate-200 overflow-hidden">
            {team.length === 0 ? (
              <p className="px-4 py-5 text-sm text-slate-400">Noch keine Teammitglieder. Lade jetzt erste Personen ein.</p>
            ) : team.map(member => (
              <div key={member.id} className="flex items-center gap-3 px-4 py-3">
                <div className="flex h-8 w-8 items-center justify-center rounded-full bg-slate-100 text-xs font-bold text-slate-600">
                  {member.name.slice(0, 1).toUpperCase()}
                </div>
                <div className="flex-1 min-w-0">
                  <div className="text-sm font-medium text-slate-800 truncate">{member.name}</div>
                  <div className="text-xs text-slate-400 truncate">{member.email}</div>
                </div>
                {member.is_owner ? (
                  <span className="rounded-full bg-slate-900 px-2.5 py-0.5 text-[11px] font-semibold text-white">Admin</span>
                ) : (
                  <>
                    <select value={member.custom_role_id ? `custom:${member.custom_role_id}` : member.role} onChange={e => handleRoleChange(member.id, e.target.value)}
                      className="rounded-lg border border-slate-200 px-2 py-1 text-xs text-slate-700 outline-none focus:border-slate-400">
                      <option value="buchhalter">Buchhalter</option>
                      <option value="readonly">Nur-Lesen</option>
                      {companyRoles.map((role) => <option key={role.id} value={`custom:${role.id}`}>{role.name}</option>)}
                    </select>
                    <button onClick={() => handleRemoveMember(member.id, member.name)}
                      className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-500">
                      <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                      </svg>
                    </button>
                  </>
                )}
              </div>
            ))}
          </div>

          {/* Invite form */}
          <div>
            <p className="mb-3 text-sm font-medium text-slate-700">Neues Mitglied einladen</p>
            <div className="flex flex-wrap gap-3">
              <input value={inviteEmail} onChange={e => setInviteEmail(e.target.value)}
                placeholder="name@firma.ch" type="email"
                className="flex-1 min-w-48 rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-slate-400" />
              <select value={inviteRole} onChange={e => setInviteRole(e.target.value)}
                className="rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-slate-400">
                <option value="buchhalter">Buchhalter</option>
                <option value="readonly">Nur-Lesen</option>
                {companyRoles.map((role) => <option key={role.id} value={`custom:${role.id}`}>{role.name}</option>)}
              </select>
              <button onClick={handleInvite} disabled={teamLoading}
                className="flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-700 disabled:opacity-40">
                {teamLoading
                  ? <LoadingLogo />
                  : <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" d="M12 4v16m8-8H4" /></svg>
                }
                Einladen
              </button>
            </div>
            {teamError && <p className="mt-2 text-xs text-red-600">{teamError}</p>}
            <p className="mt-2 text-xs text-slate-400">
              Der Einladungslink ist 7 Tage gültig. Rollen: <strong>Buchhalter</strong> = lesen + schreiben, <strong>Nur-Lesen</strong> = keine Änderungen.
            </p>
          </div>
        </div>
      )}

      {/* ── Treuhänder-Zugang (nur Admin, kein Demo) ───────────────── */}
      {isAdmin && (
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-6 shadow-sm">
          <div className="mb-4 flex items-center gap-2">
            <svg className="h-5 w-5 text-amber-600" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" d="M15.75 5.25a3 3 0 0 1 3 3m3 0a6 6 0 0 1-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 0 1 21.75 8.25Z" />
            </svg>
            <h3 className="text-base font-semibold text-amber-900">Treuhänder-Zugang</h3>
          </div>
          <p className="mb-4 text-sm text-amber-700">
            Erteile externen Steuerberatern oder Treuhändern zeitlich begrenzten Nur-Lesen-Zugriff auf Ihre Buchhaltungsdaten.
          </p>

          {/* Trustee list */}
          {team.filter(m => !m.is_owner && m.access_expires_at).length > 0 && (
            <div className="mb-5 divide-y divide-amber-100 rounded-xl border border-amber-200 bg-white overflow-hidden">
              {team.filter(m => !m.is_owner && m.access_expires_at).map(member => {
                const expired = member.access_expires_at ? new Date(member.access_expires_at) < new Date() : false;
                return (
                  <div key={member.id} className="flex items-center gap-3 px-4 py-3">
                    <div className="flex h-8 w-8 items-center justify-center rounded-full bg-amber-100 text-xs font-bold text-amber-700">
                      {member.name.slice(0, 1).toUpperCase()}
                    </div>
                    <div className="flex-1 min-w-0">
                      <div className="text-sm font-medium text-slate-800 truncate">{member.name}</div>
                      <div className="text-xs text-slate-400 truncate">{member.email}</div>
                    </div>
                    <span className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${expired ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700'}`}>
                      {expired ? 'Abgelaufen' : `bis ${new Date(member.access_expires_at!).toLocaleDateString('de-CH')}`}
                    </span>
                    <button onClick={() => handleRemoveMember(member.id, member.name)}
                      className="rounded-lg p-1.5 text-slate-400 hover:bg-red-50 hover:text-red-500"
                      title="Zugang entziehen">
                      <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
                      </svg>
                    </button>
                  </div>
                );
              })}
            </div>
          )}

          {/* Invite trustee */}
          <div>
            <p className="mb-3 text-sm font-medium text-amber-800">Treuhänder einladen</p>
            <div className="flex flex-wrap gap-3 items-end">
              <input value={treuEmail} onChange={e => setTreuEmail(e.target.value)}
                placeholder="treuhänder@kanzlei.ch" type="email"
                className="flex-1 min-w-48 rounded-lg border border-amber-200 bg-white px-3 py-2 text-sm outline-none focus:border-amber-400" />
              <div className="flex gap-1.5">
                {[30, 60, 90].map(d => (
                  <button key={d} onClick={() => setTreuDays(d)}
                    className={`rounded-lg px-3 py-2 text-sm font-medium transition-colors ${treuDays === d ? 'bg-amber-600 text-white' : 'bg-white border border-amber-200 text-amber-700 hover:bg-amber-50'}`}>
                    {d}&nbsp;Tage
                  </button>
                ))}
              </div>
              <button onClick={handleTreuInvite} disabled={treuLoading}
                className="flex items-center gap-2 rounded-lg bg-amber-600 px-4 py-2 text-sm font-medium text-white hover:bg-amber-700 disabled:opacity-40">
                {treuLoading
                  ? <LoadingLogo />
                  : <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={2} viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" d="M12 4v16m8-8H4" /></svg>
                }
                Zugang gewähren
              </button>
            </div>
            {treuError && <p className="mt-2 text-xs text-red-600">{treuError}</p>}
            <p className="mt-2 text-xs text-amber-700">
              Der Treuhänder erhält Nur-Lesen-Zugriff. Nach Ablauf der Frist wird der Zugang automatisch gesperrt.
            </p>
          </div>
        </div>
      )}

      {/* ── Navigation anpassen ─────────────────────────────────────── */}
      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h3 className="mb-1 text-base font-semibold text-slate-900">Navigation anpassen</h3>
        <p className="mb-5 text-xs text-slate-500">
          Wähle ein Profil, um nur die relevanten Seiten anzuzeigen. Du kannst danach einzelne Seiten manuell ein- oder ausblenden.
        </p>

        {/* Profile cards */}
        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
          {(Object.entries(NAV_PROFILES) as [NavProfile, typeof NAV_PROFILES[NavProfile]][]).map(([key, profile]) => {
            const isActive = navProfile === key;
            return (
              <button
                key={key}
                type="button"
                onClick={() => handleProfileChange(key)}
                className={`flex items-center gap-3 rounded-xl border p-3 text-left transition ${
                  isActive
                    ? 'border-slate-900 bg-slate-900 text-white'
                    : 'border-slate-200 hover:bg-slate-50'
                }`}
              >
                <div className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border ${
                    isActive ? 'border-white/20 text-white' : 'border-slate-200 text-slate-600'
                  }`}>
                    {NAV_PROFILE_ICONS[key]}
                  </div>
                <div className="min-w-0 flex-1">
                  <p className="text-sm font-semibold leading-tight">{profile.label}</p>
                  <p className={`text-xs leading-tight mt-0.5 ${
                    isActive ? 'text-slate-400' : 'text-slate-500'
                  }`}>{profile.description}</p>
                </div>
                {isActive && (
                  <svg className="h-4 w-4 shrink-0" fill="none" stroke="currentColor" strokeWidth={2.5} viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                  </svg>
                )}
              </button>
            );
          })}
        </div>

        {/* Manual page toggles */}
        <div className="mt-6 border-t border-slate-100 pt-5">
          <p className="mb-3 text-xs font-semibold uppercase tracking-wide text-slate-400">Seiten manuell ein-/ausblenden</p>
          <div className="grid gap-2 sm:grid-cols-2">
            {ALL_PAGES.map((kittyId) => {
              const label = PAGE_LABELS[kittyId];
              const profilePages = NAV_PROFILES[navProfile].pages;
              const inProfile = profilePages.length === 0 || profilePages.includes(kittyId);
              const visible = isPageVisible(kittyId, navProfile, hiddenPages);
              return (
                <div
                  key={kittyId}
                  className={`flex items-center justify-between rounded-lg border px-3 py-2.5 ${
                    !inProfile ? 'border-slate-100 bg-slate-50 opacity-50' : 'border-slate-200'
                  }`}
                >
                  <span className="text-sm text-slate-700">{label}</span>
                  <div className="flex items-center gap-2">
                    {!inProfile && (
                      <span className="text-[10px] text-slate-400">Nicht im Profil</span>
                    )}
                    <button
                      type="button"
                      disabled={!inProfile}
                      onClick={() => inProfile && handleTogglePage(kittyId, visible)}
                      title={visible ? 'Ausblenden' : 'Einblenden'}
                      className={`relative h-5 w-9 rounded-full transition-colors disabled:cursor-not-allowed ${
                        visible ? 'bg-slate-900' : 'bg-slate-200'
                      }`}
                    >
                      <span
                        className={`absolute left-0.5 top-0.5 h-4 w-4 rounded-full bg-white shadow transition-transform ${
                          visible ? 'translate-x-4' : 'translate-x-0'
                        }`}
                      />
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
          {hiddenPages.length > 0 && (
            <button
              type="button"
              onClick={() => { setHiddenPages([]); saveHiddenPages([]); }}
              className="mt-3 text-xs text-slate-500 underline hover:text-slate-800"
            >
              Alle manuellen Einstellungen zurücksetzen
            </button>
          )}
        </div>
      </div>

      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        {isPageVisible('rechnungen', navProfile, hiddenPages) && (
          <section aria-labelledby="invoice-templates-title">
            <h3 id="invoice-templates-title" className="text-base font-semibold text-slate-900">Rechnungsvorlagen</h3>
            <p className="mt-1 text-sm text-slate-500">Erstelle eigene PDF-Layouts und wähle, welche Vorlage standardmässig für Kundenrechnungen verwendet wird.</p>
            <div className="mt-4 space-y-3">
              {invoiceTemplates.map((template) => (
                <article key={template.id} className="border border-slate-200 p-4">
                  <div className="flex flex-wrap items-center gap-3">
                    <label className="min-w-0 flex-1 text-xs font-medium text-slate-600">
                      Vorlagenname
                      <input value={template.name} onChange={(event) => patchInvoiceTemplate(template.id, { name: event.target.value })} className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900" />
                    </label>
                    <label className="text-xs font-medium text-slate-600">
                      Layout
                      <select value={template.layout} onChange={(event) => patchInvoiceTemplate(template.id, { layout: event.target.value as InvoiceTemplateLayout })} className="mt-1 block rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900">
                        <option value="classic">Klassisch</option>
                        <option value="modern">Modern</option>
                      </select>
                    </label>
                    <label className="text-xs font-medium text-slate-600">
                      Akzentfarbe
                      <input type="color" value={template.accentColor} onChange={(event) => patchInvoiceTemplate(template.id, { accentColor: event.target.value })} className="mt-1 block h-10 w-14 cursor-pointer rounded-md border border-slate-300 bg-white p-1" />
                    </label>
                  </div>
                  <label className="mt-3 block text-xs font-medium text-slate-600">
                    Fusszeile (optional)
                    <textarea value={template.footerText} onChange={(event) => patchInvoiceTemplate(template.id, { footerText: event.target.value })} rows={2} className="mt-1 w-full resize-y rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900" placeholder="Zahlungshinweise oder Grusstext" />
                  </label>
                  <div className="mt-3 flex flex-wrap items-center justify-between gap-3">
                    <label className="flex items-center gap-2 text-xs font-medium text-slate-700">
                      <input type="radio" name="default-invoice-template" checked={template.isDefault} onChange={() => setDefaultInvoiceTemplate(template.id)} className="h-4 w-4 accent-emerald-700" />
                      Als Standard verwenden
                    </label>
                    <button type="button" disabled={template.isDefault || invoiceTemplates.length === 1} onClick={() => updateInvoiceTemplates(invoiceTemplates.filter((item) => item.id !== template.id))} className="text-xs font-semibold text-rose-700 disabled:cursor-not-allowed disabled:opacity-40">Vorlage löschen</button>
                  </div>
                </article>
              ))}
            </div>
            <div className="mt-4 flex flex-wrap items-end gap-3 border-t border-slate-100 pt-4">
              <label className="min-w-48 flex-1 text-xs font-medium text-slate-600">
                Neue Vorlage
                <input value={newTemplateName} onChange={(event) => setNewTemplateName(event.target.value)} className="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900" placeholder="z. B. Offerte mit Briefkopf" />
              </label>
              <label className="text-xs font-medium text-slate-600">
                Layout
                <select value={newTemplateLayout} onChange={(event) => setNewTemplateLayout(event.target.value as InvoiceTemplateLayout)} className="mt-1 block rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900">
                  <option value="classic">Klassisch</option>
                  <option value="modern">Modern</option>
                </select>
              </label>
              <label className="text-xs font-medium text-slate-600">
                Akzentfarbe
                <input type="color" value={newTemplateColor} onChange={(event) => setNewTemplateColor(event.target.value)} className="mt-1 block h-10 w-14 cursor-pointer rounded-md border border-slate-300 bg-white p-1" />
              </label>
              <button type="button" disabled={!newTemplateName.trim()} onClick={addInvoiceTemplate} className="rounded-md bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-40">Vorlage erstellen</button>
            </div>
            <p className="mt-3 text-[11px] text-slate-400">Vorlagen werden auf diesem Gerät gespeichert. Das Schweizer Kreuz im QR-Zahlteil bleibt als Pflichtbestandteil der QR-Rechnung erhalten.</p>
          </section>
        )}
      </div>

      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h3 className="mb-1 text-base font-semibold text-slate-900">Datenschutz &amp; Lernfunktion</h3>
        <p className="mb-4 text-sm text-slate-500">
          Bookitty kann Import-Spaltenzuordnungen und Konten anonymisiert an den Server übermitteln,
          damit alle Nutzer von verbesserten Vorschlägen profitieren. Es werden{' '}
          <strong>keine Beträge, Namen oder Bankdaten</strong> übertragen — nur strukturelle Muster.
        </p>
        <label className="flex cursor-pointer items-center gap-3">
          <div
            onClick={() => {
              const next = !learningOptIn;
              setLearningOptInState(next);
              setLearningOptIn(next);
            }}
            className={`relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors ${
              learningOptIn ? 'bg-indigo-600' : 'bg-slate-200'
            }`}
          >
            <span
              className={`inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform ${
                learningOptIn ? 'translate-x-6' : 'translate-x-1'
              }`}
            />
          </div>
          <span className="text-sm font-medium text-slate-700">
            {learningOptIn
              ? 'Ich nehme am anonymen Lernprogramm teil'
              : 'Nicht teilnehmen (nur lokal lernen)'}
          </span>
        </label>
        {learningOptIn && (
          <p className="mt-2 text-xs text-slate-400">
            Aktiv: Zuordnungsmuster werden beim nächsten Import anonym übermittelt.
          </p>
        )}
      </div>

      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
        <h3 className="mb-2 text-base font-semibold text-slate-900">Über Bookitty</h3>        <p className="text-sm text-slate-500">
          Einfach, kostengünstig und dennoch von höchster Qualität — entwickelt für Schweizer KMUs.
          Alle Daten werden lokal in Ihrem Browser gespeichert.
        </p>
        <div className="mt-4 flex flex-wrap gap-3 text-sm">
          <a
            href="mailto:support@bookitty.ch"
            className="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-4 py-2 font-medium text-slate-700 hover:bg-slate-50"
          >
            <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={1.8} viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 0 1-2.25 2.25h-15a2.25 2.25 0 0 1-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0 0 19.5 4.5h-15a2.25 2.25 0 0 0-2.25 2.25m19.5 0-9.75 6.75L2.25 6.75" />
            </svg>
            Kontakt aufnehmen
          </a>
          <a
            href="https://bookitty.bidebliss.com"
            target="_blank"
            rel="noreferrer"
            className="inline-flex items-center gap-2 rounded-lg border border-slate-200 px-4 py-2 font-medium text-slate-700 hover:bg-slate-50"
          >
            <svg className="h-4 w-4" fill="none" stroke="currentColor" strokeWidth={1.8} viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" d="M12 21a9.004 9.004 0 0 0 8.716-6.747M12 21a9.004 9.004 0 0 1-8.716-6.747M12 21c2.485 0 4.5-4.03 4.5-9S14.485 3 12 3m0 18c-2.485 0-4.5-4.03-4.5-9S9.515 3 12 3m0 0a8.997 8.997 0 0 1 7.843 4.582M12 3a8.997 8.997 0 0 0-7.843 4.582m15.686 0A11.953 11.953 0 0 1 12 10.5c-2.998 0-5.74-1.1-7.843-2.918m15.686 0A8.959 8.959 0 0 1 21 12c0 .778-.099 1.533-.284 2.253m0 0A17.919 17.919 0 0 1 12 16.5c-3.162 0-6.133-.815-8.716-2.247m0 0A9.015 9.015 0 0 1 3 12c0-1.605.42-3.113 1.157-4.418" />
            </svg>
            Website
          </a>
        </div>
      </div>
    </div>
  );
};

export default Einstellungen;
