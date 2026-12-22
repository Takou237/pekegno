# Déploiement du site de TEST — 01/12/2026 (certificats de formation)

Branche `corrections`, par-dessus le déploiement du 17/11 (`test/17_11`).
Procédures générales et pièges o2switch : `doc/deploy/README.md`.

## Ce qui change

Retour client du 01/12, partie « Certificats » :

- **Admission** : s'inscrire ne suffit plus. Dans chaque session, le formateur (ou un
  responsable) coche les admis, **ou** applique un critère de présence (ex. 70 % des
  séances et plus = admis). Écran « Admissions & certificats » : liste des inscrits avec
  leurs présences (3 / 4), taux, statut, certificat.
- **Délivrance** des certificats des admis en un clic (numéro `PEK-2026-00001`),
  **validité 3 ans**, taux de présence retenu. Un non-admis est refusé.
- **PDF A4 paysage** (fond bleu/or, logo, RCCM, nom, formation, période, numéro,
  dates, **QR code**, signature + cachet du groupe) : un certificat seul, ou **tous les
  certificats d'une session dans un seul PDF** (un par page) → téléchargement ou impression.
- **Vérification publique** sur le **site client** : `/verifier-certificat` (recherche
  par nom ou référence) et `/verifier-certificat/<numéro>` (cible du QR code). Statut
  Valide / Expiré / Révoqué, fiche imprimable.
- **Réglages → Signature & cachet** : RCCM, titre et nom du signataire, signature (PDG du
  groupe) et cachet en PNG sans fond.
- Le chef de département reçoit `certificats.creer` / `certificats.modifier`.
- Correctif : la révocation d'un certificat renvoyait une erreur (paramètre mal nommé).

| Partie | Action |
|---|---|
| Code backend | `git pull origin corrections` |
| `vendor/` | **CHANGÉ** : nouvelle librairie `bacon/bacon-qr-code` (+ `dasprid/enum`) → `composer install --no-dev --optimize-autoloader` |
| Base | 1 migration (`2026_12_01_000001`) → `php artisan migrate --force` (ajouts de colonnes uniquement) |
| `.env` | **ajouter** `CLIENT_FRONTEND_URL=<adresse du site client>` (QR code + CORS) |
| Frontend admin | `frontend-dist.zip` (API `https://api.test.pekegnogroup.com/api`) |
| Frontend client | `frontend-client-dist.zip` (même API, `.htaccess` inclus) — **nouveau site à héberger** |

## Étapes (terminal SSH)

```bash
cd ~/repositories/pekegno_test
git pull origin corrections

cd backend
composer install --no-dev --optimize-autoloader   # nouvelle dépendance QR code
ls vendor/bacon/bacon-qr-code >/dev/null && echo "QR OK"

php artisan migrate --force      # applique 2026_12_01_000001
php artisan cache:clear          # OBLIGATOIRE après une migration
php artisan config:clear && php artisan route:clear
php artisan migrate:status | tail -2
```

Sans composer sur le serveur : construire `vendor/` en local (procédure §4 du README
général, image `pekegno-php-gd-test` car PhpSpreadsheet exige l'extension GD) et
l'uploader.

Si `migrate --force` échoue : importer `migration-2026-12-01.sql` (ce dossier) via
phpPgAdmin → onglet **Importer**, puis `php artisan cache:clear`. Fichier validé
deux fois de suite sur PostgreSQL 9.6 (rejouable).

Le dossier `storage/fonts` doit être accessible en écriture (cache des polices du PDF,
créé automatiquement au premier certificat).

## `.env` du backend de test

```
CLIENT_FRONTEND_URL=https://public.pekegnogroup.com
```

Cette adresse sert à deux choses : elle est **imprimée dans le QR code** de chaque
certificat, et elle est **autorisée par CORS** (`config/cors.php`). Puis
`php artisan config:clear` et vider l'OPcache.

⚠️ Les certificats délivrés gardent l'adresse en vigueur au moment du PDF : choisir
l'adresse définitive avant de délivrer de vrais certificats (le PDF est régénéré à
chaque téléchargement, donc un changement d'adresse s'applique aux PDF suivants).

## Frontends

- Admin : `frontend-dist.zip` → `/test.pekegnogroup.com`, extraire en écrasant.
- Client : sous-domaine **`public.pekegnogroup.com`** (racine `/public.pekegnogroup.com`, créé
  le 02/12). Y téléverser `frontend-client-dist.zip`, l'extraire **à la racine** du dossier,
  vérifier que `.htaccess` est présent (fichiers cachés), puis cPanel → **SSL/TLS Status** →
  cocher `public.pekegnogroup.com` → **Run AutoSSL**. Le `.htaccess` est indispensable :
  sans lui, le lien du QR (`/verifier-certificat/PEK-…`) donne une erreur 404.
- Ce build appelle l'API **de test** (`api.test.pekegnogroup.com`), car les certificats
  n'existent que sur `corrections`. Le jour où `corrections` part en production, il faudra
  reconstruire le site client avec `VITE_API_URL=https://api.plateforme.pekegnogroup.com/api`
  et mettre `CLIENT_FRONTEND_URL=https://public.pekegnogroup.com` dans le `.env` de la prod.
- Test rapide : `https://public.pekegnogroup.com/verifier-certificat` doit afficher la page de
  recherche ; une recherche qui renvoie « Erreur réseau » signale presque toujours un
  `CLIENT_FRONTEND_URL` absent du `.env` de test (CORS) ou un `config:clear` oublié.

## Contrôles après déploiement

1. Réglages → **Signature & cachet** : téléverser signature et cachet (PNG transparents),
   RCCM, nom du signataire → Enregistrer.
2. Academy → Sessions → icône 🏅 (ou feuille de présence → « Admissions & certificats ») :
   « Admettre ceux à 70 % et plus », puis « Délivrer les certificats ».
3. « Télécharger tous (PDF) » : un certificat par page, QR, signature, cachet.
4. Scanner le QR avec un téléphone → la fiche du site client s'ouvre, statut **Valide**.
5. Sur le site client, rechercher le nom de l'apprenant → la fiche apparaît.
6. Révoquer un certificat → le QR affiche **Révoqué** et le motif.
