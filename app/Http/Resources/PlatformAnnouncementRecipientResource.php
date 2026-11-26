<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** منشأة في تفاصيل رسالة جماعية: مالكها، وما جرى للرسالة عندها. */
class PlatformAnnouncementRecipientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $organization = $this->organization;
        $user = $this->user;

        return [
            'id' => $this->id,
            'organization' => $organization ? ['uuid' => $organization->uuid, 'name' => $organization->name] : null,
            'owner' => $user ? [
                'name' => trim($user->first_name . ' ' . $user->last_name),
                'email' => $user->email,
            ] : null,
            'status' => $this->status,
            'skip_reason' => $this->skip_reason,
            'error' => $this->error,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
        ];
    }
}
