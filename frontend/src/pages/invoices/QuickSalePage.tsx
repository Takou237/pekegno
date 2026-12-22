import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { ArrowLeft, FileText, Receipt } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { invoicesApi } from '@/api/invoices.api';
import { clientsApi } from '@/api/clients.api';
import { servicesApi } from '@/api/services.api';
import { extractErrorMessage, extractFieldErrors } from '@/api/errors';
import { useToast } from '@/hooks/useToast';
import { useAuth } from '@/hooks/useAuth';
import { formatCurrency } from '@/utils/number';
import { invoiceBackPath, invoiceListPath } from '@/utils/invoiceNavigation';
import { Input } from '@/components/ui/Input';
import { Button } from '@/components/ui/Button';
import { Select } from '@/components/ui/Select';
import { Autocomplete, FREE_TEXT_PREFIX } from '@/components/ui/Autocomplete';
import { Alert } from '@/components/ui/Alert';
import { AgencyScopeSelect } from '@/components/common/AgencyScopeSelect';
import { useOrgContext } from '@/context/OrgContext';
import type { PaymentMethod } from '@/types/invoice';
import type { ServiceSearchItem, SeminarTier } from '@/types/service';
import { actsAsCommercial } from '@/utils/commercialRoles';
import { PaymentMethodOptions, requiresPayerPhone as methodNeedsPhone } from '@/components/ui/PaymentMethodOptions';
import { TransactionReferenceField, transactionReferenceFor } from '@/components/invoices/TransactionReferenceField';

