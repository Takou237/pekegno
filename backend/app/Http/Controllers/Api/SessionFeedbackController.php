<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Services\ScopeService;
use App\Services\SessionFeedbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class SessionFeedbackController extends Controller
{
    public function __construct(
        private readonly SessionFeedbackService $feedback,
        private readonly ScopeService $scope,
    ) {}

    #[OA\Get(
        path: '/api/courses/{course}/session-feedback',
        summary: 'Retours des apprenants sur les sessions d\'une formation',
        tags: ['Académie — Sessions'],
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Retours agrégés par session et observations'),
            new OA\Response(response: 403, description: 'Hors périmètre'),
            new OA\Response(response: 404, description: 'Formation introuvable'),
        ]
    )]
    public function index(Request $request, Course $course): JsonResponse
    {
        $agencyIds = $this->scope->agencyIds($request->user());

        if ($agencyIds !== null && $course->agency_id !== null && ! in_array($course->agency_id, $agencyIds, true)) {
            abort(403, "Cette formation n'est pas dans votre périmètre.");
        }

        $payload = $this->feedback->forCourse($course);
        $payload['course'] = [
            'id' => $course->id,
            'name' => $course->name,
            'code' => $course->code,
        ];

        return response()->json($payload);
    }
}
