<?php

namespace App\Observers\Concerns;

use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

trait LogsActivity
{
    protected function logActivity(string $entityType, string $action, Model $model, ?array $oldValues = null, ?array $newValues = null): void
    {
        $request = request();

        if (! $request) {
            return;
        }

        app(ActivityLogger::class)->log(
            action: $action,
            entityType: $entityType,
            entityId: $model->getKey(),
            description: $this->activityDescription($entityType, $action, $model),
            oldValues: $oldValues,
            newValues: $newValues,
            request: $request,
        );
    }

    /** P1 : libellé lisible au journal (« Département « Academy » modifié »). */
    private function activityDescription(string $entityType, string $action, Model $model): string
    {
        [$label, $feminine] = match ($entityType) {
            'agency' => ['Agence', true],
            'department' => ['Département', false],
            'service' => ['Service', false],
            'category' => ['Catégorie', true],
            default => [ucfirst(str_replace('_', ' ', $entityType)), false],
        };
        $e = $feminine ? 'e' : '';
        $verb = match ($action) {
            'created' => "créé{$e}",
            'updated' => "modifié{$e}",
            'deleted' => "supprimé{$e}",
            'restored' => "restauré{$e}",
            'force_deleted' => "supprimé{$e} définitivement",
            default => $action,
        };
        $name = $model->getAttribute('name') ?? $model->getAttribute('code') ?? $model->getKey();

        return "{$label} « {$name} » {$verb}";
    }
}
