import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react';
import { Plus, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { invoicesApi } from '@/api/invoices.api';
import { clientsApi } from '@/api/clients.api';
import { servicesApi } from '@/api/services.api';
import { productsApi } from '@/api/products.api';
import { commercialsApi } from '@/api/commercials.api';
import { employeesApi } from '@/api/employees.api';
import { usersApi } from '@/api/users.api';
import { extractErrorMessage, extractFieldErrors } from '@/api/errors';
import { useToast } from '@/hooks/useToast';
import { useAuth } from '@/hooks/useAuth';
import { formatCurrency } from '@/utils/number';
import { Input } from '@/components/ui/Input';
import { Button } from '@/components/ui/Button';
import { Select } from '@/components/ui/Select';
import { Modal } from '@/components/ui/Modal';
import { Autocomplete } from '@/components/ui/Autocomplete';
import { Alert } from '@/components/ui/Alert';
import { AgencyScopeSelect } from '@/components/common/AgencyScopeSelect';
import { EnrollmentLearnerField, emptyNewLearnerForm, isNewLearnerComplete, type LearnerMode, type NewLearnerFormState } from '@/components/academy/EnrollmentLearnerField';
import type { PaymentMethod } from '@/types/invoice';
import type { SeminarTier, Service } from '@/types/service';
import type { Commercial } from '@/types/commercial';
import { useAgencyCurrency } from '@/hooks/useAgencyCurrency';
import { actsAsCommercial } from '@/utils/commercialRoles';
import { PaymentMethodOptions, requiresPayerPhone as methodNeedsPhone } from '@/components/ui/PaymentMethodOptions';
import { TransactionReferenceField, transactionReferenceFor } from '@/components/invoices/TransactionReferenceField';

interface InvoiceLineDraft {
  key: string;
  service_id: string;
  product_id: string;
  label: string;
  unit_price: string;
  quantity: string;
  pass_tier: string;
  kind: 'service' | 'product' | '';
}

let lineCounter = 0;
function newLine(): InvoiceLineDraft {
  lineCounter += 1;
  return { key: `line-${lineCounter}`, service_id: '', product_id: '', label: '', unit_price: '', quantity: '1', pass_tier: '', kind: '' };
}

/** Entrée de la liste déroulante « Produit » : service ou produit du catalogue. */
interface ProductOption {
  value: string;
  kind: 'service' | 'product';
  label: string;
  price: number;
  tiers: SeminarTier[];
}

interface QuickSaleModalProps {
  isOpen: boolean;
  onClose: () => void;
  agencyId?: string;
}

export default function QuickSaleModal({ isOpen, onClose, agencyId: agencyProp }: QuickSaleModalProps) {
  // Le sélecteur d'agence est toujours affiché : la page peut présélectionner
  // son agence, mais l'utilisateur reste libre de la changer — la liste des
  // produits suit TOUJOURS le choix (jamais l'agence de la page en dur).
  const [pickedAgencyId, setPickedAgencyId] = useState('');
  const agencyId = pickedAgencyId || agencyProp || undefined;
  const currency = useAgencyCurrency(agencyId);
  const { t } = useTranslation();
  const { showToast } = useToast();
  const { user: currentUser } = useAuth();
  const isCommercial = actsAsCommercial(currentUser?.role?.name);
  // Comme le formulaire complet : commercial et chefs d'agence / de
  // département joignent une preuve de paiement (le backend la refuse sinon).
  const isChief = ['responsable-agence', 'responsable-departement'].includes(currentUser?.role?.name ?? '');
  const needsPaymentProof = isCommercial || isChief;
  // Le caissier et le super-admin valident directement leurs ventes de guichet.
  // La direction garde son vendeur par défaut mais ses ventes restent en attente.
  const isSelfSellerRole = ['caissier', 'super-admin', 'direction-generale', 'directeur'].includes(
    currentUser?.role?.name ?? ''
  );

  const [clientId, setClientId] = useState('');
  const [clientMode, setClientMode] = useState<LearnerMode>('existing');
  const [newClient, setNewClient] = useState<NewLearnerFormState>(emptyNewLearnerForm);
  const [sellerId, setSellerId] = useState('');
  const [sellerIsTrainer, setSellerIsTrainer] = useState(false);
  const [myCommercial, setMyCommercial] = useState<Commercial | null>(null);
  const [paymentType, setPaymentType] = useState<'' | PaymentMethod>('cash');
  const [payerPhone, setPayerPhone] = useState('');
  // P11 : numéro de transaction mobile money.
  const [transactionReference, setTransactionReference] = useState('');
  const [advance, setAdvance] = useState('');
  const [discount, setDiscount] = useState('');
  const [vatRate, setVatRate] = useState('');
  const [comment, setComment] = useState('');
  const [proofFile, setProofFile] = useState<File | null>(null);
  const [lines, setLines] = useState<InvoiceLineDraft[]>([newLine()]);
  const [catalogue, setCatalogue] = useState<Service[]>([]);
  const [productCatalogue, setProductCatalogue] = useState<{ id: string; name: string; selling_price: number | string }[]>([]);
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [submitting, setSubmitting] = useState(false);

  // Un règlement mobile money sans numéro payeur est inexploitable (traçabilité
  // de la transaction) : le champ apparaît et devient obligatoire pour OM / MoMo.
  const requiresPayerPhone = methodNeedsPhone(paymentType);

  // Les formations se vendent par une inscription (module Academy), pas par
  // une vente de guichet : la liste propose les services ET les produits du
  // catalogue. Un libellé libre + prix reste possible (produit inexistant,
  // enregistré comme produit sur la facture via le label).
  const productOptions = useMemo<ProductOption[]>(
    () => [
      ...catalogue.map((service) => ({
        value: `service:${service.id}`,
        kind: 'service' as const,
        label: service.name,
        price: Number(service.effective_price ?? service.price ?? 0),
        tiers: service.is_seminar ? (service.seminar_tiers ?? []) : [],
      })),
      ...productCatalogue.map((p) => ({
        value: `product:${p.id}`,
        kind: 'product' as const,
        label: p.name,
        price: Number(p.selling_price ?? 0),
        tiers: [] as SeminarTier[],
      })),
    ],
    [catalogue, productCatalogue],
  );

  const clientOptions = useCallback(async (query: string) => {
    const results = await clientsApi.search(query.trim());
    return results.map((c) => ({
      id: c.id,
      label: [c.first_name, c.last_name].filter(Boolean).join(' ') || c.email || '',
      subtitle: [c.email, c.client_number].filter(Boolean).join(' — '),
    }));
  }, []);

  const totals = useMemo(() => {
    const subtotal = lines.reduce(
      (sum, line) => sum + (Number(line.unit_price) || 0) * (Number(line.quantity) || 0),
      0,
    );
    const discountValue = Math.min(Math.max(Number(discount) || 0, 0), subtotal);
    const afterDiscount = subtotal - discountValue;
    const vatValue = (Number(vatRate) || 0) / 100;
    const total = afterDiscount * (1 + vatValue);
    const advanceValue = Number(advance) || 0;
    return {
      subtotal,
      discount: discountValue,
      vat: total - afterDiscount,
      total: Math.round(total * 100) / 100,
      advance: advanceValue,
      balance: Math.max(0, Math.round(total * 100) / 100 - advanceValue),
    };
  }, [lines, advance, discount, vatRate]);

  function reset() {
    setClientId('');
    setClientMode('existing');
    setNewClient(emptyNewLearnerForm);
    setSellerId('');
    setSellerIsTrainer(false);
    setPaymentType('cash');
    setPayerPhone('');
    setTransactionReference('');
    setAdvance('');
    setDiscount('');
    setVatRate('');
    setComment('');
    setProofFile(null);
    setLines([newLine()]);
    setErrors({});
  }

  useEffect(() => {
    if (!isOpen) return;
    reset();
    // Préselection avec l'agence de la page, modifiable via le sélecteur.
    setPickedAgencyId(agencyProp ?? '');
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isOpen]);

  // La liste déroulante « Produit » propose les services et produits du
  // catalogue filtrés par l'agence choisie : le catalogue fait foi sur le
  // libellé et le prix. Sans agence sélectionnée, la liste attend le choix.
  useEffect(() => {
    if (!isOpen || !agencyId) {
      if (!isOpen) {
        setCatalogue([]);
        setProductCatalogue([]);
      }
      return;
    }
    servicesApi
      .list({ per_page: 100, agency_id: agencyId })
      .then((res) => setCatalogue(res.data ?? []))
      .catch(() => setCatalogue([]));
    productsApi
      .list({ per_page: 100, agency_id: agencyId })
      .then((res) => setProductCatalogue((res.data ?? []) as { id: string; name: string; selling_price: number | string }[]))
      .catch(() => setProductCatalogue([]));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isOpen, agencyId]);

  // Vendeur par défaut : une seule fois à l'ouverture (indépendant du choix d'agence).
  useEffect(() => {
    if (!isOpen) return;
    if (isCommercial && currentUser?.id) {
      commercialsApi
        .list({ per_page: 100 })
        .then((res) => {
          const mine = (res.data ?? []).find((c) => c.user_id === currentUser.id) ?? null;
          setMyCommercial(mine);
          if (mine) {
            setSellerId(mine.id);
            setSellerIsTrainer(false);
          }
        })
        .catch(() => setMyCommercial(null));
    } else if (currentUser?.role?.name === 'caissier' && currentUser?.id) {
      // Le caissier a un profil employé (Commercial kind=employe) : on le rattache
      // via commercial_id, comme un commercial, pour que ses ventes remontent dans
      // ses stats (CA, nombre de ventes, points).
      employeesApi
        .list({ per_page: 100, include_trainers: true })
        .then((res) => {
          const mine = (res.data ?? []).find((c) => c.user_id === currentUser.id) ?? null;
          if (mine) {
            setMyCommercial(mine);
            setSellerId(mine.id);
            setSellerIsTrainer(false);
          } else {
            setMyCommercial(null);
            setSellerId(currentUser.id);
            setSellerIsTrainer(true);
          }
        })
        .catch(() => {
          setMyCommercial(null);
          setSellerId(currentUser.id);
          setSellerIsTrainer(true);
        });
    } else {
      setMyCommercial(null);
      if (isSelfSellerRole && currentUser?.id) {
        setSellerId(currentUser.id);
        setSellerIsTrainer(true);
      }
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [isOpen]);

  function handleClose() {
    reset();
    onClose();
  }

  function updateLine(key: string, patch: Partial<InvoiceLineDraft>) {
    setLines((prev) => prev.map((l) => (l.key === key ? { ...l, ...patch } : l)));
  }

  function removeLine(key: string) {
    setLines((prev) => (prev.length > 1 ? prev.filter((l) => l.key !== key) : prev));
  }

  /** Niveaux d'un séminaire déjà pris par les autres lignes de la facture. */
  function usedTiers(serviceId: string, exceptKey: string): Set<string> {
    return new Set(lines.filter((l) => l.key !== exceptKey && l.service_id === serviceId && l.pass_tier).map((l) => l.pass_tier));
  }

  function handleProductSelect(key: string, value: string) {
    if (!value) {
      updateLine(key, { service_id: '', product_id: '', kind: '', label: '', unit_price: '', pass_tier: '' });
      return;
    }
    const option = productOptions.find((o) => o.value === value);
    if (!option) {
      // Valeur libre : produit inexistant saisi à la main, enregistré comme
      // produit sur la facture via le libellé (backend : label sans ids).
      return;
    }
    const rawId = value.split(':')[1] ?? value;
    const alreadyUsed = lines.some(
      (l) => l.key !== key && ((option.kind === 'service' && l.service_id === rawId) || (option.kind === 'product' && l.product_id === rawId)),
    );
    // Séminaire : le même service peut revenir sur une autre ligne pour un
    // autre niveau (2 Classique + 1 VIP), jamais deux fois le même niveau.
    const tiers = option.tiers;
    const taken = option.kind === 'service' ? usedTiers(rawId, key) : new Set<string>();
    const freeTier = tiers.find((tier) => !taken.has(tier.tier));
    if (alreadyUsed && (tiers.length === 0 || !freeTier)) {
      showToast(t(tiers.length > 0 ? 'invoices.duplicateSeminarTier' : 'invoices.duplicateService'), 'error');
      return;
    }
    updateLine(key, {
      service_id: option.kind === 'service' ? rawId : '',
      product_id: option.kind === 'product' ? rawId : '',
      kind: option.kind,
      label: option.label,
      unit_price: String(freeTier?.price ?? option.price),
      pass_tier: freeTier?.tier ?? '',
    });
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    const validLines = lines.filter(
      (l) => l.label.trim() || l.service_id || l.product_id || Number(l.unit_price) > 0,
    );
    if (validLines.length === 0) {
      setErrors({ items: t('invoices.noItems') });
      return;
    }
    if (clientMode === 'existing' && !clientId) {
      setErrors({ client_id: t('invoices.colClient') });
      return;
    }
    if (clientMode === 'new' && !isNewLearnerComplete(newClient)) {
      setErrors({ client_id: t('academy.newLearnerRequired') });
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
    if (Number(advance) > totals.total) {
      setErrors({ advance: t('invoices.advanceExceedsTotal') });
      return;
    }
    if (totals.total > 0 && !(Number(advance) > 0)) {
      setErrors({ advance: t('invoices.advanceRequired') });
      return;
    }
    if (needsPaymentProof && !proofFile) {
      setErrors({ proof_file: t('invoices.proofRequiredForSale') });
      return;
    }
    setSubmitting(true);
    setErrors({});
    try {
      // Comme l'inscription à une formation : client existant choisi dans la
      // recherche, ou création du client à la volée (même vendeur).
      let resolvedClientId: string | undefined = clientMode === 'existing' ? clientId || undefined : undefined;
      if (clientMode === 'new') {
        const created = await clientsApi.create({
          first_name: newClient.first_name.trim(),
          last_name: newClient.last_name.trim(),
          email: newClient.email.trim() || undefined,
          phone: newClient.phone.trim() || null,
          city: newClient.city.trim() || undefined,
          country: newClient.country || undefined,
          nationality: newClient.nationality.trim() || undefined,
          quartier: newClient.quartier.trim() || undefined,
          occupation: newClient.occupation.trim() || undefined,
          registered_agency_id: agencyId || undefined,
          commercial_user_id: currentUser?.id ?? undefined,
        });
        resolvedClientId = created.id;
      }
      const payload = {
        client_id: resolvedClientId,
        commercial_id: !sellerIsTrainer && sellerId ? sellerId : undefined,
        seller_user_id: sellerIsTrainer && sellerId ? sellerId : undefined,
        agency_id: agencyId || undefined,
        payment_type: paymentType || undefined,
        payer_phone: requiresPayerPhone ? payerPhone.trim() : undefined,
        transaction_reference: transactionReferenceFor(paymentType, transactionReference),
        comment: comment || undefined,
        advance: Number(advance) || undefined,
        discount: Number(discount) || undefined,
        vat_rate: Number(vatRate) || undefined,
        items: validLines.map((l) => ({
          service_id: l.kind === 'service' ? l.service_id || undefined : undefined,
          product_id: l.kind === 'product' ? l.product_id || undefined : undefined,
          label: l.label.trim() || undefined,
          unit_price: Number(l.unit_price) || 0,
          quantity: Number(l.quantity) || 1,
          pass_tier: l.kind === 'service' ? l.pass_tier || undefined : undefined,
        })),
      };
      const created = proofFile
        ? await invoicesApi.createWithProof(payload, proofFile)
        : await invoicesApi.create(payload);
      if (created.duplicate_warning) {
        showToast(
          t('invoices.duplicateWarning', {
            number: created.duplicate_warning.number,
            amount: formatCurrency(created.duplicate_warning.total_amount, currency),
          }),
          'warning'
        );
      }
      showToast(t('invoices.created'), 'success');
      handleClose();
    } catch (error) {
      setErrors(extractFieldErrors(error));
      const msg = extractErrorMessage(error, t('invoices.saveFailed'));
      if (msg) showToast(msg, 'error');
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <Modal isOpen={isOpen} onClose={handleClose} title={t('invoices.newSale')} maxWidth="max-w-2xl">
      <form onSubmit={handleSubmit} className="flex flex-col gap-4" noValidate>
        {Object.keys(errors).length > 0 && (
          <Alert variant="error">{Object.values(errors).join(' ')}</Alert>
        )}

        <EnrollmentLearnerField
          mode={clientMode}
          onModeChange={setClientMode}
          learnerUserId={clientId}
          onLearnerUserIdChange={setClientId}
          fetchOptions={clientOptions}
          newLearner={newClient}
          onNewLearnerChange={setNewClient}
          existingLabel={t('agencyDept.clientExisting')}
          createLabel={t('clients.createClient')}
          fieldLabel={`${t('invoices.headerClient')} *`}
          searchPlaceholder={t('invoices.headerClientPlaceholder')}
          newInfoLabel={t('clients.createTitle')}
          error={errors.client_id}
        />
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          {/* Un commercial vend toujours pour lui-même : la facture lui est
              rattachée côté serveur, le champ « Vendeur » n'a rien à lui apprendre. */}
          {isCommercial ? null : isSelfSellerRole ? (
            <Input
              label={t('invoices.seller')}
              value={
                myCommercial
                  ? myCommercial.full_name || [myCommercial.first_name, myCommercial.last_name].filter(Boolean).join(' ')
                  : currentUser?.name?.trim() ||
                    [currentUser?.first_name, currentUser?.last_name].filter(Boolean).join(' ') ||
                    currentUser?.email ||
                    ''
              }
              disabled
            />
          ) : (
            <Autocomplete
              label={t('invoices.seller')}
              placeholder={t('invoices.headerCommercialPlaceholder')}
              value={sellerId}
              onChange={(id) => {
                if (!id) {
                  setSellerId('');
                  setSellerIsTrainer(false);
                }
              }}
              onPick={(option) => {
                if (option.isTrainer) {
                  setSellerIsTrainer(true);
                  setSellerId(option.userId ?? option.id);
                } else {
                  setSellerIsTrainer(false);
                  setSellerId(option.id);
                }
              }}
              fetchOptions={async (query) => {
                // Liste de tous les comptes du staff (clients exclus) : un
                // vendeur est attribuable même s'il n'a pas encore de fiche.
                const [usersRes, comsRes] = await Promise.all([
                  usersApi.list({ search: query.trim() || undefined, per_page: 100 }).catch(() => ({ data: [] })),
                  commercialsApi.list({ include_trainers: true, per_page: 100 }).catch(() => ({ data: [] })),
                ]);
                // Fiches formateurs : la vente est attributable via le compte
                // utilisateur (seller_user_id), comme avant.
                const trainerProfileByUserId = new Map<string, string>();
                for (const c of comsRes.data) {
                  if (c.is_trainer && c.user_id) trainerProfileByUserId.set(c.user_id, c.id);
                }
                return usersRes.data
                  .filter((u) => u.role?.name !== 'client')
                  .map((u) => {
                    const trainerProfileId = trainerProfileByUserId.get(u.id);
                    return trainerProfileId
                      ? {
                          id: trainerProfileId,
                          userId: u.id,
                          isTrainer: true,
                          label: u.name || [u.first_name, u.last_name].filter(Boolean).join(' ') || u.username || u.email,
                          subtitle: u.email,
                        }
                      : {
                          id: u.id,
                          label: u.name || [u.first_name, u.last_name].filter(Boolean).join(' ') || u.username || u.email,
                          subtitle: u.role?.name ?? u.email,
                        };
                  });
              }}
            />
          )}
        </div>

        <div>
          <h3 className="mb-3 text-sm font-semibold text-gray-800 dark:text-gray-100">{t('invoices.items')}</h3>
          {/* L'agence se choisit (ou se change) en tête des articles : la liste
              des produits suit ce choix, jamais l'agence imposée par la page. */}
          <div className="mb-3 sm:max-w-xs">
            <AgencyScopeSelect
              required
              allAgencies
              value={pickedAgencyId}
              onChange={(id) => {
                setPickedAgencyId(id);
                // Changer d'agence invalide les lignes déjà choisies : les
                // produits sélectionnés n'appartiennent plus au catalogue.
                setLines([newLine()]);
              }}
            />
          </div>
          <div className="flex flex-col gap-3">
            {lines.map((line, index) => {
              const lineValue = line.kind && (line.service_id || line.product_id)
                ? `${line.kind}:${line.kind === 'service' ? line.service_id : line.product_id}`
                : '';
              const tiers = productOptions.find((o) => o.value === lineValue)?.tiers ?? [];
              const hasTiers = tiers.length > 0;
              return (
                <div key={line.key} className="flex flex-col gap-2 rounded-xl border border-gray-100 p-3 dark:border-gray-800 sm:flex-row sm:items-end">
                  <div className="min-w-0 flex-1">
                    <Select
                      label={index === 0 ? t('invoices.itemProduct') : undefined}
                      value={lineValue}
                      onChange={(e) => handleProductSelect(line.key, e.target.value)}
                      error={index === 0 ? errors.items : undefined}
                    >
                      <option value="">{agencyId ? t('invoices.itemProductPlaceholder') : t('services.selectAgencyPlaceholder')}</option>
                      {productOptions.map((o) => (
                        <option key={o.value} value={o.value}>
                          {`${o.kind === 'product' ? '📦 ' : ''}${o.label} — ${formatCurrency(o.price, currency)}`}
                        </option>
                      ))}
                    </Select>
                  </div>
                  {hasTiers && (
                    <div className="w-full sm:w-40">
                      <Select
                        label={index === 0 ? t('invoices.passTier') : undefined}
                        value={line.pass_tier}
                        onChange={(e) => {
                          const tier = tiers.find((t) => t.tier === e.target.value);
                          updateLine(line.key, {
                            pass_tier: e.target.value,
                            unit_price: tier ? String(tier.price) : line.unit_price,
                          });
                        }}
                      >
                        {tiers.map((t) => (
                          <option key={t.tier} value={t.tier} disabled={usedTiers(line.service_id, line.key).has(t.tier)}>
                            {t.label} — {formatCurrency(Number(t.price), currency)}
                          </option>
                        ))}
                      </Select>
                    </div>
                  )}
                  <div className="w-full sm:w-40">
                    <Input
                      label={index === 0 ? t('invoices.itemLabel') : undefined}
                      value={line.label}
                      onChange={(e) => updateLine(line.key, { label: e.target.value })}
                    />
                  </div>
                  <div className="w-full sm:w-20">
                    <Input
                      label={index === 0 ? t('invoices.itemQuantity') : undefined}
                      type="number"
                      min={1}
                      step="1"
                      value={line.quantity}
                      onChange={(e) => updateLine(line.key, { quantity: e.target.value })}
                    />
                  </div>
                  <div className="w-full sm:w-32">
                    <Input
                      label={index === 0 ? t('invoices.itemUnitPrice') : undefined}
                      type="number"
                      min={0}
                      step="0.01"
                      value={line.unit_price}
                      onChange={(e) => updateLine(line.key, { unit_price: e.target.value })}
                    />
                  </div>
                  <div className="flex items-center gap-2 sm:flex-col sm:items-end">
                    <span className="hidden text-sm font-semibold text-gray-800 dark:text-gray-100 sm:block">
                      {formatCurrency((Number(line.unit_price) || 0) * (Number(line.quantity) || 0), currency)}
                    </span>
                    <button
                      type="button"
                      onClick={() => removeLine(line.key)}
                      className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-error-600 dark:hover:bg-gray-800"
                      title={t('invoices.removeLine')}
                    >
                      <Trash2 className="h-4 w-4" />
                    </button>
                  </div>
                </div>
              );
            })}
          </div>
          <Button
            type="button"
            variant="outline"
            onClick={() => setLines((prev) => [...prev, newLine()])}
            className="mt-3"
          >
            <Plus className="h-4 w-4" />
            {t('invoices.addLine')}
          </Button>
        </div>

        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
              {t('invoices.headerPaymentType')}
            </label>
            <Select
              value={paymentType}
              onChange={(e) => setPaymentType(e.target.value as '' | PaymentMethod)}
            >
              <PaymentMethodOptions agencyId={agencyId} />
            </Select>
          </div>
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
          <Input
            label={`${t('invoices.advance')}${totals.total > 0 ? ' *' : ''}`}
            type="number"
            min={0}
            step="0.01"
            required={totals.total > 0}
            value={advance}
            onChange={(e) => setAdvance(e.target.value)}
            error={errors.advance}
            hint={t('invoices.advanceHint')}
          />
          <Input
            label={t('invoices.discount')}
            type="number"
            min={0}
            step="0.01"
            value={discount}
            onChange={(e) => setDiscount(e.target.value)}
            error={errors.discount}
            hint={t('invoices.discountHint')}
          />
          <Input
            label={t('invoices.vatRate')}
            type="number"
            min={0}
            max={100}
            step="0.01"
            value={vatRate}
            onChange={(e) => setVatRate(e.target.value)}
            error={errors.vat_rate}
            hint={t('invoices.vatHint')}
          />
        </div>

        {needsPaymentProof && (
          <div>
            <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
              {t('invoices.paymentProof')} <span className="text-error-500">*</span>
            </label>
            <input
              type="file"
              accept="image/jpeg,image/png,image/gif,image/webp"
              onChange={(e) => setProofFile(e.target.files?.[0] ?? null)}
              className="w-full text-sm text-gray-500 file:mr-4 file:rounded-lg file:border-0 file:bg-brand-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-brand-700 hover:file:bg-brand-100 dark:text-gray-400"
            />
            {errors.proof_file && <p className="mt-1 text-xs text-error-500">{errors.proof_file}</p>}
            <p className="mt-1 text-xs text-gray-400">{t('invoices.paymentProofHint')}</p>
          </div>
        )}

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

        <div className="flex flex-wrap items-end justify-between gap-4 border-t border-gray-100 pt-4 dark:border-gray-800">
          <div className="flex flex-wrap gap-6">
            <div className="flex flex-col gap-1 text-sm">
              <span className="text-gray-500 dark:text-gray-400">{t('invoices.totalAfterDiscount')}</span>
              <span className="text-lg font-semibold text-gray-900 dark:text-white">
                {formatCurrency(totals.subtotal, currency)}
              </span>
            </div>
            {totals.discount > 0 && (
              <div className="flex flex-col gap-1 text-sm">
                <span className="text-gray-500 dark:text-gray-400">- {t('invoices.discount')}</span>
                <span className="text-lg font-semibold text-error-500">
                  - {formatCurrency(totals.discount, currency)}
                </span>
              </div>
            )}
            {totals.vat > 0 && (
              <div className="flex flex-col gap-1 text-sm">
                <span className="text-gray-500 dark:text-gray-400">{t('invoices.vatAmount')}</span>
                <span className="text-lg font-semibold text-gray-900 dark:text-white">
                  + {formatCurrency(totals.vat, currency)}
                </span>
              </div>
            )}
            <div className="flex flex-col gap-1 text-sm">
              <span className="text-gray-500 dark:text-gray-400">{t('invoices.totalAmount')}</span>
              <span className="text-lg font-semibold text-gray-900 dark:text-white">
                {formatCurrency(totals.total, currency)}
              </span>
            </div>
            <div className="flex flex-col gap-1 text-sm">
              <span className="text-gray-500 dark:text-gray-400">{t('invoices.balanceDue')}</span>
              <span className="text-lg font-semibold text-brand-600 dark:text-brand-400">
                {formatCurrency(totals.balance, currency)}
              </span>
            </div>
          </div>
          <div className="flex gap-3">
            <Button type="button" variant="outline" onClick={handleClose} disabled={submitting}>
              {t('common.cancel')}
            </Button>
            <Button
              type="submit"
              isLoading={submitting}
              disabled={needsPaymentProof && !proofFile}
              title={needsPaymentProof && !proofFile ? t('invoices.proofRequiredForSale') : undefined}
            >
              {t('invoices.createSubmit')}
            </Button>
          </div>
        </div>
      </form>
    </Modal>
  );
}
