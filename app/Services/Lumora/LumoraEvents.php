<?php

namespace App\Services\Lumora;

use App\Models\LumoraConnection;
use App\Models\LumoraSyncedBooking;
use App\Models\LumoraSyncedClient;
use App\Models\LumoraWebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/**
 * أحداث لامورا: الاستقبال (التوقيع ومنع التكرار) ثم المعالجة.
 *
 * المعالجة تقرأ الحجز من لامورا: محتوى الحدث قد لا يحمل الحجز كاملاً.
 */
class LumoraEvents
{
    public const MAX_BYTES = 256 * 1024;
    public const MAX_SKEW = 300;

    /** نوع التغيير الذي تبني عليه القواعد وسطر الموظف. */
    public const KINDS = ['created', 'confirmed', 'rescheduled', 'cancelled', 'completed', 'no_show'];

    public function __construct(private LumoraMirror $mirror)
    {
    }

    // ───────────────────── الاستقبال ─────────────────────

    /** التوقيع على «timestamp.eventId.rawBody»، وأي v1 مطابق يكفي (تدوير السر). */
    public static function signed(Request $request, string $secret, string $raw): bool
    {
        $timestamp = (string) $request->header('Lumora-Timestamp', '');
        $eventId = (string) $request->header('Lumora-Event-Id', '');

        if (!ctype_digit($timestamp) || $eventId === '' || abs(now()->timestamp - (int) $timestamp) > self::MAX_SKEW) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$eventId}.{$raw}", $secret);

        foreach (explode(',', (string) $request->header('Lumora-Signature', '')) as $part) {
            [$version, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($version === 'v1' && hash_equals($expected, $value)) {
                return true;
            }
        }

        return false;
    }

