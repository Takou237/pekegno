<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'mode' => $this->mode,
            'categories' => $this->whenLoaded('categories', fn () => $this->categories->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'color' => $c->color,
                'icon' => $c->icon,
            ]) ?? []),
            'price' => (float) $this->price,
            'effective_price' => (float) $this->effective_price,
            'duration_hours' => $this->duration_hours,
            'duration_type' => $this->duration_type,
            'duration_months' => $this->duration_months,
            'objective' => $this->objective,
            'prerequisites' => $this->prerequisites,
            'cover_image' => $this->cover_image,
            'presentation_video' => $this->presentation_video,
            'agency' => $this->whenLoaded('agency', fn () => [
                'id' => $this->agency?->id,
                'name' => $this->agency?->name,
                'code' => $this->agency?->code,
                'city' => $this->agency?->city,
            ]),
            'agency_id' => $this->agency_id,
            'availability' => $this->agency_id ? 'agency' : 'global',
            'is_active' => $this->is_active,
            'is_public' => (bool) $this->is_public,
            'exam_required_for_certificate' => $this->exam_required_for_certificate === null ? true : (bool) $this->exam_required_for_certificate,
            'sessions_count' => $this->whenCounted('sessions'),
            'modules_count' => $this->whenCounted('modules'),
            'formation_enrollments_count' => $this->whenCounted('formationEnrollments'),
            'promotions' => PromotionResource::collection($this->whenLoaded('promotions')),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
