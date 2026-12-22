<?php

namespace Tests\Feature;

use App\Console\Commands\CreateRecetteAccountsCommand;
use App\Models\Agency;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Comptes de recette (cahier de test du 03/12) : un compte par rôle sur les
 * vraies boîtes de Mike ; les comptes existants avec ces e-mails sont supprimés.
 */
class RecetteAccountsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_accounts_are_created_replayable_and_old_ones_removed(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $agency = Agency::factory()->create();
        Department::create(['agency_id' => $agency->id, 'name' => 'Academy', 'type' => Department::TYPE_ACADEMY]);
        $old = User::factory()->create(['email' => 'kengnem070@gmail.com', 'role_id' => Role::where('name', 'commercial')->value('id')]);

        $this->artisan('recette:comptes')->assertSuccessful(); // simulation : rien ne change
        $this->assertSame(1, User::where('email', 'kengnem070@gmail.com')->count());

        $this->artisan('recette:comptes', ['--apply' => true])->assertSuccessful();
        $this->artisan('recette:comptes', ['--apply' => true])->assertSuccessful(); // rejouable

        $this->assertSoftDeleted('users', ['id' => $old->id]);
        $emails = array_keys(CreateRecetteAccountsCommand::ACCOUNTS);
        $this->assertSame(count($emails), User::whereIn('email', $emails)->count());

        $dg = User::where('email', 'kengnem070@gmail.com')->firstOrFail();
        $this->assertSame('direction-generale', $dg->role->name);
        $this->assertTrue(Hash::check('Pekegno@2026', $dg->password));
        $this->assertTrue($dg->two_factor_enabled);
        $this->assertTrue(User::where('email', 'kengnem070+nv@gmail.com')->value('is_password_change_required'));
        $this->assertNotNull(User::where('email', 'michaelkengne7+cl@gmail.com')->value('client_number'));
    }

    public function test_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('recette:comptes', ['--apply' => true])->assertFailed();
    }
}
