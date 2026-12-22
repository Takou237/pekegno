<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Verrouille les dates de vente et de paiement à la date du jour, sauf
 * dérogation explicite de la direction (avec motif >= 10 car., journée de
 * caisse non clôturée, et trace au journal).
 */
class InvoiceDateService
{
    public const OVERRIDE_ROLES = ['super-admin', 'direction-generale', 'directeur'];

    public function __construct(
        private readonly CashClosingService $cashClosings,
        private readonly ActivityLogger $logger,
    ) {}

    public function canOverride(?User $user): bool
    {
        return in_array($user?->role?->name, self::OVERRIDE_ROLES, true);
    }

    /**
     * @return array{date: string, overridden: bool, old_date: string, reason: ?string}
     */
    public function resolveDate(
        ?User $user,
        ?string $requestedDate,
        string $baselineDate,
        ?string $reason,
        ?string $agencyId,
    ): array {
        if (! $this->canOverride($user) || empty($requestedDate)) {
            return [
                'date' => $baselineDate,
                'overridden' => false,
                'old_date' => $baselineDate,
                'reason' => null,
            ];
        }

        $parsed = Carbon::parse($requestedDate)->toDateString();

        if ($parsed === $baselineDate) {
            return [
                'date' => $baselineDate,
                'overridden' => false,
                'old_date' => $baselineDate,
                'reason' => null,
            ];
        }

        $trimmedReason = trim((string) $reason);
        if (mb_strlen($trimmedReason) < 10) {
            throw ValidationException::withMessages([
                'date_override_reason' => 'Un motif d\'au moins 10 caractères est obligatoire pour modifier la date.',
            ]);
        }

        if ($agencyId && $this->cashClosings->isDayClosed($agencyId, Carbon::parse($parsed))) {
            abort(422, 'Journée de caisse clôturée : impossible d\'utiliser cette date.');
        }

        return [
            'date' => $parsed,
            'overridden' => true,
            'old_date' => $baselineDate,
            'reason' => $trimmedReason,
        ];
    }

    public function logOverride(
        string $entityType,
        string $entityId,
        string $oldDate,
        string $newDate,
        string $reason,
        ?string $agencyId,
    ): void {
        $this->logger->log(
            action: 'date_override',
            entityType: $entityType,
            entityId: $entityId,
            description: "Dérogation de date ({$oldDate} → {$newDate}) : {$reason}",
            oldValues: ['date' => $oldDate],
            newValues: ['date' => $newDate, 'reason' => $reason],
            agencyId: $agencyId,
        );
    }
}
