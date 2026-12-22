# TODO — Retour client du 01/12/2026 (branche `corrections`)

Source : retour de Pekegno après ressaisie de tout novembre sur le site de test.
**Les calculs sont justes** (encaissé = WhatsApp dans les 3 agences, ventes par jour et par
vendeur exactes) : **ne rien casser de ce qui est validé** (liste en fin de fichier).

Toutes les références `fichier:ligne` sont des points d'entrée relevés le 01/12 sur `corrections`.
Elles peuvent avoir bougé de quelques lignes depuis.

---

## 0. Règles communes (à lire avant de prendre une tâche)

- **Une tâche = une branche courte** depuis `corrections` (`fix/p13-preuves-admin`…), fusionnée dans
  `corrections` après relecture de l'autre. On ne touche pas à `master` (production).
- **Tests** : `docker run --rm -v "$PWD":/app -w /app pekegno-php-gd-test php artisan test` (image
  avec GD : 0 échec attendu) **puis sur PostgreSQL** (cf. `CLAUDE.md`). Chaque tâche ajoute au moins
  un test qui échoue avant la correction.
- **Migrations** : uniquement des ajouts compatibles **PostgreSQL 9.6** (pas de `->change()`) + un
  `.sql` de secours dans `doc/deploy/test/<date>/`, rejoué 2 fois sur un conteneur `postgres:9.6`.
- **Journal** : toute action sensible ajoutée passe par `ActivityLogger::log()` (voir P1).
- **Front** : `npx tsc -b --noEmit` + clés i18n présentes en `fr.ts` **et** `en.ts`.
- **Cocher** la case de la tâche et noter le commit dans ce fichier.

Colonnes : **Prio** (P0 bloquant / P1 important / P2 confort), **Taille** (S < ½ j, M ≈ 1 j, L ≥ 2 j).

---

## 1. Répartition proposée (à ajuster entre Mike et Takou)

Le découpage regroupe les tâches qui touchent **les mêmes fichiers** pour éviter les conflits.

| Lot | Thème | Tâches | Fichiers principaux | Proposé à |
|---|---|---|---|---|
| **A** | Ventes, dates, paiements, preuves | P2, P21, P9, P11, P13, P23 | `InvoiceController`, `StoreInvoiceRequest`, `PaymentService`, `PaymentProofController`, `InvoiceFormPage`, `QuickSaleModal` | **Mike** |
| **B** | Comptes, rôles, sécurité | P3, P5, P6, P7, P20 | `UserController`, `EmployeeRoles`, `ChangePasswordController`, `ProtectedRoute`, `security.php` | **Takou** |
| **C** | Vendeurs, commissions, classement | P4, P14, P15, P16, P17, P19 | `CommercialProfileService`, `CommercialController`, `StatsController`, `Pickers.tsx` | **Takou** |
| **D** | Journal, dépenses, catalogue, prospects | P1, P12, P18, P22 | `ActivityLogger` + contrôleurs, `ExpenseService`, `SaleBranch`, `ProspectController` | **Mike** |
| **E** | Formations, documents | P8, P10, nettoyage sessions vides | `CourseController`, `TrainingSessionController`, `InvoiceController::printData`, `InvoicePrint` | à prendre par le premier libre |

Ordre conseillé : **P13 → P20 → P2/P21 → P3/P5 → P15/P16 → P1** (ce que le client a vu en premier).

---

## 2. Tâches

### Lot A — Ventes, dates, paiements, preuves

- [x] **P13 · Vente de l'admin / DG validée mais preuve « en attente » chez la caissière** — P0 · S
  - Cause trouvée : `InvoiceController::store` (~l.410) valide directement si le créateur est validateur
    (`app/Support/InvoiceValidators.php` : super-admin, caissier, direction-generale, directeur), mais
    l.527-539 crée **toujours** la `PaymentProof` en `pending` avec `amount = null`. Même schéma dans
    `FormationEnrollmentController` ~l.519-528 ; vérifier `PackageService` ~l.142 et `PrestationService` ~l.133.
  - À faire : si la facture est déjà validée (`!$needsValidation`), créer la preuve en `accepted`
    (`reviewed_by` = créateur, `reviewed_at = now()`). Option : exclure de la file
    `PaymentProofController::index` (l.64-109) les preuves `pending` d'une facture `validated`.
  - **Données** (les 195 preuves) : script SQL rejouable dans `doc/deploy/test/<date>/` :
    `UPDATE payment_proofs pp SET status='accepted', reviewed_by=i.created_by, reviewed_at=now() FROM invoices i WHERE pp.invoice_id=i.id AND pp.status='pending' AND pp.amount IS NULL AND i.validation_status='validated';`
    → compter avant/après (attendu ≈ 195 sur le test).
  - Recette : vente créée par le DG avec preuve → absente de la file caissière ; vente d'un chef d'agence → toujours en file (point 9 validé, ne pas casser).
  - Tests voisins : `PaymentProofFileTest`, `DirectorInvoiceValidationTest`.

