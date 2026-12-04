-- Site de TEST — deploiement du 03/12/2026 : TOUTES les migrations depuis le 01/12.
-- = les 3 fichiers de 02_12 (catalogue public, cachets/signatures, n° de transaction)
--   + P14/P4 de Takou (commission employes 10 %, vendeur general PEKEGNO), migrations notees.
-- Si les fichiers de 02_12 ont deja ete importes, celui-ci ne refait rien de leur partie.
-- A importer via phpPgAdmin -> base sc1fopa5058_pekegno_test -> onglet « Importer ».
-- Rejouable, compatible PostgreSQL 9.6 (valide 2 fois de suite sur postgres:9.6).

BEGIN;

-- ===== 2026_12_02_000001 : catalogue visible sur le site client
-- Une seule fois (si la migration n'est pas encore notee) : tout ce qui existe devient visible
-- sur public.pekegnogroup.com. Rejouer ce fichier ne republie pas ce qu'on a decoche depuis.
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_02_000001_publish_catalog_on_public_site') THEN
    UPDATE services SET is_public = true WHERE is_public = false AND deleted_at IS NULL;
    UPDATE products SET is_public = true WHERE is_public = false AND deleted_at IS NULL AND is_active = true;
    UPDATE courses  SET is_public = true WHERE is_public = false AND deleted_at IS NULL AND is_active = true;
  END IF;
END $$;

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

-- ===== 2026_12_02_000002 : P10 cachet et signature par agence / departement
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

-- ===== 2026_12_02_000003 : P11 numero de transaction sur les versements
ALTER TABLE invoice_payments ADD COLUMN IF NOT EXISTS reference varchar(100) NULL;
CREATE INDEX IF NOT EXISTS invoice_payments_reference_index ON invoice_payments (reference);

-- Versements deja encaisses a partir d'une preuve : on reprend le numero saisi sur la preuve
-- (preuve acceptee de la meme facture et du meme moyen de paiement, la plus proche).
UPDATE invoice_payments ip
SET reference = pp.reference
FROM payment_proofs pp
WHERE ip.reference IS NULL
  AND pp.invoice_id = ip.invoice_id
  AND pp.status = 'accepted'
  AND pp.reference IS NOT NULL AND trim(pp.reference) <> ''
  AND pp.payment_method = ip.payment_method
  AND pp.id = (
      SELECT p2.id FROM payment_proofs p2
      WHERE p2.invoice_id = ip.invoice_id AND p2.status = 'accepted'
        AND p2.reference IS NOT NULL AND trim(p2.reference) <> '' AND p2.payment_method = ip.payment_method
      ORDER BY abs(extract(epoch FROM (p2.created_at - ip.created_at))) LIMIT 1
  );

INSERT INTO migrations (migration, batch)
SELECT '2026_12_02_000003_add_reference_to_invoice_payments',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM migrations WHERE migration = '2026_12_02_000003_add_reference_to_invoice_payments'
);

-- ===== 2026_12_02_000004 / 000005 : P14 commission employes 10 % + P4 vendeur general PEKEGNO
INSERT INTO settings (id, key, value, description, created_at, updated_at)
SELECT md5('default_employee_commission_value')::uuid,
       'default_employee_commission_value',
       '10',
       'Commission par défaut des employés non commerciaux (%)',
       now(),
       now()
WHERE NOT EXISTS (SELECT 1 FROM settings WHERE key = 'default_employee_commission_value');

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_02_000004_default_employee_commission_10_percent') THEN
    UPDATE commercials
    SET commission_type = 'percent', commission_value = 10, updated_at = now()
    WHERE kind = 'employe' AND commission_type = 'none' AND deleted_at IS NULL;
  END IF;
END $$;

-- P4 : Vendeur PEKEGNO (idempotent, mot de passe aléatoire inutilisable)
DO $$
DECLARE
    v_role_id uuid;
    v_user_id uuid;
BEGIN
    SELECT id INTO v_role_id FROM roles WHERE name = 'commercial' LIMIT 1;
    IF v_role_id IS NULL THEN
        RETURN;
    END IF;

    SELECT id INTO v_user_id FROM users WHERE LOWER(email) = 'vendeur@pekegno.local' LIMIT 1;
    IF v_user_id IS NULL THEN
        v_user_id := md5('user:vendeur@pekegno.local')::uuid;
        INSERT INTO users (id, first_name, last_name, username, email, password, role_id, is_active, is_password_change_required, created_at, updated_at)
        VALUES (v_user_id, 'Vendeur', 'PEKEGNO', 'vendeur-pekegno', 'vendeur@pekegno.local', '$2y$10$DISABLED000000000000000000000000000000000000000000000', v_role_id, true, false, now(), now());
    END IF;

    IF NOT EXISTS (SELECT 1 FROM commercials WHERE user_id = v_user_id) THEN
        INSERT INTO commercials (id, user_id, agency_id, kind, first_name, last_name, email, commission_type, commission_value, points_balance, is_active, created_at, updated_at)
        VALUES (md5('commercial:vendeur@pekegno.local')::uuid, v_user_id, NULL, 'commercial', 'Vendeur', 'PEKEGNO', 'vendeur@pekegno.local', 'none', 0, 0, true, now(), now());
    END IF;
END $$;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_02_000004_default_employee_commission_10_percent', (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_02_000004_default_employee_commission_10_percent');

INSERT INTO migrations (migration, batch)
SELECT '2026_12_02_000005_create_general_seller_pekegno', (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_02_000005_create_general_seller_pekegno');

COMMIT;

-- Controle (boite SQL) : 5 lignes attendues
-- SELECT migration FROM migrations WHERE migration LIKE '2026_12_02%' ORDER BY migration;
