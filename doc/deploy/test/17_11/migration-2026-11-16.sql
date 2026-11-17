-- Site de TEST — migration 2026_11_16_000001 (le commercial peut annuler sa
-- propre facture non encaissée : droit invoices.annuler).
-- SECOURS uniquement : à importer via phpPgAdmin (base sc1fopa5058_pekegno_test,
-- onglet « Importer ») si `php artisan migrate --force` échoue. Rejouable.

INSERT INTO role_permission (role_id, permission_id)
SELECT r.id, p.id
FROM roles r, permissions p
WHERE r.name = 'commercial' AND p.name = 'invoices.annuler'
  AND NOT EXISTS (
      SELECT 1 FROM role_permission rp WHERE rp.role_id = r.id AND rp.permission_id = p.id
  );

INSERT INTO migrations (migration, batch)
SELECT '2026_11_16_000001_grant_invoice_cancel_to_commercial',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM migrations WHERE migration = '2026_11_16_000001_grant_invoice_cancel_to_commercial'
);
