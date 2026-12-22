# Déploiement du site de TEST — 08/12/2026

Branche `corrections`, par-dessus `03_12` (déjà appliqué).

## Ce qui change (retour du 08/12)

| # | Changement | Partie |
|---|---|---|
| 1 | **Procédure des certificats** : admission impossible sans présence (aucun appel fait dans la session, ou apprenant jamais présent) ; certificat délivré seulement si l'apprenant est **admis**, sa formation **soldée** (facture validée, non annulée, rien à payer) et son parcours **« formation terminée »**. L'écran Admissions grise les cases, affiche ce qui manque pour chaque apprenant et signale les apprenants écartés | Backend + admin |
| 2 | **Identité par pays sur les certificats** : espace du pays → **Paramètres → Signature & cachet** : RCCM, nom et titre du signataire, signature et cachet **de ce pays** (avant le correctif « bis », cet onglet enregistrait pour tout le groupe). Le certificat prend ceux du pays de la session ; un champ vide reprend PEKEGNO Group (Paramètres du groupe → Signature & cachet). Le formulaire « Modifier le pays » est inchangé | Backend + admin |

| Partie | Action |
|---|---|
| Code backend | `git pull origin corrections` |
| `vendor/` | inchangé |
| Base | **rien à importer** (les nouveaux champs vont dans les réglages existants du pays) |
| Frontend admin | `frontend-dist.zip` (ce dossier) → `/test.pekegnogroup.com` |
| Site client | inchangé |

## Étapes

1. SSH : `cd ~/repositories/pekegno_test && git pull origin corrections`
2. SSH, dans `backend/` : `php artisan cache:clear && php artisan config:clear && php artisan route:clear && php artisan view:clear`
   (`view:clear` : le modèle PDF du certificat a changé), puis vider l'OPcache (`reset-opcache.php`).
3. Admin : extraire `frontend-dist.zip` dans `/test.pekegnogroup.com` en écrasant (fichiers cachés affichés).
4. **Correctif « bis » (même soir)** : après le `git pull`, refaire `php artisan route:clear` puis réextraire
   `frontend-dist.zip` (reconstruit).
5. Paramètres **du groupe** → Signature & cachet : remettre les valeurs du groupe (le « Mike » saisi depuis le
   Cameroun y a été enregistré par erreur).
6. Chaque pays → Paramètres → Signature & cachet : son cachet, sa signature, son RCCM et son signataire.

## Contrôles

- Admissions d'une session sans appel : impossible de cocher / « Admission refusée ».
- Apprenant à 0 % : case grisée ; forcer l'enregistrement → refus avec son nom.
- Apprenant admis mais facture non soldée : colonne Certificat « Formation non soldée : reste … » ; « Délivrer » l'écarte.
- Formation pas terminée : « Formation pas encore terminée ». Pour tester sans attendre : mettre une date de fin
  passée sur la session puis `php artisan academy:refresh-statuses` (tourne aussi chaque nuit à 00 h 15 via
  `schedule:run`).
- Cameroun → Paramètres → Signature & cachet : signataire « X » ; Côte d'Ivoire → même onglet : vide (ou ses propres valeurs).
- Certificat d'une session en Côte d'Ivoire : RCCM / signataire / cachet de la Côte d'Ivoire (ou du groupe si
  vides), jamais ceux du Cameroun.
- Le certificat délivré à tort pendant la recette du 08/12 : Certificats → Révoquer (motif).
