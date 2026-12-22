<?php

namespace App\Http\Resources;

use App\Helpers\DateTimeHelper;
use App\Services\Subscription\PlanChannels;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionPlanResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);
        $data['updated_at'] = DateTimeHelper::formatDate($this->updated_at);
        $data['created_at'] = DateTimeHelper::formatDate($this->created_at);
        // قنوات الباقة لصفحة الأسعار.
        $data['channels'] = PlanChannels::pricing($this->resource);

        return $data;
    }
}
