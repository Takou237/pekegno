-- P13 : Rattrapage des preuves de paiement restées « pending » sur des factures
-- créées déjà validées (super-admin, direction-generale, directeur, caissier).
-- Rejouable (idempotent) et compatible PostgreSQL 9.6.

BEGIN;

-- Comptage avant rattrapage
SELECT count(*) AS pending_proofs_before
FROM payment_proofs pp
JOIN invoices i ON pp.invoice_id = i.id
WHERE pp.status = 'pending'
  AND pp.amount IS NULL
  AND i.validation_status = 'validated';

UPDATE payment_proofs pp
SET status = 'accepted',
    reviewed_by = i.created_by,
    reviewed_at = now()
FROM invoices i
WHERE pp.invoice_id = i.id
  AND pp.status = 'pending'
  AND pp.amount IS NULL
  AND i.validation_status = 'validated';

-- Comptage après rattrapage (attendu : 0)
SELECT count(*) AS pending_proofs_after
FROM payment_proofs pp
JOIN invoices i ON pp.invoice_id = i.id
WHERE pp.status = 'pending'
  AND pp.amount IS NULL
  AND i.validation_status = 'validated';

COMMIT;
