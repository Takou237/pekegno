# Circuit des entrées d'argent (caissière) — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal :** la caissière enregistre de nouveau les entrées d'argent hors facture, avec le même circuit que les sorties : brouillon → soumission → validation par un chef → encaissement dans une caisse avec justificatif → clôture, annulation par contre-passation.

**Architecture :** une entité `Income` qui reproduit `Expense`, avec un service `IncomeService` (transitions, encaissement, contre-passation), un contrôleur `IncomeController` et des droits `entrees.*` accordés aux mêmes rôles que les droits `depenses.*` équivalents. L'encaissement crée un mouvement de caisse entrant (`TreasuryService::recordMovement`, direction `in`, source `income`) et une écriture comptable de type `income`. Côté plateforme, un onglet **Entrées à valider** est ajouté dans Comptabilité, à côté de **Sorties à valider**.

**Tech Stack :** Laravel 11 / PHP 8.3, PostgreSQL (9.6 en production), React + TypeScript + i18next.

**Spec (décisions du 22/12/2026) :**
- Cause du problème : le 12/11, la « matrice caissier » (`doc/DECISIONS_T0_3_0_6.md` §6) a retiré `comptabilite.creer` au rôle, et `AccountingPage` a masqué le bouton **Nouvelle transaction** pour la caissière. Les sorties ont survécu parce qu'elles passent par `depenses.*`.
- Choix de l'utilisateur : un **circuit complet** calqué sur les sorties, et un **encaissement en caisse seulement après validation** (le solde de la caisse ne bouge qu'à l'étape « Encaisser »).
- On ne rend pas `comptabilite.creer` à la caissière : la décision du 12/11 tient.

## Global Constraints

- Pas de `->change()` dans les migrations (PostgreSQL 9.6 en production) ; après la migration : `php artisan cache:clear`.
- Tests : `docker run --rm -v "$PWD/backend":/app -w /app --entrypoint php pekegno-php artisan test`. Seuls les ~30 échecs « GD extension is not installed » sont admis, et leur liste ne doit pas changer.
- Avant livraison : relancer sur PostgreSQL (procédure du `CLAUDE.md`).
- Libellés et messages d'erreur en français, sur le modèle des sorties.
- Numérotation `ENT-00001` (5 chiffres, en comptant les entrées supprimées, comme `Expense::generateNextNumber`).
- Travailler sur une branche dédiée `feat/entrees-caisse` créée depuis `main`.

## Review Focus

1. **Annuler une entrée encaissée alors que la caisse a déjà dépensé cet argent** : la contre-passation (sortie) ne doit pas laisser la caisse en négatif sans le dire. Attendu : refus 422 « Solde insuffisant dans cette caisse pour annuler cette entrée. » → test dans la tâche 2.
2. **La caissière tente d'encaisser dans une caisse O, M ou B, ou dans la caisse d'une autre agence** : caisse invisible → 403 « Vous n'avez pas accès à cette caisse. » ; caisse visible d'une autre agence → 422 → tests dans les tâches 2 et 3.
3. **Une même personne crée, approuve et encaisse** : refus 422 « Une même personne ne peut pas créer, approuver et encaisser une entrée. » → test dans la tâche 2.
4. **Catégorie de type dépense, ou catégorie qui ressemble à un transfert entre caisses** : refus 422 (`AccountingTransaction::looksLikeTransfer`) → test dans la tâche 3.
5. **Entrée d'une autre agence** : 404 en lecture comme pour les actions, comme les sorties (`assertInScope`) → test dans la tâche 3.

---

### Task 1 : table, modèle et droits

