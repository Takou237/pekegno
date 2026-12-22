<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Services\CertificateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Vérification publique d'un certificat : aucune authentification, seules les
 * informations nécessaires à la preuve sont exposées (jamais l'email).
 * Accès par numéro (QR code) ou recherche par nom.
 */
class PublicCertificateController extends Controller
{
    public function __construct(private readonly CertificateService $certificates) {}

    public function verify(string $serial): JsonResponse
    {
        $certificate = Certificate::query()
            ->with([
                'enrollment' => fn ($q) => $q->with([
                    'course:id,name',
                    'learner:id,first_name,last_name',
                ]),
                'session:id,start_at,end_at,agency_id',
                'session.agency:id,name,city',
            ])
            ->where('number', trim($serial))
            ->first();

        if (! $certificate) {
            return response()->json([
                'valid' => false,
                'message' => 'Certificat introuvable.',
            ], 404);
        }

        return response()->json($this->present($certificate));
    }

    /**
     * Recherche publique : par numéro exact, ou par nom (au moins 3 lettres,
     * nom et prénom dans n'importe quel ordre). 20 résultats au plus.
     */
    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 3) {
            return response()->json([
                'data' => [],
                'message' => 'Saisir au moins 3 caractères (nom ou numéro du certificat).',
            ], 422);
        }

        $needle = '%'.mb_strtolower(preg_replace('/\s+/', ' ', $q)).'%';

        $results = Certificate::query()
            ->with([
                'enrollment' => fn ($eq) => $eq->with([
                    'course:id,name',
                    'learner:id,first_name,last_name',
                ]),
                'session:id,start_at,end_at,agency_id',
                'session.agency:id,name,city',
            ])
            ->where(function ($w) use ($q, $needle) {
                $w->where('number', $q)
                    ->orWhereHas('enrollment.learner', fn ($l) => $l
                        ->whereRaw("LOWER(COALESCE(first_name, '') || ' ' || COALESCE(last_name, '')) LIKE ?", [$needle])
                        ->orWhereRaw("LOWER(COALESCE(last_name, '') || ' ' || COALESCE(first_name, '')) LIKE ?", [$needle]));
            })
            ->orderByDesc('issued_on')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => $results->map(fn (Certificate $c) => $this->present($c))->values(),
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Certificate $certificate): array
    {
        $learner = $certificate->enrollment?->learner;
        $status = $certificate->validity_status;

        return [
            'valid' => $status === Certificate::STATUS_ISSUED,
            'status' => $certificate->status,
            'validity_status' => $status,
            'number' => $certificate->number,
            'issued_on' => $certificate->issued_on?->toDateString(),
            'expires_on' => $certificate->expires_on?->toDateString(),
            'mention' => $certificate->mention,
            'revoked_reason' => $status === Certificate::STATUS_REVOKED ? $certificate->revoked_reason : null,
            'learner' => trim(($learner?->first_name ?? '').' '.($learner?->last_name ?? '')) ?: null,
            'course' => $certificate->enrollment?->course?->name,
            'period' => [
                'from' => $certificate->session?->start_at?->toDateString(),
                'to' => $certificate->session?->end_at?->toDateString(),
            ],
            'site' => $certificate->session?->agency?->city ?: $certificate->session?->agency?->name,
            'verification_url' => $this->certificates->verificationUrl($certificate),
            'qr' => $this->certificates->qrDataUri($this->certificates->verificationUrl($certificate)),
        ];
    }
}
