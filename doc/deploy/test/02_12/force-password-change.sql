-- P5 : Obliger tous les utilisateurs (hors clients) à changer leur mot de passe
-- à la prochaine connexion. Rejouable sans erreur sur PostgreSQL 9.6+.
UPDATE users
SET is_password_change_required = true
WHERE deleted_at IS NULL
  AND role_id <> (SELECT id FROM roles WHERE name = 'client');