    /** @return int|null الصف الجديد، أو null إن وصل الحدث من قبل. */
    public static function store(LumoraConnection $connection, array $event): ?int
    {
        try {
            $row = LumoraWebhookEvent::create([
                'connection_id' => $connection->id,
                'organization_id' => $connection->organization_id,
                'event_id' => mb_substr((string) $event['event_id'], 0, 100),
                'event' => mb_substr((string) ($event['event'] ?? ''), 0, 64),
                'branch_id' => isset($event['branch_id']) ? mb_substr((string) $event['branch_id'], 0, 64) : null,
                'resource_type' => isset($event['resource']['type']) ? mb_substr((string) $event['resource']['type'], 0, 32) : null,
                'resource_id' => isset($event['resource']['id']) ? mb_substr((string) $event['resource']['id'], 0, 64) : null,
                'resource_version' => is_numeric($event['resource']['version'] ?? null) ? (int) $event['resource']['version'] : null,
                'origin_channel' => isset($event['origin']['channel']) ? mb_substr((string) $event['origin']['channel'], 0, 32) : null,
                'occurred_at' => isset($event['occurred_at']) ? \Carbon\CarbonImmutable::parse($event['occurred_at'])->utc() : null,
                'payload' => self::withoutHealth($event),
                'status' => LumoraWebhookEvent::PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $row->id;
    }

    /** الملف الصحي لا يُحفظ عندنا أبداً، ولا أي مفتاح فيه health. */
    public static function withoutHealth(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && str_contains(strtolower($key), 'health')) {
                unset($value[$key]);
            } elseif (is_array($item)) {
                $value[$key] = self::withoutHealth($item);
            }
        }

        return $value;
    }

    // ───────────────────── المعالجة ─────────────────────

    /**
     * @return array{kind: ?string, booking: ?LumoraSyncedBooking, stale: bool}
     * @throws LumoraException تُعاد المحاولة لاحقاً.
     */
    public function process(LumoraWebhookEvent $event): array
    {
        $connection = $event->connection;
        $branchId = (string) $event->branch_id;
        $none = ['kind' => null, 'booking' => null, 'stale' => false];

        if (str_starts_with($event->event, 'client.')) {
            $this->client($connection, $branchId, $event);

            return $none;
        }

        if (!str_starts_with($event->event, 'booking.') || !$event->resource_id) {
            return $none;
        }

        $known = LumoraSyncedBooking::where('connection_id', $connection->id)->where('booking_id', $event->resource_id)->first();
        if ($known?->version !== null && $event->resource_version !== null && $event->resource_version < $known->version) {
            return ['stale' => true] + $none;
        }

        if ($event->event === 'booking.deleted') {
            $booking = $this->mirror->deleteBooking($connection, $branchId, $event->resource_id, (array) ($event->payload['data'] ?? []), $event->resource_version);

            return ['kind' => 'deleted', 'booking' => $booking, 'stale' => false];
        }

        $row = $this->read($connection, $branchId, $event->resource_id);
        if ($row === null) {
            $booking = $this->mirror->deleteBooking($connection, $branchId, $event->resource_id, [], $event->resource_version);

            return ['kind' => null, 'booking' => $booking, 'stale' => false];
        }

        $this->knowClient($connection, $branchId, $row);
        [$before, $after] = $this->mirror->booking($connection, $branchId, $row, $event->resource_version, true);

        return ['kind' => $this->kind($event, $before, $after), 'booking' => $after, 'stale' => false];
    }

    private function kind(LumoraWebhookEvent $event, ?LumoraSyncedBooking $before, LumoraSyncedBooking $after): ?string
    {
        return match ($event->event) {
            'booking.created' => 'created',
            'booking.status_changed' => match ((string) ($event->payload['data']['to'] ?? $after->status)) {
                'confirmed' => 'confirmed',
                'cancelled' => 'cancelled',
                'completed' => 'completed',
                'no_show' => 'no_show',
                default => null,
            },
            // يصل أيضاً لتغيّر الموظف أو الملاحظات أو المبالغ: المهم الموعد.
            'booking.updated' => $before?->notified_start_at !== null && $after->start_at !== null
                && !$before->notified_start_at->equalTo($after->start_at) ? 'rescheduled' : null,
            default => null,
        };
    }

    /** null = الحجز لم يعد موجوداً في لامورا. */
    private function read(LumoraConnection $connection, string $branchId, string $bookingId): ?array
    {
        try {
            $data = LumoraClient::background($connection)->get("/bookings/{$bookingId}", ['branch_id' => $branchId])['data'] ?? null;
        } catch (LumoraException $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }

        return is_array($data) && !empty($data['id']) ? $data : null;
    }

    /**
     * عميل لم تصل النسخة المحلية إليه بعد (حجز أول، أو حدث سبق client.created):
     * يُقرأ من لامورا، فرقم الحجز المحلي يحتاج كود دولته.
     */
    private function knowClient(LumoraConnection $connection, string $branchId, array $row): void
    {
        $clientId = LumoraMirror::clientId($row);
        $customer = (array) ($row['customer'] ?? []);
        if ($clientId === null || LumoraMirror::phone($customer['phone'] ?? null, $customer['phone_country_code'] ?? null) !== null
            || LumoraSyncedClient::where('connection_id', $connection->id)->where('client_id', $clientId)->whereNotNull('phone_e164')->exists()) {
            return;
        }

        try {
            $data = LumoraClient::background($connection)->get("/clients/{$clientId}", ['branch_id' => $branchId])['data'] ?? [];
        } catch (LumoraException $e) {
            if ($e->status === 404) {
                return;
            }
            throw $e;
        }

        $this->mirror->client($connection, $branchId, self::withoutHealth($data));
    }

    private function client(LumoraConnection $connection, string $branchId, LumoraWebhookEvent $event): void
    {
        $clientId = (string) ($event->resource_id ?: ($event->payload['data']['id'] ?? ''));
        if ($clientId === '') {
            return;
        }

        // بيانات الحدث قد تكون ناقصة (الاسم والرقم وحدهما)، فتمسح الوسوم وآخر
        // زيارة. العميل يُقرأ من لامورا دائماً، كالحجز.
        try {
            $data = LumoraClient::background($connection)->get("/clients/{$clientId}", ['branch_id' => $branchId])['data'] ?? [];
        } catch (LumoraException $e) {
            // لم يعد في هذا الفرع: اتمسح أو اتشال منه.
            if ($e->status === 404) {
                $this->mirror->forgetClient($connection, $branchId, $clientId);

                return;
            }
            throw $e;
        }

        $this->mirror->client($connection, $branchId, self::withoutHealth($data));
    }
}
