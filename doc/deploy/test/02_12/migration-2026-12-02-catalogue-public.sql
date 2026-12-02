-- Site de TEST — migration 2026_12_02_000001 (catalogue visible sur le site client).
-- A importer via phpPgAdmin -> base sc1fopa5058_pekegno_test -> onglet « Importer »
-- (ALTER ... SET DEFAULT exige le proprietaire des tables : le role de phpPgAdmin).
-- Rejouable, compatible PostgreSQL 9.6.

BEGIN;

-- Tout ce qui existe et n'est pas supprime devient visible sur public.pekegnogroup.com.
UPDATE services SET is_public = true WHERE is_public = false AND deleted_at IS NULL;
UPDATE products SET is_public = true WHERE is_public = false AND deleted_at IS NULL AND is_active = true;
UPDATE courses  SET is_public = true WHERE is_public = false AND deleted_at IS NULL AND is_active = true;

-- Les nouveaux elements sont visibles par defaut (decochable dans leur formulaire).
ALTER TABLE services ALTER COLUMN is_public SET DEFAULT true;
ALTER TABLE products ALTER COLUMN is_public SET DEFAULT true;
ALTER TABLE courses  ALTER COLUMN is_public SET DEFAULT true;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_02_000001_publish_catalog_on_public_site',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM migrations WHERE migration = '2026_12_02_000001_publish_catalog_on_public_site'
);

COMMIT;

-- Controle (boite SQL, SELECT seul) :
-- SELECT 'services', count(*) FROM services WHERE is_public AND deleted_at IS NULL
-- UNION ALL SELECT 'products', count(*) FROM products WHERE is_public AND deleted_at IS NULL
-- UNION ALL SELECT 'courses', count(*) FROM courses WHERE is_public AND deleted_at IS NULL;
