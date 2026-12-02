<?php

use App\Models\Commercial;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * P4 : insère de façon idempotente le vendeur général « Vendeur PEKEGNO »
 * (sans connexion possible, commission_type='none', sans agence) pour les
 * ventes sans vendeur identifié.
 */
return new class extends Migration
{
    public function up(): void
    {
        $commercialRoleId = Role::where('name', 'commercial')->value('id');
        if (! $commercialRoleId) {
            return;
        }

        $email = 'vendeur@pekegno.local';

        $user = User::withTrashed()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (! $user) {
            $user = User::create([
                'first_name' => 'Vendeur',
                'last_name' => 'PEKEGNO',
                'username' => 'vendeur-pekegno',
                'email' => $email,
                'password' => Hash::make(Str::random(40)),
                'role_id' => $commercialRoleId,
                'is_active' => true,
                'is_password_change_required' => false,
            ]);
        }

        $commercial = Commercial::withTrashed()
            ->where('user_id', $user->id)
            ->first();

        if (! $commercial) {
            Commercial::create([
                'user_id' => $user->id,
                'agency_id' => null,
                'kind' => 'commercial',
                'first_name' => 'Vendeur',
                'last_name' => 'PEKEGNO',
                'email' => $email,
                'commission_type' => 'none',
                'commission_value' => 0,
                'points_balance' => 0,
                'is_active' => true,
            ]);
        }
    }

    public function down(): void
    {
        // Donnée métier conservée.
    }
};
