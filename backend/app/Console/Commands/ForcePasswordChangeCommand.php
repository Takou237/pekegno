<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Console\Command;

class ForcePasswordChangeCommand extends Command
{
    protected $signature = 'users:force-password-change
        {--role= : Cibler uniquement ce rôle (ex. commercial)}
        {--except-role=client : Exclure ce rôle (client par défaut ; ignoré si --role est fourni)}
        {--dry-run : Compter les comptes sans modifier la base}';

    protected $description = 'Impose le changement de mot de passe à la prochaine connexion (P5)';

    public function handle(ActivityLogger $logger): int
    {
        $roleName = $this->option('role');
        $exceptRole = $this->option('except-role');

        $query = User::query()->where('is_password_change_required', false);

        if (is_string($roleName) && $roleName !== '') {
            $roleId = Role::where('name', $roleName)->value('id');
            if (! $roleId) {
                $this->error("Rôle introuvable : {$roleName}");

                return self::FAILURE;
            }
            $query->where('role_id', $roleId);
        } elseif (is_string($exceptRole) && $exceptRole !== '') {
            $exceptRoleId = Role::where('name', $exceptRole)->value('id');
            if ($exceptRoleId) {
                $query->where(function ($q) use ($exceptRoleId) {
                    $q->whereNull('role_id')->orWhere('role_id', '!=', $exceptRoleId);
                });
            }
        }

        $count = (clone $query)->count();

        if ($this->option('dry-run')) {
            $this->info("[dry-run] {$count} compte(s) seraient marqués pour changement de mot de passe.");

            return self::SUCCESS;
        }

        $updated = $query->update(['is_password_change_required' => true]);

        $logger->log(
            action: 'force_password_change',
            entityType: 'user',
            description: "Changement de mot de passe imposé à {$updated} compte(s) via CLI",
        );

        $this->info("{$updated} compte(s) marqués pour changement de mot de passe à la prochaine connexion.");

        return self::SUCCESS;
    }
}
