<?php

namespace App\Console\Commands;

use App\Models\SellerProfile;
use App\Services\CommissionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * P19 (retour client du 01/12) : le bouton « Recalculer les commissions » de la
 * fiche formateur est remplacé par cette tâche planifiée (chaque nuit). Elle
 * crée les commissions manquantes des paiements déjà encaissés, pour chaque
 * profil vendeur actif ; elle est sans effet sur ce qui existe déjà (rejouable).
 * Une erreur sur un vendeur est journalisée et n'arrête pas les autres.
 */
class RecalculateSellerCommissionsCommand extends Command
{
    protected $signature = 'commissions:recalculate {--seller= : id d\'un profil vendeur (sinon tous les profils actifs)}';

    protected $description = 'Crée les commissions manquantes des paiements encaissés (profils vendeurs).';

    public function handle(CommissionService $commissions): int
    {
        $profiles = SellerProfile::query()
            ->when($this->option('seller'), fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->where('is_active', true))
            ->get();

        $created = 0;
        $failed = 0;

        foreach ($profiles as $profile) {
            try {
                $result = $commissions->recalculateForSellerProfile($profile);
                $created += $result['created'];
            } catch (Throwable $e) {
                $failed++;
                Log::error('commissions:recalculate — échec pour le profil vendeur', [
                    'seller_profile_id' => $profile->id,
                    'error' => $e->getMessage(),
                ]);
                $this->error("Profil {$profile->id} : {$e->getMessage()}");
            }
        }

        $this->info("{$profiles->count()} profil(s) traité(s), {$created} commission(s) créée(s), {$failed} échec(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
