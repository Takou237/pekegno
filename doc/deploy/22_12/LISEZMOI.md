# PEKEGNO — mise à jour de la PRODUCTION (22/12/2026)

Code : `master` = `corrections` (`5e333319`, PR #5). La prod tourne déjà le code de `corrections`
jusqu'au 09/12 ; cette livraison ajoute :

- **Espace apprenant + examens en ligne** sur `public.pekegnogroup.com`, avec la vérification des
  certificats. **Toujours sans catalogue, panier ni paiement.**
- **Circuit des entrées d'argent** (caissière → validation → encaissement en caisse ; écritures `ENT-`
  protégées en Comptabilité), retours de session, onglet Examens côté académie et formateur.
- **7 migrations** PostgreSQL 9.6 (`2026_12_21_000001` → `2026_12_22_000004`), sans `->change()`.

**Répété le 22/12** sur une copie PostgreSQL 9.6 au niveau de la prod du 09/12 : les 7 migrations
passent avec le rôle propriétaire, l'utilisateur applicatif a les droits sur les nouvelles tables, la
restauration de la sauvegarde ramène la base à l'état d'avant.

## Contenu

| Fichier | Rôle |
|---|---|
| `deploy-prod.sh` | Script tout-en-un (Terminal cPanel) |
| `frontend-dist.zip` | Admin → `~/plateforme.pekegnogroup.com` (API `https://api.plateforme.pekegnogroup.com/api`, `.htaccess` inclus) |
| `frontend-client-dist.zip` | Site public, mode **espace apprenant** (`build.sh learner`) → `~/public.pekegnogroup.com` (même API) |
| `fix-permissions.sql` | Droits de `sc1fopa5058_sc1fopa5058` sur les nouvelles tables (rejouable) |
| `SHA256SUMS.txt` | Empreintes (le script les vérifie) |

## Avant de lancer : le `.env` de production

