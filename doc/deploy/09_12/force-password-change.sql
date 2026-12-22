-- PRODUCTION 09/12 — P5 : tout le personnel change son mot de passe à la prochaine connexion.
-- Clients et compte technique « Vendeur PEKEGNO » exclus. À importer APRÈS les migrations
-- (phpPgAdmin -> base sc1fopa5058_pekegno -> Importer). Rejouable, PostgreSQL 9.6.
BEGIN;
UPDATE users
SET is_password_change_required = true
WHERE deleted_at IS NULL
  AND lower(email) <> 'vendeur@pekegno.local'
  AND (role_id IS NULL OR role_id <> (SELECT id FROM roles WHERE name = 'client'));
COMMIT;
-- Contrôle : SELECT count(*) FROM users WHERE is_password_change_required AND deleted_at IS NULL;
