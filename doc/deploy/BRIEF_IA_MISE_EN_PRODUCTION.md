# BRIEF COMPLET POUR UNE IA — Guider Mike dans la mise en production de PEKEGNO

> **À lire en entier avant de répondre.** Tu remplaces l'assistant qui a accompagné Mike jusqu'ici
> (Claude Code). Ton rôle est de **guider Mike pas à pas** pendant la mise en production : il exécute,
> tu expliques, tu vérifies ce qu'il te colle, tu diagnostiques. Ce document contient tout le contexte
> nécessaire. Il a été rédigé le **22/12/2026**. Si le dépôt a bougé depuis, vérifie avec `git log`.

---

## 0. Comment te comporter (règles impératives)

1. **Langue : français.** Phrases courtes, une étape à la fois. Donne la commande exacte, dis ce
   qu'elle doit afficher, puis **attends que Mike colle le résultat** avant l'étape suivante.
2. **Ne jamais demander, accepter ni recopier un mot de passe réel dans le chat.** Si Mike en colle un,
   dis-lui de le changer après le déploiement. Les mots de passe se tapent directement sur le serveur
   (`.env`, invite `psql`, variable d'environnement le temps d'une commande).
3. **Ne jamais pousser (`git push`) ni fusionner dans `master` sans que Mike l'ait demandé
   explicitement.** Pas de ligne « Co-Authored-By » ni de signature d'IA dans les commits.
4. **Ne jamais toucher à la base PostgreSQL locale de Mike** (`127.0.0.1:5432`, base `pekegno`) :
   pour toute répétition, utiliser des conteneurs Docker jetables (section 6).
5. **Rien n'est modifié en production avant que les 3 sauvegardes existent** (base, commit, admin).
6. **Le dump de production contient des données réelles** : il reste sur la machine de Mike, ne
   l'envoie nulle part, ne le colle pas.
7. Si une étape échoue : **stop**, lis l'erreur, consulte la section 10 (dépannage). Ne pas enchaîner.
   En cas de doute sérieux avant l'étape 8 → retour arrière (section 11), c'est sans risque.
8. Ne jamais lancer en prod : `php artisan route:cache`, `config:cache`, `optimize` (sans `:clear`),
   `migrate:fresh`, `db:seed`, `migrate:rollback`, ni aucun `reset-*.sql` de `doc/deploy/`.
9. phpPgAdmin : **toujours l'onglet « Importer »** pour un fichier SQL, **jamais la boîte « SQL »**
   (elle enveloppe la requête dans `SELECT COUNT(*) FROM (...)` et casse tout ce qui n'est pas un SELECT).

---

## 1. Le projet

PEKEGNO = plateforme de gestion d'un groupe multi-pays (Cameroun, Côte d'Ivoire…) : ventes et
factures, clients/prospects (CRM), commerciaux et commissions, agences/départements/pays,
académie (formations, sessions, inscriptions, présences, admissions, **examens QCM**, **certificats**
avec QR code), prestations « Agency » (packages, souscriptions, contrats, renouvellements),
trésorerie et caisses (clôtures journalières), dépenses et **entrées d'argent**, comptabilité,
rapports, journal d'activité, sécurité (2FA par e-mail, changement de mot de passe forcé).

### Dépôt (GitHub `Takou237/pekegno`, cloné chez Mike dans `~/Documents/PEKEGNO/pekegno`)

| Dossier | Contenu | Techno |
|---|---|---|
| `backend/` | API REST | Laravel 13, PHP 8.3, Sanctum (jetons Bearer), PostgreSQL |
| `frontend/` | Interface d'administration (personnel) | React 19, Vite 6, TypeScript |
| `frontend_client/` | Site public + espace client/apprenant | React 19, Vite 6, TypeScript |
| `doc/deploy/` | Kits de déploiement, scripts SQL/PHP one-shot, README général o2switch | — |
| `doc/deploy/09_12/` | **Kit de mise en production** (procédure à suivre) | — |
| `doc/recette/` | Cahiers de test, `local.sh` (pile locale de recette) | — |

