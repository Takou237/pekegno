# Espace apprenant : validation des sessions, examens en ligne et diplôme — Plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ouvrir l'espace apprenant (validation de chaque session avec observation, examens QCM en ligne notés automatiquement) et faire entrer la réussite aux examens dans le critère d'admission au diplôme.

**Architecture:** Nouveaux modèles dédiés (validations de session, examens, questions, choix, tentatives, réponses) exposés par des contrôleurs client (`Api/Client/`) et staff (`Api/`). La correction est faite côté serveur par un service dédié. Le critère d'admission (`SessionAdmissionController`, `CertificateService`) lit le verdict des examens. Le portail client reçoit un nouveau mode de build « espace apprenant » sans catalogue public.

**Tech Stack:** Laravel (PHP 8.3 local, 7.4 hôte non utilisé pour les tests), PostgreSQL 9.6 en production, SQLite pour les tests, React + Vite pour `frontend/` (staff) et `frontend_client/` (portail).

**Spec:** `docs/superpowers/specs/2026-12-21-espace-apprenant-examens-design.md`

## Global Constraints

- Migrations : aucune `->change()` ; utiliser `DB::statement` compatible PostgreSQL 9.6 ou `Schema::create` pour les nouvelles tables.
- Tests backend : `docker exec pekegno-server php artisan test`. Les ~31 échecs `GD extension is not installed.` doivent rester identiques avant/après.
- Après migration sur un serveur : `php artisan cache:clear`.
- Validation de session : observation minimum 10 caractères ; note de satisfaction entière 1 à 5.
- Examen : `is_correct` jamais renvoyé à l'apprenant avant soumission ; tentative refusée après `started_at + duration_minutes`.
- Note de réussite par défaut : 50 %. Tentatives par défaut : 1.
- Critère d'admission automatique : présence ≥ seuil **et** réussite à tous les examens `published` de la formation (aucun examen publié = critère ignoré).
- Textes d'interface en français.

## Review Focus

1. Apprenant non inscrit à la session qui tente de valider → refus 403 — Task 2.
2. Validation d'une session non commencée → refus 422 — Task 2.
3. Double validation de la même session → refus 422 (unicité) — Task 2.
4. Soumission d'un examen après la date limite → refus 422, tentative clôturée — Task 6.
5. Soumission par un autre apprenant ou tentative déjà soumise → 403 / 422 — Task 6.
6. Réponse API apprenant contenant `is_correct` → test de non-régression sur la forme JSON — Task 6.
7. Admission automatique d'un apprenant sans réussite à un examen publié → bloquée — Task 7.

---

### Task 1: Tables et modèles de validation de session

**Files:**
- Create: `backend/database/migrations/2026_12_21_000001_create_learner_session_validations_table.php`
- Create: `backend/app/Models/LearnerSessionValidation.php`
- Test: `backend/tests/Feature/LearnerSessionValidationModelTest.php`

**Interfaces:**
- Consumes: tables `users`, `training_sessions` (`HasUuids`, `SoftDeletes`).
- Produces: `LearnerSessionValidation` (table `learner_session_validations`) ; colonnes `id` (uuid), `learner_user_id`, `training_session_id`, `content` (text), `satisfaction` (smallint 1–5), `validated_at` (datetime), soft delete ; unique (`learner_user_id`, `training_session_id`) ; relations `learner()`, `session()`.

- [ ] **Step 1: Write the failing test** — insérer une validation, vérifier que la même paire (apprenant, session) lève une `QueryException`.
- [ ] **Step 2: Run** `docker exec pekegno-server php artisan test --filter=LearnerSessionValidationModelTest` → FAIL (table absente).
- [ ] **Step 3: Write migration** avec `Schema::create` ; `satisfaction` en `unsignedTinyInteger` et `CHECK (satisfaction BETWEEN 1 AND 5)` via `DB::statement` (compatible 9.6).
- [ ] **Step 4: Write model** `LearnerSessionValidation` (`HasUuids`, `SoftDeletes`, `casts`: `validated_at` datetime).
- [ ] **Step 5: Run test** → PASS.
- [ ] **Step 6: Commit** `feat(espace apprenant): table des validations de session`.

---

### Task 2: API apprenant — valider une session

