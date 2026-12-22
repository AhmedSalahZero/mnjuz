<?php

namespace App\Services\Lumora;

use App\Models\ChatLog;
use App\Models\ChatTicketLog;
use App\Models\LumoraConnection;
use App\Models\LumoraSyncedBooking;
use App\Models\Setting;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * سطر في محادثة العميل حين يتغيّر حجزه في لامورا، كسطور التذكرة.
 *
 * السطر يُحفظ نصاً جاهزاً (المحادثة تعرضه كما هو)، فيُكتب بلغة مالك
 * المنشأة. بلا جهة اتصال بالرقم لا سطر، ولا تُنشأ جهة اتصال من أجله.
 */
class LumoraStaffLine
{
    /** الحدث ← نص السطر (مفتاح ترجمة). */
    private const TEXTS = [
        'created' => 'Lumora: booking :reference was booked for :time.',
        'confirmed' => 'Lumora: booking :reference was confirmed (:time).',
        'rescheduled' => 'Lumora: booking :reference was moved to :time.',
        'cancelled' => 'Lumora: booking :reference was cancelled (:time).',
        'completed' => 'Lumora: booking :reference was completed.',
        'no_show' => 'Lumora: the customer did not come to booking :reference (:time).',
        'deleted' => 'Lumora: booking :reference was deleted.',
        'flow_unknown' => 'Lumora: a booking from the flow is not confirmed yet. Check the customer bookings in Lumora.',
        'flow_unknown_reschedule' => 'Lumora: a booking change from the flow is not confirmed yet. Check the customer bookings in Lumora.',
        'flow_unknown_cancel' => 'Lumora: a cancellation from the flow is not confirmed yet. Check the customer bookings in Lumora.',
        'flow_done' => 'Lumora: the customer request from the flow was completed (:reference), and the customer got the result.',
        'flow_failed' => 'Lumora: the customer request from the flow could not be completed, and the customer got an apology.',
        'flow_limit' => 'Lumora: the monthly message limit is reached, so the customer did not get the result of their request from the flow. Check the request in Lumora and contact the customer.',
        'flow_channel' => 'Lumora: the channel of this conversation is not in your plan, so the customer did not get the result of their request from the flow. Check the request in Lumora and contact the customer.',
        'flow_unsent' => 'Lumora: we could not confirm that the customer got the result of their request from the flow. Check the request in Lumora and contact the customer.',
    ];

    public static function add(LumoraConnection $connection, string $kind, LumoraSyncedBooking $booking): void
    {
        $contact = LumoraMirror::contactFor((int) $connection->organization_id, $booking->phone_e164);
        if ($contact === null || !isset(self::TEXTS[$kind])) {
            return;
        }

        $locale = self::locale((int) $connection->organization_id);
        $zone = $connection->branch((string) $booking->branch_id)['timezone'] ?? 'Asia/Riyadh';
        $time = $booking->start_at
            ? CarbonImmutable::parse($booking->start_at)->setTimezone($zone)->locale($locale)->isoFormat('dddd D MMMM h:mm A')
            : '';

        self::write((int) $contact->id, __(self::TEXTS[$kind], ['reference' => $booking->reference ?: '—', 'time' => $time], $locale));
    }

    /** سطر بلا حجز معروف (حجز من الـ flow لم تُعرف نتيجته). */
    public static function addText(int $organizationId, int $contactId, string $kind, array $values = []): void
    {
        self::write($contactId, __(self::TEXTS[$kind], $values, self::locale($organizationId)));
    }

    private static function write(int $contactId, string $text): void
    {
        DB::transaction(function () use ($contactId, $text) {
            $id = ChatTicketLog::insertGetId(['contact_id' => $contactId, 'description' => mb_substr($text, 0, 500), 'created_at' => now()]);
            ChatLog::insert(['contact_id' => $contactId, 'entity_type' => 'ticket', 'entity_id' => $id, 'created_at' => now()]);
        });
    }

    /** لغة المالك، ثم لغة المنصة، كما يختار Localization للمستخدم. */
    public static function locale(int $organizationId): string
    {
        $ownerId = Team::where('organization_id', $organizationId)->where('role', 'owner')->orderBy('id')->value('user_id');
        $language = $ownerId ? User::whereKey($ownerId)->value('language') : null;

        return strtolower((string) ($language ?: Setting::where('key', 'default_language')->value('value') ?: 'en'));
    }
}
