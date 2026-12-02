# Déployer le site client sur `public.pekegnogroup.com`

Site public de Pekegno (catalogue, compte client) et **vérification des certificats** :
`https://public.pekegnogroup.com/verifier-certificat` (recherche par nom ou référence) et
`https://public.pekegnogroup.com/verifier-certificat/PEK-2026-00001` (lien du QR code).

| Fichier | Rôle |
|---|---|
| `frontend-client-dist.zip` | Site prêt à téléverser, construit pour l'API **de test** (`https://api.test.pekegnogroup.com/api`), `.htaccess` inclus |
| `build.sh` | Reconstruire le zip : `deploy/build.sh test` ou `deploy/build.sh prod` |

## ⚠️ À savoir avant tout

**L'adresse de l'API est figée dans le site au moment du build.** Un fichier `.env` ou une
variable (`PUBLIC_URL`…) sur le serveur ne change rien : le site est fait de fichiers statiques.
Un build fait sans `VITE_API_URL` appelle `https://public.pekegnogroup.com/api`, où il n'y a pas
de backend, et rien ne se charge. C'était le cas du build `dist2` mis en ligne le 02/12.
`build.sh` refuse désormais de produire un zip dans ce cas.

Trois choses doivent être en place, **côté backend et côté site** :

| # | Où | Quoi |
|---|---|---|
| 1 | Backend de test (`~/repositories/pekegno_test`) | Code de `corrections` à jour (certificats) + migration + caches vidés |
| 2 | `.env` du backend de test | `CLIENT_FRONTEND_URL=https://public.pekegnogroup.com` (autorise le site : CORS ; adresse imprimée dans le QR) |
| 3 | Dossier `/public.pekegnogroup.com` | Contenu de `frontend-client-dist.zip`, **avec** son `.htaccess` |

## 1. Backend de test (SSH)

```bash
cd ~/repositories/pekegno_test
git pull origin corrections
git log -1 --oneline                 # doit être le dernier commit de corrections

cd backend
composer install --no-dev --optimize-autoloader    # librairie QR code ajoutée le 01/12
php artisan migrate --force                        # 2026_12_01_000001 (certificats)
```

Puis éditer `backend/.env` (gestionnaire de fichiers ou `nano .env`). **Le nom exact compte** :
c'est `CLIENT_FRONTEND_URL`, pas `PUBLIC_URL`.

```
CLIENT_FRONTEND_URL=https://public.pekegnogroup.com
```

```bash
php artisan config:clear && php artisan route:clear && php artisan cache:clear
```

Puis **vider l'OPcache** (README général §3.4) : téléverser `doc/deploy/reset-opcache.php` dans
`backend/public/`, ouvrir `https://api.test.pekegnogroup.com/reset-opcache.php`, puis **supprimer le fichier**.

**Contrôles** : depuis n'importe quel terminal (ou en ouvrant l'adresse dans le navigateur) :

```bash
# doit répondre {"data":[]} (ou des certificats), PAS « route could not be found »
curl "https://api.test.pekegnogroup.com/api/public/certificates/search?q=abcd"

# doit afficher : access-control-allow-origin: https://public.pekegnogroup.com
curl -sI -H "Origin: https://public.pekegnogroup.com" \
  "https://api.test.pekegnogroup.com/api/public/certificates/search?q=abcd" | grep -i allow-origin
```

| Symptôme | Cause | Correction |
|---|---|---|
| Formations / produits / services **vides** sur le site (pays et packages OK) | éléments non marqués « visible sur le site public » | importer `doc/deploy/test/02_12/migration-2026-12-02-catalogue-public.sql`, puis `cache:clear` (cache de 10 min) |
| `route ... could not be found` | code pas à jour, ou cache de routes / OPcache | `git pull`, `route:clear`, OPcache |
| `allow-origin: https://test.pekegnogroup.com` | `CLIENT_FRONTEND_URL` absent, mal nommé, ou config en cache | corriger le `.env`, `config:clear`, OPcache |
| Erreur 500 sur les certificats | migration non passée ou `vendor/` sans la librairie QR | `migrate --force`, `composer install` |

## 2. Site client (cPanel)

1. **Gestionnaire de fichiers** → dossier `/public.pekegnogroup.com`.
2. **Supprimer l'ancien contenu** (anciens `index.html` et `assets/` du build `dist2`).
3. Paramètres (en haut à droite) → cocher **« Afficher les fichiers cachés »**, sinon le
   `.htaccess` est invisible.
4. **Téléverser** `frontend-client-dist.zip`, clic droit → **Extraire** dans
   `/public.pekegnogroup.com` (les fichiers doivent être à la racine du dossier, pas dans un sous-dossier).
5. Vérifier la présence de `index.html`, `assets/` et **`.htaccess`**, puis supprimer le zip.
6. **SSL** : cPanel → *SSL/TLS Status* → cocher `public.pekegnogroup.com` → **Run AutoSSL** (si pas déjà fait).

**Contrôles** (Ctrl+Maj+R pour vider le cache du navigateur) :

- `https://public.pekegnogroup.com/verifier-certificat` affiche la page de recherche.
- `https://public.pekegnogroup.com/verifier-certificat/PEK-2026-00001` affiche une fiche ou
  « certificat introuvable », mais **jamais une page 404 d'o2switch**. Une 404 signifie que le
  `.htaccess` manque (étape 3).
- F12 → onglet **Réseau** → lancer une recherche : l'appel part vers
  `https://api.test.pekegnogroup.com/api/public/certificates/search` avec une réponse 200.
  S'il part vers `public.pekegnogroup.com/api/...`, c'est un mauvais build : reprendre le zip de ce dossier.

## 3. Reconstruire le zip (quand le code client change)

Depuis `frontend_client/` sur la machine de dev :

```bash
npm install            # première fois seulement
deploy/build.sh test   # API de test  -> deploy/frontend-client-dist.zip
deploy/build.sh prod   # API de production (le jour où corrections passe en production)
```

Le script vérifie que le `.htaccess` est présent et que l'adresse de l'API est bien celle attendue.

## 4. Passage en production (plus tard)

Quand `corrections` sera fusionné dans `master` :

1. `deploy/build.sh prod` et téléverser le zip.
2. Dans le `.env` de la **prod** : `CLIENT_FRONTEND_URL=https://public.pekegnogroup.com`.
3. `config:clear`, puis OPcache.

Les QR codes déjà imprimés restent valables (même adresse `public.pekegnogroup.com`). Seul le
backend interrogé change : les certificats délivrés sur le site de test n'existent pas en production.
