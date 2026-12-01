-- Site de TEST — migration 2026_12_01_000001 (certificats : admission, validité 3 ans, QR).
-- SECOURS uniquement : à importer via phpPgAdmin (base du site de test, onglet
-- « Importer ») si `php artisan migrate --force` échoue. Rejouable, compatible PostgreSQL 9.6.

BEGIN;

-- 1. Admission des apprenants d'une session (formateur ou critère de présence).
ALTER TABLE session_participants ADD COLUMN IF NOT EXISTS admitted_at timestamp(0) without time zone NULL;
ALTER TABLE session_participants ADD COLUMN IF NOT EXISTS admitted_by uuid NULL;
ALTER TABLE session_participants ADD COLUMN IF NOT EXISTS admission_mode varchar(20) NULL;
ALTER TABLE session_participants ADD COLUMN IF NOT EXISTS attendance_rate numeric(5, 2) NULL;

-- 2. Certificat : session suivie, date d'expiration, taux de présence retenu.
ALTER TABLE certificates ADD COLUMN IF NOT EXISTS training_session_id uuid NULL;
ALTER TABLE certificates ADD COLUMN IF NOT EXISTS expires_on date NULL;
ALTER TABLE certificates ADD COLUMN IF NOT EXISTS attendance_rate numeric(5, 2) NULL;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'session_participants_admitted_by_foreign') THEN
        ALTER TABLE session_participants
            ADD CONSTRAINT session_participants_admitted_by_foreign
            FOREIGN KEY (admitted_by) REFERENCES users (id) ON DELETE SET NULL;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'certificates_training_session_id_foreign') THEN
        ALTER TABLE certificates
            ADD CONSTRAINT certificates_training_session_id_foreign
            FOREIGN KEY (training_session_id) REFERENCES training_sessions (id) ON DELETE SET NULL;
    END IF;
END $$;

-- 3. Validité de 3 ans pour les certificats déjà délivrés.
UPDATE certificates SET expires_on = (issued_on + INTERVAL '3 years')::date WHERE expires_on IS NULL;

-- 4. Le chef de département (Academy) délivre et révoque les certificats.
INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id
FROM roles r, permissions p
WHERE r.name = 'responsable-departement' AND p.name IN ('certificats.creer', 'certificats.modifier')
  AND NOT EXISTS (
      SELECT 1 FROM role_permission rp WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

INSERT INTO migrations (migration, batch)
SELECT '2026_12_01_000001_certificates_admissions_and_validity',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM migrations WHERE migration = '2026_12_01_000001_certificates_admissions_and_validity'
);

COMMIT;
