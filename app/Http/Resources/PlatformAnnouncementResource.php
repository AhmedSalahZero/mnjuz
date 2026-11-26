<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * الرسالة الجماعية كما تعرضها صفحات الأدمن. التواريخ ISO (الواجهة تنسّقها):
 * لا DateTimeHelper::formatDate لكل صفّ، فهو استعلامان لكل نداء.
 */
class PlatformAnnouncementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $audience = $this->audience ?? [];
        $creator = $this->relationLoaded('creator') ? $this->creator : null;

        return [
            'uuid' => $this->uuid,
            'channel' => $this->channel,
            'title' => $this->title,
            'body' => $this->body,
            'status' => $this->status,
            'last_error' => $this->last_error,
            'audience' => [
                'type' => $audience['type'] ?? null,
                'plan_names' => array_values($audience['plan_names'] ?? []),
                'organizations_count' => count($audience['organization_ids'] ?? []),
            ],
            'created_by' => $creator ? trim($creator->first_name . ' ' . $creator->last_name) : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'counts' => $this->when($this->total_count !== null, fn () => [
                'total' => (int) $this->total_count,
                'pending' => (int) $this->pending_count,
                'sent' => (int) $this->sent_count,
                'read' => (int) $this->read_count,
                'failed' => (int) $this->failed_count,
                'skipped' => (int) $this->skipped_count,
            ]),
        ];
    }
}
