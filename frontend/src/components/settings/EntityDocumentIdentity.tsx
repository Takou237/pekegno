import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Save } from 'lucide-react';
import { extractErrorMessage } from '@/api/errors';
import { useToast } from '@/hooks/useToast';
import { Button } from '@/components/ui/Button';
import { ImageField } from '@/components/settings/GroupIdentitySettings';

interface Props {
  /** « l'agence » / « le département » : utilisé dans le texte d'aide. */
  entityLabel: string;
  stampUrl?: string | null;
  signatureUrl?: string | null;
  onSave: (values: { stamp_url: string | null; signature_url: string | null }) => Promise<void>;
}

/**
 * P10 : cachet et signature d'une agence ou d'un département, imprimés sur ses
 * factures et reçus. Sans image ici, la facture reprend celle du niveau
 * supérieur (agence → pays / direction → PEKEGNO Group).
 */
export function EntityDocumentIdentity({ entityLabel, stampUrl, signatureUrl, onSave }: Props) {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [stamp, setStamp] = useState<string | null>(stampUrl ?? null);
  const [signature, setSignature] = useState<string | null>(signatureUrl ?? null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    setStamp(stampUrl ?? null);
    setSignature(signatureUrl ?? null);
  }, [stampUrl, signatureUrl]);

  const dirty = stamp !== (stampUrl ?? null) || signature !== (signatureUrl ?? null);

  async function save() {
    setSaving(true);
    try {
      await onSave({ stamp_url: stamp, signature_url: signature });
      showToast(t('common.saved'), 'success');
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
      <h2 className="text-sm font-semibold uppercase tracking-wide text-gray-500">{t('documentIdentity.title')}</h2>
      <p className="mb-5 mt-1 text-xs text-gray-500">{t('documentIdentity.hint', { entity: entityLabel })}</p>
      <div className="grid grid-cols-1 gap-6 md:grid-cols-2">
        <ImageField label={t('documentIdentity.stamp')} hint={t('groupIdentity.transparentHint')} url={stamp} onChange={setStamp} />
        <ImageField label={t('documentIdentity.signature')} hint={t('groupIdentity.transparentHint')} url={signature} onChange={setSignature} />
      </div>
      <div className="mt-5 flex justify-end">
        <Button onClick={save} isLoading={saving} disabled={!dirty}>
          <Save className="h-4 w-4" />
          {t('common.save')}
        </Button>
      </div>
    </div>
  );
}
