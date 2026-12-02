<?php

namespace App\Services;

use App\Models\Department;
use App\Models\Invoice;
use App\Models\Setting;

/**
 * P10 (retour client du 01/12) : cachet et signature imprimés sur une facture
 * ou un reçu. Chaque image se cherche du plus précis au plus général :
 * département de la vente → agence → pays (direction) → PEKEGNO Group.
 * Le cachet et la signature se résolvent séparément (un département peut
 * avoir son cachet et reprendre la signature de la direction).
 */
class DocumentIdentityResolver
{
    public function __construct(private readonly DepartmentLedger $ledger) {}

    /**
     * @return array{stamp_url: ?string, signature_url: ?string, signatory: string, source: ?string}
     */
    public function forInvoice(Invoice $invoice): array
    {
        $invoice->loadMissing('agency.geoCountry');
        $agency = $invoice->agency;
        $country = $agency?->geoCountry;
        $countrySettings = $country?->invoice_settings ?? [];

        $departmentId = $agency ? $this->ledger->departmentForInvoice($invoice) : null;
        $department = $departmentId ? Department::find($departmentId) : null;

        // Du plus précis au plus général : [libellé du signataire, cachet, signature].
        $levels = [
            'department' => [$department ? 'Le Département '.$department->name : null, $department?->stamp_url, $department?->signature_url],
            'agency' => [$agency ? "L'Agence ".$agency->name : null, $agency?->stamp_url, $agency?->signature_url],
            'country' => ['La Direction', $countrySettings['stamp_url'] ?? null, $countrySettings['signature_url'] ?? null],
            'group' => ['PEKEGNO Group', Setting::get('group_stamp_url'), Setting::get('group_signature_url')],
        ];

        $stamp = $this->first($levels, 1);
        $signature = $this->first($levels, 2);
        // Le signataire affiché est le niveau qui fournit le cachet (sinon la signature).
        $source = $stamp['level'] ?? $signature['level'] ?? null;

        return [
            'stamp_url' => $stamp['url'] ?? null,
            'signature_url' => $signature['url'] ?? null,
            'signatory' => $source ? ($levels[$source][0] ?? 'La Direction') : 'La Direction',
            'source' => $source,
        ];
    }

    /**
     * @param  array<string, array{0: ?string, 1: mixed, 2: mixed}>  $levels
     * @return array{level: string, url: string}|null
     */
    private function first(array $levels, int $index): ?array
    {
        foreach ($levels as $level => $values) {
            $url = $values[$index] ?? null;
            if (is_string($url) && trim($url) !== '') {
                return ['level' => $level, 'url' => $url];
            }
        }

        return null;
    }
}
