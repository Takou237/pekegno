# Déploiement du site de TEST — 03/12/2026

Branche `corrections`, par-dessus `01_12` (certificats). Ce kit **contient aussi tout `02_12`** :
qu'il ait été appliqué ou non, suivre ces étapes suffit.

## Ce qui change (depuis le 01/12)

- **02/12 (Mike)** : catalogue visible sur le site client, admission mixte, P8, P9, P10, P11, P12, P15, P17, P19,
  P22, P23, P1 (détail : `../02_12/README.md`).
- **02/12 (Takou)** : P3 mot de passe initial, P5, P6 2FA, P7, P13, P14 commission des employés 10 %,
  P4 vendeur général « Vendeur PEKEGNO », P16, P18, P20 (rôles attribuables par le DG).
- **03/12 (recette)** :
  - 2FA imposée aussi aux chefs d'agence et de département ;
  - menu réduit pour un compte qui n'a pas encore activé la 2FA ou changé son mot de passe ;
  - un commercial peut vendre à n'importe quel client ;
  - les téléphones collés (espaces insécables) sont acceptés ;
  - les réglages vides ne plantent plus (F0) ;
  - le bouton « Primes du mois » est retiré : le calcul passe par une tâche planifiée le 1er du mois à 5 h ;
  - **fiche utilisateur** : clic sur un nom dans Utilisateurs → tout l'historique (ou une période), services vendus,
    évolution mensuelle, ventes, factures saisies et commissions paginées par 10, lien vers la fiche commerciale.

| Partie | Action |
|---|---|
| Code backend | `git pull origin corrections` |
| `vendor/` | inchangé depuis le 01/12 (pas de `composer install`) |
| Base | **1 fichier** : `migration-2026-12-03.sql` via phpPgAdmin → Importer |
| `.env` de test | **à vérifier avant tout** : 2FA et e-mails (voir étape 0) |
| Frontend admin | `frontend-dist.zip` (ce dossier) → `/test.pekegnogroup.com` |
| Site client | inchangé depuis le 02/12 : ne redéployer `frontend_client/deploy/frontend-client-dist.zip` que s'il ne l'a pas été |

## Étapes

0. **`.env` de test — 2FA par e-mail.** La 2FA est désormais **activée par défaut** (P6) pour super-admin,
   DG, directeur, comptable, caissier, chefs d'agence et de département : le code arrive **par e-mail**.
   Avec `MAIL_MAILER=log` (valeur de `env-test.example`), les codes ne partent pas et ces comptes ne
   peuvent plus se connecter. Choisir :
   - **recommandé** : mettre dans le `.env` de test le même SMTP que la production (`MAIL_MAILER=smtp`,
     `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`) et
     **garder `CLIENT_EMAILS_ENABLED=false`** (pas de mails aux clients depuis le test) ;
   - ou, pour tester sans 2FA : `SECURITY_ENFORCE_2FA=false`.
1. SSH : `cd ~/repositories/pekegno_test && git pull origin corrections`
2. phpPgAdmin → base `sc1fopa5058_pekegno_test` → **Importer** → `migration-2026-12-03.sql`.
   Rejouable : il ne refait rien de ce qui a déjà été importé depuis `02_12`. Validé 2 fois de suite
   sur PostgreSQL 9.6.
   Contrôle : `SELECT migration FROM migrations WHERE migration LIKE '2026_12_02%';` → **5 lignes**.
3. *(Facultatif, P5 de Takou)* `../02_12/force-password-change.sql` : **tout le personnel** devra changer
   son mot de passe à la prochaine connexion. À n'importer que si c'est voulu sur le test.
4. SSH, dans `backend/` :
   `php artisan cache:clear && php artisan config:clear && php artisan route:clear`
   (**obligatoire** : rôles, pays et catalogue sont en cache jusqu'à 1 h), puis vider l'OPcache
   (`reset-opcache.php`, README général §3.4).
   Si les signatures et cachets envoyés ne s'affichent pas : `php artisan storage:link`
   (ou `deploy-test.php?…&run=1`).
5. Admin : extraire `frontend-dist.zip` dans `/test.pekegnogroup.com` en écrasant (fichiers cachés
   affichés : `.htaccess` inclus).

## Tâches planifiées

Le cron de `02_12` reste le même (une seule ligne, toutes les minutes) :

```
cd /home/sc1fopa5058/repositories/pekegno_test/backend && php artisan schedule:run >> /dev/null 2>&1
```

Il lance désormais aussi `commissions:compute-period` le 1er de chaque mois à 5 h (primes du mois
précédent). Liste : `php artisan schedule:list`.

## Contrôles

```bash
curl -s https://api.test.pekegnogroup.com/api/public/countries | head -c 120
```

- Connexion avec un compte caissier ou chef : le code 2FA arrive par e-mail ; tant que la 2FA n'est pas
  activée, le menu ne montre que « Sécurisez votre compte ».
- Réglages → Signature & cachet : enregistrer avec le RCCM vide → pas d'erreur ; les images s'affichent.
- Réglages → Utilisateurs → clic sur le nom d'un commercial → sa fiche (ventes, factures, commissions).
- Vente rapide avec un compte commercial : la recherche client propose aussi les clients des autres.
- Réglages → Commissions : plus de bouton « Primes du mois », un encadré indique le calcul automatique.
