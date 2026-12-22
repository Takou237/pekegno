-- Site de TEST — migration 2026_12_02_000003 (P11 : numéro de transaction sur les versements).
-- A importer via phpPgAdmin -> base sc1fopa5058_pekegno_test -> onglet « Importer »
-- (ALTER TABLE exige le proprietaire des tables : le role de phpPgAdmin).
-- Rejouable, compatible PostgreSQL 9.6. Ajout de colonne uniquement.

BEGIN;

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

COMMIT;
