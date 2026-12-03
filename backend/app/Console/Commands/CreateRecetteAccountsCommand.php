<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Models\Department;
use App\Models\Role;
use App\Models\Trainer;
use App\Models\User;
use App\Services\ChiefAssignmentService;
use App\Services\CommercialProfileService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Comptes de recette du site de TEST (cahier de test du 03/12) : un compte par
 * rôle, sur de vraies boîtes Gmail (alias « +… » qui arrivent dans la même
 * boîte), pour tester aussi ce qui envoie un e-mail (code 2FA, mot de passe
 * oublié, notifications). Les comptes qui portent déjà ces adresses sont
 * d'abord supprimés (suppression douce : l'historique reste intact).
 *
 *   php artisan recette:comptes              # simulation : affiche ce qui sera fait
 *   php artisan recette:comptes --apply      # supprime les anciens, crée les comptes
 *
 * Refuse de tourner en production (APP_ENV=production) sauf --force.
 */
class CreateRecetteAccountsCommand extends Command
{
    protected $signature = 'recette:comptes
        {--apply : exécuter (sinon simulation)}
        {--password=Pekegno@2026 : mot de passe commun des comptes}
        {--agency= : agence des comptes (id, code ou nom) ; défaut : première agence commerciale}
        {--force : autoriser l\'exécution en production}';

    protected $description = 'Crée (ou recrée) les comptes de recette, un par rôle, sur de vraies boîtes e-mail.';

    /**
     * Compte => [rôle, prénom, nom, 2FA par e-mail, changement de mot de passe imposé].
     * Les 3 adresses de base sont celles de Mike ; les alias « + » arrivent dans la même boîte.
     */
    public const ACCOUNTS = [
        'michaelkengne7@gmail.com' => ['super-admin', 'Michael', 'Kengne', true, false],
        'kengnem070@gmail.com' => ['direction-generale', 'Mike', 'Kengne', true, false],
        'mikeyken848@gmail.com' => ['caissier', 'Mikey', 'Ken', true, false],
        'kengnem070+dir@gmail.com' => ['directeur', 'Daniel', 'Essomba', true, false],
        'mikeyken848+cpt@gmail.com' => ['comptable', 'Carole', 'Ngo Bassa', true, false],
        'michaelkengne7+ca@gmail.com' => ['responsable-agence', 'Alain', 'Fotso', false, false],
        'michaelkengne7+cd@gmail.com' => ['responsable-departement', 'Brigitte', 'Ondoa', false, false],
        'kengnem070+v1@gmail.com' => ['commercial', 'Paul', 'Mbida', false, false],
        'kengnem070+v2@gmail.com' => ['commercial', 'Sarah', 'Nkeng', false, false],
        'mikeyken848+f1@gmail.com' => ['formateur', 'Eric', 'Tchinda', false, false],
        'mikeyken848+cm@gmail.com' => ['community-manager', 'Linda', 'Abena', false, false],
        'michaelkengne7+cl@gmail.com' => ['client', 'Jeanne', 'Mvondo', false, false],
        'kengnem070+nv@gmail.com' => ['commercial', 'Hervé', 'Kamga', false, true],
    ];

    public function handle(ChiefAssignmentService $chiefs, CommercialProfileService $profiles): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('APP_ENV=production : commande réservée au site de test (--force pour passer outre).');

            return self::FAILURE;
        }

        $agency = $this->agency();
        if (! $agency) {
            $this->error('Aucune agence trouvée : créez une agence ou passez --agency=…');

            return self::FAILURE;
        }
        $academy = Department::where('agency_id', $agency->id)->where('type', Department::TYPE_ACADEMY)->first()
            ?? Department::where('agency_id', $agency->id)->first();

        $apply = (bool) $this->option('apply');
        $password = (string) $this->option('password');

        $this->info(($apply ? 'EXÉCUTION' : 'SIMULATION')." — agence : {$agency->name}".($academy ? " — département : {$academy->name}" : ' — aucun département'));