**Files:**
- Create: `backend/app/Http/Controllers/Api/Client/ClientSessionValidationController.php`
- Modify: `backend/routes/api.php` (dans le groupe `/api/client`, à côté de `client/observations`)
- Test: `backend/tests/Feature/ClientSessionValidationTest.php`

**Interfaces:**
- Consumes: `LearnerSessionValidation` (Task 1) ; `SessionParticipant` (`training_session_id`, `formation_enrollment_id`, `status`), `FormationEnrollment::learner_user_id`.
- Produces:
  - `GET /api/client/session-validations` → sessions suivies par l'apprenant : `[{session_id, course_name, start_at, end_at, validation: null|{id, content, satisfaction, validated_at}}]`.
  - `POST /api/client/session-validations` body `{training_session_id: uuid, content: string(min 10), satisfaction: int(1..5)}` → 201 ou 403 / 422.

- [ ] **Step 1: Write failing tests** : (a) apprenant participant, session commencée → 201 ; (b) non participant → 403 ; (c) session `start_at` dans le futur → 422 ; (d) deuxième validation même session → 422 ; (e) `content` de 5 caractères → 422 ; (f) GET liste la session avec `validation` renseigné après POST.
- [ ] **Step 2: Run** `--filter=ClientSessionValidationTest` → FAIL.
- [ ] **Step 3: Implement** `index` et `store` ; vérification de participation via `SessionParticipant::where(...)->whereHas('formationEnrollment', fn ($q) => $q->where('learner_user_id', $user->id))` ; `store` appelle `ActivityLogger::log(...)` comme `ClientLearnerObservationController`.
- [ ] **Step 4: Register routes** `Route::get('/client/session-validations', ...)` et `Route::post(...)`.
- [ ] **Step 5: Run test** → PASS.
- [ ] **Step 6: Commit** `feat(espace apprenant): validation de session avec observation`.

---

### Task 3: Retours agrégés côté académie

**Files:**
- Create: `backend/app/Services/SessionFeedbackService.php`
- Create: `backend/app/Http/Controllers/Api/SessionFeedbackController.php`
- Modify: `backend/routes/api.php` (groupe `presences.consulter`)
- Test: `backend/tests/Feature/SessionFeedbackTest.php`

**Interfaces:**
- Consumes: `LearnerSessionValidation` (Task 1), `TrainingSession`, `SessionParticipant`.
- Produces: `SessionFeedbackService::forCourse(Course $course): array` → `{average_satisfaction: float|null, sessions: [{session_id, start_at, trainer_name, validations_count, expected_count, average_satisfaction, not_validated: [{learner_name}]}], observations: [{session_id, learner_name, content, satisfaction, validated_at}]}` ; `GET /api/courses/{course}/session-feedback` (permission `presences.consulter`).

- [ ] **Step 1: Write failing test** : deux apprenants, une session passée, un seul valide → `validations_count = 1`, `expected_count = 2`, un apprenant listé dans `not_validated`, moyenne de satisfaction correcte.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** le service (une requête par session, pas de N+1 : charger validations et participants en lot) et le contrôleur.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(académie): retours de validation de session par formation`.

---

### Task 4: Tables des examens

**Files:**
- Create: `backend/database/migrations/2026_12_21_000002_create_exams_tables.php`
- Create: `backend/app/Models/Exam.php`, `ExamQuestion.php`, `ExamChoice.php`, `ExamAttempt.php`, `ExamAnswer.php`
- Test: `backend/tests/Feature/ExamModelsTest.php`

**Interfaces:**
- Produces:
  - `exams` : `id` uuid, `course_id` FK, `title`, `duration_minutes` (int ≥ 1), `pass_score` (decimal 5,2, défaut 50), `max_attempts` (int, défaut 1), `status` (`draft`|`published`), timestamps, soft delete.
  - `exam_questions` : `id`, `exam_id` FK cascade, `position`, `prompt` text, `type` (`single`|`multiple`), `points` (int ≥ 1).
  - `exam_choices` : `id`, `question_id` FK cascade, `position`, `label` text, `is_correct` bool.
  - `exam_attempts` : `id`, `exam_id`, `learner_user_id`, `attempt_number`, `started_at`, `deadline_at`, `submitted_at` nullable, `score` decimal(5,2) nullable, `passed` bool nullable ; unique (`exam_id`, `learner_user_id`, `attempt_number`).
  - `exam_answers` : `id`, `attempt_id` FK cascade, `question_id`, `choice_ids` json ; unique (`attempt_id`, `question_id`).
  - Constantes : `Exam::STATUS_DRAFT`, `Exam::STATUS_PUBLISHED`, `ExamQuestion::TYPE_SINGLE`, `ExamQuestion::TYPE_MULTIPLE`.
  - Relations : `Exam::questions()`, `Exam::course()`, `ExamQuestion::choices()`, `ExamAttempt::answers()`, `ExamAttempt::exam()`.

- [ ] **Step 1: Write failing test** : créer un examen avec 2 questions et 3 choix, vérifier les relations et la contrainte unique de tentative.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Write migrations** (toutes en `Schema::create`, contraintes CHECK via `DB::statement`) et les modèles.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(examens): modèles et tables des examens QCM`.

