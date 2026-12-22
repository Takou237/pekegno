<?php

namespace Tests;

use App\Models\TreasuryTransaction;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * P9 (01/12) : une vente qui encaisse un montant exige un mode de paiement.
     * Les tests qui vérifient autre chose n'ont pas à le répéter : on ajoute
     * « espèces » quand la requête encaisse sans préciser de mode. Pour tester
     * l'absence de mode, envoyer explicitement 'payment_type' => null.
     */
    private const SALE_ENDPOINTS = '#^/?api/(invoices|formation-enrollments|subscriptions|packages/[^/]+/subscribe|prestations/[^/]+/submit|clients/[^/]+/subscriptions)/?$#';

    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        return parent::json($method, $uri, $this->withDefaultPaymentType($method, $uri, $data), $headers, $options);
    }

    public function post($uri, array $data = [], array $headers = [])
    {
        return parent::post($uri, $this->withDefaultPaymentType('POST', $uri, $data), $headers);
    }

    /**
     * P11 (01/12) : un paiement mobile money exige un numéro de transaction unique.
     * Même principe : un numéro distinct est ajouté quand le test ne l'envoie pas.
     */
    private const PAYMENT_ENDPOINTS = '#^/?api/invoices/[^/]+/payments/?$#';

    private const PROOF_ENDPOINTS = '#^/?api/(client/)?invoices/[^/]+/(payment-proof|pay-remaining)/?$#';

    private static int $referenceSeq = 0;

    private function withDefaultPaymentType(string $method, string $uri, array $data): array
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        if (strtoupper($method) !== 'POST') {
            return $data;
        }

        if (preg_match(self::SALE_ENDPOINTS, $path)) {
            $collects = (float) ($data['advance'] ?? 0) > 0 || (float) ($data['amount_paid'] ?? 0) > 0;
            if ($collects && ! array_key_exists('payment_type', $data)) {
                $data['payment_type'] = 'cash';
            }
            if ($collects && ! array_key_exists('transaction_reference', $data)
                && \App\Support\TransactionReference::requiredFor($data['payment_type'] ?? null)) {
                $data['transaction_reference'] = 'TEST-TX-'.(++self::$referenceSeq);
            }
        } elseif (preg_match(self::PAYMENT_ENDPOINTS, $path)) {
            if (! array_key_exists('transaction_reference', $data)
                && \App\Support\TransactionReference::requiredFor($data['payment_method'] ?? null)) {
                $data['transaction_reference'] = 'TEST-TX-'.(++self::$referenceSeq);
            }
        } elseif (preg_match(self::PROOF_ENDPOINTS, $path)) {
            if (! array_key_exists('reference', $data)
                && \App\Support\TransactionReference::requiredFor($data['payment_method'] ?? null)) {
                $data['reference'] = 'TEST-TX-'.(++self::$referenceSeq);
            }
        }

        return $data;
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Les commandes de rattrapage désactivent le verrou de clôture : chaque
        // test repart avec le verrou actif.
        TreasuryTransaction::$enforceCashClosing = true;
        \App\Support\PaymentMethods::flush();
    }
}
