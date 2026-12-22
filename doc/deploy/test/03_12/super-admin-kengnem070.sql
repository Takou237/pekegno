-- Super-admin kengnem070@gmail.com (mot de passe : password).
-- Si l'adresse existe déjà (même supprimée) : le compte devient super-admin, réactivé, mot de passe remplacé.
-- Rejouable, compatible PostgreSQL 9.6. Import : phpPgAdmin -> base -> Importer (ou boîte SQL).
-- Ensuite : php artisan cache:clear. À la 1re connexion, la 2FA (par e-mail) est demandée.

DO $$
DECLARE
    v_role uuid;
    v_user uuid;
    v_hash text := '$2y$12$LSQ81Iv6rE9EaDDW8h3bMucCqdkYF3vtuncqq1eBJ9KPzFYLE43ui';
BEGIN
    SELECT id INTO v_role FROM roles WHERE name = 'super-admin' LIMIT 1;
    IF v_role IS NULL THEN
        RAISE EXCEPTION 'Role super-admin introuvable';
    END IF;

    SELECT id INTO v_user FROM users WHERE lower(email) = 'kengnem070@gmail.com' LIMIT 1;

    IF v_user IS NULL THEN
        INSERT INTO users (id, first_name, last_name, username, email, password, role_id,
                           is_active, status, is_password_change_required, created_at, updated_at)
        VALUES (md5(random()::text || clock_timestamp()::text)::uuid, 'Mike', 'Kengne',
                CASE WHEN EXISTS (SELECT 1 FROM users WHERE username = 'kengnem070')
                     THEN 'kengnem070-' || substr(md5(random()::text), 1, 4) ELSE 'kengnem070' END,
                'kengnem070@gmail.com', v_hash, v_role,
                true, 'active', false, now(), now());
    ELSE
        UPDATE users
        SET role_id = v_role, password = v_hash, is_active = true, status = 'active',
            deleted_at = NULL, failed_attempts = 0, is_password_change_required = false, updated_at = now()
        WHERE id = v_user;
    END IF;
END $$;

-- Contrôle :
-- SELECT u.email, r.name, u.is_active, u.deleted_at FROM users u JOIN roles r ON r.id = u.role_id
-- WHERE lower(u.email) = 'kengnem070@gmail.com';
