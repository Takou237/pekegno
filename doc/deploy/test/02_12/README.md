# Déploiement du site de TEST — 02/12/2026

Par-dessus `01_12` (certificats) **déjà appliqué**. Branche `corrections`.

## Ce qui change

| # | Changement | Partie |
|---|---|---|
| 1 | **Catalogue visible sur le site client** : les formations, services et produits existants deviennent visibles sur `public.pekegnogroup.com` (ils étaient tous « non publics » par défaut, d'où les listes vides) ; les nouveaux le sont par défaut. On peut décocher « Visible sur le site public » dans le formulaire d'un service ou d'une formation | Base |
| 2 | **Admission mixte** : « Cocher ceux à 70 % et plus » coche les cases sans enregistrer ; le formateur ajoute ou retire des apprenants, puis « Enregistrer les admis » | Backend + admin |
| 3 | **P12** : une dépense ne se paie plus sans justificatif ; le demandeur ne peut pas approuver sa propre dépense | Backend + admin |
| 4 | **P9** : le mode de paiement est obligatoire dès qu'un montant est encaissé (plus de « espèces » par défaut) | Backend + admin |
| 5 | Site client : logo et favicon Pekegno, lien « Vérifier un certificat » dans l'en-tête | Site client |
| 6 | **P10 — cachet et signature sur les factures et reçus** : chaque département et chaque agence a son cachet et sa signature (Paramètres de l'agence / du département → « Cachet et signature sur les factures ») ; le pays a sa signature en plus de son cachet (Pays → Modèle de facture). Une facture prend ceux du **département de la vente**, sinon de l'**agence**, sinon de la **direction du pays**, sinon de **PEKEGNO Group** (Réglages → Signature & cachet). L'entité signataire est écrite au-dessus | Backend + admin |
| 7 | **P8 — formations protégées** : une formation qui a des inscrits ne peut plus être supprimée (message « rendez-la inactive ») ni supprimée définitivement depuis la corbeille si elle a un historique ; décocher un pays dans une formation ne supprime plus la copie d'une agence qui a des inscrits (elle est conservée et un avertissement l'indique). Suppressions tracées au journal | Backend + admin |
| 8 | **P23** : tant qu'un paiement attend la caissière, aucun autre paiement n'est accepté sur la vente (encaissement direct, 2ᵉ preuve, reste à payer, preuve du client) | Backend |
| 9 | **P22** : prospect refusé s'il existe déjà (même téléphone — indicatif et espaces ignorés —, même e-mail, ou même nom complet), ou s'il est déjà client ; le message indique qui le suit | Backend |
| 10 | **P17** : classement des meilleurs commerciaux juste (trié sur tous les commerciaux, ventes comptées dans l'agence de la facture) et filtrable par agence sur le tableau de bord | Backend + admin |
| 11 | **P19** : bouton « Recalculer les commissions » retiré de la fiche formateur ; tâche planifiée `commissions:recalculate` chaque nuit à 2 h | Backend + admin + **cron** |
| 12 | **P11** : un paiement Orange Money / MTN / Wave / Moov exige le **N° de transaction** (SMS de l'opérateur) — vente, inscription, souscription, package, prestation, encaissement, preuve, reste à payer, preuve du client ; un numéro déjà utilisé pour le même opérateur est refusé ; le numéro est repris sur le versement et imprimé sur le reçu | Backend + admin + **SQL** |
| 13 | **P15 — tout le monde peut vendre** : le champ « Vendeur » (nouvelle vente, vente rapide, modification d'une facture, inscription, souscription de package, prestation) liste **tous les comptes de la plateforme, toutes agences, sauf le super-admin** (et les clients) ; il est modifiable par tous les rôles, la personne connectée étant présélectionnée | Backend + admin |
| 14 | **P1 — journal d'activité** : toute écriture du personnel (création, modification, suppression, validation, paiement, clôture…) laisse désormais une ligne au journal : qui, quoi, sur quel objet, dans quelle agence, depuis quelle adresse (jamais le contenu envoyé). Lignes détaillées pour les clôtures de caisse (attendu / compté / écart) et les changements de rôle (ancien → nouveau) ; libellés lisibles en français. ⚠️ Rappel de la décision du 14/11 : les actions faites **avec un compte super-admin restent invisibles pour le Directeur général** — si le client saisit avec un compte super-admin, son journal de DG paraîtra vide | Backend |

| Partie | Action |
|---|---|
| Code backend | `git pull origin corrections` |
| `vendor/` | inchangé depuis le 01/12 |
| Base | **3 fichiers** via **phpPgAdmin → Importer** (`artisan migrate` échoue : les tables appartiennent au rôle de phpPgAdmin) : `migration-2026-12-02-catalogue-public.sql`, `migration-2026-12-02-cachets-signatures.sql`, `migration-2026-12-02-reference-transaction.sql` |
| Frontend admin | `frontend-dist.zip` (ce dossier) → `/test.pekegnogroup.com` |
| Site client | `frontend_client/deploy/frontend-client-dist.zip` → `/public.pekegnogroup.com` (voir `frontend_client/deploy/README.md`) |

## Étapes

1. SSH : `cd ~/repositories/pekegno_test && git pull origin corrections`
2. phpPgAdmin → base `sc1fopa5058_pekegno_test` → **Importer** → `migration-2026-12-02-catalogue-public.sql`,
   puis **Importer** → `migration-2026-12-02-cachets-signatures.sql`,
   puis **Importer** → `migration-2026-12-02-reference-transaction.sql`
   (chacun validé 2 fois de suite sur PostgreSQL 9.6, rejouables ; les deux premiers sont déjà importés
   si vous avez suivi le déploiement du site client : il suffit d'importer le troisième).
   Contrôle : `SELECT migration FROM migrations WHERE migration LIKE '2026_12_02%';` → 3 lignes.
3. SSH, dans `backend/` : `php artisan cache:clear && php artisan config:clear && php artisan route:clear`
   (**obligatoire** : le catalogue public est en cache jusqu'à 10 minutes), puis vider l'OPcache
   (`reset-opcache.php`, README général §3.4).
4. Admin : extraire `frontend-dist.zip` dans `/test.pekegnogroup.com` en écrasant.
5. Site client : vider `/public.pekegnogroup.com`, afficher les fichiers cachés, extraire
   `frontend_client/deploy/frontend-client-dist.zip`, vérifier `.htaccess` et `favicon.png`.

## Tâche planifiée (P19)

Le recalcul des commissions ne tourne que si le **cron** du serveur est actif. Sur le site de
test, cPanel → **Tâches cron** → toutes les minutes :

```
cd /home/sc1fopa5058/repositories/pekegno_test/backend && php artisan schedule:run >> /dev/null 2>&1
```

Vérifier d'abord que le `.env` de test a `MAIL_MAILER=log` et `CLIENT_EMAILS_ENABLED=false` (le cron
envoie aussi des rappels aux clients). Lancer à la main pour essayer :
`php artisan commissions:recalculate` → « N profil(s) traité(s), N commission(s) créée(s), 0 échec(s) ».

## Contrôles

```bash
# des formations / services : des listes NON vides
curl -s https://api.test.pekegnogroup.com/api/public/courses  | head -c 200
curl -s https://api.test.pekegnogroup.com/api/public/services | head -c 200
```

- `https://public.pekegnogroup.com` : catalogue rempli (onglets Formations, Produits, Packages), logo dans l'onglet du navigateur.
- Admin → une dépense sans justificatif : la fenêtre « Payer » affiche « Justificatif manquant » et le bouton est grisé.
- Admin → Nouvelle vente : le mode de paiement est obligatoire ; en Orange Money / MTN / Wave, le champ
  « N° de transaction » apparaît et est obligatoire ; le même numéro une 2ᵉ fois est refusé ; le reçu l'affiche.
- Admin → Sessions → 🏅 : « Cocher ceux à 70 % et plus », décocher un apprenant, « Enregistrer les admis ».
- Admin → Réglages → Signature & cachet (groupe), puis une facture → Imprimer : cachet + signature du groupe,
  « PEKEGNO Group » au-dessus. Ajouter un cachet à l'agence (Paramètres de l'agence) : la même facture
  affiche désormais celui de l'agence.
- Admin → Formations : supprimer une formation qui a des inscrits → refus « … inscrit(s) : elle ne peut pas être
  supprimée ». Modifier une formation déployée et décocher un pays dont l'agence a des inscrits → avertissement,
  la copie reste.

> Le site **client** ne dépend que des étapes 1, 2 (catalogue), 3 et 5. L'admin (étape 4) peut attendre.