**Files :**
- Create : `backend/database/migrations/2026_12_22_000003_create_incomes_table.php`
- Create : `backend/database/migrations/2026_12_22_000004_add_income_permissions.php`
- Create : `backend/app/Models/Income.php`
- Modify : `backend/database/seeders/PermissionSeeder.php` (module `entrees` + libellé « les entrées d'argent »)
- Modify : `backend/database/seeders/RoleSeeder.php` (chaque bloc qui a `depenses` reçoit `entrees` avec les mêmes actions)
- Test : `backend/tests/Feature/IncomePermissionsTest.php`

**Interfaces :**
- Produces :
  - table `incomes` : `id` uuid, `number` string unique, `agency_id` uuid null, `country_id` uuid null, `department_id` uuid null, `category_id` uuid, `amount` decimal(15,2), `income_date` date, `payer` string(255) null (qui remet l'argent), `status` string (défaut `draft`), `requested_by`, `approved_by`, `approved_at`, `rejected_by`, `rejection_reason`, `received_by`, `received_at`, `treasury_account_id`, `justification_path`, `note` text, `cancelled_by`, `cancelled_at`, timestamps, softDeletes.
  - `Income::STATUS_DRAFT|SUBMITTED|APPROVED|REJECTED|RECEIVED|CLOSED` (`'received'` remplace le `'paid'` des sorties), `Income::STATUSES`, `Income::generateNextNumber(): string`, relations `agency`, `country`, `category`, `requestor`, `approver`, `receiver`, `treasuryAccount`, `department`.
  - droits `entrees.consulter|creer|modifier|supprimer|valider|encaisser|exporter`.

- [ ] **Step 1 : tests en échec** (`IncomePermissionsTest`)
  - `test_cashier_records_and_receives_but_does_not_approve` : le caissier a `entrees.creer` et `entrees.encaisser`, mais pas `entrees.valider`.
  - `test_agency_chief_approves_incomes` : `responsable-agence` a `entrees.valider`.
  - `test_migration_grants_income_rights_to_roles_holding_the_expense_equivalent` : on retire tous les `entrees.*`, on exécute la migration 000004, puis chaque rôle qui a `depenses.X` a `entrees.X`, et seulement ceux-là.
  - `test_numbers_follow_ENT_00001_even_after_deletion` : création de 2 entrées, suppression de la seconde, la suivante vaut `ENT-00003`.
- [ ] **Step 2 : lancer `--filter=IncomePermissionsTest`** → échec (table ou droits absents).
- [ ] **Step 3 : implémenter** la migration de table, puis la migration de droits : création des 7 permissions si elles sont absentes (même forme que `2026_12_21_000003_add_exam_permissions.php`), puis `insertOrIgnore` dans `role_permission` pour chaque rôle qui détient le droit `depenses.X` correspondant. Ensuite le modèle (cast `amount` en decimal:2, `income_date` en date, `approved_at`/`received_at`/`cancelled_at` en datetime) et les seeders.
- [ ] **Step 4 : relancer** → tout passe.
- [ ] **Step 5 : commit** `feat(entrées): table, modèle et droits entrees.* calqués sur les dépenses`

### Task 2 : service du circuit

**Files :**
- Create : `backend/app/Services/IncomeService.php`
- Test : `backend/tests/Feature/IncomeCircuitTest.php`

**Interfaces :**
- Consumes : `Income` (tâche 1), `TreasuryService::recordMovement(...)`, `TreasuryService::reverse(TreasuryTransaction, string)`, `TreasuryService::balanceFor(TreasuryAccount): float`, `AccountingService::nextNumber()`.
- Produces : `submit(Income, string $actorUserId): Income`, `approve(...)`, `reject(Income, string $reason, string $actorUserId)`, `receive(Income, string $accountId, string $actorUserId): Income`, `close(...)`, `reopen(...)`, `cancel(...)`. Transitions identiques à `ExpenseService::assertTransition`, avec `RECEIVED` à la place de `PAID`.

- [ ] **Step 1 : tests en échec** (`IncomeCircuitTest`, setup : agence, caisse C active de l'agence, catégorie `income` « Apport », caissière et chef d'agence)
  - `test_full_circuit_credits_the_cash_box_only_on_receipt` : après soumission et approbation, `balanceFor(C)` n'a pas bougé ; après `receive`, il augmente du montant, un `TreasuryTransaction` `direction=in`, `source_type=income` existe, et une `AccountingTransaction` `type=income` avec `reference=ENT-…` et `treasury_account_id=C` aussi.
  - `test_receipt_requires_a_justification` : 422 « Ajoutez le justificatif de l'entrée avant de l'encaisser. »
  - `test_same_person_cannot_create_approve_and_receive` : 422 (Review Focus n° 3).
  - `test_cash_box_of_another_agency_is_refused` : 422 « La caisse choisie n'appartient pas à l'agence de l'entrée. »
  - `test_invalid_transitions_are_refused` : encaisser un brouillon → 422 « Transition 'draft' → 'received' interdite. »
  - `test_cancelling_a_received_income_reverses_cash_and_accounting` : solde revenu à l'état initial et écriture `income` supprimée.
  - `test_cancel_is_refused_when_the_cash_box_no_longer_holds_the_amount` : après encaissement, une sortie vide la caisse ; l'annulation renvoie 422 « Solde insuffisant dans cette caisse pour annuler cette entrée. » (Review Focus n° 1).
  - `test_rejected_income_can_be_reopened_as_draft`.
- [ ] **Step 2 : lancer `--filter=IncomeCircuitTest`** → échec.
- [ ] **Step 3 : implémenter `IncomeService`** sur le modèle d'`ExpenseService`, mais sans contrôle de solde à l'encaissement. Écriture comptable : catégorie de type `income`, sinon 422 « La catégorie comptable de l'entrée doit être de type recette. ». Libellé `"Entrée {number} — {catégorie}"`, `beneficiary` = nom de la caisse. Annulation : contre-passation des mouvements `source_type=income` et `direction=in`, précédée du contrôle de solde ; suppression des `AccountingTransaction` de `reference=number` et `type=income`.
- [ ] **Step 4 : relancer** → tout passe.
- [ ] **Step 5 : commit** `feat(entrées): circuit soumission, validation, encaissement en caisse, annulation`

### Task 3 : API

**Files :**
- Create : `backend/app/Http/Controllers/Api/IncomeController.php`
- Modify : `backend/routes/api.php` (à côté du bloc `/expenses`, lignes ~502-516)
- Test : `backend/tests/Feature/IncomeApiTest.php`

**Interfaces :**
- Consumes : `IncomeService` (tâche 2).
- Produces (JSON = modèle avec `agency`, `country:id,name`, `category`, `requestor`, `approver`, `receiver`, `treasuryAccount`, `department`) :
  - `GET /incomes` (`entrees.consulter`, filtres `status`, `agency_id`, `from`, `to`, `search` ; pagination comme `ExpenseController::index`)
  - `POST /incomes` (`entrees.creer` ; champs `agency_id`|`country_id`, `department_id`, `category_id` requis, `amount` ≥ 0,01, `income_date`, `payer`, `note`)
  - `GET|PUT|DELETE /incomes/{income}` (`consulter` | `modifier` | `supprimer`)
  - `POST /incomes/{income}/justification` (`entrees.consulter` + l'un de `creer|modifier|valider|encaisser`, fichier jpg/jpeg/png/webp/heic/pdf de 8 Mo maximum, disque `public`, dossier `income-justifications`)
  - `POST /incomes/{income}/submit` (`creer`), `approve` et `reject` (`valider`, motif requis), `receive` (`encaisser`, `treasury_account_id` requis), `close` et `reopen` (`modifier`), `cancel` (`supprimer`).

- [ ] **Step 1 : tests en échec** (`IncomeApiTest`, avec la caissière affectée à l'agence A)
  - `test_cashier_records_an_income_in_her_agency` : 201, `number` commence par `ENT-`, `status=draft`.
  - `test_income_of_another_agency_is_invisible` : GET et `submit` → 404 (Review Focus n° 5).
  - `test_cashier_cannot_approve` : 403.
  - `test_cashier_cannot_receive_into_a_hidden_cash_box` : caisse O de l'agence → 403 « Vous n'avez pas accès à cette caisse. » (même contrôle `isVisibleTo` que `ExpenseController::pay`, Review Focus n° 2).
  - `test_expense_or_transfer_category_is_refused` : catégorie `expense` → 422 ; catégorie « Transfert caisse » → 422 avec `AccountingTransaction::TRANSFER_NOT_EXPENSE_MESSAGE` (Review Focus n° 4).
  - `test_administration_income_is_reserved_to_administration_roles` : la caissière envoie `country_id` sans agence → 403.
  - `test_chief_approves_then_cashier_receives_into_her_cash_box` : bout en bout par l'API, puis `GET /accounting/transactions?type=income` contient l'écriture.
- [ ] **Step 2 : lancer `--filter=IncomeApiTest`** → échec.
- [ ] **Step 3 : implémenter** le contrôleur en reprenant les règles de périmètre d'`ExpenseController` (`allowedAgencyIds`, `assertInScope` → 404 « Entrée introuvable. », `administrationAttributes`, `assertNotTransfer`), sans `passThroughAttributes`, `eventAttributes` ni campagne publicitaire. Modification possible seulement à l'état brouillon, soumis ou rejeté, comme les sorties.
- [ ] **Step 4 : relancer**, puis `ExpenseEditCancelTest` et `ExpenseScopeTest` (aucune régression sur les sorties).
- [ ] **Step 5 : commit** `feat(entrées): API du circuit des entrées avec périmètre agence et caisses visibles`

### Task 4 : écrans de la plateforme

**Files :**
- Create : `frontend/src/api/incomes.api.ts` (mêmes méthodes que `expenses.api.ts`, avec `receive` à la place de `pay`)
- Create : `frontend/src/types/income.ts`
- Create : `frontend/src/pages/incomes/IncomeListPage.tsx` (props `{ embedded?: boolean; createSignal?: number; prefill?: { amount?: string; income_date?: string; note?: string; category_id?: string } }`)
- Modify : `frontend/src/pages/accounting/AccountingPage.tsx`
- Modify : `frontend/src/i18n/locales/fr.ts` et `en.ts` (bloc `incomes`, `catalogRevenue.tab_incomes`)

**Interfaces :**
- Consumes : routes de la tâche 3.

- [ ] **Step 1 : `IncomeListPage`** construite sur le modèle d'`ExpenseListPage` : tableau (numéro, date, agence, catégorie de type `income`, payeur, montant, statut, caisse) ; formulaire de saisie ; boutons du circuit **Soumettre / Approuver / Rejeter / Encaisser / Clôturer / Rouvrir / Annuler**, chacun affiché selon le droit `entrees.*` correspondant (`hasPermission`) ; fenêtre « Encaisser » qui propose les caisses visibles de l'agence (`treasuryApi.listAccounts`) et exige un justificatif joint avant validation.
- [ ] **Step 2 : `AccountingPage`**
  - Ajouter l'onglet `incomes` (« Entrées à valider »), affiché si l'utilisateur a `entrees.consulter`, avec le même filtre que l'onglet `expenses`.
  - Afficher le bouton **Nouvelle transaction** quand `canManage` **ou** `entrees.creer` **ou** `depenses.creer`. Les boutons catégorie et commission restent réservés à `canManage`.
  - Dans la fenêtre, choisir **Entrée** bascule vers l'onglet `incomes` avec pré-remplissage (`setIncomePrefill` + `setIncomeSignal`), exactement comme **Sortie** bascule déjà vers `expenses`. Cela vaut pour tous les rôles, par symétrie avec les sorties. Les écritures de recette directes restent modifiables par `canManage` via le crayon.
- [ ] **Step 3 : `npx tsc --noEmit -p tsconfig.app.json`** dans `frontend` → aucune erreur.
- [ ] **Step 4 : commit** `feat(entrées): onglet Entrées à valider et saisie d'entrée par la caissière`

### Task 5 : recette et livraison

- [ ] **Step 1 :** appliquer la migration sur la recette (`doc/recette/local.sh artisan migrate --force` puis `cache:clear`).
- [ ] **Step 2 : navigateur (agent-browser).** La caissière de recette (Mikey Ken, `mikeyken848@gmail.com`, qui joue Sandrine) : **Comptabilité → Nouvelle transaction → Entrée**, saisie, justificatif, **Soumettre**. Le chef d'agence **approuve**. Sandrine **encaisse** dans sa caisse C : le solde de la caisse augmente, l'écriture apparaît dans l'onglet des écritures et dans la clôture de caisse du jour. Les caisses O, M et B ne sont pas proposées.
- [ ] **Step 3 :** suite complète sur SQLite (seuls les échecs GD) et suite complète sur PostgreSQL.
- [ ] **Step 4 :** support de test (HTML + PDF) des scénarios de l'étape 2, avec les identifiants de recette ; note de déploiement : `migrate` puis `cache:clear`.
- [ ] **Step 5 : commit + push** `doc(recette): support de test du circuit des entrées`.