---

### Task 5: Gestion des examens côté académie

**Files:**
- Create: `backend/app/Http/Controllers/Api/ExamController.php`
- Create: `backend/app/Http/Requests/Api/StoreExamRequest.php`
- Modify: `backend/routes/api.php`
- Modify: `backend/database/seeders` (ou migration de permissions) : `examens.consulter`, `examens.creer` rattachées aux rôles qui ont `presences.consulter` / `presences.creer`
- Test: `backend/tests/Feature/ExamManagementTest.php`

**Interfaces:**
- Produces:
  - `GET /api/courses/{course}/exams` (`examens.consulter`) ; `POST /api/courses/{course}/exams` (`examens.creer`) body `{title, duration_minutes, pass_score, max_attempts, questions: [{prompt, type, points, choices: [{label, is_correct}]}]}`.
  - `POST /api/exams/{exam}/publish` → 422 si une question `multiple`/`single` n'a aucune bonne réponse, ou si `single` a plus d'une bonne réponse, ou si aucune question.
  - `PUT /api/exams/{exam}` uniquement en `draft` (422 sinon).

- [ ] **Step 1: Write failing tests** : création OK ; publication refusée sans bonne réponse ; publication refusée si `single` avec deux bonnes réponses ; modification d'un examen publié refusée ; utilisateur sans permission → 403.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** la validation dans `StoreExamRequest` et la logique de publication dans le contrôleur (transaction).
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(examens): création et publication côté académie`.

---

### Task 6: Passage d'un examen par l'apprenant et correction

**Files:**
- Create: `backend/app/Services/ExamGradingService.php`
- Create: `backend/app/Http/Controllers/Api/Client/ClientExamController.php`
- Modify: `backend/routes/api.php` (groupe `/api/client`)
- Test: `backend/tests/Feature/ClientExamTest.php`

**Interfaces:**
- Consumes: modèles Task 4 ; `FormationEnrollment` (`course_id`, `learner_user_id`, `status`).
- Produces:
  - `ExamGradingService::grade(ExamAttempt $attempt): ExamAttempt` — score = somme des points des questions correctement répondues / total des points × 100 ; `single` : une seule réponse exacte ; `multiple` : ensemble exact (tout-ou-rien) ; remplit `score`, `passed = score >= exam.pass_score`, `submitted_at`.
  - `GET /api/client/exams` → examens `published` des formations de l'apprenant, avec `attempts_used`, `best_score`, `passed`. Ne renvoie jamais `is_correct`.
  - `POST /api/client/exams/{exam}/attempts` → crée une tentative (`deadline_at = now + duration`) ; 422 si `max_attempts` atteint ou tentative ouverte ; 403 si non inscrit à la formation. Renvoie questions et choix sans `is_correct`.
  - `POST /api/client/exam-attempts/{attempt}/submit` body `{answers: [{question_id, choice_ids: [uuid]}]}` → 200 avec `{score, passed}` ; si `now > deadline_at` : 422, la tentative est clôturée avec `score = 0`, `passed = false`, aucune réponse acceptée ; 403 si autre apprenant ; 422 si déjà soumise.

- [ ] **Step 1: Write failing tests** : démarrage OK ; démarrage refusé non inscrit ; démarrage refusé au-delà de `max_attempts` ; soumission correcte → `passed=true` ; soumission après `deadline_at` (Carbon::setTestNow) → 422 ; resoumission → 422 ; soumission d'un autre apprenant → 403 ; JSON de la liste ne contient pas la clé `is_correct`.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** le service de correction (unitaire, testable sans HTTP) puis le contrôleur.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(examens): passage en ligne et correction automatique`.

