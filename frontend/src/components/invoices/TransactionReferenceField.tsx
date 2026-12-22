import { useTranslation } from 'react-i18next';
import { Input } from '@/components/ui/Input';
import { requiresPayerPhone } from '@/components/ui/PaymentMethodOptions';

interface Props {
  /** Moyen de paiement choisi : le champ n'apparaît qu'en mobile money. */
  method?: string | null;
  value: string;
  onChange: (value: string) => void;
  error?: string;
}

/**
 * P11 : numéro de transaction d'un paiement Orange Money, MTN MoMo, Wave ou Moov
 * (celui du SMS de confirmation de l'opérateur). Obligatoire côté serveur, et un
 * numéro déjà utilisé pour le même opérateur est refusé.
 */
export function TransactionReferenceField({ method, value, onChange, error }: Props) {
  const { t } = useTranslation();
  if (!requiresPayerPhone(method)) return null;

  return (
    <Input
      label={`${t('invoices.transactionReference')} *`}
      value={value}
      onChange={(e) => onChange(e.target.value)}
      error={error}
      hint={t('invoices.transactionReferenceHint')}
      placeholder="PP251201.1530.A12345"
      maxLength={100}
    />
  );
}

/** Le numéro est-il à envoyer pour ce moyen ? (sinon on n'envoie rien) */
export function transactionReferenceFor(method: string | null | undefined, value: string): string | undefined {
  return requiresPayerPhone(method) && value.trim() !== '' ? value.trim() : undefined;
}
