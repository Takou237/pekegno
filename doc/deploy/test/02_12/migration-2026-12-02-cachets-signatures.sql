-- Site de TEST — migration 2026_12_02_000002 (P10 : cachet et signature par agence et departement).
-- A importer via phpPgAdmin -> base sc1fopa5058_pekegno_test -> onglet « Importer »
-- (ALTER TABLE exige le proprietaire des tables : le role de phpPgAdmin).
-- Rejouable, compatible PostgreSQL 9.6. Ajouts de colonnes uniquement.

BEGIN;

ALTER TABLE agencies    ADD COLUMN IF NOT EXISTS stamp_url varchar(500) NULL;
ALTER TABLE agencies    ADD COLUMN IF NOT EXISTS signature_url varchar(500) NULL;
ALTER TABLE departments ADD COLUMN IF NOT EXISTS stamp_url varchar(500) NULL;
ALTER TABLE departments ADD COLUMN IF NOT EXISTS signature_url varchar(500) NULL;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_02_000002_add_document_identity_to_agencies_and_departments',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM migrations WHERE migration = '2026_12_02_000002_add_document_identity_to_agencies_and_departments'
);

COMMIT;
