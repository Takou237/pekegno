<?php

namespace App\Console\Commands;

use App\Models\Commercial;
use App\Services\ActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * P16 : fusionne les fiches vendeurs en double (même e-mail ou même prénom+nom,
 * dont au moins une sans user_id) en repointant toutes les références métier
 * vers la fiche principale, puis en supprimant logiquement le doublon.
 */
class MergeDuplicateCommercialsCommand extends Command
{
    protected $signature = 'commercials:merge-duplicates
        {--apply : Appliquer la fusion en base (simulation par défaut)}';

    protected $description = 'Fusionne les fiches vendeurs en double (P16)';

    /** @var array<int, array{string, string}> */
    private const FOREIGN_KEYS = [
        ['invoices', 'commercial_id'],
        ['prospects', 'commercial_id'],
        ['commission_entries', 'beneficiary_commercial_id'],
        ['commission_payments', 'commercial_id'],
        ['commission_rules', 'beneficiary_commercial_id'],
        ['commercial_points', 'commercial_id'],
        ['opportunities', 'commercial_id'],
        ['orders', 'commercial_id'],
        ['prestations', 'commercial_id'],
        ['contracts', 'commercial_id'],
    ];

    public function handle(ActivityLogger $logger): int
    {
        $apply = (bool) $this->option('apply');
        $commercials = Commercial::query()
            ->orderByRaw('CASE WHEN user_id IS NOT NULL THEN 0 ELSE 1 END')
            ->orderBy('created_at')
            ->get();

        $groups = $this->findDuplicateGroups($commercials);

        if ($groups === []) {
            $this->info('Aucun doublon de fiche vendeur détecté.');

            return self::SUCCESS;
        }

        $mergedCount = 0;

        foreach ($groups as $group) {
            /** @var Commercial $primary */
            $primary = $group->shift();

            foreach ($group as $duplicate) {
                $this->line(sprintf(
                    '%s Doublon %s (%s, user_id=%s) -> %s (%s, user_id=%s)',
                    $apply ? '[APPLY]' : '[SIMULATION]',
                    $duplicate->id,
                    $duplicate->email ?: $duplicate->full_name,
                    $duplicate->user_id ?? 'null',
                    $primary->id,
                    $primary->email ?: $primary->full_name,
                    $primary->user_id ?? 'null',
                ));

                if ($apply) {
                    DB::transaction(function () use ($primary, $duplicate) {
                        foreach (self::FOREIGN_KEYS as [$table, $column]) {
                            DB::table($table)
                                ->where($column, $duplicate->id)
                                ->update([$column => $primary->id]);
                        }

                        if (! $primary->email && $duplicate->email) {
                            $primary->email = $duplicate->email;
                        }
                        if (! $primary->phone && $duplicate->phone) {
                            $primary->phone = $duplicate->phone;
                        }
                        if (! $primary->agency_id && $duplicate->agency_id) {
                            $primary->agency_id = $duplicate->agency_id;
                        }
                        $primary->save();

                        $duplicate->delete();
                    });
                }

                $mergedCount++;
            }
        }

        if ($apply) {
            $logger->log(
                action: 'merge_duplicate_commercials',
                entityType: 'commercial',
                description: "{$mergedCount} fiche(s) vendeur en double fusionnée(s)",
            );
            $this->info("{$mergedCount} doublon(s) fusionné(s).");
        } else {
            $this->info("[Simulation] {$mergedCount} doublon(s) détecté(s). Relancer avec --apply pour fusionner.");
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Commercial>  $commercials
     * @return array<int, Collection<int, Commercial>>
     */
    private function findDuplicateGroups(Collection $commercials): array
    {
        $groups = [];
        $consumedIds = [];

        // 1. Regroupement par e-mail normalisé.
        $byEmail = $commercials
            ->filter(fn (Commercial $c) => trim((string) $c->email) !== '')
            ->groupBy(fn (Commercial $c) => mb_strtolower(trim((string) $c->email)));

        foreach ($byEmail as $group) {
            if ($group->count() > 1 && $group->contains(fn (Commercial $c) => $c->user_id === null)) {
                $groups[] = $group->values();
                foreach ($group as $c) {
                    $consumedIds[$c->id] = true;
                }
            }
        }

        // 2. Regroupement par prénom + nom normalisés parmi les fiches restantes.
        $byName = $commercials
            ->reject(fn (Commercial $c) => isset($consumedIds[$c->id]))
            ->filter(fn (Commercial $c) => trim((string) $c->first_name) !== '' && trim((string) $c->last_name) !== '' && trim((string) $c->last_name) !== '—')
            ->groupBy(fn (Commercial $c) => mb_strtolower(trim((string) $c->first_name)).'|'.mb_strtolower(trim((string) $c->last_name)));

        foreach ($byName as $group) {
            if ($group->count() > 1 && $group->contains(fn (Commercial $c) => $c->user_id === null)) {
                $groups[] = $group->values();
            }
        }

        return $groups;
    }
}
