<?php

namespace App\Http\Resources;

use App\Helpers\DateTimeHelper;
use App\Services\LocationRequest\TemplateLocationButton;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TemplateResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);

        // Convert updated_at to the organization's timezone and format it
        $updatedAt = DateTimeHelper::convertToOrganizationTimezone($this->updated_at);
        $data['updated_at'] = DateTimeHelper::formatDate($updatedAt);

        // زرّ «طلب الموقع»: علامةٌ فقط، فنصّ رسالة الطلب شأن الخادم.
        $data['location_request'] = TemplateLocationButton::decode($this->resource->location_request ?? null) !== null;

        return $data;
    }
}
