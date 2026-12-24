<?php

namespace App\Services\Salla;

use App\Models\ChatLog;
use App\Models\ChatTicketLog;
use App\Services\Lumora\LumoraStaffLine;
use Illuminate\Support\Facades\DB;

/** سطر للموظف في المحادثة بعد ضغطة العميل، بلغة مالك المنشأة. */
class SallaStaffLine
{
    private const TEXTS = [
        'confirmed' => 'Salla: the customer confirmed order :reference, and it is now in progress.',
        'confirm_changed' => 'Salla: the customer confirmed order :reference, but its status is ":status", so we did not change it.',
        'confirm_not_cod' => 'Salla: the customer confirmed order :reference, but it is no longer cash on delivery, so we did not change it.',
        'confirm_failed' => 'Salla: the customer confirmed order :reference, but we could not change it. Check the order in your Salla dashboard.',
        'cancel_asked' => 'Salla: the customer asked to cancel order :reference. We did not change the order. Contact the customer or cancel it in Salla.',
    ];

    public static function add(int $organizationId, int $contactId, string $kind, array $values): void
    {
        $text = __(self::TEXTS[$kind], $values, LumoraStaffLine::locale($organizationId));

        DB::transaction(function () use ($contactId, $text) {
            $id = ChatTicketLog::insertGetId(['contact_id' => $contactId, 'description' => mb_substr($text, 0, 500), 'created_at' => now()]);
            ChatLog::insert(['contact_id' => $contactId, 'entity_type' => 'ticket', 'entity_id' => $id, 'created_at' => now()]);
        });
    }
}
