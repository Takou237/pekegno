-- P14 + P4 : commission par défaut des employés (10 %) + vendeur général PEKEGNO
-- Rejouable sans erreur sur PostgreSQL 9.6+.

INSERT INTO settings (id, key, value, description, created_at, updated_at)
SELECT md5('default_employee_commission_value')::uuid,
       'default_employee_commission_value',
       '10',
       'Commission par défaut des employés non commerciaux (%)',
       now(),
       now()
WHERE NOT EXISTS (SELECT 1 FROM settings WHERE key = 'default_employee_commission_value');

UPDATE commercials
SET commission_type = 'percent',
    commission_value = 10,
    updated_at = now()
WHERE kind = 'employe'
  AND commission_type = 'none'
  AND deleted_at IS NULL;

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
