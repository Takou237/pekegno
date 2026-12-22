# Espace apprenant : validation des sessions, examens en ligne et diplôme

Date : 2026-12-21
Statut : approuvé (validé oralement par le demandeur : « ça me convient »)

## 1. Intention et pourquoi

Ouvrir l'espace apprenant pour que chaque apprenant :

1. se connecte et suive sa progression (formations, sessions, présences) ;
2. valide chaque session qu'il a suivie, en laissant une observation sur la qualité de la formation ;
3. passe des examens en ligne dont le résultat compte dans son évaluation pour le diplôme.

Objectif côté académie : recueillir le retour de tous les apprenants pour s'assurer que les formations sont bien dispensées, et disposer d'une évaluation objective avant délivrance du diplôme.

## 2. Objectifs

- Connexion et espace « Mon compte » accessibles aux apprenants, sans ouvrir le catalogue public.
- Validation par session avec observation obligatoire et note de satisfaction (1 à 5).
- Retours agrégés côté académie (par formation, session et formateur).
- Examens en ligne à QCM, corrigés automatiquement, avec note et verdict « réussi / échoué ».
- Le critère d'admission au diplôme combine présence et réussite aux examens. Le formateur garde la main pour ajuster.

## 3. Non-objectifs (v1)

- Pas de questions ouvertes corrigées à la main (QCM uniquement).
- Pas de surveillance vidéo ni de contrôle anti-triche avancé (le chrono est côté serveur, rien d'autre).
- Pas d'ouverture du catalogue public (reste masqué en production).
- Pas de refonte de la facturation ni des certificats existants.

## 4. Anti-objectifs

- Un apprenant ne doit jamais voir les bonnes réponses avant d'avoir soumis son examen.
- Un examen soumis après la durée limite ne doit pas être accepté.
- Une validation de session ne doit pas être modifiable après coup (sinon le retour perd sa valeur) : seule la suppression par l'académie est possible.
- Le passage du site à l'« espace apprenant » ne doit pas exposer le catalogue public.

## 5. Contraintes

- Backend Laravel, frontend staff en React (`frontend/`), portail client en React (`frontend_client/`).
- Production sous PostgreSQL 9.6 : aucune migration qui utilise `->change()` ; passer en `DB::statement` compatible 9.6 ou livrer en SQL.
- Tests : `docker exec pekegno-server php artisan test` (SQLite), puis rejeu sur PostgreSQL 16 selon `CLAUDE.md`.
- Les ~31 échecs connus (extension GD) doivent rester les mêmes avant/après.
- Après toute migration sur un serveur : `php artisan cache:clear` (listes en cache jusqu'à 1 h).
- Interface et messages utilisateur en français.

## 6. Approches considérées

1. **Tout dans l'existant (tables d'admission et fiche apprenant)** : rejeté. Les observations existantes ne sont pas liées à une session précise et n'ont pas de note ; les examens n'ont pas de modèle.
2. **Modèles dédiés + API client et staff (retenu)** : nouvelles tables pour les validations de session, les examens, les tentatives et les réponses. Réutilise `FormationEnrollment`, `SessionParticipant`, `CertificateService` et les permissions existantes.
3. **Outil externe d'examen (ex. formulaire tiers)** : rejeté. Résultats non intégrés au diplôme, saisie manuelle, données hors plateforme.

Choix retenu : **2**.

## 7. Conception

### 7.1 Validation de session par l'apprenant

- Une validation = un apprenant, une session (`training_session_id`), une observation obligatoire (texte, 10 caractères minimum), une note de satisfaction (1 à 5), une date de validation.
- Possible uniquement si : l'apprenant est participant de la session (`session_participants`, statut différent de `cancelled`) **et** la session a commencé (`start_at <= now`).
- Contrainte d'unicité (apprenant, session) : une seule validation par session.
- Pas de modification après validation ; l'académie peut supprimer une validation (soft delete).
- Les observations sont stockées dans une nouvelle table `learner_session_validations`. Elles ne remplacent pas `learner_observations` (notes libres existantes, conservées).

### 7.2 Retours côté académie

- Vue agrégée : par formation, par session, par formateur ; moyenne des notes, nombre de validations, liste des observations.
- Accès : même permission que la consultation des présences (`presences.consulter`), limitée au périmètre existant (département/agence) comme les autres vues académie.
- Un apprenant qui n'a pas validé une session déjà tenue apparaît comme « non validée » (indicateur de suivi).

### 7.3 Examens en ligne (QCM)

- Un examen est rattaché à une formation (`course_id`), a un titre, une durée (minutes), une note de réussite (%), un nombre de tentatives autorisées (défaut 1) et un statut `draft` / `published`.
- Question : énoncé, points, type `single` (une bonne réponse) ou `multiple` (plusieurs bonnes réponses, notée en tout-ou-rien en v1).
- Choix : texte, indicateur `is_correct`.
- Tentative : démarrage (`started_at`), date limite calculée côté serveur (`started_at + durée`), soumission (`submitted_at`), score (%), verdict.
- La correction est faite côté serveur au moment de la soumission ; le score n'est pas recalculable par le client.
- Soumission après la date limite : refusée (422). La tentative est clôturée avec un score de 0 % (aucune réponse acceptée après la limite). L'apprenant peut utiliser une tentative suivante si elle reste disponible.
- L'API apprenant ne renvoie jamais `is_correct`.

### 7.4 Diplôme : critère d'admission

- Critère automatique de la session : présence ≥ seuil **et** réussite à tous les examens publiés de la formation.
- Un apprenant « jamais présent » ou sans réussite à un examen obligatoire ne peut pas être admis en mode automatique.
- Le formateur peut toujours ajuster en mode manuel, mais le refus est affiché : l'écran d'admission montre présence, note d'examen et verdict côte à côte.
- La délivrance du certificat (`CertificateService::certificateBlockers`) ajoute la raison « examen non réussi » si une réussite manque.
- Un certificat déjà délivré n'est jamais retiré (règle existante conservée).

### 7.5 Ouverture de l'espace apprenant (portail client)

- Aujourd'hui le portail ne montre que la vérification des certificats (`VITE_CERTIFICATES_ONLY`).
- Nouveau mode de build : « espace apprenant » = connexion, inscription, mot de passe oublié, `/mon-compte` (formations, progression, sessions à valider, examens, certificats), et vérification de certificat. Le catalogue public, le panier et le paiement restent masqués.
- Les modes existants (`test`, `prod`, `prod-complet`) ne changent pas de comportement.

### 7.6 Points de vigilance (à tester)

- Apprenant non inscrit à la session qui tente de valider.
- Validation avant le début de la session.
- Double validation de la même session.
- Observation vide ou trop courte.
- Tentative d'examen d'une formation à laquelle l'apprenant n'est pas inscrit.
- Soumission après la date limite.
- Soumission d'une tentative déjà soumise ou d'une tentative d'un autre apprenant.
- Examen en brouillon (non visible, non démarrable).
- Question à choix multiple sans aucune bonne réponse définie (refusée à la publication).
- Calcul du critère d'admission sans aucun examen publié (le critère examen ne bloque pas).

## 8. Ce qui reste au constructeur

- Noms exacts des permissions (nouvelles permissions `examens.consulter` / `examens.creer` à créer dans les seeders et rattacher aux rôles concernés).
- Format exact des écrans (sur la base des pages existantes `AcademySessionsPage`, `SessionAdmissionsPage`, `LearnerPage`).
- Règle après date limite : tentative clôturée à 0 % (voir 7.3), à confirmer par le demandeur.

## 9. Mes choix (à relire)

- Mode de build « espace apprenant » ajouté à `deploy/build.sh` plutôt que de désactiver `VITE_CERTIFICATES_ONLY` : évite d'ouvrir le catalogue par accident.
- Tentatives : 1 par défaut.
- Note de réussite : 50 % par défaut.
- Observation minimum : 10 caractères.
