<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Console\Command;

/**
 * Lot 9 + P7 : audit des comptes nominatifs. Repère les comptes génériques ou
 * partagés (admin, caissier provisoire, test, mailinator, pekegno, prénom vide…)
 * et peut les désactiver (--fix) ou les supprimer logiquement (--delete).
 */
class SecurityAuditAccounts extends Command
{
    protected $signature = 'security:audit-accounts
                            {--fix : Désactiver les comptes génériques (hors super-admin)}
                            {--delete : Supprimer logiquement les comptes détectés (hors super-admin et comptes avec factures, désactivés à la place)}
                            {--json : Sortir le rapport en JSON}';

    protected $description = 'Audite les comptes génériques/partagés et propose leur désactivation';

    /** Fragments de nom ou d'email qui trahissent un compte non nominatif. */
    private const GENERIC_PATTERNS = [
        'admin',
        'administrateur',
        'root',
        'test',
        'demo',
        'provisoire',
        'support',
        'caissier',
        'comptable',
        'direction',
        'manager',
        'pekegno',
    ];

    public function handle(ActivityLogger $logger): int
    {
        $staff = User::query()
            ->with('role')
            ->whereHas('role', fn ($q) => $q->where('name', '!=', 'client'))
            ->orderBy('created_at')
            ->get();

        $findings = $staff
            ->map(fn (User $user) => [
                'user' => $user,
                'reasons' => $this->reasons($user),
            ])
            ->filter(fn (array $finding) => $finding['reasons'] !== [])
            ->values();

        $duplicates = $this->duplicateNames($staff);

        $report = $findings->map(fn (array $finding) => [
            'id' => $finding['user']->id,
            'name' => trim(($finding['user']->first_name ?? '').' '.($finding['user']->last_name ?? '')),
            'email' => $finding['user']->email,
            'role' => $finding['user']->role?->name,
            'active' => (bool) $finding['user']->is_active,
            'reasons' => $finding['reasons'],
        ])->all();

        $fixed = [];
        $deleted = [];
        $deactivatedWithInvoices = [];

        if ($this->option('delete')) {
            foreach ($findings as $finding) {
                $user = $finding['user'];

                if ($user->role?->name === 'super-admin' || $this->isReservedGeneralSeller($user)) {
                    continue;
                }

                $hasInvoices = Invoice::query()
                    ->where('created_by', $user->id)
                    ->orWhere('seller_user_id', $user->id)
                    ->exists();

                if ($hasInvoices) {
                    $user->update(['is_active' => false]);
                    $deactivatedWithInvoices[] = $user->email;
                } else {
                    $originalEmail = $user->email;
                    $user->softDeleteAccount();
                    $deleted[] = $originalEmail;
                }
            }

            if ($deleted !== [] || $deactivatedWithInvoices !== []) {
                $logger->log(
                    action: 'audit_accounts_cleanup',
                    entityType: 'user',
                    description: sprintf(
                        'Nettoyage audit comptes : %d supprimé(s) logiquement, %d désactivé(s) (factures liées)',
                        count($deleted),
                        count($deactivatedWithInvoices),
                    ),
                );
            }
        } elseif ($this->option('fix')) {
            foreach ($findings as $finding) {
                $user = $finding['user'];

                if ($user->role?->name === 'super-admin' || $this->isReservedGeneralSeller($user)) {
                    continue;
                }

                $user->update(['is_active' => false]);
                $fixed[] = $user->email;
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'findings' => $report,
                'duplicate_names' => $duplicates,
                'deactivated' => array_values(array_merge($fixed, $deactivatedWithInvoices)),
                'deleted' => $deleted,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return $report === [] ? self::SUCCESS : self::FAILURE;
        }

        if ($report === [] && $duplicates === []) {
            $this->info('Aucun compte générique ou partagé détecté.');

            return self::SUCCESS;
        }

        $this->warn(count($report).' compte(s) générique(s) détecté(s).');
        $this->table(
            ['Nom', 'Email', 'Rôle', 'Actif', 'Motifs'],
            array_map(fn (array $row) => [
                $row['name'],
                $row['email'],
                $row['role'],
                $row['active'] ? 'oui' : 'non',
                implode(', ', $row['reasons']),
            ], $report),
        );

        if ($duplicates !== []) {
            $this->warn('Noms identiques parmi le personnel :');
            foreach ($duplicates as $name => $emails) {
                $this->line(" - {$name} : ".implode(', ', $emails));
            }
        }

        if ($deleted !== []) {
            $this->info(count($deleted).' compte(s) supprimé(s) logiquement : '.implode(', ', $deleted));
        }
        if ($deactivatedWithInvoices !== []) {
            $this->info(count($deactivatedWithInvoices).' compte(s) désactivé(s) (factures liées) : '.implode(', ', $deactivatedWithInvoices));
        }
        if ($fixed !== []) {
            $this->info(count($fixed).' compte(s) désactivé(s) : '.implode(', ', $fixed));
        } elseif ($report !== [] && $deleted === [] && $deactivatedWithInvoices === []) {
            $this->line('Relancer avec --fix pour désactiver ou --delete pour supprimer logiquement les comptes détectés (le super-admin est conservé).');
        }

        return self::FAILURE;
    }

    /**
     * @return string[]
     */
    private function reasons(User $user): array
    {
        if ($this->isReservedGeneralSeller($user)) {
            return [];
        }

        $reasons = [];
        $email = mb_strtolower((string) $user->email);
        $localPart = strstr($email, '@', true) ?: $email;
        $fullName = mb_strtolower(trim(($user->first_name ?? '').' '.($user->last_name ?? '')));

        if (trim((string) $user->first_name) === '') {
            $reasons[] = 'prénom vide (compte sans nom de personne)';
        }

        if (str_contains($email, 'mailinator')) {
            $reasons[] = 'adresse jetable (mailinator)';
        }

        foreach (self::GENERIC_PATTERNS as $pattern) {
            if (str_contains($localPart, $pattern) || str_contains($fullName, $pattern) || ($pattern === 'demo' && str_contains($email, 'demo'))) {
                $reasons[] = "compte générique « {$pattern} »";
                break;
            }
        }

        if (str_contains($email, '@sans-email.pekegno.local')) {
            $reasons[] = 'aucune adresse email personnelle';
        }

        if ($user->role?->name === 'super-admin' && ! $user->two_factor_enabled) {
            $reasons[] = 'super-admin sans double authentification';
        }

        return array_values(array_unique($reasons));
    }

    /**
     * P4 : le compte système « Vendeur PEKEGNO » (ventes sans vendeur identifié)
     * ne doit jamais être supprimé ou désactivé par l'audit.
     */
    private function isReservedGeneralSeller(User $user): bool
    {
        $fullName = mb_strtolower(trim(($user->first_name ?? '').' '.($user->last_name ?? '')));

        return $fullName === 'vendeur pekegno'
            || mb_strtolower((string) $user->email) === 'vendeur@pekegno.local';
    }

    /**
     * @return array<string, string[]>
     */
    private function duplicateNames($staff): array
    {
        return $staff
            ->filter(fn (User $user) => $user->is_active && trim((string) $user->first_name) !== '')
            ->groupBy(fn (User $user) => mb_strtolower(trim(($user->first_name ?? '').' '.($user->last_name ?? ''))))
            ->filter(fn ($group) => $group->count() > 1)
            ->map(fn ($group) => $group->pluck('email')->all())
            ->all();
    }
}
