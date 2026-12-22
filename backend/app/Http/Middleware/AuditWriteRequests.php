<?php

namespace App\Http\Middleware;

use App\Services\ActivityLogger;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * P1 (retour client du 01/12) : « le journal d'activité est vide, je ne peux pas
 * savoir qui a fait quoi ». Filet de sécurité : toute écriture réussie de
 * l'espace du personnel (création, modification, suppression, action) qui n'a
 * pas écrit sa propre ligne de journal en reçoit une, générique : qui, quoi, sur
 * quel objet, dans quelle agence, depuis quelle adresse. Le contenu envoyé
 * (mots de passe, fichiers…) n'est jamais enregistré.
 */
class AuditWriteRequests
{
    /** Écritures sans intérêt pour l'audit (session, lecture de notifications…). */
    private const IGNORED = [
        'api/auth/*',
        'api/user/*',
        'api/notifications*',
        'api/*/notifications*',
        'api/uploads',
        'api/heartbeat',
        'api/profile/heartbeat',
    ];

    /** @var array<string, string> libellés des objets (premier segment de l'URL) */
    private const ENTITIES = [
        'invoices' => 'facture', 'expenses' => 'dépense', 'clients' => 'client', 'prospects' => 'prospect',
        'users' => 'utilisateur', 'agencies' => 'agence', 'departments' => 'département', 'countries' => 'pays',
        'courses' => 'formation', 'training-sessions' => 'session', 'trainers' => 'formateur',
        'formation-enrollments' => 'inscription', 'certificates' => 'certificat', 'services' => 'service',
        'products' => 'produit', 'packages' => 'package', 'prestations' => 'prestation', 'contracts' => 'contrat',
        'subscriptions' => 'abonnement', 'commercials' => 'commercial', 'employees' => 'employé',
        'seller-profiles' => 'fiche vendeur', 'commissions' => 'commission', 'commission-rules' => 'règle de commission',
        'treasury' => 'trésorerie', 'cash-closings' => 'clôture de caisse', 'accounting' => 'comptabilité',
        'accounting-categories' => 'catégorie comptable', 'categories' => 'catégorie', 'promotions' => 'promotion',
        'settings' => 'réglages', 'roles' => 'rôle', 'payment-proofs' => 'preuve de paiement',
        'opportunities' => 'opportunité', 'activities' => 'activité CRM', 'ad-campaigns' => 'campagne publicitaire',
        'attendances' => 'présences', 'orders' => 'commande',
    ];

    /** @var array<string, string> verbes d'action (dernier segment de l'URL) */
    private const VERBS = [
        'approve' => 'Approbation', 'reject' => 'Rejet', 'pay' => 'Paiement', 'payments' => 'Encaissement',
        'validate' => 'Validation', 'cancel' => 'Annulation', 'close' => 'Clôture', 'reopen' => 'Réouverture',
        'submit' => 'Soumission', 'restore' => 'Restauration', 'force-delete' => 'Suppression définitive',
        'revoke' => 'Révocation', 'transfer' => 'Transfert', 'transfers' => 'Transfert', 'role' => 'Changement de rôle',
        'reset-password' => 'Réinitialisation du mot de passe', 'chief' => 'Nomination du chef',
        'attendances' => 'Saisie des présences', 'admissions' => 'Admissions', 'certificates' => 'Délivrance de certificats',
        'justification' => 'Justificatif', 'payment-proof' => 'Preuve de paiement', 'pay-remaining' => 'Règlement du reste',
        'subscribe' => 'Souscription', 'convert' => 'Conversion', 'renew' => 'Renouvellement', 'close-all' => 'Clôture groupée',
        'reopen-all' => 'Réouverture groupée',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        ActivityLogger::$loggedThisRequest = false;

        $response = $next($request);

        if ($this->shouldAudit($request, $response)) {
            try {
                // Point de sauvegarde : un échec du journal n'annule jamais l'action
                // (ni la transaction en cours sous PostgreSQL).
                \Illuminate\Support\Facades\DB::transaction(fn () => $this->audit($request));
            } catch (Throwable $e) {
                // Le journal ne doit jamais faire échouer l'action elle-même.
                report($e);
            }
        }

        return $response;
    }

    private function shouldAudit(Request $request, Response $response): bool
    {
        return in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300
            && $request->user() !== null
            && ! ActivityLogger::$loggedThisRequest
            && ! $request->is(...self::IGNORED);
    }

    private function audit(Request $request): void
    {
        $segments = array_values(array_filter(explode('/', (string) $request->route()?->uri())));
        array_shift($segments); // « api »
        $resource = $segments[0] ?? 'action';
        $last = end($segments) ?: $resource;
        $isParam = str_starts_with($last, '{');

        [$entityId, $model] = $this->routeEntity($request);

        $verb = match (true) {
            ! $isParam && $last !== $resource && isset(self::VERBS[$last]) => self::VERBS[$last],
            ! $isParam && $last !== $resource => ucfirst(str_replace('-', ' ', $last)),
            $request->isMethod('DELETE') => 'Suppression',
            $request->isMethod('POST') => 'Création',
            default => 'Modification',
        };
        $entityLabel = self::ENTITIES[$resource] ?? str_replace('-', ' ', $resource);
        $name = $this->displayName($model);

        app(ActivityLogger::class)->log(
            action: match (true) {
                $request->isMethod('DELETE') => 'deleted',
                $request->isMethod('POST') && ($isParam || $last === $resource) => 'created',
                $request->isMethod('POST') => Str::snake(str_replace('-', '_', $last)),
                default => 'updated',
            },
            entityType: Str::singular(str_replace('-', '_', $resource)),
            entityId: $entityId,
            description: trim("{$verb} — {$entityLabel}".($name ? " « {$name} »" : '')),
            request: $request,
            agencyId: $this->existingAgencyId($model?->getAttribute('agency_id')),
        );
    }

    /** @return array{0: ?string, 1: ?Model} premier objet de l'URL (facture, dépense…) */
    private function routeEntity(Request $request): array
    {
        foreach ($request->route()?->parameters() ?? [] as $value) {
            if ($value instanceof Model) {
                return [(string) $value->getKey(), $value];
            }
            if (is_string($value) && Str::isUuid($value)) {
                return [$value, null];
            }
        }

        return [null, null];
    }

    private function displayName(?Model $model): ?string
    {
        if (! $model) {
            return null;
        }

        foreach (['number', 'reference', 'code', 'name'] as $attribute) {
            $value = $model->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        $full = trim(($model->getAttribute('first_name') ?? '').' '.($model->getAttribute('last_name') ?? ''));

        return $full !== '' ? $full : null;
    }

    /** Agence encore présente en base (sinon la clé étrangère du journal refuserait la ligne). */
    private function existingAgencyId(mixed $agencyId): ?string
    {
        return is_string($agencyId) && \Illuminate\Support\Facades\DB::table('agencies')->where('id', $agencyId)->exists()
            ? $agencyId
            : null;
    }
}
