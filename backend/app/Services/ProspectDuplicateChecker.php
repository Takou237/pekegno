<?php

namespace App\Services;

use App\Models\Prospect;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * P22 (retour client du 01/12) : un prospect en double est refusé. Une même
 * personne est reconnue par son téléphone (chiffres seuls, indicatif pays
 * ignoré), son e-mail (sans tenir compte des majuscules) ou son nom complet
 * (prénom + nom, dans un sens ou dans l'autre), parmi les prospects et les
 * clients déjà enregistrés, toutes agences confondues.
 */
class ProspectDuplicateChecker
{
    /** Nombre de chiffres comparés : numéro national sans l'indicatif (+237, +225…). */
    private const PHONE_DIGITS = 8;

    /**
     * @param  array{first_name?: ?string, last_name?: ?string, email?: ?string, phone?: ?string}  $data
     * @return array{field: string, message: string}|null
     */
    public function find(array $data, ?string $ignoreProspectId = null): ?array
    {
        $phone = $this->phoneKey($data['phone'] ?? null);
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $first = mb_strtolower(trim((string) ($data['first_name'] ?? '')));
        $last = mb_strtolower(trim((string) ($data['last_name'] ?? '')));

        $prospects = Prospect::query()
            ->with(['commercial:id,first_name,last_name', 'agency:id,name'])
            ->when($ignoreProspectId, fn ($q) => $q->whereKeyNot($ignoreProspectId));

        if ($phone !== null && ($match = $this->byPhone(clone $prospects, $phone))) {
            return $this->result('phone', 'téléphone', $match);
        }
        if ($email !== '' && ($match = (clone $prospects)->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first())) {
            return $this->result('email', 'e-mail', $match);
        }
        if ($first !== '' && $last !== '' && ($match = $this->byName(clone $prospects, $first, $last)->first())) {
            return $this->result('first_name', 'nom complet', $match);
        }

        // La personne est déjà cliente : ce n'est plus un prospect.
        $clients = User::query()->whereHas('role', fn ($q) => $q->where('name', 'client'));
        if ($phone !== null && ($client = $this->byPhone(clone $clients, $phone))) {
            return $this->clientResult('phone', 'téléphone', $client);
        }
        if ($email !== '' && ($client = (clone $clients)->whereRaw('LOWER(TRIM(email)) = ?', [$email])->first())) {
            return $this->clientResult('email', 'e-mail', $client);
        }
        if ($first !== '' && $last !== '' && ($client = $this->byName(clone $clients, $first, $last)->first())) {
            return $this->clientResult('first_name', 'nom complet', $client);
        }

        return null;
    }

    /** Les 8 derniers chiffres du numéro, ou null s'il est trop court pour comparer. */
    public function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return strlen($digits) >= self::PHONE_DIGITS ? substr($digits, -self::PHONE_DIGITS) : null;
    }

    /** Présélection SQL (LIKE sur la fin du numéro), puis comparaison exacte des chiffres. */
    private function byPhone(Builder $query, string $key): mixed
    {
        // Les séparateurs (espaces, points, tirets) empêchent un LIKE sur plusieurs
        // chiffres : on présélectionne sur le dernier chiffre, puis on compare en PHP.
        return $query->whereNotNull('phone')
            ->where('phone', 'like', '%'.substr($key, -1))
            ->get()
            ->first(fn ($row) => $this->phoneKey($row->phone) === $key);
    }

    private function byName(Builder $query, string $first, string $last): Builder
    {
        return $query->where(fn ($q) => $q
            ->where(fn ($w) => $w->whereRaw('LOWER(TRIM(first_name)) = ?', [$first])->whereRaw('LOWER(TRIM(last_name)) = ?', [$last]))
            ->orWhere(fn ($w) => $w->whereRaw('LOWER(TRIM(first_name)) = ?', [$last])->whereRaw('LOWER(TRIM(last_name)) = ?', [$first])));
    }

    /** @return array{field: string, message: string} */
    private function result(string $field, string $criterion, Prospect $match): array
    {
        $name = trim($match->first_name.' '.$match->last_name);
        $by = $match->commercial ? trim($match->commercial->first_name.' '.$match->commercial->last_name) : null;
        $agency = $match->agency?->name;

        $details = implode(', ', array_filter([$by ? "suivi par {$by}" : null, $agency ? "agence {$agency}" : null]));

        return [
            'field' => $field,
            'message' => "Ce prospect existe déjà (même {$criterion}) : {$name}".($details !== '' ? " ({$details})" : '').'.',
        ];
    }

    /** @return array{field: string, message: string} */
    private function clientResult(string $field, string $criterion, User $client): array
    {
        $name = trim($client->first_name.' '.$client->last_name);

        return [
            'field' => $field,
            'message' => "Cette personne est déjà cliente (même {$criterion}) : {$name}. Retrouvez-la dans la liste des clients.",
        ];
    }
}