export default function QuickSalePage() {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const { user: currentUser } = useAuth();
  const location = useLocation();

  // Agence de travail : TOUJOURS sélectionnable via le sélecteur en tête de
  // formulaire. La page peut présélectionner l'agence du contexte, mais le
  // choix de l'utilisateur prime : la recherche de services n'interroge que le
  // catalogue de l'agence choisie.
  const { selectedAgency } = useOrgContext();
  const [pickedAgencyId, setPickedAgencyId] = useState('');
  useEffect(() => {
    if (!pickedAgencyId && selectedAgency?.id) setPickedAgencyId(selectedAgency.id);
  }, [selectedAgency?.id, pickedAgencyId]);
  const agencyId = pickedAgencyId ?? undefined;
  const isCommercial = actsAsCommercial(currentUser?.role?.name);
  // Comme le formulaire complet : la vente des vendeurs soumis à validation
  // (commerciaux, chefs d'agence/departement) exige une preuve de paiement.
  const isChief = ['responsable-agence', 'responsable-departement'].includes(currentUser?.role?.name ?? '');
  const sellsWithProof = isCommercial || isChief;

  // Retour contextuel : on revient à l'écran d'origine (tableau de bord
  // caissier, liste filtrée…) plutôt qu'à une liste de factures sans rapport.
  const backPath = invoiceBackPath(location.state, invoiceListPath());

  // Service
  const [serviceId, setServiceId] = useState('');
  const [serviceLabel, setServiceLabel] = useState('');
  const [unitPrice, setUnitPrice] = useState('');
  const [quantity, setQuantity] = useState('1');
  const [passTier, setPassTier] = useState('');
  const [seminarTiers, setSeminarTiers] = useState<SeminarTier[]>([]);

  // Payment
  const [paymentType, setPaymentType] = useState<'' | PaymentMethod>('cash');
  const [payerPhone, setPayerPhone] = useState('');
  // P11 : numéro de transaction mobile money.
  const [transactionReference, setTransactionReference] = useState('');
  const [amountReceived, setAmountReceived] = useState('');
  // Avance déclarée (commercial uniquement) : encaissée par le caissier à la validation.
  const [advance, setAdvance] = useState('');
  // Preuve de paiement (commercial uniquement) : obligatoire avant de créer la facture.
  const [proofFile, setProofFile] = useState<File | null>(null);

  // Optional
  const [clientId, setClientId] = useState('');
  const [comment, setComment] = useState('');

  // Form state
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [submitting, setSubmitting] = useState(false);
  // Facture de la vente qui vient d'être enregistrée : on reste sur l'écran
  // d'encaissement, prêt pour le client suivant, avec un lien pour la revoir.
  const [lastInvoice, setLastInvoice] = useState<{ id: string; number: string; paymentId?: string } | null>(null);
  const [proofInputKey, setProofInputKey] = useState(0);
  const serviceResultsRef = useRef<ServiceSearchItem[]>([]);

  const total = useMemo(
    () => (Number(unitPrice) || 0) * (Number(quantity) || 0),
    [unitPrice, quantity],
  );

  const change = useMemo(
    () => Math.max(0, (Number(amountReceived) || 0) - total),
    [amountReceived, total],
  );

  // Un règlement mobile money sans numéro payeur est inexploitable (traçabilité
  // de la transaction) : le champ apparaît et devient obligatoire pour OM / MoMo.
  const requiresPayerPhone = methodNeedsPhone(paymentType);

  /**
   * Vide le formulaire. Appelé après chaque vente enregistrée : le guichet
   * enchaîne les clients, et une saisie restante (client, montant, ou pire la
   * preuve de paiement d'une autre vente) repartirait sur la facture suivante.
   */
  function resetForm() {
    setServiceId('');
    setServiceLabel('');
    setUnitPrice('');
    setQuantity('1');
    setPassTier('');
    setSeminarTiers([]);
    setPaymentType('cash');
    setPayerPhone('');
    setTransactionReference('');
    setAmountReceived('');
    setAdvance('');
    setProofFile(null);
    // Le champ fichier n'est pas contrôlé : on le remonte pour vider son libellé.
    setProofInputKey((key) => key + 1);
    setClientId('');
    setComment('');
    setErrors({});
    serviceResultsRef.current = [];
  }

  function handleServiceSelect(id: string) {
    const service = serviceResultsRef.current.find((s) => s.id === id);
    if (!service) return;
    if (!agencyId) {
      setErrors({ service_id: t('services.selectAgencyPlaceholder') });
      return;
    }
    setServiceId(service.id);
    setServiceLabel(service.name);
    if (service.is_seminar && service.seminar_tiers && service.seminar_tiers.length > 0) {
      setSeminarTiers(service.seminar_tiers);
      setPassTier(service.seminar_tiers[0].tier);
      setUnitPrice(String(service.seminar_tiers[0].price));
    } else {
      setSeminarTiers([]);
      setPassTier('');
      setUnitPrice(String(service.effective_price ?? service.price ?? ''));
    }
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();

    if (!serviceId && !serviceLabel.trim()) {
      setErrors({ service_id: t('invoices.quickSelectService') });
      return;
    }
    if (requiresPayerPhone && !payerPhone.trim()) {
      setErrors({ payer_phone: t('invoices.payerPhoneRequired') });
      return;
    }
    if (requiresPayerPhone && !transactionReference.trim()) {
      setErrors({ transaction_reference: t('invoices.transactionReferenceRequired') });
      return;
    }
    if (!paymentType && !isCommercial) {
      setErrors({ payment_type: t('invoices.quickSelectPaymentType') });
      return;
    }
    if (!isCommercial && Number(amountReceived) <= 0 && total > 0) {
      setErrors({ amount_received: t('invoices.quickReceiveAmountRequired') });
      return;
    }
    if (!isCommercial && Number(amountReceived) > total) {
      setErrors({ amount_received: t('invoices.advanceExceedsTotal') });
      return;
    }
    if (isCommercial && !(Number(advance) > 0)) {
      setErrors({ advance: t('invoices.advanceRequired') });
      return;
    }
    if (sellsWithProof && !proofFile) {
      setErrors({ proof_file: t('invoices.proofRequiredForSale') });
      return;
    }

    setSubmitting(true);
    setErrors({});
    try {
      const freeClientName = clientId.startsWith(FREE_TEXT_PREFIX) ? clientId.slice(FREE_TEXT_PREFIX.length) : '';
      const invoice = await invoicesApi.createWithProof(
        {
          client_id: freeClientName ? undefined : clientId || undefined,
          client_name: freeClientName || undefined,
          payment_type: paymentType || undefined,
          payer_phone: requiresPayerPhone ? payerPhone.trim() : undefined,
          transaction_reference: transactionReferenceFor(paymentType, transactionReference),
          comment: comment || undefined,
          // L'avance d'un commercial est enregistrée comme avance déclarée
          // (declared_advance) côté backend, appliquée à la validation par le caissier.
          // Au guichet, le montant reçu est encaissé directement comme avance.
          advance: isCommercial ? Number(advance) : Number(amountReceived) || undefined,
          items: [
            {
              service_id: serviceId || undefined,
              label: serviceLabel.trim() || undefined,
              unit_price: Number(unitPrice) || 0,
              quantity: Number(quantity) || 1,
              pass_tier: passTier || undefined,
            },
          ],
        },
        // Preuve jointe à la création : le commercial doit toujours en fournir une.
        proofFile as File,
      );

      if (invoice.duplicate_warning) {
        showToast(
          t('invoices.duplicateWarning', {
            number: invoice.duplicate_warning.number,
            amount: formatCurrency(invoice.duplicate_warning.total_amount),
          }),
          'warning'
        );
      }

      // Un commercial ne peut pas encaisser : sa facture part en attente de validation.
      // Au guichet, l'avance est appliquée directement par la création de la facture.
      const paymentId = invoice.payments?.[0]?.id;

      showToast(isCommercial ? t('invoices.quickSuccessPending') : t('invoices.quickSuccess'), 'success');
      setLastInvoice({ id: invoice.id, number: invoice.number, paymentId });
      // On reste sur l'écran d'encaissement : la vente suivante peut être
      // saisie immédiatement, et l'origine n'est pas quittée pour autant.
      resetForm();
    } catch (error) {
      setErrors(extractFieldErrors(error));
      const msg = extractErrorMessage(error, t('invoices.saveFailed'));
      if (msg) showToast(msg, 'error');
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="flex flex-col gap-6">
      <div>
        <Link
          to={backPath}
          className="mb-3 inline-flex items-center gap-1.5 text-sm font-medium text-brand-600 hover:underline"
        >
          <ArrowLeft className="h-4 w-4" />
          {t('invoices.backToList')}
        </Link>
        <h1 className="text-xl font-semibold text-gray-900 dark:text-white">
          {t('invoices.quickTitle')}
        </h1>
        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
          {t('invoices.quickSubtitle')}
        </p>
      </div>

      {lastInvoice && (
        <Alert variant="success">
          <span className="inline-flex flex-wrap items-center gap-1.5">
            <FileText className="h-4 w-4" />
            {t('invoices.quickLastInvoice')}{' '}
            <Link
              to={`/invoices/${lastInvoice.id}`}
              state={{ from: backPath }}
              className="font-semibold underline"
            >
              {lastInvoice.number}
            </Link>
            {lastInvoice.paymentId && (
              <Link
                to={`/invoices/${lastInvoice.id}?receipt=${lastInvoice.paymentId}`}
                state={{ from: backPath }}
                className="inline-flex items-center gap-1 font-semibold underline"
              >
                <Receipt className="h-4 w-4" />
                {t('invoices.printReceipt')}
              </Link>
            )}
            {' — '}
            {t('invoices.quickFormReset')}
          </span>
        </Alert>
      )}

      <form onSubmit={handleSubmit} className="flex flex-col gap-6" noValidate>
        {Object.keys(errors).length > 0 && (
          <Alert variant="error">{Object.values(errors).join(' ')}</Alert>
        )}

        {/* Service & pricing */}
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-800 dark:text-gray-100">
            {t('invoices.items')}
          </h2>
          <div className="flex flex-col gap-4 sm:flex-row sm:items-end">
            <div className="sm:w-64">
              <AgencyScopeSelect
                required
                allAgencies
                label={t('contextBar.agency')}
                value={pickedAgencyId}
                onChange={(id) => {
                  setPickedAgencyId(id);
                  // Changer d'agence invalide le service choisi : il
                  // n'appartient plus au catalogue de la nouvelle agence.
                  setServiceId('');
                  setServiceLabel('');
                  setUnitPrice('');
                  setPassTier('');
                  setSeminarTiers([]);
                  setErrors({});
                }}
              />
            </div>
            <div className="min-w-0 flex-1">
              <Autocomplete
                label={t('invoices.itemService')}
                placeholder={t('invoices.itemServicePlaceholder')}
                value={serviceId}
                onChange={handleServiceSelect}
                fetchOptions={async (query) => {
                  if (!agencyId) return [];
                  const res = await servicesApi.search(query.trim(), agencyId);
                  serviceResultsRef.current = res;
                  return res.map((s) => ({
                    id: s.id,
                    label: s.name,
                    subtitle: `${formatCurrency(Number(s.effective_price ?? s.price))}${
                      s.has_promotion ? ' · promo' : ''
                    }${s.category ? ` · ${s.category}` : ''}`,
                  }));
                }}
                error={errors.service_id}
              />
            </div>
            {seminarTiers.length > 0 && (
              <div className="w-full sm:w-40">
                <Select
                  label={t('invoices.passTier')}
                  value={passTier}
                  onChange={(e) => {
                    const tier = seminarTiers.find((t) => t.tier === e.target.value);
                    setPassTier(e.target.value);
                    if (tier) setUnitPrice(String(tier.price));
                  }}
                >
                  {seminarTiers.map((t) => (
                    <option key={t.tier} value={t.tier}>{t.label} — {formatCurrency(Number(t.price))}</option>
                  ))}
                </Select>
              </div>
            )}
            <div className="w-full sm:w-36">
              <Input
                label={t('invoices.itemUnitPrice')}
                type="number"
                min={0}
                step="0.01"
                value={unitPrice}
                onChange={(e) => setUnitPrice(e.target.value)}
                error={errors['items.0.unit_price']}
              />
            </div>
            <div className="w-full sm:w-24">
              <Input
                label={t('invoices.itemQuantity')}
                type="number"
                min={1}
                step="1"
                value={quantity}
                onChange={(e) => setQuantity(e.target.value)}
                error={errors['items.0.quantity']}
              />
            </div>
            <div className="flex items-center">
              <span className="text-lg font-semibold text-gray-900 dark:text-white">
                {formatCurrency(total)}
              </span>
            </div>
          </div>
        </div>

        {/* Payment */}
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-800 dark:text-gray-100">
            {t('invoices.pay')}
          </h2>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <Select
              label={t('invoices.headerPaymentType')}
              value={paymentType}
              onChange={(e) => setPaymentType(e.target.value as '' | PaymentMethod)}
              error={errors.payment_type}
            >
              {isCommercial && <option value="">—</option>}
              <PaymentMethodOptions agencyId={agencyId} />
            </Select>
            {requiresPayerPhone && (
              <Input
                label={`${t('invoices.payerPhone')} *`}
                value={payerPhone}
                onChange={(e) => setPayerPhone(e.target.value)}
                error={errors.payer_phone}
                hint={t('invoices.payerPhoneHint')}
                placeholder="+237 6XX XXX XXX"
              />
            )}
            <TransactionReferenceField method={paymentType} value={transactionReference} onChange={setTransactionReference} error={errors.transaction_reference} />
            {isCommercial ? (
              <Input
                label={`${t('invoices.advance')} *`}
                type="number"
                min={0}
                step="0.01"
                required
                value={advance}
                onChange={(e) => setAdvance(e.target.value)}
                error={errors.advance}
                hint={t('invoices.declaredAdvanceHint')}
              />
            ) : (
              <Input
                label={total > 0 ? `${t('invoices.quickReceiveAmount')} *` : t('invoices.quickReceiveAmount')}
                type="number"
                min={0}
                step="0.01"
                required={total > 0}
                value={amountReceived}
                onChange={(e) => setAmountReceived(e.target.value)}
                error={errors.amount_received}
                hint={t('invoices.quickReceiveAmountHint')}
              />
            )}
            <div className="flex flex-col justify-end gap-1">
              {isCommercial && Number(advance) > 0 && (
                <span className="text-sm text-gray-500 dark:text-gray-400">
                  {t('invoices.balanceDue')}: {formatCurrency(Math.max(0, total - Number(advance)))}
                </span>
              )}
              {!isCommercial && Number(amountReceived) > 0 && (
                <span className="text-sm text-gray-500 dark:text-gray-400">
                  {t('invoices.balanceDue')}: {formatCurrency(change)}
                </span>
              )}
            </div>
          </div>
          {sellsWithProof && (
            <div className="mt-4">
              <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
                {t('invoices.paymentProof')} <span className="text-error-500">*</span>
              </label>
              <input
                key={proofInputKey}
                type="file"
                accept="image/jpeg,image/png,image/gif,image/webp"
                onChange={(e) => setProofFile(e.target.files?.[0] ?? null)}
                className="w-full text-sm text-gray-500 file:mr-4 file:rounded-lg file:border-0 file:bg-brand-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-brand-700 hover:file:bg-brand-100 dark:text-gray-400"
              />
              {errors.proof_file && <p className="mt-1 text-xs text-error-500">{errors.proof_file}</p>}
              <p className="mt-1 text-xs text-gray-400">{t('invoices.paymentProofHint')}</p>
            </div>
          )}
          {sellsWithProof && (
            <p className="mt-3 text-sm text-amber-700 dark:text-amber-300">
              {t('invoices.quickPendingNote')}
            </p>
          )}
        </div>

        {/* Optional fields */}
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-800 dark:text-gray-100">
            {t('invoices.quickOptional')}
          </h2>
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Autocomplete
              label={t('invoices.headerClient')}
              placeholder={t('invoices.headerClientPlaceholder')}
              value={clientId}
              onChange={setClientId}
              freeText
              fetchOptions={async (query) => {
                const res = await clientsApi.search(query.trim());
                return res.map((c) => ({
                  id: c.id,
                  label: [c.first_name, c.last_name].filter(Boolean).join(' ') || c.email || '',
                  subtitle: [c.email, c.client_number].filter(Boolean).join(' — '),
                }));
              }}
              error={errors.client_id}
            />
            <div>
              <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
                {t('invoices.headerComment')}
              </label>
              <textarea
                value={comment}
                onChange={(e) => setComment(e.target.value)}
                placeholder={t('invoices.headerCommentPlaceholder')}
                rows={2}
                className="w-full rounded-lg border border-gray-300 px-4 py-2.5 text-sm text-gray-800 placeholder:text-gray-400 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
              />
            </div>
          </div>
        </div>

        {/* Summary & submit */}
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <div className="flex flex-wrap items-end justify-between gap-4">
            <div className="flex flex-col gap-1 text-sm">
              <span className="text-gray-500 dark:text-gray-400">
                {t('invoices.totalAmount')}
              </span>
              <span className="text-lg font-semibold text-gray-900 dark:text-white">
                {formatCurrency(total)}
              </span>
            </div>
            {isCommercial && Number(advance) > 0 && (
              <div className="flex flex-col gap-1 text-sm">
                <span className="text-gray-500 dark:text-gray-400">{t('invoices.balanceDue')}</span>
                <span className="text-lg font-semibold text-brand-600 dark:text-brand-400">
                  {formatCurrency(Math.max(0, total - Number(advance)))}
                </span>
              </div>
            )}
            <Button
              type="submit"
              isLoading={submitting}
              disabled={sellsWithProof && !proofFile}
              title={sellsWithProof && !proofFile ? t('invoices.proofRequiredForSale') : undefined}
            >
              {sellsWithProof ? t('invoices.quickSubmitPending') : t('invoices.quickSubmit')}
            </Button>
          </div>
        </div>
      </form>
    </div>
  );
}
