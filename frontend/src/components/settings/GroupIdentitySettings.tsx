import { useEffect, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Save, Trash2, Upload } from 'lucide-react';
import { settingsApi } from '@/api/settings.api';
import { countriesApi } from '@/api/countries.api';
import { uploadsApi } from '@/api/uploads.api';
import { extractErrorMessage } from '@/api/errors';
import { useToast } from '@/hooks/useToast';
import { Button } from '@/components/ui/Button';
import { Input } from '@/components/ui/Input';
import { SkeletonDetail } from '@/components/ui/Skeleton';

interface IdentityForm {
  group_rccm: string;
  certificate_signatory_name: string;
  certificate_signatory_title: string;
  group_signature_url: string | null;
  group_stamp_url: string | null;
}

const EMPTY: IdentityForm = {
  group_rccm: '',
  certificate_signatory_name: '',
  certificate_signatory_title: 'Directeur de certification',
  group_signature_url: null,
  group_stamp_url: null,
};

/** Fond en damier : montre qu'une image est bien sans fond (transparente). */
const CHECKER =
  'repeating-conic-gradient(#e5e7eb 0% 25%, #ffffff 0% 50%) 50% / 16px 16px';

export function ImageField({
  label,
  hint,
  url,
  onChange,
}: {
  label: string;
  hint: string;
  url: string | null;
  onChange: (url: string | null) => void;
}) {
  const { t } = useTranslation();
  const [uploading, setUploading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  async function upload(file: File | undefined) {
    if (!file) return;
    setUploading(true);
    setError(null);
    try {
      const res = await uploadsApi.upload(file);
      onChange(res.url);
    } catch (e) {
      setError(extractErrorMessage(e, t('common.error')));
    } finally {
      setUploading(false);
    }
  }

  return (
    <div className="flex flex-col gap-2">
      <span className="text-sm font-medium text-gray-700 dark:text-gray-300">{label}</span>
      <div className="flex flex-wrap items-center gap-4">
        <div className="flex h-28 w-44 items-center justify-center overflow-hidden rounded-lg border border-gray-200 dark:border-gray-700" style={{ background: CHECKER }}>
          {url ? <img src={url} alt="" className="max-h-full max-w-full object-contain" /> : <span className="text-xs text-gray-400">—</span>}
        </div>
        <div className="flex flex-col gap-2">
          <label className="inline-flex cursor-pointer items-center gap-2 rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800">
            <Upload className="h-4 w-4" />
            {uploading ? t('common.loading') : t('groupIdentity.upload')}
            <input type="file" accept="image/png,image/webp" className="hidden" disabled={uploading} onChange={(e) => upload(e.target.files?.[0])} />
          </label>
          {url && (
            <button type="button" onClick={() => onChange(null)} className="inline-flex items-center gap-1 text-sm text-error-600 hover:underline">
              <Trash2 className="h-4 w-4" /> {t('common.delete')}
            </button>
          )}
        </div>
      </div>
      <p className="text-xs text-gray-500">{hint}</p>
      {error && <p className="text-sm text-error-500">{error}</p>}
    </div>
  );
}

/**
 * Identité de PEKEGNO Group sur les documents : signature et cachet (images
 * sans fond), RCCM et signataire. Utilisés sur les certificats de formation ;
 * les factures les reprendront (point 10 du retour client).
 */
/**
 * `countryId` (espace d'un pays, retour du 08/12) : on modifie l'identité DE CE PAYS
 * (RCCM, signataire, signature, cachet), pas celle du groupe.
 */
export function GroupIdentitySettings({ countryId }: { countryId?: string } = {}) {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [form, setForm] = useState<IdentityForm>(EMPTY);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    setLoading(true);
    if (countryId) {
      countriesApi
        .documentIdentity(countryId)
        .then((c) => setForm({
          group_rccm: c.rccm ?? '',
          certificate_signatory_name: c.certificate_signatory_name ?? '',
          certificate_signatory_title: c.certificate_signatory_title ?? '',
          group_signature_url: c.signature_url,
          group_stamp_url: c.stamp_url,
        }))
        .catch(() => {})
        .finally(() => setLoading(false));
      return;
    }
    settingsApi
      .list()
      .then((rows) => {
        const map = new Map(rows.map((r) => [r.key, r.value]));
        const str = (k: string, d = '') => (map.get(k) == null ? d : String(map.get(k)));
        setForm({
          group_rccm: str('group_rccm'),
          certificate_signatory_name: str('certificate_signatory_name'),
          certificate_signatory_title: str('certificate_signatory_title', EMPTY.certificate_signatory_title),
          group_signature_url: str('group_signature_url') || null,
          group_stamp_url: str('group_stamp_url') || null,
        });
      })
      .catch(() => {})
      .finally(() => setLoading(false));
  }, [countryId]);

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setSaving(true);
    try {
      if (countryId) {
        await countriesApi.updateDocumentIdentity(countryId, {
          rccm: form.group_rccm.trim() || null,
          certificate_signatory_name: form.certificate_signatory_name.trim() || null,
          certificate_signatory_title: form.certificate_signatory_title.trim() || null,
          signature_url: form.group_signature_url,
          stamp_url: form.group_stamp_url,
        });
        showToast(t('common.saved'), 'success');
        return;
      }
      await settingsApi.update({
        group_rccm: form.group_rccm.trim() || null,
        certificate_signatory_name: form.certificate_signatory_name.trim() || null,
        certificate_signatory_title: form.certificate_signatory_title.trim() || null,
        group_signature_url: form.group_signature_url,
        group_stamp_url: form.group_stamp_url,
      });
      showToast(t('common.saved'), 'success');
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    } finally {
      setSaving(false);
    }
  }

  if (loading) return <SkeletonDetail />;

  return (
    <form onSubmit={handleSubmit} className="flex flex-col gap-6">
      <div className="rounded-2xl border border-gray-100 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
        <h2 className="mb-1 text-sm font-semibold uppercase tracking-wide text-gray-500">{countryId ? t('groupIdentity.countryTitle') : t('groupIdentity.title')}</h2>
        <p className="mb-5 text-xs text-gray-500">{countryId ? t('groupIdentity.countryHint') : t('groupIdentity.hint')}</p>
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
          <Input label={t('groupIdentity.rccm')} placeholder="CI-ABJ-03-2025-B12-03762" value={form.group_rccm} onChange={(e) => setForm((p) => ({ ...p, group_rccm: e.target.value }))} />
          <Input label={t('groupIdentity.signatoryTitle')} value={form.certificate_signatory_title} onChange={(e) => setForm((p) => ({ ...p, certificate_signatory_title: e.target.value }))} />
          <Input label={t('groupIdentity.signatoryName')} hint={t('groupIdentity.signatoryNameHint')} value={form.certificate_signatory_name} onChange={(e) => setForm((p) => ({ ...p, certificate_signatory_name: e.target.value }))} />
        </div>
      </div>

      <div className="grid grid-cols-1 gap-6 rounded-2xl border border-gray-100 bg-white p-6 md:grid-cols-2 dark:border-gray-800 dark:bg-gray-900">
        <ImageField label={t('groupIdentity.signature')} hint={t('groupIdentity.transparentHint')} url={form.group_signature_url} onChange={(url) => setForm((p) => ({ ...p, group_signature_url: url }))} />
        <ImageField label={t('groupIdentity.stamp')} hint={t('groupIdentity.transparentHint')} url={form.group_stamp_url} onChange={(url) => setForm((p) => ({ ...p, group_stamp_url: url }))} />
      </div>

      <div className="flex justify-end">
        <Button type="submit" isLoading={saving}>
          <Save className="h-4 w-4" />
          {t('common.save')}
        </Button>
      </div>
    </form>
  );
}
