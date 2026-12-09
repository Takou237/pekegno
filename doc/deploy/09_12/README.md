# Mise en PRODUCTION de `corrections` — 09/12/2026

`master` ← `corrections` (avance rapide, 135+ commits, aucun conflit). Base de production :
`sc1fopa5058_pekegno` (PostgreSQL 9.6), arrêtée à la migration `2026_11_04_000001` → **37 migrations**.

## Répétition faite le 09/12 (copie 9.6 de la prod, dump du 09/12)

- Les 37 migrations passent avec le **rôle propriétaire des tables** (`sc1fopa5058`, celui de phpPgAdmin)
  — un correctif était nécessaire (`2026_11_13_000006`, `->change()` → SQL 9.6, commit `361941b2`).
- L'utilisateur de l'application (`sc1fopa5058_sc1fopa5058`) lit et écrit dans les nouvelles tables.
- **140 écrans de l'API** (toutes les routes GET sans paramètre) répondent sans erreur sur les données réelles.
- `commissions:recalculate` : 0 commission rétroactive (aucun profil vendeur en prod).

## Décisions (09/12)

| Sujet | Décision |
|---|---|
| Commission des 13 employés | **10 %** sur leurs prochaines ventes (migration) |
| 3 services cachés | **publiés** (migration) — sans effet visible : le site public n'a pas de catalogue |
| Mot de passe | **tout le personnel** le change à la prochaine connexion (`force-password-change.sql`) |
| E-mails aux clients | **aucun** : `CLIENT_EMAILS_ENABLED=false` |
| Site public | `public.pekegnogroup.com` = **vérification des certificats uniquement**, base de production. Plus de site public de test |

## Ce que les utilisateurs verront

- **15 comptes** (super-admins, DG, caissiers, comptable, chefs) : nouveau mot de passe puis **double
  authentification par e-mail** à la prochaine connexion → le SMTP de la prod doit fonctionner (étape 0).
- Caissière : perd catégories comptables, écritures comptables et suppression de clients ; gagne la trésorerie.
- Nouveau : trésorerie et caisses (22 créées), certificats, fiche utilisateur, journal d'activité complet…
- Première nuit (cron déjà en place) : ~34 sessions mises à jour, ~102 inscriptions « terminées »,
  créances échues notifiées (au personnel), prestations expirées.

## Contenu

| Fichier | Usage |
|---|---|
| `frontend-dist.zip` | Admin, `VITE_API_URL=https://api.plateforme.pekegnogroup.com/api`, `.htaccess` inclus → `/plateforme.pekegnogroup.com` |
| `frontend-client-dist.zip` | Site public **certificats seulement**, API de production → `/public.pekegnogroup.com` |
| `force-password-change.sql` | P5, après les migrations (rejouable) |
| `fix-permissions.sql` | Droits de l'utilisateur applicatif sur les tables créées par les migrations (rejouable) |

## Étape 0 — la veille

1. **Mot de passe du rôle propriétaire** `sc1fopa5058` (celui qui ouvre phpPgAdmin). Tester en SSH :
   `psql -h 127.0.0.1 -U sc1fopa5058 -d sc1fopa5058_pekegno -c "select count(*) from migrations"` → `187`.
   S'il est refusé : **ne pas déployer**, me prévenir (plan B : fichier SQL généré depuis un dump frais).
2. **SMTP de production** : copier `doc/deploy/mail-test.php` dans `backend/public/`, ouvrir
   `https://api.plateforme.pekegnogroup.com/mail-test.php` → l'e-mail arrive sur `MAIL_FROM_ADDRESS` ;
   **supprimer le fichier** aussitôt.
3. `php -m | grep -i -E "gd|zip"` → `gd` présent (cachet et signature sur les certificats PDF).
4. (Recommandé) M'envoyer un dump frais : je rejoue la répétition dessus.

## Jour J (heure creuse, ~30 min)

**1. Sauvegardes** (rien n'est modifié avant que les trois existent)
- Base : phpPgAdmin → `sc1fopa5058_pekegno` → **Exporter** (structure + données) → garder le fichier.
- Code : noter le commit actuel : `cd ~/repositories/pekegno && git rev-parse HEAD`.
- Admin : télécharger le contenu actuel de `/plateforme.pekegnogroup.com` (zip) depuis le Gestionnaire de fichiers.

**2. Maintenance**
```bash
cd ~/repositories/pekegno/backend && php artisan down
```

**3. Code**
```bash
cd ~/repositories/pekegno && git fetch origin && git checkout master && git pull --ff-only origin master
cd backend && composer install --no-dev --optimize-autoloader
```

**4. Base** — migrations avec le rôle propriétaire (variables pour cette commande seulement) :
```bash
php artisan config:clear
DB_USERNAME=sc1fopa5058 DB_PASSWORD='<mot de passe phpPgAdmin>' php artisan migrate --force
php artisan migrate:status | tail -40      # les 37 en « Ran », dernière : 2026_12_02_000005
```
Puis phpPgAdmin → **Importer** : `fix-permissions.sql`, puis `force-password-change.sql`.
> Ne jamais coller ces fichiers dans la boîte SQL (piège §3.2 du README général) : onglet Importer.

**5. `.env` de production** (`~/repositories/pekegno/backend/.env`) — ajouter / vérifier :
```
CLIENT_FRONTEND_URL=https://public.pekegnogroup.com
CLIENT_EMAILS_ENABLED=false
```
(`SECURITY_ENFORCE_2FA` : ne pas le mettre → 2FA imposée. `MAIL_*` : ceux testés à l'étape 0.)

**6. Caches**
```bash
php artisan optimize:clear && php artisan storage:link
```
puis vider l'OPcache (`reset-opcache.php`, README général §3.4).

**7. Frontends** (Gestionnaire de fichiers, fichiers cachés affichés)
- `/plateforme.pekegnogroup.com` : extraire `frontend-dist.zip` en écrasant.
- `/public.pekegnogroup.com` : **vider** puis extraire `frontend-client-dist.zip` (`.htaccess` inclus).

**8. Remise en ligne et contrôles** (5 min, avec ton compte)
```bash
php artisan up
```
- `https://plateforme.pekegnogroup.com` : connexion → nouveau mot de passe → 2FA par e-mail → tableau de bord.
- Factures : la liste s'ouvre, une facture → Imprimer (PDF).
- Trésorerie / Caisses du jour s'ouvrent.
- Pays → espace du pays → Paramètres → Signature & cachet : saisir cachet, signature, RCCM, signataire.
- `https://public.pekegnogroup.com` → arrive sur « Vérifier un certificat » ; `/panier` renvoie aussi dessus.
- `php artisan schedule:list` : les tâches apparaissent (le cron existant suffit).

## Retour arrière (si l'étape 8 échoue)

1. `php artisan down`
2. Code : `cd ~/repositories/pekegno && git checkout <commit noté à l'étape 1>` puis `composer install --no-dev`.
3. Base : phpPgAdmin → supprimer et recréer le schéma `public`, **Importer** la sauvegarde de l'étape 1,
   puis `../fix-permissions.sql`. (Ce qui a été saisi depuis la mise à jour est perdu.)
4. Remettre l'ancien contenu de `/plateforme.pekegnogroup.com` ; `php artisan optimize:clear`, OPcache, `php artisan up`.
