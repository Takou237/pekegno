# Déploiement du site de TEST — 17/11/2026

Branche `corrections`, commit `d12816d` (Takou, 17/11) — par-dessus le déploiement
du 14/11 (rôles directeur / directeur général, transferts entre caisses).

Vérifié avant livraison : suite complète sur SQLite **et** PostgreSQL 16 (777 tests
réussis, seuls les ~30 échecs connus « GD extension » en local), typage frontend sans
erreur, aucune traduction manquante, SQL de secours rejoué sur PostgreSQL 9.6.

## Ce qui change (commit de Takou « points 1-14 »)

- Factures : annulation par le commercial de sa propre facture non encaissée
  (nouveau droit `invoices.annuler`), facture toujours visible, détail retravaillé.
- Preuves de paiement : fichiers servis correctement, motifs de rejet.
- Dépenses / sorties : modification et annulation, périmètre.
- Caisses : clôture groupée, **clôture et réouverture automatiques** (nouvelles
  tâches `treasury:auto-close` / `treasury:auto-reopen`, chaque minute).
- Formateurs : rattachement à un compte utilisateur.
- Réglages : nouveaux paramètres (Réglages → Général).

| Partie | Action |
|---|---|
| Code backend | `git pull origin corrections` |
| `vendor/` | **inchangé** (composer.json / composer.lock identiques) |
| Base | 1 migration **de données** (`2026_11_16_000001`) → `php artisan migrate --force` |
| Frontend | `frontend-dist.zip` de ce dossier (construit pour `https://api.test.pekegnogroup.com/api`) |

## Étapes (terminal SSH)

```bash
cd ~/repositories/pekegno_test
git pull origin corrections
git log -1 --oneline            # doit afficher d12816d (ou plus récent)

cd backend
php artisan migrate --force     # applique 2026_11_16_000001
php artisan cache:clear         # OBLIGATOIRE après une migration (rôles/droits en cache 1 h)
php artisan config:clear && php artisan route:clear
php artisan migrate:status | tail -3   # 2026_11_16_000001 doit être « Ran »
```

Si `migrate --force` échoue : importer `migration-2026-11-16.sql` (ce dossier) via
**phpPgAdmin → base sc1fopa5058_pekegno_test → Importer**, puis `php artisan cache:clear`.

## Frontend

Téléverser `frontend-dist.zip` dans `/test.pekegnogroup.com`, l'extraire **à la racine**
du dossier en écrasant, puis recharger avec Ctrl+Maj+R.

## Tâches planifiées (à décider)

La clôture / réouverture automatique des caisses ne tourne **que si le cron est actif**.
Le site de test n'a pas encore de cron. Pour tester ces deux fonctions :

- soit les lancer à la main : `php artisan treasury:auto-close` puis `php artisan treasury:auto-reopen` ;
- soit ajouter le cron (cPanel → Tâches cron, toutes les minutes) :
  `cd /home/sc1fopa5058/repositories/pekegno_test/backend && php artisan schedule:run >> /dev/null 2>&1`
  — vérifier d'abord que le `.env` de test a `MAIL_MAILER=log` et `CLIENT_EMAILS_ENABLED=false`
  (le cron envoie aussi les rappels de renouvellement aux clients).

## Contrôles après déploiement

1. `https://api.test.pekegnogroup.com` répond `{"status":"ok"}`.
2. Connexion sur `https://test.pekegnogroup.com`.
3. Commercial : bouton « Annuler » sur sa facture non encaissée → accepté.
4. Caisses du jour : clôture groupée visible.
