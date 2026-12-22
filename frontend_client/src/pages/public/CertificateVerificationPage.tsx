import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { Printer, Search, ShieldAlert, ShieldCheck, ShieldX } from 'lucide-react';
import { publicApi } from '@/api/public.api';
import { extractErrorMessage } from '@/api/client';
import type { CertificateVerification } from '@/types';
import logoUrl from '@/assets/pekegno-logo.png';

function fmt(date?: string | null): string {
  return date ? new Date(`${date.slice(0, 10)}T12:00:00`).toLocaleDateString('fr-FR') : '—';
}

/** Impression : seule la fiche de vérification sort sur la page. */
const PRINT_CSS = `@media print {
  body * { visibility: hidden !important; }
  #certificate-proof, #certificate-proof * { visibility: visible !important; }
  #certificate-proof { position: absolute; left: 0; top: 0; width: 100%; box-shadow: none !important; }
}`;

function StatusBadge({ cert }: { cert: CertificateVerification }) {
  const { t } = useTranslation();
  const status = cert.validity_status ?? (cert.valid ? 'issued' : 'revoked');
  const tone = {
    issued: { cls: 'border-emerald-200 bg-emerald-50 text-emerald-600', icon: <ShieldCheck size={16} />, label: t('certificate.statusValid') },
    expired: { cls: 'border-amber-200 bg-amber-50 text-amber-600', icon: <ShieldAlert size={16} />, label: t('certificate.statusExpired') },
    revoked: { cls: 'border-red-200 bg-red-50 text-red-600', icon: <ShieldX size={16} />, label: t('certificate.statusRevoked') },
  }[status];

  return (
    <span className={`inline-flex items-center gap-2 rounded-lg border px-4 py-2 text-xs font-bold uppercase tracking-wide ${tone.cls}`}>
      {tone.icon} {t('certificate.statusLabel')} : {tone.label}
    </span>
  );
}

function Row({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <div className="grid grid-cols-[130px_1fr] items-baseline gap-3 border-b border-gray-100 py-3 sm:grid-cols-[150px_1fr]">
      <dt className="text-xs text-gray-400">{label} :</dt>
      <dd className="text-sm font-semibold text-gray-900">{children}</dd>
    </div>
  );
}

/** Fiche d'un certificat : informations à gauche, QR code à droite. */
function CertificateProof({ cert, printable }: { cert: CertificateVerification; printable: boolean }) {
  const { t } = useTranslation();

  return (
    <article id={printable ? 'certificate-proof' : undefined} className="rounded-2xl border border-gray-100 bg-white p-6 shadow-sm sm:p-8">
      <header className="flex flex-wrap items-center justify-between gap-4 border-b border-gray-100 pb-6">
        <div className="flex items-center gap-3">
          <img src={logoUrl} alt="Pekegno" className="h-10 w-auto object-contain" />
          <div>
            <p className="text-sm font-extrabold uppercase tracking-wide text-gray-900">Pekegno Academy</p>
            <p className="text-[11px] font-semibold uppercase tracking-wider text-gray-400">{t('certificate.documentCheck')}</p>
          </div>
        </div>
        <StatusBadge cert={cert} />
      </header>

      <div className="mt-6 grid gap-6 md:grid-cols-[1fr_220px]">
        <div>
          <h2 className="border-b-2 border-gray-800 pb-2 text-base font-bold text-gray-900">{t('certificate.registration')}</h2>
          <dl>
            <Row label={t('certificate.fullName')}>{cert.learner ?? '—'}</Row>
            <Row label={t('certificate.course')}>{cert.course ?? '—'}</Row>
            {cert.period?.from && (
              <Row label={t('certificate.period')}>
                {fmt(cert.period.from)} → {fmt(cert.period.to)}
              </Row>
            )}
            <Row label={t('certificate.reference')}>
              <span className="font-mono text-brand-600">{cert.number}</span>
            </Row>
            <Row label={t('certificate.issuedOn')}>{fmt(cert.issued_on)}</Row>
            <Row label={t('certificate.expiresOn')}>{fmt(cert.expires_on)}</Row>
            {cert.mention && (
              <Row label={t('certificate.mention')}>
                <span className="text-emerald-600">{cert.mention}</span>
              </Row>
            )}
            {cert.site && <Row label={t('certificate.site')}>{cert.site}</Row>}
            {cert.revoked_reason && (
              <Row label={t('certificate.reason')}>
                <span className="text-red-600">{cert.revoked_reason}</span>
              </Row>
            )}
          </dl>
        </div>

        <aside className="flex flex-col items-center justify-center gap-3 rounded-2xl border border-gray-100 bg-gray-50 p-5 text-center">
          {cert.qr && (
            <div className="rounded-xl bg-white p-3 shadow-sm">
              <img src={cert.qr} alt="QR" className="h-36 w-36" />
            </div>
          )}
          <p className="break-all font-mono text-[11px] text-gray-500">ID : {cert.number}</p>
          <p className="text-[10px] leading-relaxed text-gray-400">{t('certificate.qrHint')}</p>
        </aside>
      </div>
    </article>
  );
}