`~/repositories/pekegno/backend/.env` doit contenir :
```
FRONTEND_URL=https://plateforme.pekegnogroup.com
CLIENT_FRONTEND_URL=https://public.pekegnogroup.com
CLIENT_EMAILS_ENABLED=false
```
`CLIENT_FRONTEND_URL` est **indispensable** : sans lui, l'API refuse (CORS) les appels venant du site public,
donc les apprenants ne peuvent pas se connecter. Le script vérifie et s'arrête s'il manque (rien n'est modifié).

## Déroulé

1. cPanel → Gestionnaire de fichiers : créer `~/maj-pekegno` et y envoyer les 6 fichiers (sans décompresser).
2. Terminal cPanel :
   ```bash
   cd ~/maj-pekegno && bash deploy-prod.sh
   ```
3. Le script :
   - **0. contrôle sans rien modifier** : kit intact, PHP 8.3, `gd`, `.env`, dépôt propre et avance
     rapide possible, mot de passe du rôle propriétaire `sc1fopa5058` (celui de phpPgAdmin, demandé
     sans affichage), **liste des migrations à appliquer** (attendu : les 7). Puis il demande « oui » ;
   - 1. sauvegardes dans `~/sauvegardes-pekegno/` : `commit-…txt`, `base-…sql`, `admin-…tar.gz`, `client-…tar.gz` ;
   - 2. `artisan down` ; 3. `git pull --ff-only` (branche actuelle du serveur) + `composer install --no-dev` ;
   - 4. migrations avec le rôle propriétaire + `fix-permissions.sql` ;
   - 5. extraction des deux zips (en écrasant) ; 6. `optimize:clear`, `cache:clear`, `storage:link` ;
   - 7. `artisan up` + **vidage de l'OPcache** (script jetable créé, appelé puis supprimé) ;
   - 8. `migrate:status`, codes HTTP de l'API (`/up`), de l'admin et du site public, en-tête CORS.

Options : `SKIP_DUMP=1` (base déjà exportée via phpPgAdmin), `SKIP_CLIENT=1` (ne pas toucher au site
public), `BRANCH=master` (forcer la branche).

Si une étape échoue après la mise en maintenance, le script le dit : le site reste en maintenance.
Lire l'erreur avant toute chose (voir « Retour arrière »).

## Contrôles manuels (5 min)

- `https://plateforme.pekegnogroup.com` (navigation privée) :
  - Comptabilité → onglet **Entrées à valider** ; caissière → saisie d'une **entrée** ;
  - Académie → une formation → **Examens** et **Retours de session** ; formateur → bouton Examens.
- `https://public.pekegnogroup.com` :
  - arrive sur **Connexion** ; pas de catalogue ; `/panier` renvoie sur Connexion ;
  - `/verifier-certificat` : chercher un numéro de certificat existant → trouvé ;
  - connexion d'un apprenant → **Mon compte → Sessions / Examens**.
- Si l'admin ne montre pas les nouveaux écrans : OPcache (`doc/deploy/reset-opcache.php`, README général §3.4).

## Identifiants des apprenants

Les e-mails aux clients restant coupés (`CLIENT_EMAILS_ENABLED=false`), un apprenant ne reçoit **ni**
e-mail de bienvenue **ni** lien « mot de passe oublié ». L'agence lui donne ses identifiants : fiche
client → modifier → **mot de passe** (à la création, sans mot de passe saisi, l'admin met `12345678`).

## Retour arrière

Les fichiers sont dans `~/sauvegardes-pekegno/` avec l'horodatage affiché par le script (`AAAAMMJJ-HHMM`) :
```bash
S=AAAAMMJJ-HHMM
cd ~/repositories/pekegno/backend && php artisan down
cd ~/repositories/pekegno && git reset --hard "$(cat ~/sauvegardes-pekegno/commit-$S.txt)"
tar -xzf ~/sauvegardes-pekegno/admin-$S.tar.gz  -C ~/plateforme.pekegnogroup.com
tar -xzf ~/sauvegardes-pekegno/client-$S.tar.gz -C ~/public.pekegnogroup.com
# Base (perd ce qui a été saisi depuis la mise à jour) — mot de passe du rôle propriétaire demandé :
psql -h 127.0.0.1 -U sc1fopa5058 -d sc1fopa5058_pekegno -v ON_ERROR_STOP=1 -f ~/sauvegardes-pekegno/base-$S.sql
psql -h 127.0.0.1 -U sc1fopa5058 -d sc1fopa5058_pekegno -f ~/maj-pekegno/fix-permissions.sql
cd ~/repositories/pekegno/backend && php artisan optimize:clear && php artisan up
```
puis vider l'OPcache (`reset-opcache.php`). La sauvegarde de la base est faite avec `--clean` : elle se
réimporte par-dessus la base existante (testé). Si le problème ne touche que l'affichage, restaurer
seulement le code et les frontends : les 7 migrations n'ajoutent que des tables et des droits, l'ancien
code les ignore.

## Déploiement effectué le 23/12/2026 (00 h 04) — notes

- Prod passée de `76cdcab6` à `5e33331` ; les 7 migrations en batch 26 ; OPcache vidé ; contrôles HTTP et CORS OK.
- Avant le script, le dépôt serveur n'était pas aligné : le code du 09/12 avait été copié à la main sur un `master`
  resté à `d923245`, avec une route web de déploiement (`routes/deploy.php`, inactive : pas de `DEPLOY_TOKEN`).
  Après sauvegarde (`~/sauvegardes-pekegno/code-avant-alignement-20261222-2358.tar.gz`, `senior-20261222-2358/`),
  `git reset --hard 76cdcab6` (même code) et suppression des fichiers parasites, dont `.env.save`.
- Migrations lancées avec **l'utilisateur applicatif** (`DB_OWNER_USER=sc1fopa5058_sc1fopa5058`, mot de passe du
  `.env`) : elles ne font que créer des tables. Les 7 nouvelles tables (`learner_session_validations`, `exams`,
  `exam_questions`, `exam_choices`, `exam_attempts`, `exam_answers`, `incomes`) appartiennent donc à
  `sc1fopa5058_sc1fopa5058` ; les 92 autres à `sc1fopa5058` (mot de passe = celui du compte cPanel).
  Une future migration qui MODIFIE l'une de ces 7 tables devra tourner avec l'utilisateur applicatif.
- Les « ATTENTION : aucun droit n'a été accordé » de `fix-permissions.sql` sont normaux dans ce cas.
- Le Terminal o2switch n'a pas `/dev/fd` : pas de `<(...)` dans les scripts (corrigé dans `deploy-prod.sh`).
- `.env` : `CLIENT_FRONTEND_URL=https://public.pekegnogroup.com` ajouté (CORS + QR des certificats, qui pointaient
  vers `http://localhost:5174`) ; `/` final retiré de `APP_URL`.