- [x] **P2 + P21 · Date de vente verrouillée comme la date de paiement** — P0 · M
  - Règle client : *le paiement prend la date du jour ; la date de vente aussi. Seule la direction peut
    faire une exception, avec un motif, tracée au journal, et seulement tant que la journée de caisse
    n'est pas clôturée.*
  - Aujourd'hui : `StoreInvoiceRequest.php:22` / `UpdateInvoiceRequest.php:28` acceptent `invoice_date`
    de n'importe qui ; `InvoiceController::store` l.464 (`$data['invoice_date'] ?? now()`), `update` l.729-741.
    Paiements : `PaymentService::applyPayment` l.36-43 accepte tout `paid_at` / `received_at` passé
    (`StoreInvoicePaymentRequest:20-21`).
  - À faire :
    1. Forcer `invoice_date = today()` et `paid_at = now()` pour tous les rôles.
    2. Exception réservée à super-admin / direction-generale / directeur : champ `date_override_reason`
       obligatoire (min. 10 caractères).
    3. Nouveau `CashClosingService::isDayClosed(string $agencyId, Carbon $date): bool` (une `CashClosing`
       de la caisse de l'agence avec `closing_date >= $date` et non rouverte) → 422 « journée de caisse clôturée ».
    4. Journal : `action = 'date_override'`, anciennes/nouvelles valeurs + motif.
    5. Front : `InvoiceFormPage.tsx:626-632` et `InvoiceDetailPage.tsx:530` → champ date masqué (ou en
       lecture seule) hors direction ; pour la direction, date + motif. Idem `InvoiceDetailPage.tsx:336` (paiement).
  - Les autres parcours forcent déjà `now()` (inscriptions l.489, souscriptions l.532, commandes) : ne pas y toucher.
  - Tests : commercial envoie une date passée → ignorée (date du jour) ; DG sans motif → 422 ; DG avec
    motif, journée ouverte → OK + ligne de journal ; journée clôturée → 422.

- [x] **P9 · Vente sans mode de paiement** — P1 · S — *fait 02/12 (Claude pour Mike) : mode obligatoire dès qu’un montant est encaissé (vente, inscription, souscription, package, prestation) ; select sans option vide ; `SaleRequiresPaymentMethodTest` (les tests existants reçoivent « espèces » via `tests/TestCase.php`)*
  - `StoreInvoiceRequest:23` : `payment_type` nullable, puis défaut silencieux `'cash'`
    (`InvoiceController` l.535, 547). Même chose dans `FormationEnrollmentController` (l.81, 193, 525)
    et `SubscriptionController` (l.251/292, 330/368).
  - À faire : `required_with:advance` (ou `required` dès qu'une avance > 0). Supprimer l'option vide « — »
    de `InvoiceFormPage.tsx:633-640` (état par défaut `''` l.103).

- [x] **P11 · Orange Money / MTN / Wave sans numéro de transaction** — P1 · M — *fait 02/12 (Claude pour Mike) : `TransactionReference` (obligatoire pour tout moyen mobile money dès qu'un montant est encaissé, refus d'un numéro déjà utilisé pour le même opérateur) sur vente, inscription, souscriptions, package, prestation, encaissement, preuve staff, reste à payer, preuve client ; colonne `invoice_payments.reference` (reprise de la preuve à la validation, imprimée sur le reçu) ; champ « N° de transaction » dans les formulaires admin ; `TransactionReferenceTest` ; SQL `doc/deploy/test/02_12/migration-2026-12-02-reference-transaction.sql`*
  - Seul `payer_phone` est obligatoire (`StoreInvoiceRequest:24`). `payment_proofs.reference` existe
    mais est nullable partout et n'est même pas enregistré dans `InvoiceController::store` (l.532).
    `invoice_payments` n'a pas de colonne de référence.
  - À faire : `transaction_reference` `required_if:payment_type,om,momo,wave,moov` (vente, paiement,
    preuve, inscription, souscription) ; enregistrer dans `payment_proofs.reference` + nouvelle colonne
    `invoice_payments.reference` (migration + SQL 9.6) ; afficher sur le reçu. Option : refuser une
    référence déjà utilisée pour le même mode.
  - Front : champ à côté de « Téléphone du payeur » dans `InvoiceFormPage`, `QuickSaleModal`,
    `FormationEnrollmentModal`, `PackageSubscribeModal`.

- [x] **P23 · Deux paiements sur une vente tant que la caissière n'a pas validé le premier** — P1 · S — *fait 02/12 (Claude pour Mike) : `Invoice::hasPendingPayment()` bloque l'encaissement direct (`InvoiceController::pay`), une 2ᵉ preuve (`uploadStaffProof`), le reste à payer (toute preuve en attente) et la preuve du client ; `SinglePendingPaymentTest`*
  - Déjà bloqué pour « payer le reste » (`PaymentProofController::payRemaining` l.231-241).
  - Trous : `uploadStaffProof` (l.145-197) et `InvoiceController::pay` (l.943-991) ignorent une preuve
    en attente → `abort_if($invoice->paymentProofs()->where('status','pending')->exists(), 422, 'Un paiement est déjà en attente de validation par la caissière.')`.

### Lot B — Comptes, rôles, sécurité

- [x] **P20 · Impossible de donner le rôle de chef d'agence** — P0 · M
  - Règle client : super-admin et DG attribuent **n'importe quel rôle** ; le DG ne peut pas attribuer super-admin (déjà le cas).
  - Cause : `app/Support/EmployeeRoles.php:83-91` `isAssignable()` refuse toujours `CHIEF_ROLES`
    (responsable-agence, responsable-departement) ; miroir front `frontend/src/utils/employeeRoles.ts`
    (`CHIEF_ROLE_NAMES`, `isRoleAssignableToForm`). Utilisé par `StoreUserRequest::after`,
    `UpdateUserRequest:61`, `AssignRoleRequest:34`.
  - À faire : pour super-admin et direction-generale, autoriser tous les rôles (DG : sauf super-admin),
    y compris chefs et community-manager. Quand un rôle chef est choisi : `agency_id` / `department_id`
    obligatoire, puis réutiliser la logique de `UserAssignmentController::assignChief` (`is_primary`,
    `department_chiefs`) pour que le menu « Mon équipe » apparaisse.
  - Tests : `RoleRestructureTest`, `UserAssignmentUpdateTest` + DG qui tente super-admin → 422.

- [x] **P3 · Changement du mot de passe de départ non imposé** — P0 · M — *fait 02/12 : `ChangePasswordController` remet `is_password_change_required=false` ; `UserController::store` le pose à `true` ; middleware `password.changed` (`EnsurePasswordChanged`, 403 `PASSWORD_CHANGE_REQUIRED` sauf `auth/change-password`, `auth/logout`, `user`) ; redirection `ProtectedRoute.tsx` vers `/profile/settings` + `refreshUser()` dans `ChangePasswordForm` + bannière d'avis ; `PasswordChangeEnforcementTest`*
  - `users.is_password_change_required` existe (défaut `true`) mais n'est **jamais vérifié** ni remis à
    `false` (`Auth/ChangePasswordController` l.39-58).
  - À faire :
    1. `ChangePasswordController` : remettre le drapeau à `false`.
    2. Middleware `password.changed` (modèle : `EnsureTwoFactorEnrollment`) : 403
       `code=PASSWORD_CHANGE_REQUIRED`, sauf `auth/change-password`, `auth/logout`, `user`. L'ajouter au
       groupe staff de `routes/api.php` (~l.189).
    3. `UserController::store` : drapeau à `true` explicitement.
    4. Front `ProtectedRoute.tsx` : redirection vers `/profile/settings` si le drapeau est vrai (même
       logique que `two_factor_setup_required`, l.39).

- [x] **P5 · Obliger tous les utilisateurs à changer leur mot de passe** — P0 · S (après P3) — *fait 02/12 : commande `users:force-password-change` (`--role=`, `--except-role=client`, `--dry-run`, journalisée) + SQL `doc/deploy/test/02_12/force-password-change.sql` ; `PasswordChangeEnforcementTest`*
  - Commande `php artisan users:force-password-change {--role=} {--except-role=client}` + SQL de secours :
    `UPDATE users SET is_password_change_required = true WHERE deleted_at IS NULL AND role_id <> (SELECT id FROM roles WHERE name='client');`
  - Prévenir le client : tout le monde change son mot de passe à la prochaine connexion.

- [x] **P6 · Double authentification obligatoire (même pour le PDG)** — P0 · S — *fait 02/12 : `config/security.php` (`SECURITY_ENFORCE_2FA` défaut `true`, `false` dans `phpunit.xml`) ; middleware `two_factor.enrolled` et route `/security/center` réactivés (`routes/api.php`) ; menu et route `/security` réactivés (`navItems.ts`, `router/index.tsx`) ; `markTestSkipped` retirés de `TwoFactorEnforcementTest` et `SecurityCenterTest` (⚠️ confirmer la liste des rôles `User::requiresTwoFactor()` et vérifier le SMTP en prod avant mise en ligne)* — *03/12 (Mike) : 2FA imposée aussi aux chefs d'agence et de département (`User::requiresTwoFactor`, aligné sur le Centre de sécurité)*
  - Déjà codée mais **désactivée le 11/11 (décision Pekegno)** : `config/security.php:23`
    (`SECURITY_ENFORCE_2FA`, défaut false), middleware `two_factor.enrolled` commenté
    `routes/api.php:188-189`. Rôles concernés : `User::requiresTwoFactor()` (super-admin, DG, directeur,
    comptable, caissier).
  - À faire : **faire confirmer par le client la liste des rôles** (il dit « même pour moi » : tout le
    monde ?), décommenter le middleware et la route `/security/center`, remettre le menu `/security`
    (`navItems.ts`, `router/index.tsx`), retirer `markTestSkipped` de `TwoFactorEnforcementTest` et
    `SecurityCenterTest`, `.env` `SECURITY_ENFORCE_2FA=true`, `config:clear`.
  - ⚠️ 2FA par e-mail : le SMTP doit fonctionner sur le serveur (README §3.8), sinon plus personne ne se connecte.

- [x] **P7 · Supprimer les comptes sans nom de personne (Pekegno, demo, mailinator)** — P1 · S — *fait 02/12 : `security:audit-accounts` étendu (prénom vide, `mailinator`, `demo`, `pekegno`, en préservant « Vendeur PEKEGNO ») + option `--delete` (soft-delete via `softDeleteAccount()` sans factures, désactivation si factures liées, super-admin préservé, journalisé) ; `SecurityAuditAccountsTest`*
  - Ne **jamais** faire de `DELETE` SQL (clés étrangères factures / `created_by`). Utiliser
    `User::softDeleteAccount()` (User.php:246) comme `UserController::destroy`.
  - Étendre `php artisan security:audit-accounts` : motifs `mailinator`, `pekegno`, prénom vide ; option
    `--delete` qui saute super-admin et les comptes ayant des factures (les désactiver à la place).
  - Liste à faire valider par le client avant suppression :
    `SELECT id,email,first_name,last_name FROM users WHERE deleted_at IS NULL AND (coalesce(trim(first_name),'')='' OR email ILIKE '%mailinator%' OR email ILIKE '%demo%' OR lower(first_name||' '||coalesce(last_name,'')) LIKE '%pekegno%');`
  - Attention : ne pas supprimer le futur « Vendeur PEKEGNO » (P4).

### Lot C — Vendeurs, commissions, classement

- [x] **P15 · Tout le monde doit pouvoir vendre** — P0 · M — *fait 02/12 (Claude pour Mike) : `GET /users/sellers` (staff actif sauf super-admin et clients, toutes agences, recherche) ; utilisé par Nouvelle vente, Vente rapide, modification de facture, `CommercialPicker` (packages, prestations), inscriptions (fiche formation, page Inscriptions) ; champ « Vendeur » déverrouillé pour tous les rôles, la personne connectée présélectionnée ; `SellersListTest`. Point à confirmer : un commercial peut désormais attribuer une vente à un collègue*
  - Règle : le select « Vendeur » (nouvelle facture, vente rapide, inscription, souscription…) liste
    **tous les utilisateurs de la plateforme sauf le super-admin**.
  - Déjà bon : `components/agencyDept/Pickers.tsx` `CommercialPicker` (`exclude_role:'super-admin'`).
  - À corriger : `InvoiceFormPage.tsx:541-571` et `QuickSaleModal.tsx:463-495` (pas d'`exclude_role`) ;
    `InvoiceFormPage.tsx:507-518` verrouille le vendeur sur soi pour commercial / chef d'agence ;
    `CourseDetailPage.tsx:296`, `FormationEnrollmentPage.tsx:248` construisent la liste à partir de
    commerciaux + employés + formateurs filtrés par agence.
  - `UserController::index` restreint les chefs à leur agence → créer `GET /users/sellers` (tous les
    actifs hors super-admin et clients, sans filtre d'agence, champs minimaux) et l'utiliser partout.
  - Point à faire préciser : un commercial peut-il choisir un autre vendeur que lui ?

- [x] **P16 · Créer un compte commercial crée une 2ᵉ fiche vendeur** — P1 · M — *fait 02/12 : `CommercialProfileService::ensureForAny` reprend une fiche orpheline (`user_id IS NULL`) de même e-mail ou prénom+nom ; `CommercialController::store` lie automatiquement l'utilisateur de même e-mail ou renvoie 422 s'il a déjà une fiche ; commande `commercials:merge-duplicates {--apply}` (repointe factures, prospects, commissions, etc., et soft-delete le doublon) ; `CommercialDeduplicationTest`*
  - `UserController::store:382` → `CommercialProfileService::ensureFor` crée une fiche ; à côté,
    `CommercialController::store` (l.348-370, écran `CommercialListPage.tsx:163-186`) crée une fiche sans
    `user_id` pour la même personne.
  - À faire : dans `ensureForAny`, **reprendre** une fiche orpheline (même e-mail, ou même prénom + nom)
    au lieu d'en créer une ; dans `CommercialController::store`, si un utilisateur a cet e-mail → lier
    ou refuser. Script de fusion des doublons existants (repointer `invoices.commercial_id`, prospects,
    `commission_entries`) en simulation puis `--apply`.

- [x] **P14 · Personnel non commercial relié à sa fiche vendeur (10 %)** — P1 · M (après P16) — *fait 02/12 : `StoreCommercialRequest` et `UpdateCommercialRequest` acceptent tout rôle hors `client` ; `CommercialProfileService::ensureForAny` et `CommercialController::store` utilisent `default_employee_commission_value` (10 % par défaut, exposé dans `SettingController` et `SettingSeeder`) pour `kind='employe'` ; migration `2026_12_02_000004_default_employee_commission_10_percent.php` + SQL `doc/deploy/test/02_12/migration-2026-12-02-p14-p4.sql` ; `EmployeeCommissionAndGeneralSellerTest`*
  - `StoreCommercialRequest.php:42-46` / `UpdateCommercialRequest.php:56-60` n'acceptent que commercial
    (ou caissier en `kind=employe`). `CommercialProfileService::ensureForAny` crée les autres en
    `commission_type 'none'`.
  - À faire : accepter tout rôle sauf client ; commission par défaut des employés via un réglage
    (`default_employee_commission_value = 10`) ; rattrapage des fiches `kind='employe'` existantes.
  - Vérifier avec les règles de primes déjà validées (point 7 validé : ne pas changer les montants de novembre).

- [x] **P4 · Insérer un vendeur général « PEKEGNO »** — P1 · S — *fait 02/12 : migration idempotente `2026_12_02_000005_create_general_seller_pekegno.php` + SQL `doc/deploy/test/02_12/migration-2026-12-02-p14-p4.sql` (utilisateur `Vendeur PEKEGNO` / `vendeur@pekegno.local`, mot de passe aléatoire inutilisable, actif pour apparaître dans `GET /users/sellers`, fiche `commercials` `commission_type='none'` sans agence) ; `EmployeeCommissionAndGeneralSellerTest`*
  - Migration idempotente (recherche par e-mail) : utilisateur « Vendeur PEKEGNO » sans connexion
    possible (`is_active=false` ou mot de passe aléatoire), rôle commercial, + fiche `commercials`
    (`commission_type='none'`, sans agence). Il doit apparaître dans le select de P15.
  - Usage : ventes sans vendeur identifié (le point 8 validé interdit une vente sans vendeur).

- [x] **P17 · Classement des meilleurs commerciaux par agence** — P1 · S — *fait 02/12 (Claude pour Mike) : `StatsController::rankCommercials` (CA groupé en SQL dans l'agence de la facture, trié puis limité) pour le tableau de bord, la page agence, la page pays et `/stats/top-commercials` ; filtres `agency_id` / `country_id` croisés avec le périmètre ; sélecteur d'agence sur le panneau du tableau de bord ; `TopCommercialsRankingTest`*
  - `StatsController::topCommercials` (l.280-318) ignore `agency_id` / `country_id` ; `stats.api.ts:49`
    ne les envoie pas. `overview` (l.69), `agency()` (l.155-174) et `country()` (l.591) font
    `limit(15)` **avant** le tri par CA → le top peut être faux.
  - À faire : filtres agence / pays (croisés avec le périmètre), calcul du CA en SQL groupé par
    commercial, tri puis limite. Le CA d'un commercial reste « dans l'agence de la facture » (B16, déjà validé).

- [x] **P19 · Bouton de recalcul des commissions en erreur → tâche cron** — P1 · S — *fait 02/12 (Claude pour Mike) : bouton retiré (mention « recalculé chaque nuit ») ; commande `commissions:recalculate {--seller=}` (profils actifs, une erreur n'arrête pas les autres, journalisée) planifiée `dailyAt('02:00')->withoutOverlapping()` ; cron documenté dans `doc/deploy/test/02_12/README.md` ; test dans `Phase6AcademyTest`. Cause probable de l'erreur : recalcul de toutes les factures dans une requête web (délai o2switch) + droit `commissions.valider` absent pour les chefs*
  - Bouton : `AcademyTrainerDetailPage.tsx` `handleRecalculate` (l.446-460, bouton l.816-826) →
    `POST /commissions/seller-profiles/{id}/recalculate` → `CommissionService::recalculateForSellerProfile`.
  - À faire : retirer le bouton ; commande `commissions:recalculate {--seller=}` planifiée
    `dailyAt('02:00')->withoutOverlapping()` dans `routes/console.php` ; ajouter la ligne dans le
    README de déploiement (cron `schedule:run` à configurer chez l'hébergeur). Garder ou retirer la route.

### Lot D — Journal, dépenses, catalogue, prospects

- [x] **P1 · Journal d'activité vide** — P0 · M — *fait 02/12 (Claude pour Mike) : middleware `audit.writes` sur l'espace du personnel (toute écriture réussie sans ligne propre en reçoit une : qui / quoi / objet / agence / IP, sans le contenu envoyé ; point de sauvegarde pour ne jamais bloquer l'action) ; agence résolue pour 13 types d'objets ; lignes détaillées pour les clôtures de caisse (attendu / compté / écart) et les changements de rôle ; libellés des observateurs en français ; `ActivityJournalTest`. Décision du 14/11 conservée : le DG ne voit pas les actions du super-admin (à reconfirmer avec le client si son journal paraît encore vide)*
  - **D'abord diagnostiquer** sur le test : `SELECT count(*), max(created_at) FROM activity_logs;` →
    « rien d'écrit » ou « caché » ?
  - Masquage : `ActivityLog::scopeHideSuperAdminFrom` (ActivityLog.php:57-75) cache **toutes** les
    actions d'un super-admin à tous les autres, DG compris. `ScopeService::scopeManagerQuery` filtre sur
    `agency_id` → les lignes sans agence disparaissent pour chefs / directeurs. responsable-agence n'a pas
    `activity-logs.consulter`. Faire trancher par le client : le DG voit-il les actions du super-admin ?
  - Actions jamais journalisées à ajouter : `ExpenseController` store / update / destroy /
    uploadJustification ; `CashClosingController` (clôture, réouverture, groupée, validation) ;
    `TreasuryController` (transferts, caisses) ; `UserRoleController::update` ; `CourseController`,
    `TrainingSessionController`, `SellerProfileController`, `ProductController`.
    (Déjà fait : factures, preuves, workflow dépenses, utilisateurs, clients, prospects, certificats.)
  - Remplir `agency_id` à chaque `log()` quand il est connu.

- [x] **P12 · Dépense : justificatif obligatoire + séparation des tâches** — P0 · S — *fait 02/12 (Claude pour Mike) : `ExpenseService::approve` refuse le demandeur, `pay` exige le justificatif ; modale Payer bloquée sans justificatif ; `ExpenseSegregationTest`*
  - `ExpenseService` : submit (l.20), approve (l.30), pay (l.58). `justification_path` jamais exigé ;
    `requested_by` / `approved_by` / `paid_by` jamais comparés.
  - À faire : `pay()` → 422 sans justificatif ; `approve()` → 422 si l'approbateur est le demandeur ;
    `pay()` → 422 si le payeur est le demandeur ou l'approbateur. Décider avec le client si le
    super-admin peut passer outre (alors : motif + journal).
  - Le point 4 validé (dépense refusée si la caisse n'a pas assez) doit rester vrai.
    Tests : `ExpenseJustificationTest`, `ExpenseEditCancelTest`, `AdministrationExpensesTest`.

- [x] **P18 · Toutes les catégories rangées dans Store** — P1 · S — *fait 02/12 : `SaleBranch::branchSql()` lit `coalesce(sb_services.branch, 'store')` et `coalesce(sb_products.branch, 'store')` ; `InvoiceController::store` enregistre `course_id` sur `invoice_items` ; `ProductBranchTest`, `SalesByCategoryTest` et `CorrectionsP1Test` passés*
  - `app/Support/SaleBranch.php::branchSql()` classe toute ligne avec `service_id` / `product_id` en
    Store sans lire `services.branch` / `products.branch` (colonnes ajoutées le 10/11).
  - À faire : `coalesce(sb_services.branch,'store')` / `coalesce(sb_products.branch,'store')` dans
    `joinCatalog`. Vérifier les branches réellement saisies en base (Academy, Agency, Studio).
    `InvoiceController::store` n'enregistre pas `course_id` sur `invoice_items` (l.490-501).
  - ⚠️ Le point 5 validé (total par catégorie = total des ventes) doit rester vrai : rejouer
    `SalesByCategoryTest`, `ProductBranchTest` et comparer novembre avant / après.

- [x] **P22 · Prospect en double accepté (téléphone, e-mail, nom complet)** — P1 · S — *fait 02/12 (Claude pour Mike) : `ProspectDuplicateChecker` (téléphone sur les 8 derniers chiffres, indicatif ignoré ; e-mail sans casse ; nom complet dans les deux sens ; prospects + clients, toutes agences) en création et en modification → 422 « Ce prospect existe déjà… (suivi par X, agence Y) » ; `ProspectDuplicateTest`*
  - `StoreProspectRequest` sans contrôle ; `ProspectController::store` (l.109-160).
  - Modèle à copier : `ClientController::similarClients` (l.56-79, 409 `duplicate:true`).
  - À faire : refus si même téléphone normalisé, même e-mail (insensible à la casse) ou même nom complet,
    parmi les prospects non supprimés **et** les clients ; même contrôle en `update`. Message clair dans
    le formulaire (« Ce prospect existe déjà : suivi par X »).

### Lot E — Formations et documents

- [x] **P8 · Formations protégées** — P0 · M — *fait 02/12 (Claude pour Mike) : `CourseController::destroy` refuse une formation avec inscrits (hors annulés), `forceDelete` refuse tout historique d'inscription, `syncDeployment` garde les copies avec inscrits et renvoie un avertissement (affiché à l'enregistrement) ; suppressions journalisées ; `CourseProtectionTest`. Suppression d'une session laissée telle quelle (comportement voulu, testé par `Phase6AcademyTest`)*
  - Retirer un pays : `CourseController::syncDeployment` (l.266-316) supprime toute copie du même nom
    dans les pays décochés, **sans** regarder les inscrits ni les sessions (et même une formation
    indépendante du même nom).
  - Suppression : `destroy` (l.332-336) et `forceDelete` (l.370) sans garde ; idem
    `TrainingSessionController::destroy` (l.238-247) qui efface participants et présences.
  - À faire : 422 si `formationEnrollments()->exists()` ou `sessions()->exists()` ; `syncDeployment` saute
    et signale les copies utilisées ; contrôle du périmètre agence ; journal.
  - Front : `CourseFormModal.tsx:150-160`, `AgencyAcademyFormations.tsx` → afficher le refus.

- [x] **P10 · Signature et cachet sur chaque facture (département, agence, direction, groupe)** — P1 · M — *fait 02/12 (Claude pour Mike) : colonnes `stamp_url`/`signature_url` sur agences et départements + `signature_url` du pays ; `DocumentIdentityResolver` (département → agence → pays → groupe) ; bloc dans Paramètres agence/département ; `DocumentSignature` sur facture et reçu ; `InvoiceDocumentIdentityTest` ; SQL `doc/deploy/test/02_12/migration-2026-12-02-cachets-signatures.sql`*
  - Déjà fait (01/12) : **Réglages → Signature & cachet** du groupe (`group_signature_url`,
    `group_stamp_url`, RCCM, signataire), utilisés sur les certificats.
  - Factures : `InvoiceController::printData` (l.647-694, `stamp_url` l.674) ne lit que le cachet du pays.
  - À faire : `stamp_url` / `signature_url` sur agences et départements (colonnes ou JSON) avec upload
    dans leurs réglages ; résolution **département → agence → pays (direction) → groupe** ; renvoyer
    `signature_url` ; afficher dans `InvoicePrint.tsx:177-180` et `PaymentReceiptPrint.tsx:119-120`.
    Test : `InvoicePrintDataTest`.
  - Faire préciser : quelle entité signe une facture d'Academy vendue en agence ?

---

## 3. À montrer en direct au client (préparer la démo)

| Point | État dans le code | Préparation |
|---|---|---|
| Chef d'agence : ni création de compte, ni export clients | **Autorisé aujourd'hui** : `RoleSeeder` donne `users.creer` et `clients.exporter` à responsable-agence | **Décision à confirmer**, puis retirer ces deux droits (seeder + migration de données) et tester |
| Annuler une vente annule son encaissement, la vente reste visible | **Fait** (`InvoiceCancellationService::reverseFinancials`, filtre « Annulée ») | Scénario : vendre, encaisser, annuler → caisse diminuée, vente visible avec le filtre |
| Clôture du soir : attendu / compté / écart | **Fait** pour la clôture manuelle (`CashClosingsPage`) ; ⚠️ la clôture automatique de 22 h et la clôture groupée mettent compté = attendu (écart toujours 0) ; message de réouverture mal encodé (`CashClosingService` ~l.185) | Montrer une clôture manuelle avec écart + justification ; corriger l'encodage |
| Rapport des primes par commercial | **Existe** (`/commercials/report`, calcul de période) | Préparer novembre (primes validées au point 7) 

---

## 4. Certificats — FAIT le 01/12 (ne pas refaire)

Livré sur `corrections` (déploiement : `doc/deploy/test/01_12/README.md`) :
admission par le formateur ou par critère de présence, délivrance réservée aux admis, numéro
`PEK-AAAA-00001`, **validité 3 ans**, PDF A4 paysage (fond fourni, logo, RCCM, QR code, signature +
cachet du groupe) unitaire ou multiple, espace public de vérification sur le **site client**
(`/verifier-certificat` et `/verifier-certificat/<numéro>`), réglages « Signature & cachet ».

Reste côté certificats :
- [x] Mettre en ligne le **site client** (sous-domaine + SSL + `CLIENT_FRONTEND_URL`), sans quoi le QR ne mène nulle part. — *fait 02/12 : `https://public.pekegnogroup.com` (API de test), catalogue et vérification contrôlés ; kit `frontend_client/deploy/`*
- [ ] Téléverser la vraie signature du PDG et le cachet (PNG sans fond) dans Réglages.
- [ ] Optionnel : l'apprenant télécharge son certificat depuis son espace client.

---

## 5. Déjà validé par le client — à revérifier après chaque lot

1. Commission sur ce que le client a réellement payé. 2. Plusieurs caisses par agence (C, OM, MTN, Wave).
3. Vente validée non modifiable. 4. Dépense refusée si la caisse n'a pas assez. 5. Total par catégorie =
total des ventes. 6. Client en double refusé. 7. Primes par produit / poste / paliers (novembre exact).
8. Vente sans vendeur refusée. 9. Vente d'un chef d'agence en attente de la caissière. 10. Preuve acceptée
→ en comptabilité. 11. Administration d'un pays : caisse et dépenses propres.

Contrôle de non-régression avant chaque livraison : ressaisir 3 ventes de novembre (une par agence) et
comparer encaissé / ventes par vendeur avec le rapport WhatsApp.

---

## 6. Pour la suite : Yiva

Prochain projet, multi-entreprise dès le départ (Pekegno premier client). Leçons de PEKEGNO à reprendre :
`company_id` sur toutes les tables métier dès la première migration, réglages et identité (logo,
cachet, signature, RCCM) **par entreprise**, rôles et droits par entreprise, journal d'activité
obligatoire dans un service central, dates de vente et de paiement fixées côté serveur.