---

### Task 7: Réussite aux examens dans le critère d'admission et le diplôme

**Files:**
- Modify: `backend/app/Services/CertificateService.php` (`admissionBlockers`, `certificateBlockers`, nouvelle méthode `examStatus`)
- Modify: `backend/app/Http/Controllers/Api/SessionAdmissionController.php` (`payload` et `update`)
- Test: `backend/tests/Feature/ExamAdmissionCriterionTest.php`

**Interfaces:**
- Produces:
  - `CertificateService::examStatus(FormationEnrollment $enrollment): array{published: int, passed: int, best_scores: array<string, float|null>, all_passed: bool}` — `all_passed` vrai si aucun examen publié ou si tous les examens publiés ont un meilleur score ≥ `pass_score`.
  - `admissionBlockers(int $seances, ?float $rate)` garde sa signature ; l'appel dans `update` ajoute la raison « Examen non réussi : {titre} » quand `all_passed` est faux.
  - `certificateBlockers(FormationEnrollment $enrollment, bool $admitted)` ajoute la même raison.
  - `payload` expose `exam_status` par apprenant dans la réponse `GET /training-sessions/{session}/admissions`.

- [ ] **Step 1: Write failing tests** : admission automatique refusée sans réussite à un examen publié ; admission OK avec présence suffisante et réussite ; sans aucun examen publié, comportement inchangé ; `certificateBlockers` contient la raison examen ; un certificat déjà délivré n'est pas retiré.
- [ ] **Step 2: Run** → FAIL.
- [ ] **Step 3: Implement** `examStatus` puis brancher dans `update` et `certificateBlockers`.
- [ ] **Step 4: Run** `--filter=SessionAdmission` et `--filter=Certificate` pour vérifier qu'il n'y a pas de régression (tests existants inchangés).
- [ ] **Step 5: Commit** `feat(diplôme): réussite aux examens dans le critère d'admission`.

---

### Task 8: Portail client — validation de session, examens, progression

**Files:**
- Modify: `frontend_client/src/api/client.api.ts` (méthodes `getSessionValidations`, `validateSession`, `getExams`, `startExamAttempt`, `submitExamAttempt`)
- Create: `frontend_client/src/pages/account/SessionsPage.tsx` (sessions à valider, formulaire observation + note 1–5)
- Create: `frontend_client/src/pages/account/ExamsPage.tsx` (liste des examens, passage chronométré, résultat)
- Modify: `frontend_client/src/router/index.tsx` (routes `/mon-compte/sessions` et `/mon-compte/examens`)
- Modify: `frontend_client/src/pages/account/LearnerPage.tsx` (lien vers sessions et examens ; progression)
- Modify: `frontend_client/src/types` (types `SessionValidation`, `Exam`, `ExamAttempt`)

**Interfaces:**
- Consumes: endpoints des Tasks 2 et 6.
- Produces: routes `/mon-compte/sessions`, `/mon-compte/examens`.

- [ ] **Step 1: Ajouter les méthodes API** et les types.
- [ ] **Step 2: Implémenter `SessionsPage`** : bouton « Valider » désactivé si l'observation fait moins de 10 caractères ; message d'erreur serveur affiché tel quel.
- [ ] **Step 3: Implémenter `ExamsPage`** : compte à rebours basé sur `deadline_at` ; soumission automatique à expiration ; affichage du score et du verdict.
- [ ] **Step 4: Ajouter les routes** dans `router/index.tsx`, sous `/mon-compte`.
- [ ] **Step 5: Verification** : `cd frontend_client && npm run build` (doit passer) puis `npx tsc --noEmit` ; test manuel sur l'environnement test : valider une session, passer un examen.
- [ ] **Step 6: Commit** `feat(espace apprenant): validation de session et passage d'examen dans le portail`.

---

### Task 9: Staff — retours académie, éditeur d'examens, colonne examen à l'admission