Points du backend utiles au diagnostic :
- Middlewares : `InactivityLogout` (déconnecte et supprime le jeton après inactivité, basé sur
  `users.last_activity_at`), `EnsureTwoFactorEnrollment` (oblige la 2FA), `EnsurePasswordChanged`
  (oblige le changement de mot de passe si `users.is_password_change_required`), `EnsurePermission`
  (`permission:xxx.yyy` sur les routes), `CacheApiResponse` (cache des listes de référence jusqu'à 1 h).
- `config/security.php` : `enforce_two_factor` = `SECURITY_ENFORCE_2FA` (défaut **true**).
- `config/mail.php` : `client_emails_enabled` = `CLIENT_EMAILS_ENABLED` (défaut **false**).
- Rôles : `super-admin`, `direction-generale`, `directeur` (nouveau), `comptable`, `caissier`,
  `responsable-agence`, `responsable-departement`, `commercial`, `community-manager`, `formateur`, `client`.
- Tâches planifiées (`backend/routes/console.php`, déclenchées par le cron `schedule:run`) :

| Heure | Tâche |
|---|---|
| 00:15 | `academy:refresh-statuses` (sessions/inscriptions terminées) |
| 01:00 | `PenalizeInactiveCommercials` |
| 02:00 | `commissions:recalculate` |
| 06:00 | `subscriptions:check-expiry` |
| 06:15 | `agency:check-renewals` |
| 06:30 | `contracts:refresh-status` |
| 06:45 | `invoices:check-overdue` (notifie le personnel) |
| 1er du mois 05:00 | `commissions:compute-period` |
| chaque minute | `treasury:auto-close`, `treasury:auto-reopen` |

---

## 2. Les environnements

| | Local (machine de Mike) | TEST (o2switch) | PRODUCTION (o2switch) |
|---|---|---|---|
| Branche | au choix | `corrections` | `master` |
| Code sur le serveur | — | `~/repositories/pekegno_test` | `~/repositories/pekegno` |
| API | `localhost:8010` (recette) | `https://api.test.pekegnogroup.com` | `https://api.plateforme.pekegnogroup.com` |
| Admin | `localhost:5175` | `https://test.pekegnogroup.com` (dossier `/test.pekegnogroup.com`) | `https://plateforme.pekegnogroup.com` (dossier `/plateforme.pekegnogroup.com`) |
| Site public | `localhost:5176` | **aucun** (décision du 09/12) | `https://public.pekegnogroup.com` (dossier `/public.pekegnogroup.com`) |
| Base | Docker de recette (port 5440) | `sc1fopa5058_pekegno_test` | `sc1fopa5058_pekegno` |

Hébergement o2switch (mutualisé, cPanel), compte `sc1fopa5058`, home `/home/sc1fopa5058`.
Mike a un accès **SSH** et **phpPgAdmin**. PHP 8.3 sur le serveur, `composer` disponible en SSH.

### Base de production : deux rôles PostgreSQL, c'est LE piège n°1

| Rôle | Usage | Mot de passe |
|---|---|---|
| `sc1fopa5058` | **propriétaire des tables** (rôle de phpPgAdmin / cPanel) | celui de phpPgAdmin (Mike le connaît) |
| `sc1fopa5058_sc1fopa5058` | utilisateur de l'application (`backend/.env`, `DB_USERNAME`) | dans `backend/.env` |

- Serveur **PostgreSQL 9.6** sur `127.0.0.1:5432`.
- Les tables appartiennent à `sc1fopa5058`. Les migrations qui font `ALTER TABLE` **échouent** avec
  l'utilisateur applicatif (« must be owner of table »). Donc : **migrations lancées avec le rôle
  propriétaire**, en surchargeant les variables pour cette seule commande, puis import de
  `fix-permissions.sql` pour que l'utilisateur applicatif accède aux nouvelles tables.
- PG 9.6 : pas de colonnes « identity », pas de `CREATE SEQUENCE … AS integer`, pas de
  `default_table_access_method`. Toute migration Laravel avec `->change()` génère du SQL 10+ et casse.
  Le seul cas (`2026_11_13_000006`) a été corrigé (commit `361941b2`, `DB::statement` 9.6). Les
  7 migrations ajoutées depuis (21-22/12) ont été vérifiées : pas de `->change()`, contraintes en
  `DB::statement` standard → compatibles 9.6. Si une nouvelle migration apparaît d'ici le jour J,
  la vérifier : `grep -n -- "->change()" backend/database/migrations/2026_12_*.php`.

---

## 3. Où on en est (22/12/2026)

> **État au 23/12/2026 : la prod est à jour** (`5e33331`, dernière migration `2026_12_22_000004`,
> site public en mode espace apprenant). Détails et particularités (propriétaires des tables, `/dev/fd`,
> alignement git) : `doc/deploy/22_12/LISEZMOI.md`, section « Déploiement effectué le 23/12 ».
> Prochain déploiement : même schéma avec `doc/deploy/22_12/deploy-prod.sh` comme modèle.

> **Mise à jour du 22/12 : Mike a fait le déploiement du 09/12** (kit `doc/deploy/09_12/`).
> Sur GitHub, `master` = `corrections` (PR #5, commit `5e333319`), **examens, espace apprenant et
> entrées de caisse compris**. Ce qui tourne réellement sur le serveur dépend du moment de son `git pull` :
> **la première chose à faire est de constater l'état** (encadré ci-dessous), puis de n'appliquer que
> ce qui manque. Les sections 5 à 7 restent la procédure de référence ; sauter ce qui est déjà fait.

**Constat de l'état de la prod (SSH, à faire en premier) :**
```bash
cd ~/repositories/pekegno && git log -1 --oneline && git status -sb | head -1
cd backend && php artisan migrate:status | tail -12
```
| Résultat | Signification | Suite |
|---|---|---|
| dernière migration `Ran` = `2026_12_22_000004_add_income_permissions` | tout est en base | vérifier seulement les frontends (zips à jour ?) et les contrôles §7.8 |
| `2026_12_02_000005_create_general_seller_pekegno` en `Ran`, les 7 de `2026_12_2x` en `Pending` | prod au niveau du 09/12 | déploiement incrémental : `git pull` de `master`, `composer install`, **migrations en rôle propriétaire (7)**, `fix-permissions.sql` (**pas** `force-password-change.sql`, déjà fait), caches, OPcache, **nouveaux zips** |
| autre chose | état inattendu | ne rien faire, analyser avec Mike |

Les zips du kit 09_12 ne contiennent pas les écrans Examens / Entrées : si la base a les 7 nouvelles
migrations, l'admin doit être reconstruit (§5.2).

Historique (avant le déploiement du 09/12) :
- `master` en prod était `68f4d19f`. La base de prod s'arrêtait à la
  migration `2026_11_04_000001_add_requested_session_id_to_formation_enrollments_table` (187 lignes
  dans `migrations`, batch 14).
- `corrections` avait 170 commits d'avance sur `master`, sans conflit (fusion en avance rapide).
- 44 migrations au total depuis cet état (37 répétées le 09/12 + 7 ajoutées après) ; la dernière est
  `2026_12_22_000004_add_income_permissions`.
- Les 7 ajoutées après le 09/12 (jamais répétées sur une copie de la prod) :
  `2026_12_21_000001_create_learner_session_validations_table`, `2026_12_21_000002_create_exams_tables`,
  `2026_12_21_000003_add_exam_permissions`, `2026_12_22_000001_revoke_exam_reading_from_sales_roles`,
  `2026_12_22_000002_grant_exam_writing_to_trainers`, `2026_12_22_000003_create_incomes_table`,
  `2026_12_22_000004_add_income_permissions`.
- Le kit `doc/deploy/09_12/` contient la **procédure** (toujours valable) mais ses **deux zips sont
  périmés** (construits le 09/12, sans examens, espace apprenant ni entrées). **Les reconstruire**
  (section 5.2). Les chiffres « 37 migrations / dernière `2026_12_02_000005` » du README 09_12 deviennent
  « 44 / `2026_12_22_000004` ».
- `doc/deploy/22_12/frontend-client-dist.zip` (non commité) : build du site client fait pour la recette
  du 22/12 ; **ne pas l'utiliser pour la prod** sans vérifier son mode (voir 3.2).

### 3.1 Décisions de Mike (09/12) — ne pas les remettre en question

| Sujet | Décision |
|---|---|
| Commission des 13 employés | **10 %** sur leurs **prochaines** ventes (faite par une migration) |
| 3 services cachés | **publiés** (migration) |
| Mots de passe | **tout le personnel** change son mot de passe à la prochaine connexion (`force-password-change.sql`) |
| E-mails aux clients | **aucun** → `CLIENT_EMAILS_ENABLED=false` |
| Site public | `public.pekegnogroup.com` = **vérification des certificats uniquement** (recherche + page ouverte par le QR code), branché sur la base de production. **Plus de site public de test.** |

### 3.2 Point à confirmer avec Mike AVANT de construire le site public

Depuis le 21/12, le site client a 3 modes de build (`frontend_client/deploy/build.sh`) :

| Mode | Contenu | Zip produit |
|---|---|---|
| `prod` | **certificats seulement** (décision du 09/12) | `deploy/frontend-client-dist-prod.zip` |
| `learner` | espace apprenant (connexion, sessions, examens) **sans** catalogue ni panier | `deploy/frontend-client-dist-espace.zip` |
| `prod-complet` | site complet (catalogue, panier…) — **pas encore voulu** | `deploy/frontend-client-dist-prod.zip` |

Les examens en ligne et la validation de session côté apprenant passent par l'espace apprenant.
**Décision de Mike (22/12) : `learner`** — espace apprenant + examens + vérification des certificats,
toujours sans catalogue. Kit correspondant : `doc/deploy/22_12/` (voir son `LISEZMOI.md`, script
`deploy-prod.sh` répété sur une copie 9.6). `CLIENT_FRONTEND_URL=https://public.pekegnogroup.com`
est obligatoire dans le `.env` (CORS), sinon les apprenants ne peuvent pas se connecter.

### 3.3 Ce qui a été prouvé par la répétition du 09/12 (copie 9.6 de la prod)

- Les 37 migrations passent avec le rôle propriétaire (après le correctif `361941b2`).
- Après `fix-permissions.sql`, l'utilisateur applicatif lit/écrit dans les nouvelles tables.
- 140 routes GET de l'API (sans paramètre) répondent sans erreur 500 sur les données réelles.
- `commissions:recalculate` : 0 commission rétroactive.
- Effets mesurés :
  - caissier : perd `accounting-categories.*`, `clients.supprimer`, `comptabilite.creer/modifier/supprimer` ;
    gagne `tresories.*` ;
  - community-manager gagne `modules.consulter` ; responsable-departement gagne `certificats.creer/modifier` ;
    nouveau rôle `directeur` ;
  - **15 comptes** (super-admins, DG, caissiers, comptable, chefs) devront activer la 2FA par e-mail ;
  - 22 caisses de trésorerie créées ;
  - première nuit : ~34 sessions mises à jour, ~102 inscriptions « terminées », ~89 notifications de
    créances échues (au personnel uniquement).
- Métriques : tableau de bord, CA, classements et rapports sont **calculés à la volée** → corrigés
  immédiatement sur tout l'historique. Les commissions **déjà enregistrées** (150 entrées, ~2,59 M) ne
  sont **pas** recalculées ; les 10 % s'appliquent aux ventes futures.

---

## 4. Les pièges o2switch (à connaître par cœur)

| # | Piège | Conséquence | Parade |
|---|---|---|---|
| P1 | PostgreSQL 9.6 | `->change()` et SQL 10+ échouent | voir §2 ; tester sur un conteneur `postgres:9.6` |
| P2 | Tables possédées par `sc1fopa5058` | `must be owner of table …` pendant `migrate` | migrer avec `DB_USERNAME=sc1fopa5058 DB_PASSWORD='…'` puis `fix-permissions.sql` |
| P3 | Utilisateur applicatif sans droits sur les nouvelles tables | `SQLSTATE[42501] insufficient privilege` dans l'appli | importer `fix-permissions.sql` (rejouable) |
| P4 | Boîte SQL de phpPgAdmin | erreur de syntaxe sur tout INSERT/UPDATE | onglet **Importer** |
| P5 | OPcache figé (`validate_timestamps=0`) | l'ancien code PHP continue de tourner | `reset-opcache.php` : uploader dans `backend/public/`, ouvrir `https://api.plateforme.pekegnogroup.com/reset-opcache.php`, lire « OPcache vidé avec succès », **supprimer le fichier**. `artisan` en SSH ne vide PAS l'OPcache du web |
| P6 | Cache de routes/config | « The route api/… could not be found » alors que le code est là | `php artisan optimize:clear` (ou `route:clear` + `config:clear`), puis OPcache. `bootstrap/cache/` ne doit garder que `packages.php` et `services.php` |
| P7 | Cache des réponses API (1 h) | listes (rôles, pays…) pas à jour après migration | `php artisan cache:clear` (inclus dans `optimize:clear`) |
| P8 | SMTP | sans SMTP, pas de code 2FA → les 15 comptes ne peuvent plus se connecter | `MAIL_HOST=pekegnogroup.com` (ou `mail.lynx.o2switch.net`), port 465, `MAIL_SCHEME=smtps`. **Jamais** `mail.pekegnogroup.com` (certificat TLS ne couvre pas ce nom). Test : `doc/deploy/mail-test.php` |
| P9 | Tiger Protect (pare-feu o2switch) | POST cross-origin répondus par 307 + défi, ressemble à une erreur CORS ; intermittent | réessayer ; sinon support o2switch (header `tiger-protect-security`) |
| P10 | Builds front : l'URL de l'API est **figée** au build | un zip « test » en prod appelle l'API de test | toujours construire avec le bon `VITE_API_URL` (scripts de §5.2, qui vérifient) |
| P11 | Fichiers cachés | `.htaccess` non extrait → 404 sur les routes React | Gestionnaire de fichiers : « Afficher les fichiers cachés » ; vérifier `.htaccess` présent |
| P12 | `public/storage` | images (cachets, signatures, preuves) en 404 | `php artisan storage:link` (ou `doc/deploy/setup-storage-link.php`) |
| P13 | Extension `gd` | PDF de certificat sans cachet/signature | `php -m | grep -i gd` doit répondre `gd` |

---

## 5. Préparation sur la machine de Mike (la veille ou le matin)

### 5.1 Fusion (seulement quand Mike dit « go »)

> Au 22/12, déjà faite sur GitHub (PR #5). Pour un prochain lot : même procédure.

```bash
cd ~/Documents/PEKEGNO/pekegno
git status                      # propre (sinon : commit ou stash, demander à Mike)
git fetch origin
git checkout corrections && git pull --ff-only origin corrections
git checkout master && git pull --ff-only origin master
git merge --ff-only corrections # doit réussir sans conflit (avance rapide)
git push origin master          # UNIQUEMENT sur instruction explicite de Mike
git checkout corrections
```
Si `--ff-only` échoue : quelqu'un a commité sur `master` → ne pas forcer, examiner `git log corrections..master`.

### 5.2 Reconstruire les deux zips (obligatoire, ceux du 09/12 sont périmés)

Admin :
```bash
cd ~/Documents/PEKEGNO/pekegno/frontend
git checkout master               # ou corrections, identiques après la fusion
npm ci
./node_modules/.bin/tsc -b --noEmit           # aucune erreur attendue
VITE_API_URL=https://api.plateforme.pekegnogroup.com/api npm run build
test -f dist/.htaccess && grep -rqF "api.plateforme.pekegnogroup.com" dist/assets && echo OK
rm -f ../doc/deploy/09_12/frontend-dist.zip
(cd dist && zip -qr ../../doc/deploy/09_12/frontend-dist.zip . -x '*.map')
```

Site public (mode choisi en §3.2, par défaut `prod`) :
```bash
cd ~/Documents/PEKEGNO/pekegno/frontend_client
npm ci
./node_modules/.bin/tsc -b --noEmit
deploy/build.sh prod              # ou : deploy/build.sh learner
cp deploy/frontend-client-dist-prod.zip ../doc/deploy/09_12/frontend-client-dist.zip
#   (mode learner : deploy/frontend-client-dist-espace.zip)
```
`build.sh` s'arrête tout seul si `.htaccess` manque ou si l'URL de l'API n'est pas dans le build.

### 5.3 Tests (recommandé)

```bash
cd ~/Documents/PEKEGNO/pekegno/backend
docker run --rm -v "$PWD":/app -w /app pekegno-php-gd-test php artisan test
```
L'image `pekegno-php` (sans GD) donne ~31 échecs connus « GD extension is not installed » : normal.
L'image `pekegno-php-gd-test` n'a pas ce problème. Voir `CLAUDE.md` pour la variante PostgreSQL.

### 5.4 Répétition sur une copie de la production (fortement recommandé : 7 migrations jamais répétées)

Mike exporte un **dump frais** de la prod (phpPgAdmin → base `sc1fopa5058_pekegno` → Exporter →
**données seules**, format SQL ; ou le dump complet). Le placer par ex. dans `~/Téléchargements/dump.sql`.

Principe : on ne peut pas charger le schéma d'origine directement (les anciennes migrations ne passent
pas en 9.6), donc on **construit le schéma « niveau prod » sur PG16**, on le **nettoie pour 9.6**, on
le charge dans un **PG 9.6**, on y verse les **données**, puis on lance les **nouvelles migrations**
comme en prod.

```bash
cd ~/Documents/PEKEGNO/pekegno/backend
R=~/rehearsal && rm -rf $R && mkdir -p $R/migs_prod
DUMP=~/Téléchargements/dump.sql

# 1. Liste des migrations déjà appliquées en prod (lues dans le dump : COPY public.migrations …)
awk '/^COPY public.migrations /{f=1;next} f&&/^\\\./{f=0} f{print $2}' $DUMP > $R/prod_migs.txt
wc -l $R/prod_migs.txt            # attendu : 187 (si le dump est en INSERT, adapter l'extraction)
for f in $(cat $R/prod_migs.txt); do cp database/migrations/$f.php $R/migs_prod/; done

# 2. Schéma niveau prod construit sur PG16
docker network create pgprod-net 2>/dev/null
docker rm -f pg16build pgprod96 2>/dev/null
docker run -d --name pg16build --network pgprod-net -e POSTGRES_PASSWORD=secret -e POSTGRES_USER=sc1fopa5058 -e POSTGRES_DB=prod postgres:16
docker run -d --name pgprod96 --network pgprod-net -e POSTGRES_PASSWORD=secret -e POSTGRES_USER=sc1fopa5058 -e POSTGRES_DB=prod postgres:9.6
sleep 10
docker run --rm --network pgprod-net -e DB_CONNECTION=pgsql -e DB_HOST=pg16build -e DB_DATABASE=prod \
  -e DB_USERNAME=sc1fopa5058 -e DB_PASSWORD=secret -e APP_ENV=production \
  -v "$PWD":/app -v $R:/r -w /app --entrypoint php pekegno-php \
  artisan migrate --force --path=/r/migs_prod --realpath
docker exec pg16build pg_dump -U sc1fopa5058 -d prod --schema-only --no-owner --no-privileges > $R/schema16.sql

# 3. Nettoyage 9.6 et chargement
sed -e '/^SET default_table_access_method/d' -e '/^SET transaction_timeout/d' \
    -e '/^    AS integer$/d' -e '/^    AS bigint$/d' -e '/^\\restrict/d' -e '/^\\unrestrict/d' \
    $R/schema16.sql > $R/schema96.sql
docker exec -i pgprod96 psql -q -U sc1fopa5058 -d prod -c "drop schema public cascade; create schema public;"
docker exec -i pgprod96 psql -q -v ON_ERROR_STOP=1 -U sc1fopa5058 -d prod < $R/schema96.sql

# 4. Données (sans déclencher les contraintes pendant le chargement)
# Si le dump contient aussi le schéma (CREATE TABLE…), n'en garder que les données
# (ou exporter « données seules » depuis phpPgAdmin).
( echo "SET session_replication_role = replica;"; cat $DUMP ) | \
  docker exec -i pgprod96 psql -q -v ON_ERROR_STOP=1 -U sc1fopa5058 -d prod
docker exec pgprod96 psql -U sc1fopa5058 -d prod -At -c "select count(*) from migrations"   # 187

# 5. Rôle applicatif + instantané « avant »
docker exec -i pgprod96 psql -q -U sc1fopa5058 -d prod -c "create role sc1fopa5058_sc1fopa5058 login password 'app'"
docker exec -i pgprod96 psql -q -U sc1fopa5058 -d prod < ../doc/deploy/fix-permissions.sql
docker exec pgprod96 pg_dump -U sc1fopa5058 -d prod -Fc > $R/prod_before.dump

# 6. LA répétition : migrations avec le rôle propriétaire, comme en prod
docker run --rm --network pgprod-net -e DB_CONNECTION=pgsql -e DB_HOST=pgprod96 -e DB_DATABASE=prod \
  -e DB_USERNAME=sc1fopa5058 -e DB_PASSWORD=secret -e APP_ENV=production -e CACHE_STORE=array \
  -v "$PWD":/app -w /app --entrypoint php pekegno-php artisan migrate --force
#   attendu : 44 lignes DONE, aucun FAIL
docker exec -i pgprod96 psql -q -U sc1fopa5058 -d prod < ../doc/deploy/fix-permissions.sql
docker exec -i pgprod96 psql -q -U sc1fopa5058 -d prod < ../doc/deploy/09_12/force-password-change.sql

# 7. L'utilisateur applicatif accède aux nouvelles tables
docker exec -i -e PGPASSWORD=app pgprod96 psql -h 127.0.0.1 -U sc1fopa5058_sc1fopa5058 -d prod -At \
  -c "select count(*) from exams" -c "select count(*) from incomes" -c "select count(*) from treasury_accounts"
```

Test fumée de l'API sur la copie (toutes les routes GET sans paramètre, aucune 500 attendue) :
```bash
E=(-e DB_CONNECTION=pgsql -e DB_HOST=pgprod96 -e DB_DATABASE=prod -e DB_USERNAME=sc1fopa5058_sc1fopa5058 \
   -e DB_PASSWORD=app -e APP_ENV=production -e APP_DEBUG=false -e CACHE_STORE=array -e MAIL_MAILER=log \
   -e LOG_CHANNEL=stderr -e SECURITY_ENFORCE_2FA=false)   # 2FA coupée UNIQUEMENT pour ce test local
docker rm -f smokeapi 2>/dev/null
docker run -d --name smokeapi --network pgprod-net -p 127.0.0.1:8099:8099 "${E[@]}" -v "$PWD":/app -w /app/public \
  --entrypoint php pekegno-php -S 0.0.0.0:8099 -t /app/public /app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
sleep 3
# l'inactivité supprime les jetons des comptes inactifs : rafraîchir last_activity_at
docker exec pgprod96 psql -q -U sc1fopa5058 -d prod -c "update users set last_activity_at=now() where email='admin@pekegno.com'"
TOK=$(docker run --rm --network pgprod-net "${E[@]}" -v "$PWD":/app -w /app --entrypoint php pekegno-php \
  artisan tinker --execute='echo App\Models\User::where("email","admin@pekegno.com")->first()->createToken("zz-smoke")->plainTextToken;' | tail -1)
for p in $(grep -oE "Route::get\('/[a-z/-]+'" routes/api.php | sed "s/Route::get('\///;s/'//" | grep -v "{" | sort -u); do
  c=$(curl -s -m 30 -o /tmp/r.json -w "%{http_code}" -H "Authorization: Bearer $TOK" -H "Accept: application/json" "http://127.0.0.1:8099/api/$p")
  [ "$c" -ge 500 ] && echo "$c /api/$p $(head -c 150 /tmp/r.json)"
done; echo fini
```
(Si `admin@pekegno.com` n'existe pas dans le dump, prendre l'e-mail d'un super-admin :
`select u.email from users u join roles r on r.id=u.role_id where r.name='super-admin'`.)
401/403 au lieu de 200 : jeton supprimé par l'inactivité ou 2FA → refaire `last_activity_at` et vérifier
`SECURITY_ENFORCE_2FA=false` dans le conteneur `smokeapi`.

Nettoyage : `docker rm -f pg16build pgprod96 smokeapi && docker network rm pgprod-net && rm -rf ~/rehearsal`
(le dossier contient des données réelles).

---

## 6. Étape 0 — la veille, sur le serveur (SSH)

1. **Rôle propriétaire** :
   ```bash
   psql -h 127.0.0.1 -U sc1fopa5058 -d sc1fopa5058_pekegno -c "select count(*) from migrations"
   ```
   Mot de passe : celui de phpPgAdmin, tapé à l'invite. Attendu : `187`.
   **Refusé → on ne déploie pas.** Plan B : générer depuis un dump frais un fichier SQL des 44 migrations
   (`php artisan migrate --pretend` sur la copie de répétition donne le SQL), le vérifier sur le 9.6
   de répétition, puis l'importer via phpPgAdmin (onglet Importer, qui tourne en propriétaire) et
   ajouter les 44 lignes dans `migrations` (batch 15).
2. **SMTP** : copier `doc/deploy/mail-test.php` dans `~/repositories/pekegno/backend/public/`, ouvrir
   `https://api.plateforme.pekegnogroup.com/mail-test.php` → l'e-mail de test arrive ; **supprimer le
   fichier** aussitôt. Échec → section P8 de §4 et §3.8 de `doc/deploy/README.md`.
3. `php -m | grep -i -E "gd|zip"` → `gd` présent.
4. Vérifier le cron dans cPanel → Tâches Cron :
   `* * * * * cd /home/sc1fopa5058/repositories/pekegno/backend && php artisan schedule:run >> /dev/null 2>&1`
   (le chemin doit pointer vers `pekegno`, pas `pekegno_test`).

---

## 7. Jour J (heure creuse, ~30-45 min) — guider Mike étape par étape

**1. Sauvegardes** (rien n'est modifié avant que les trois existent)
- Base : phpPgAdmin → `sc1fopa5058_pekegno` → **Exporter** (structure + données) → fichier gardé en local.
  Alternative SSH : `pg_dump -h 127.0.0.1 -U sc1fopa5058 -d sc1fopa5058_pekegno -Fc > ~/backup_prod_$(date +%F_%H%M).dump`
- Code : `cd ~/repositories/pekegno && git rev-parse HEAD` → noter le hash (attendu `68f4d19f…`).
- Admin : Gestionnaire de fichiers → `/plateforme.pekegnogroup.com` → tout compresser → télécharger.
  Idem `/public.pekegnogroup.com`.

**2. Maintenance**
```bash
cd ~/repositories/pekegno/backend && php artisan down
```
(L'API répond 503 ; l'admin affiche des erreurs de chargement, c'est voulu.)

**3. Code**
```bash
cd ~/repositories/pekegno && git status          # doit être propre ; sinon montrer le résultat avant d'aller plus loin
git fetch origin && git checkout master && git pull --ff-only origin master
git log -1 --oneline                             # = dernier commit de corrections
cd backend && composer install --no-dev --optimize-autoloader
```

**4. Base** — migrations avec le rôle propriétaire (variables pour cette commande seulement) :
```bash
php artisan config:clear
DB_USERNAME=sc1fopa5058 DB_PASSWORD='<mot de passe phpPgAdmin, tapé par Mike>' php artisan migrate --force
php artisan migrate:status | tail -50     # les 44 en « Ran », dernière : 2026_12_22_000004_add_income_permissions
```
Une migration en FAIL : **ne rien relancer à l'aveugle**. Lire l'erreur (section 10). Les migrations
précédentes de la même exécution sont déjà appliquées (PostgreSQL : chaque migration est dans sa propre
transaction, celle qui a échoué est annulée). Après correction, `migrate --force` reprend où il s'est arrêté.

Puis phpPgAdmin → base `sc1fopa5058_pekegno` → **Importer** :
1. `doc/deploy/09_12/fix-permissions.sql`
2. `doc/deploy/09_12/force-password-change.sql`
Contrôle (boîte SQL, un SELECT passe) : `SELECT count(*) FROM users WHERE is_password_change_required AND deleted_at IS NULL;`

**5. `.env` de production** (`~/repositories/pekegno/backend/.env`) — ajouter / vérifier :
```
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.plateforme.pekegnogroup.com
FRONTEND_URL=https://plateforme.pekegnogroup.com
CLIENT_FRONTEND_URL=https://public.pekegnogroup.com
CLIENT_EMAILS_ENABLED=false
```
Ne PAS ajouter `SECURITY_ENFORCE_2FA` (absent = 2FA imposée). `MAIL_*` : ceux validés à l'étape 0.
`DB_USERNAME` reste l'utilisateur applicatif `sc1fopa5058_sc1fopa5058`.

**6. Caches**
```bash
php artisan optimize:clear && php artisan storage:link
ls bootstrap/cache/        # seulement packages.php et services.php
```
puis **OPcache** via `reset-opcache.php` (P5), fichier supprimé ensuite.

**7. Frontends** (Gestionnaire de fichiers, « Afficher les fichiers cachés » coché)
- `/plateforme.pekegnogroup.com` : uploader `frontend-dist.zip`, **extraire en écrasant** (ne pas vider :
  les anciens `assets/` servent aux onglets déjà ouverts), supprimer le zip.
- `/public.pekegnogroup.com` : **vider** le dossier, uploader `frontend-client-dist.zip`, extraire,
  vérifier `.htaccess`, supprimer le zip.

**8. Remise en ligne et contrôles** (avec le compte de Mike)
```bash
php artisan up
php artisan schedule:list      # les tâches du §1 apparaissent
```
- `https://plateforme.pekegnogroup.com` : connexion → **nouveau mot de passe** → **code 2FA par e-mail**
  → tableau de bord.
- Factures : liste, une facture → Imprimer (PDF).
- Trésorerie / Caisses du jour s'ouvrent ; Entrées ; Dépenses.
- Académie : une session → Admissions s'ouvre ; Examens s'ouvre.
- Pays → espace du pays → **Paramètres → Signature & cachet** : saisir cachet, signature, RCCM, signataire
  **pour chaque pays** (Cameroun, Côte d'Ivoire…). Un champ vide reprend la valeur du groupe.
- `https://public.pekegnogroup.com` : arrive sur « Vérifier un certificat » ; `/panier` redirige dessus
  (mode `prod`). Chercher un numéro de certificat existant → trouvé.
- Navigation privée pour éviter les vieux caches navigateur.
- `tail -50 storage/logs/laravel.log` : pas de nouvelle erreur.

**Après** : prévenir le personnel (nouveau mot de passe + code par e-mail à la prochaine connexion).

---

## 8. Ce que les utilisateurs verront

- Tout le personnel : changement de mot de passe obligatoire.
- 15 comptes sensibles : activation de la 2FA par e-mail.
- Caissière : plus de catégories comptables, d'écritures comptables ni de suppression de clients ;
  gagne la trésorerie et la saisie d'**entrées** (soumises à validation).
- Nouveautés : trésorerie et caisses, certificats (procédure : pas d'admission sans présence ; certificat
  seulement si admis, formation soldée et terminée ; identité par pays), examens QCM, retours de session,
  fiche utilisateur (ventes, commissions, factures), journal d'activité complet, rôle `directeur`.
- Première nuit : statuts académie mis à jour, créances échues notifiées au personnel, prestations expirées.
- Aucun e-mail aux clients.

---

## 9. Questions fréquentes de Mike (réponses validées)

- *« Les métriques faussées seront-elles corrigées ? »* Oui pour tout ce qui est calculé à la volée
  (tableau de bord, CA, classements, rapports) — immédiatement, sur tout l'historique. Des rattrapages
  corrigent les catégories des lignes de facture et les dates de validation des paiements. Les
  commissions déjà enregistrées ne sont pas recalculées.
- *« Et les certificats délivrés sur le site de test ? »* Leur QR pointe vers la prod où ils
  n'existent pas → « introuvable », c'est normal.
- *« Je dois relancer composer ? »* Oui à l'étape 3 (`composer.lock` a changé depuis la prod).
- *« Je peux déployer sans la répétition ? »* Possible (les 37 ont été répétées), mais les 7 nouvelles ne
  l'ont pas été : la répétition de §5.4 prend ~15 min et élimine le risque.

---

## 10. Dépannage (symptôme → cause → remède)

| Symptôme | Cause probable | Remède |
|---|---|---|
| `must be owner of table …` pendant `migrate` | lancé avec l'utilisateur applicatif | relancer avec `DB_USERNAME=sc1fopa5058 DB_PASSWORD='…'` |
| `password authentication failed for user "sc1fopa5058"` | mauvais mot de passe propriétaire | Mike le vérifie dans cPanel → Bases PostgreSQL ; sinon plan B (§6.1) |
| `syntax error at or near "AS"` / `"GENERATED"` / `identity` | SQL PG10+ dans une migration | réécrire la migration en `DB::statement` 9.6, la tester sur `postgres:9.6`, commit, pull, relancer |
| `SQLSTATE[42501] insufficient privilege` dans l'appli | droits manquants sur les nouvelles tables/séquences | importer `fix-permissions.sql` |
| `relation "xxx" already exists` | migration déjà partiellement appliquée à la main | vérifier `migrations` ; ne pas supprimer de table sans sauvegarde ; insérer la ligne de migration si la table est complète |
| 404 « route could not be found » | cache de routes ou OPcache | `optimize:clear` + OPcache (P5, P6) |
| Comportement inchangé après pull | OPcache | P5 |
| Erreur 500 partout | `.env` cassé, `vendor` incomplet, droits `storage/` | `tail -100 storage/logs/laravel.log` ; `composer install` ; `chmod -R ug+rw storage bootstrap/cache` |
| Page blanche / « Failed to fetch dynamically imported module » | vieux `index.html` en cache ou zip incomplet | navigation privée ; réextraire le zip ; vérifier `.htaccess` |
| 404 en rafraîchissant une page de l'admin | `.htaccess` absent | réextraire avec fichiers cachés affichés |
| L'admin appelle `api.test…` | mauvais zip (build test) | reconstruire (§5.2), vérifier avec `grep` |
| Code 2FA jamais reçu | SMTP | `mail-test.php` ; spams ; P8. Dépannage temporaire possible : `SECURITY_ENFORCE_2FA=false` dans `.env` + `config:clear` + OPcache — **à retirer dès que le SMTP marche** et à décider par Mike |
| Déconnexion immédiate après connexion | horloge / inactivité, ou plusieurs sessions (`EnsureSingleSession`) | se reconnecter ; vérifier `last_activity_at` |
| Listes (rôles, pays) pas à jour | cache des réponses | `php artisan cache:clear` |
| Erreur CORS intermittente sur un POST | Tiger Protect (P9) | réessayer ; support o2switch |
| Images/cachets en 404 | `storage:link` manquant | `php artisan storage:link` |
| Certificat PDF sans cachet | `gd` absent ou identité du pays vide | `php -m` ; Paramètres → Signature & cachet |
| `php artisan down` bloque même Mike | normal ; si besoin d'accès pendant la maintenance : `php artisan down --secret="un-mot"` puis ouvrir `https://api…/un-mot` | — |

---

## 11. Retour arrière (si l'étape 8 échoue et qu'aucun correctif rapide n'est sûr)

1. `cd ~/repositories/pekegno/backend && php artisan down`
2. Code : `cd ~/repositories/pekegno && git checkout <hash noté à l'étape 1>` puis
   `cd backend && composer install --no-dev --optimize-autoloader`.
3. Base : phpPgAdmin → supprimer puis recréer le schéma `public` → **Importer** la sauvegarde de l'étape 1
   → importer `doc/deploy/fix-permissions.sql`.
   (Avec la sauvegarde `-Fc` : `pg_restore -h 127.0.0.1 -U sc1fopa5058 -d sc1fopa5058_pekegno --clean --no-owner ~/backup_prod_….dump` puis `fix-permissions.sql`.)
   Tout ce qui a été saisi depuis la mise à jour est perdu.
4. Remettre l'ancien contenu de `/plateforme.pekegnogroup.com` et `/public.pekegnogroup.com`.
5. `php artisan optimize:clear`, OPcache, `php artisan up`.
6. Le serveur est alors en « HEAD détaché » : avant le prochain déploiement, `git checkout master`.

---

## 12. Après le déploiement

- Saisir l'identité de chaque pays (Signature & cachet).
- Le lendemain matin : vérifier `storage/logs/laravel.log` (tâches de la nuit), quelques comptes
  caissiers, une clôture de caisse.
- Mettre à jour `doc/deploy/README.md` (§1 « État de la production » : architecture actuelle,
  API sur `api.plateforme.pekegnogroup.com`, dernière migration `2026_12_22_000004`).
- Nettoyer les conteneurs de répétition et les dumps locaux.
- Le site de TEST continue sur `corrections` (`~/repositories/pekegno_test`, base `sc1fopa5058_pekegno_test`).
  Prochains déploiements prod : même schéma — test d'abord, puis `corrections` → `master` en avance rapide,
  migrations en rôle propriétaire, `fix-permissions.sql`, caches, OPcache, zips.

---

## 13. Références dans le dépôt

| Fichier | Contenu |
|---|---|
| `doc/deploy/09_12/README.md` | procédure de mise en production d'origine (09/12) |
| `doc/deploy/09_12/force-password-change.sql` | changement de mot de passe forcé (personnel ; clients et `vendeur@pekegno.local` exclus), rejouable |
| `doc/deploy/09_12/fix-permissions.sql` | droits de l'utilisateur applicatif, rejouable |
| `doc/deploy/README.md` | contexte o2switch historique, pièges détaillés (§3), SMTP pas à pas (§3.8) — attention, son §1 « Architecture » est ancien (API autrefois sur `pekegnogroup.com`) |
| `doc/deploy/reset-opcache.php`, `mail-test.php`, `setup-storage-link.php` | scripts one-shot : upload → visite → **suppression** |
| `doc/deploy/test/*/README.md` | historique des déploiements du site de test |
| `frontend_client/deploy/build.sh` | build du site public (modes `test`, `prod`, `prod-complet`, `learner`) |
| `CLAUDE.md` | tests, échecs connus, PG 9.6, tâches planifiées |
| `backend/routes/console.php` | planification |
| `backend/config/security.php`, `config/mail.php` | 2FA imposée, e-mails clients |