/**
 * Espace public de vérification d'un certificat Pekegno : recherche par nom ou
 * référence ; le QR code imprimé sur chaque certificat ouvre directement sa fiche
 * (/verifier-certificat/PEK-2026-00001).
 */
export default function CertificateVerificationPage() {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { number } = useParams<{ number?: string }>();
  const [searchParams] = useSearchParams();
  const initial = number ?? searchParams.get('numero') ?? '';

  const [query, setQuery] = useState(initial);
  const [results, setResults] = useState<CertificateVerification[] | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  // Arrivée par le QR code (ou ancien lien ?numero=) : fiche directe.
  useEffect(() => {
    if (!initial) return;
    let active = true;
    setLoading(true);
    setError('');
    publicApi
      .verifyCertificate(initial)
      .then((cert) => active && setResults([cert]))
      .catch((err) => {
        if (!active) return;
        setResults(null);
        setError(extractErrorMessage(err, t('certificate.notFound')));
      })
      .finally(() => active && setLoading(false));
    return () => {
      active = false;
    };
  }, [initial, t]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const q = query.trim();
    if (q.length < 3) {
      setError(t('certificate.minChars'));
      return;
    }
    if (number) navigate('/verifier-certificat', { replace: true });
    setError('');
    setLoading(true);
    try {
      setResults(await publicApi.searchCertificates(q));
    } catch (err: unknown) {
      setResults(null);
      setError(extractErrorMessage(err, t('certificate.notFound')));
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="min-h-[80vh] bg-gray-50 px-4 py-10">
      <style>{PRINT_CSS}</style>
      <div className="mx-auto flex w-full max-w-3xl flex-col gap-6">
        <div className="text-center">
          <h1 className="text-2xl font-bold text-gray-900">{t('certificate.title')}</h1>
          <p className="mt-2 text-sm text-gray-500">{t('certificate.subtitle')}</p>
        </div>

        <form onSubmit={handleSubmit} className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
          <label htmlFor="certificate-search" className="mb-2 block text-sm font-semibold text-gray-900">
            {t('certificate.searchLabel')}
          </label>
          <div className="flex flex-col gap-3 sm:flex-row">
            <div className="relative flex-1">
              <Search size={16} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
              <input
                id="certificate-search"
                value={query}
                onChange={(e) => setQuery(e.target.value)}
                placeholder={t('certificate.serialPlaceholder')}
                className="w-full rounded-lg border border-gray-200 py-2.5 pl-9 pr-3 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30"
              />
            </div>
            <button
              type="submit"
              disabled={loading}
              className="inline-flex items-center justify-center gap-2 rounded-lg bg-[#1e3a8a] px-6 py-2.5 text-sm font-semibold text-white hover:bg-[#1e40af] disabled:opacity-60"
            >
              <ShieldCheck size={16} />
              {loading ? t('certificate.searching') : t('certificate.submit')}
            </button>
          </div>
        </form>

        {error && <p className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">{error}</p>}

        {results && results.length === 0 && <p className="text-center text-sm text-gray-500">{t('certificate.noResult')}</p>}

        {results && results.length > 1 && (
          <p className="text-sm text-gray-500">{t('certificate.resultCount', { count: results.length })}</p>
        )}

        {results?.map((cert) => (
          <CertificateProof key={cert.number} cert={cert} printable={results.length === 1} />
        ))}

        {results && results.length === 1 && (
          <div className="flex justify-center">
            <button
              type="button"
              onClick={() => window.print()}
              className="inline-flex items-center gap-2 rounded-lg border border-gray-300 bg-white px-5 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
            >
              <Printer size={16} /> {t('certificate.print')}
            </button>
          </div>
        )}
      </div>
    </div>
  );
}
