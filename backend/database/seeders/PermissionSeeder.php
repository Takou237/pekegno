<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    /**
     * Matrice entité × action. Chaque permission est nommée "entité.action".
     */
    private const GROUPS = [
        'users' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'roles' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'agencies' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'countries' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'cities' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'departments' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'categories' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'services' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'products' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'promotions' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'clients' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'commercials' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter', 'reporting'],
        'employes' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'prospects' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'invoices' => ['consulter', 'creer', 'modifier', 'imprimer', 'annuler', 'encaisser', 'valider', 'exporter'],
        'activity-logs' => ['consulter', 'exporter'],
        'settings' => ['modifier'],
        'stats' => ['consulter'],
        'comptabilite' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'accounting-categories' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'bilans' => ['consulter', 'exporter'],
        'abonnements' => ['consulter', 'creer', 'modifier', 'supprimer', 'renouveler'],
        'tresories' => ['consulter', 'modifier'],
        'courses' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'sessions' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'enrollments' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'orders' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'reports' => ['consulter', 'exporter'],
        'depenses' => ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'encaisser', 'exporter'],
        'entrees' => ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'encaisser', 'exporter'],
        'commissions' => ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'encaisser', 'exporter'],
        'entreprises' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'opportunites' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'activites' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'presences' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'certificats' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'contrats' => ['consulter', 'creer', 'modifier', 'supprimer', 'exporter'],
        'modules' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'vendeurs' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'packages' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'prestations' => ['consulter', 'creer', 'modifier', 'supprimer', 'valider', 'exporter'],
        'prestation-actions' => ['consulter', 'creer', 'modifier', 'supprimer'],
        'equipe-client' => ['consulter', 'gerer'],
        'examens' => ['consulter', 'creer'],
    ];

    private const ACTION_LABELS = [
        'consulter' => 'Consulter',
        'creer' => 'Créer',
        'modifier' => 'Modifier',
        'supprimer' => 'Supprimer',
        'exporter' => 'Exporter',
        'imprimer' => 'Imprimer',
        'annuler' => 'Annuler',
        'encaisser' => 'Encaisser',
        'renouveler' => 'Renouveler',
        'reporting' => 'Reporting',
        'valider' => 'Valider',
        'gerer' => 'Gérer',
    ];

    private const ENTITY_LABELS = [
        'users' => 'les utilisateurs',
        'roles' => 'les rôles',
        'agencies' => 'les agences',
        'countries' => 'les pays',
        'cities' => 'les villes',
        'departments' => 'les départements',
        'categories' => 'les catégories',
        'services' => 'les services',
        'products' => 'les produits',
        'promotions' => 'les promotions',
        'clients' => 'les clients',
        'commercials' => 'les commerciaux',
        'employes' => 'les employés',
        'prospects' => 'les prospects',
        'invoices' => 'les factures',
        'activity-logs' => "le journal d'activité",
        'settings' => 'les réglages',
        'stats' => 'les statistiques',
        'comptabilite' => 'la comptabilité',
        'accounting-categories' => 'les catégories comptables',
        'bilans' => 'les bilans du jour',
        'abonnements' => 'les abonnements',
        'tresories' => 'la trésorerie',
        'courses' => 'les cours',
        'sessions' => 'les sessions de formation',
        'enrollments' => 'les inscriptions aux formations',
        'orders' => 'les commandes',
        'reports' => 'les rapports',
        'depenses' => 'les dépenses',
        'entrees' => "les entrées d'argent",
        'commissions' => 'les commissions',
        'entreprises' => 'les entreprises',
        'opportunites' => 'les opportunités',
        'activites' => 'les activités',
        'presences' => 'les présences',
        'certificats' => 'les certificats',
        'contrats' => 'les contrats',
        'modules' => 'les modules de formation',
        'vendeurs' => 'les profils vendeurs',
        'packages' => 'les packages Agency',
        'prestations' => 'les prestations Agency',
        'prestation-actions' => 'les actions des prestations',
        'equipe-client' => "l'équipe client Agency",
        'examens' => 'les examens',
    ];

    public static function permissionNames(): array
    {
        $names = [];

        foreach (self::GROUPS as $entity => $actions) {
            foreach ($actions as $action) {
                $names[] = "$entity.$action";
            }
        }

        return $names;
    }

    public function run(): void
    {
        // Anciennes permissions génériques (Phase 1/2), remplacées par la matrice entité.action
        Permission::whereIn('name', [
            'creer', 'modifier', 'supprimer', 'exporter', 'consulter', 'imprimer', 'valider', 'encaisser', 'annuler',
        ])->delete();

        foreach (self::GROUPS as $entity => $actions) {
            foreach ($actions as $action) {
                Permission::updateOrCreate(
                    ['name' => "$entity.$action"],
                    [
                        'description' => sprintf('%s : %s', self::ACTION_LABELS[$action], self::ENTITY_LABELS[$entity]),
                    ],
                );
            }
        }
    }
}
