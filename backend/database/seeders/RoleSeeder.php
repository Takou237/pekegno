<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['name' => 'super-admin', 'description' => 'Accès complet à l\'ensemble de l\'application'],
            ['name' => 'direction-generale', 'description' => 'Pilote tout le groupe (mêmes pouvoirs que le super-admin, sans voir le super-admin)'],
            ['name' => 'directeur', 'description' => 'Dirige le pays qui lui est attribué (agences, équipes, comptabilité de ce pays)'],
            ['name' => 'responsable-agence', 'description' => 'Gère une agence, ses commerciaux, factures et promotions'],
            ['name' => 'responsable-departement', 'description' => 'Gère un département et ses équipes'],
            ['name' => 'commercial', 'description' => 'Suit sa clientèle, crée des factures et gagne des points'],
            ['name' => 'caissier', 'description' => 'Encaisse les paiements et édite les factures'],
            ['name' => 'comptable', 'description' => 'Consulte et exporte les factures et la comptabilité'],
            ['name' => 'formateur', 'description' => 'Consulte le catalogue de services et les promotions'],
            ['name' => 'client', 'description' => 'Compte client enregistré lors de l\'inscription en ligne'],
            ['name' => 'community-manager', 'description' => 'Exécute les prestations Agency auxquelles il est affecté'],
        ];

        foreach ($roles as $role) {
            Role::updateOrCreate(['name' => $role['name']], ['description' => $role['description']]);
        }

        // Construction des permissions "entité.action"
        $p = fn (string $entity, array $actions): array => array_map(
            fn (string $action): string => "$entity.$action",
            $actions
        );

        $all = PermissionSeeder::permissionNames();

        $assignments = [
            'super-admin' => $all,
            'direction-generale' => $all,
            // Directeur : mêmes droits que la direction, limités à son pays par le périmètre.
            'directeur' => $all,
            'responsable-agence' => array_merge(
                $p('prospects', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('agencies', ['consulter', 'modifier', 'exporter']),
                $p('departments', ['consulter', 'creer', 'modifier', 'exporter']),
                $p('categories', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('services', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('products', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('promotions', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('users', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('clients', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('commercials', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter', 'reporting']),
                $p('employes', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('countries', ['consulter']),
                $p('cities', ['consulter']),
                $p('invoices', ['consulter', 'creer', 'modifier', 'imprimer', 'annuler', 'encaisser', 'exporter']),
                $p('stats', ['consulter']),
                $p('tresories', ['consulter', 'modifier']),
                $p('comptabilite', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('accounting-categories', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('bilans', ['consulter', 'exporter']),
                $p('abonnements', ['consulter', 'creer', 'modifier', 'supprimer', 'renouveler']),
                $p('courses', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('sessions', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('enrollments', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('orders', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('reports', ['consulter', 'exporter']),
                $p('depenses', ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'encaisser', 'exporter']),
                $p('entrees', ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'encaisser', 'exporter']),
                $p('commissions', ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'encaisser', 'exporter']),
                $p('entreprises', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('opportunites', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('activites', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('presences', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('certificats', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('contrats', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('modules', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('vendeurs', ['consulter', 'creer', 'modifier', 'supprimer']),
                // Agency — D9 : le chef d'agence valide les prestations de son périmètre.
                $p('packages', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('prestations', ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'exporter']),
                $p('prestation-actions', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('equipe-client', ['consulter', 'gerer']),
                $p('examens', ['consulter', 'creer']),
            ),
            'responsable-departement' => array_merge(
                $p('prospects', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('agencies', ['consulter', 'modifier', 'exporter']),
                $p('departments', ['consulter', 'creer', 'modifier', 'exporter']),
                $p('categories', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('services', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('products', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('promotions', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('users', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('clients', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('commercials', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter', 'reporting']),
                $p('invoices', ['consulter', 'creer', 'modifier', 'imprimer', 'annuler', 'encaisser', 'exporter']),
                $p('stats', ['consulter']),
                $p('tresories', ['consulter', 'modifier']),
                $p('comptabilite', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('accounting-categories', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('bilans', ['consulter', 'exporter']),
                $p('courses', ['consulter', 'creer', 'modifier']),
                $p('sessions', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('enrollments', ['consulter', 'creer', 'modifier']),
                $p('orders', ['consulter', 'creer', 'modifier']),
                $p('reports', ['consulter', 'exporter']),
                $p('depenses', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('entrees', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('commissions', ['consulter', 'supprimer', 'exporter']),
                $p('countries', ['consulter']),
                $p('cities', ['consulter']),
                $p('entreprises', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('opportunites', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('activites', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('presences', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('certificats', ['consulter', 'creer', 'modifier']),
                $p('contrats', ['consulter', 'creer', 'modifier']),
                $p('modules', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('vendeurs', ['consulter', 'creer', 'modifier', 'supprimer']),
                // Agency — pas de `prestations.valider` (D9 : chef d'agence + direction).
                $p('packages', ['consulter', 'creer', 'modifier']),
                $p('prestations', ['consulter', 'creer', 'modifier', 'exporter']),
                $p('prestation-actions', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('equipe-client', ['consulter', 'gerer']),
                $p('examens', ['consulter', 'creer']),
            ),
            'commercial' => array_merge(
                $p('prospects', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('clients', ['consulter', 'creer', 'modifier', 'supprimer']),
                // clients.modifier : le commercial peut corriger les informations des
                // apprenants qu'il a créés (fiche d'apprenant éditable).
                // reporting : le commercial consulte son propre « Rapport commercial mensuel ».
                $p('commercials', ['consulter', 'reporting']),
                $p('employes', ['consulter']),
                $p('services', ['consulter']),
                $p('products', ['consulter']),
                $p('categories', ['consulter']),
                $p('promotions', ['consulter']),
                // countries.consulter sert au sélecteur de pays du formulaire apprenant
                // (formulaire "Nouvelle inscription" côté commercial).
                $p('countries', ['consulter']),
                $p('invoices', ['consulter', 'creer', 'imprimer', 'annuler']),
                $p('stats', ['consulter']),
                $p('orders', ['consulter', 'creer', 'modifier']),
                $p('reports', ['consulter', 'exporter']),
                $p('entreprises', ['consulter', 'creer', 'modifier']),
                $p('opportunites', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('activites', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('presences', ['consulter']),
                $p('certificats', ['consulter']),
                $p('contrats', ['consulter', 'creer']),
                $p('courses', ['consulter']),
                $p('sessions', ['consulter']),
                $p('enrollments', ['consulter', 'creer']),
                // Agency : le commercial vend packages et prestations, et ne voit que les siennes.
                $p('packages', ['consulter']),
                $p('prestations', ['consulter', 'creer']),
                $p('prestation-actions', ['consulter']),
                $p('equipe-client', ['consulter']),
            ),
            'caissier' => array_merge(
                // Le caissier vend au guichet et inscrit des apprenants aux formations :
                // il peut créer des clients (nouveau apprenant dans le formulaire
                // d'inscription), créer/modifier des inscriptions et vendre (factures).
                // countries.consulter sert au sélecteur de pays du formulaire apprenant.
                // Matrice validée (T0.6 / Lot 9) : le caissier ne supprime pas de
                // client — la suppression reste à l'administration.
                $p('clients', ['consulter', 'creer', 'modifier']),
                $p('countries', ['consulter']),
                $p('services', ['consulter']),
                $p('products', ['consulter']),
                $p('categories', ['consulter']),
                // employes.consulter : la vente au guichet rattache la facture au profil
                // employé du caissier (commercial_id) pour que ses ventes remontent dans
                // ses stats — le formulaire cherche ce profil via GET /employees.
                $p('employes', ['consulter']),
                $p('invoices', ['consulter', 'creer', 'imprimer', 'encaisser', 'valider']),
                // Comptabilité de son agence en lecture seule (matrice validée T0.6) :
                // la saisie et la suppression d'écritures reviennent au comptable et
                // à l'administration ; le caissier consulte et exporte.
                $p('comptabilite', ['consulter', 'exporter']),
                $p('accounting-categories', ['consulter']),
                $p('bilans', ['consulter', 'exporter']),
                $p('abonnements', ['consulter', 'creer', 'renouveler']),
                $p('courses', ['consulter']),
                $p('sessions', ['consulter']),
                $p('enrollments', ['consulter', 'creer', 'modifier']),
                $p('orders', ['consulter']),
                $p('reports', ['consulter']),
                $p('depenses', ['consulter', 'creer', 'encaisser']),
                $p('entrees', ['consulter', 'creer', 'encaisser']),
                $p('commissions', ['consulter', 'encaisser']),
                $p('stats', ['consulter']),
                $p('contrats', ['consulter']),
                $p('tresories', ['consulter', 'modifier']),
                // Agency (K1) : le caissier vend des packages au guichet et crée + valide
                // directement les prestations de son périmètre. Il exécute aussi les
                // actions qui lui sont attribuées (Enregistrer la réalisation).
                $p('packages', ['consulter']),
                $p('prestations', ['consulter', 'creer', 'valider']),
                $p('prestation-actions', ['consulter', 'modifier']),
            ),
            'comptable' => array_merge(
                $p('clients', ['consulter', 'modifier', 'supprimer', 'exporter']),
                $p('commercials', ['consulter', 'exporter', 'reporting']),
                $p('employes', ['consulter', 'exporter']),
                $p('services', ['consulter']),
                $p('products', ['consulter']),
                $p('categories', ['consulter']),
                $p('invoices', ['consulter', 'imprimer', 'encaisser', 'exporter']),
                $p('stats', ['consulter']),
                $p('comptabilite', ['consulter', 'creer', 'modifier', 'supprimer', 'exporter']),
                $p('accounting-categories', ['consulter', 'creer', 'modifier', 'supprimer']),
                $p('bilans', ['consulter', 'exporter']),
                $p('abonnements', ['consulter']),
                $p('courses', ['consulter']),
                $p('sessions', ['consulter']),
                $p('enrollments', ['consulter']),
                $p('orders', ['consulter']),
                $p('reports', ['consulter', 'exporter']),
                $p('depenses', ['consulter', 'creer', 'modifier', 'valider', 'encaisser', 'exporter']),
                $p('entrees', ['consulter', 'creer', 'modifier', 'valider', 'encaisser', 'exporter']),
                $p('commissions', ['consulter', 'creer', 'modifier', 'valider', 'encaisser', 'exporter']),
                $p('entreprises', ['consulter', 'exporter']),
                $p('opportunites', ['consulter', 'exporter']),
                $p('activites', ['consulter']),
                $p('certificats', ['consulter']),
                $p('contrats', ['consulter']),
                $p('packages', ['consulter']),
                $p('prestations', ['consulter', 'exporter']),
            ),
            'formateur' => array_merge(
                $p('services', ['consulter']),
                $p('products', ['consulter']),
                $p('categories', ['consulter']),
                $p('promotions', ['consulter']),
                $p('courses', ['consulter']),
                $p('sessions', ['consulter', 'creer', 'modifier']),
                $p('enrollments', ['consulter', 'creer', 'modifier']),
                $p('presences', ['consulter', 'modifier']),
                $p('modules', ['consulter']),
                $p('vendeurs', ['consulter']),
                // Écriture limitée aux formations qu'il anime (ExamController).
                $p('examens', ['consulter', 'creer']),
                $p('certificats', ['consulter']),
            ),
        ];

        // Community-manager : un employé qui vend comme les autres (toutes les
        // fonctionnalités du commercial : ventes, prospects, rapport…) et qui
        // exécute en plus les prestations dont il est équipier. (La décision T0.6
        // « exécutant sans vente » a été annulée par le client le 13/11.)
        $assignments['community-manager'] = array_values(array_unique(array_merge(
            $assignments['commercial'],
            $p('clients', ['consulter', 'modifier']),
            $p('packages', ['consulter']),
            $p('prestations', ['consulter']),
            $p('prestation-actions', ['consulter', 'modifier']),
            $p('equipe-client', ['consulter']),
            // Espace formateur : un community-manager lié à un profil formateur
            // garde ses formations, ses apprenants et ses feuilles de présence.
            $p('courses', ['consulter']),
            $p('sessions', ['consulter']),
            $p('enrollments', ['consulter']),
            $p('presences', ['consulter']),
            $p('modules', ['consulter']),
        )));

        $assignments += [
            'client' => array_merge(
                $p('services', ['consulter']),
                $p('products', ['consulter']),
                $p('categories', ['consulter']),
                $p('courses', ['consulter']),
                $p('sessions', ['consulter']),
                $p('enrollments', ['consulter']),
            ),
        ];

        $permissions = DB::table('permissions')->pluck('id', 'name');
        $rolesMap = DB::table('roles')->pluck('id', 'name');

        DB::table('role_permission')->delete();

        $rolePermissions = [];

        foreach ($assignments as $roleName => $permNames) {
            $roleId = $rolesMap[$roleName] ?? null;
            if (! $roleId) {
                continue;
            }

            foreach ($permNames as $permName) {
                $permId = $permissions[$permName] ?? null;
                if ($permId) {
                    $rolePermissions[] = [
                        'role_id' => $roleId,
                        'permission_id' => $permId,
                    ];
                }
            }
        }

        DB::table('role_permission')->insert($rolePermissions);
    }
}
