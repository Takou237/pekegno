<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\Certificate;
use App\Models\Country;
use App\Models\Course;
use App\Models\FormationEnrollment;
use App\Models\Role;
use App\Models\Setting;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\CertificateService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Retour du 08/12 : le cachet, le RCCM et le signataire du Cameroun ne doivent
 * pas apparaître sur les certificats des autres pays : chaque pays a les siens.
 */
class CertificateCountryBrandingTest extends TestCase
{
    use RefreshDatabase;

    private function certificateIn(Country $country): Certificate
    {
        $agency = Agency::create(['name' => 'Agence '.$country->name, 'code' => 'A'.$country->code, 'country_id' => $country->id, 'country' => $country->name, 'city' => 'Ville']);
        $course = Course::factory()->create();
        $session = TrainingSession::create(['course_id' => $course->id, 'agency_id' => $agency->id, 'start_at' => '2026-08-01 09:00:00', 'end_at' => '2026-08-30 17:00:00']);
        $enrollment = FormationEnrollment::create([
            'course_id' => $course->id, 'learner_user_id' => User::factory()->create()->id,
            'enrolled_at' => now(), 'status' => FormationEnrollment::STATUS_COMPLETED,
        ]);

        return app(CertificateService::class)->issue($enrollment, $session, User::factory()->create());
    }

    public function test_each_country_prints_its_own_identity_and_falls_back_on_the_group(): void
    {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Setting::set('group_rccm', 'RCCM-GROUPE');
        Setting::set('certificate_signatory_name', 'Signataire Groupe');

        $cameroon = Country::create(['name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF']);
        $ivory = Country::create(['name' => "Côte d'Ivoire", 'code' => 'CI', 'currency_code' => 'XOF']);

        // Saisie par l'écran Pays (Modèle de facture).
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));
        $this->putJson("/api/countries/{$cameroon->id}", [
            'name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF',
            'invoice_settings' => [
                'rccm' => 'RC/DLA/2024/B/123',
                'certificate_signatory_name' => 'Jean Directeur',
                'certificate_signatory_title' => 'Directeur Pays',
            ],
        ])->assertOk();

        $service = app(CertificateService::class);

        $cm = $service->viewData($this->certificateIn($cameroon->fresh()))['branding'];
        $this->assertSame('RC/DLA/2024/B/123', $cm['rccm']);
        $this->assertSame('Jean Directeur', $cm['signatory_name']);
        $this->assertSame('Directeur Pays', $cm['signatory_title']);

        // Côte d'Ivoire non renseignée : rien du Cameroun, valeurs du groupe.
        $ci = $service->viewData($this->certificateIn($ivory))['branding'];
        $this->assertSame('RCCM-GROUPE', $ci['rccm']);
        $this->assertSame('Signataire Groupe', $ci['signatory_name']);
        $this->assertSame('Directeur de certification', $ci['signatory_title']);
    }

    public function test_the_country_settings_tab_saves_for_that_country_only(): void
    {
        // Recette du 08/12 : Cameroun → Paramètres → Signature & cachet, signataire « Mike »,
        // et la Côte d'Ivoire affichait aussi « Mike » (l'onglet écrivait dans le réglage du groupe).
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $cameroon = Country::create(['name' => 'Cameroun', 'code' => 'CM', 'currency_code' => 'XAF',
            'invoice_settings' => ['company_name' => 'PEKEGNO Cameroun SARL', 'footer_lines' => 'NUI : 123']]);
        $ivory = Country::create(['name' => "Côte d'Ivoire", 'code' => 'CI', 'currency_code' => 'XOF']);
        Sanctum::actingAs(User::factory()->create(['role_id' => Role::where('name', 'super-admin')->value('id')]));

        $this->putJson("/api/countries/{$cameroon->id}/document-identity", [
            'rccm' => 'RC/DLA/1', 'certificate_signatory_name' => 'Mike', 'certificate_signatory_title' => 'DG Cameroun',
            'signature_url' => 'https://x/sign-cm.png', 'stamp_url' => 'https://x/stamp-cm.png',
        ])->assertOk()->assertJsonPath('certificate_signatory_name', 'Mike');

        $this->getJson("/api/countries/{$ivory->id}/document-identity")->assertOk()
            ->assertJsonPath('certificate_signatory_name', null)
            ->assertJsonPath('rccm', null)
            ->assertJsonPath('stamp_url', null)
            ->assertJsonPath('signature_url', null);
        $this->assertNull(Setting::get('certificate_signatory_name')); // le groupe n'est pas touché

        // Le reste du modèle de facture du Cameroun est conservé.
        $settings = $cameroon->fresh()->invoice_settings;
        $this->assertSame('PEKEGNO Cameroun SARL', $settings['company_name']);
        $this->assertSame('NUI : 123', $settings['footer_lines']);
        $this->assertSame('https://x/stamp-cm.png', $settings['stamp_url']);
    }
}