        $existing = User::withTrashed()
            ->whereIn(DB::raw('LOWER(email)'), array_map('strtolower', array_keys(self::ACCOUNTS)))
            ->whereNull('deleted_at')
            ->get();
        foreach ($existing as $user) {
            $this->line("  suppression de l'ancien compte {$user->email} ({$user->role?->name})");
        }

        if (! $apply) {
            $this->table(['E-mail', 'Rôle'], collect(self::ACCOUNTS)->map(fn ($a, $email) => [$email, $a[0]])->values()->all());
            $this->warn('Simulation : relancer avec --apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($existing, $agency, $academy, $password, $chiefs, $profiles) {
            foreach ($existing as $user) {
                // Libère ses postes (chef d'agence / de département) pour le nouveau compte.
                DB::table('user_assignments')->where('user_id', $user->id)->delete();
                DB::table('department_chiefs')->where('user_id', $user->id)->delete();
                $user->softDeleteAccount();
            }

            foreach (self::ACCOUNTS as $email => [$roleName, $first, $last, $twoFactor, $mustChange]) {
                $role = Role::where('name', $roleName)->firstOrFail();

                $user = User::create([
                    'username' => $this->username($first, $last),
                    'email' => $email,
                    'password' => Hash::make($password),
                    'first_name' => $first,
                    'last_name' => $last,
                    'role_id' => $role->id,
                    'is_active' => true,
                    'is_password_change_required' => $mustChange,
                    'two_factor_enabled' => $twoFactor,
                    // Comme l'activation « par e-mail » de l'écran Profil : un secret est requis.
                    'two_factor_secret' => $twoFactor ? \Illuminate\Support\Facades\Crypt::encrypt(app(\App\Services\TwoFactorService::class)->generateSecretKey()) : null,
                    'two_factor_channel' => 'email', // colonne non nulle ; la 2FA n'est active que si two_factor_enabled
                    'country_id' => $agency->country_id,
                    'registered_agency_id' => $roleName === 'client' ? $agency->id : null,
                ]);

                match ($roleName) {
                    'super-admin', 'direction-generale', 'directeur' => null,
                    'responsable-agence' => $chiefs->promoteToAgencyChief($user, $agency->id),
                    'responsable-departement' => $academy ? $chiefs->promoteToDepartmentChief($user, $academy->id) : null,
                    'client' => $user->assignClientNumber(),
                    // is_primary = chef d'agence (un seul par agence) : jamais pour les autres comptes.
                    default => $user->assignments()->attach($agency->id, ['is_primary' => false, 'department_id' => $roleName === 'formateur' ? $academy?->id : null]),
                };

                if (in_array($roleName, ['commercial', 'community-manager'], true)) {
                    $profiles->ensureFor($user, $agency->id);
                }
                if ($roleName === 'formateur') {
                    Trainer::create([
                        'agency_id' => $agency->id,
                        'user_id' => $user->id,
                        'first_name' => $first,
                        'last_name' => $last,
                        'email' => $email,
                        'is_active' => true,
                    ]);
                }
            }
        });

        $this->table(['E-mail', 'Rôle', 'Mot de passe'], collect(self::ACCOUNTS)->map(fn ($a, $email) => [$email, $a[0], $password])->values()->all());
        $this->info(count(self::ACCOUNTS).' comptes créés.');

        return self::SUCCESS;
    }

    private function agency(): ?Agency
    {
        $ref = (string) $this->option('agency');
        $query = Agency::query()->whereNull('deleted_at');

        if ($ref !== '') {
            return (clone $query)->where(fn ($q) => $q
                ->where('code', $ref)->orWhere('name', $ref)
                ->when(Str::isUuid($ref), fn ($w) => $w->orWhere('id', $ref)))
                ->first();
        }

        return (clone $query)->where('type', '!=', 'administration')->orderBy('created_at')->first()
            ?? $query->orderBy('created_at')->first();
    }

    private function username(string $first, string $last): string
    {
        $base = Str::lower(Str::ascii($first.'.'.str_replace(' ', '', $last)));
        $candidate = $base;
        for ($i = 2; User::withTrashed()->where('username', $candidate)->exists(); $i++) {
            $candidate = $base.$i;
        }

        return $candidate;
    }
}