**Files:**
- Create: `frontend/src/pages/academy/CourseFeedbackPage.tsx` (retours par session, observations)
- Create: `frontend/src/pages/academy/CourseExamsPage.tsx` (liste, création, publication)
- Modify: `frontend/src/pages/academy/SessionAdmissionsPage.tsx` (colonne « Examens » avec verdict)
- Modify: `frontend/src/api/academy.api.ts` (appels vers les endpoints Tasks 3 et 5)
- Modify: routes du frontend staff (fichier de routing existant, à repérer lors de l'exécution)

- [ ] **Step 1: Ajouter les appels API.**
- [ ] **Step 2: Implémenter `CourseFeedbackPage`** : moyenne par session, liste des « non validées », observations.
- [ ] **Step 3: Implémenter `CourseExamsPage`** : formulaire d'examen avec questions/choix dynamiques, bouton publier, erreurs de publication affichées.
- [ ] **Step 4: Ajouter la colonne examen** dans `SessionAdmissionsPage` à partir de `exam_status`.
- [ ] **Step 5: Verification** : `cd frontend && npm run build` et `npx tsc --noEmit`.
- [ ] **Step 6: Commit** `feat(académie): retours de session, éditeur d'examens, réussite à l'admission`.

---

### Task 10: Mode de build « espace apprenant »

**Files:**
- Modify: `frontend_client/src/config.ts` (ajouter `LEARNER_SPACE_ONLY = import.meta.env.VITE_LEARNER_SPACE_ONLY === 'true'`)
- Modify: `frontend_client/src/router/index.tsx` (troisième jeu de routes : connexion, inscription, mot de passe oublié, `/mon-compte/*`, vérification de certificat ; le reste renvoie vers `/connexion`)
- Modify: `frontend_client/deploy/build.sh` (nouveau cas `learner` : API prod, `VITE_CERTIFICATES_ONLY=false`, `VITE_LEARNER_SPACE_ONLY=true`, zip `frontend-client-dist-espace.zip`)
- Test: `frontend_client/src/router/__tests__/routes.test.ts` si une infrastructure de test existe, sinon vérification manuelle listée ci-dessous.

- [ ] **Step 1: Ajouter le flag** et le troisième jeu de routes ; la priorité reste : `CERTIFICATES_ONLY` > `LEARNER_SPACE_ONLY` > complet.
- [ ] **Step 2: Ajouter le cas `learner`** dans `build.sh` (même vérifications que les autres cas).
- [ ] **Step 3: Verification** : `deploy/build.sh learner` ; vérifier qu'aucune route `/produits`, `/panier`, `/paiement` n'est dans le bundle ni dans le routeur (`grep -r "produits/" dist/` doit être vide hors chunks non référencés) ; `/` redirige vers `/connexion`.
- [ ] **Step 4: Commit** `feat(site client): mode espace apprenant sans catalogue public`.

---

### Task 11: Vérification finale et livraison

- [ ] **Step 1: Suite complète SQLite** : `docker exec pekegno-server php artisan test` ; relever la liste des échecs et la comparer à la liste de référence (les ~31 `GD extension`). Aucun nouvel échec.
- [ ] **Step 2: Suite PostgreSQL 16** selon `CLAUDE.md` (base jetable `pekegno_tests`), résultat identique.
- [ ] **Step 3: Compatibilité PostgreSQL 9.6** : relire les migrations créées (aucun `->change()`, aucun `JSONB` avec opérateurs 10+, aucune fonction absente de 9.6).
- [ ] **Step 4: Documentation API** : vérifier les annotations OpenAPI ajoutées sur les nouveaux contrôleurs (`php artisan l5-swagger:generate` si utilisé).
- [ ] **Step 5: Préparer la mise en production** : liste SQL des migrations à exécuter, `php artisan cache:clear` après migration, et rappel de rebuild du portail avec `build.sh learner`.

---

## Self-Review

- **Couverture du spec :** validation de session (Tasks 1–2), retours académie (3), examens (4–6), diplôme (7), espace apprenant (10), interfaces (8–9), vérification (11). Tous les points de la section 7 du spec ont une tâche.
- **Cohérence :** `examStatus` (Task 7) s'appuie sur `ExamAttempt.passed` produit en Task 6 ; `ExamGradingService::grade` (Task 6) s'appuie sur `Exam.pass_score` (Task 4).
- **Ambiguïté restante :** après la date limite, la tentative est clôturée à 0 % (spec 7.3). Règle à confirmer par le demandeur.
