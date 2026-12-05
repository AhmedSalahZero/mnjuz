<?php

namespace App\Services\Lumora;

use App\Models\Contact;
use App\Models\LumoraConnection;
use App\Models\LumoraSyncedBooking;
use App\Models\LumoraSyncedClient;
use App\Services\Messaging\Channel;
use App\Services\PhoneService;
use Carbon\CarbonImmutable;

/**
 * يكتب النسخة المحلية من عملاء لامورا وحجوزاتهم.
 *
 * يكتبها حدث (Webhook) أو مزامنة updated_since. المزامنة لا تكتب version ولا
 * notified_start_at: هذان لما أعلنّاه من الأحداث، فلا تُخفي المزامنة حدثاً
 * وصل بعدها.
 */
class LumoraMirror
{
    /**
     * @return array{0: ?LumoraSyncedBooking, 1: LumoraSyncedBooking} قبل التغيير وبعده.
     */
    public function booking(LumoraConnection $connection, string $branchId, array $row, ?int $version = null, bool $fromEvent = false): array
    {
        $existing = LumoraSyncedBooking::where('connection_id', $connection->id)->where('booking_id', (string) $row['id'])->first();
        $before = $existing ? clone $existing : null;
        $services = collect($row['services'] ?? []);
        $start = self::time($row['start_at'] ?? null);

        $values = [
            'organization_id' => $connection->organization_id,
            'branch_id' => (string) ($row['branch_id'] ?? $branchId),
            'reference' => $row['reference'] ?? null,
            'client_id' => self::clientId($row),
            'phone_e164' => $this->bookingPhone($connection, $row) ?? $existing?->phone_e164,
            'status' => $row['status'] ?? null,
            'start_at' => $start,
            'end_at' => self::time($row['end_at'] ?? null),
            'service_names' => $services->pluck('service_name')->filter()->values()->all(),
            'employee_names' => $services->pluck('employee_name')->filter()->unique()->values()->all(),
            'remote_updated_at' => self::time($row['updated_at'] ?? null),
            'deleted_at' => null,
        ];

        if ($fromEvent) {
            if ($version !== null) {
                $values['version'] = $version;
            }
            $values['notified_start_at'] = $start;
        } elseif ($existing === null) {
            // أول ما نعرف عن الحجز: موعده كما هو الآن.
            $values['notified_start_at'] = $start;
        }

        $after = LumoraSyncedBooking::updateOrCreate(
            ['connection_id' => $connection->id, 'booking_id' => (string) $row['id']],
            $values
        );

        return [$before, $after];
    }

    /**
     * رقم العميل في الحجز محلي بلا كود الدولة («01025894984»)، فيُكمَّل من
     * عميل لامورا في النسخة المحلية.
     */
    private function bookingPhone(LumoraConnection $connection, array $row): ?string
    {
        $customer = (array) ($row['customer'] ?? []);
        $phone = self::phone($customer['phone'] ?? null, $customer['phone_country_code'] ?? null);
        $clientId = self::clientId($row);

        return $phone ?? ($clientId === null ? null : LumoraSyncedClient::where('connection_id', $connection->id)
            ->where('client_id', $clientId)->whereNotNull('phone_e164')->value('phone_e164'));
    }

    public static function clientId(array $row): ?string
    {
        $id = $row['customer']['id'] ?? $row['customer_id'] ?? null;

        return $id === null || $id === '' ? null : (string) $id;
    }

    public function deleteBooking(LumoraConnection $connection, string $branchId, string $bookingId, array $data, ?int $version): ?LumoraSyncedBooking
    {
        $row = LumoraSyncedBooking::firstOrNew(['connection_id' => $connection->id, 'booking_id' => $bookingId]);
        $row->fill([
            'organization_id' => $connection->organization_id,
            'branch_id' => $row->branch_id ?? $branchId,
            'reference' => $row->reference ?? ($data['reference'] ?? null),
            'deleted_at' => now(),
            'version' => $version ?? $row->version,
        ])->save();

        return $row;
    }

    public function client(LumoraConnection $connection, string $branchId, array $row): ?LumoraSyncedClient
    {
        if (empty($row['id'])) {
            return null;
        }

        $client = LumoraSyncedClient::updateOrCreate(
            ['connection_id' => $connection->id, 'branch_id' => $branchId, 'client_id' => (string) $row['id']],
            [
                'organization_id' => $connection->organization_id,
                'phone_e164' => self::phone($row['phone'] ?? null, $row['phone_country_code'] ?? null),
                'name' => isset($row['name']) ? mb_substr((string) $row['name'], 0, 191) : null,
                'tag_ids' => array_values((array) ($row['tag_ids'] ?? [])),
                'group_ids' => array_values((array) ($row['group_ids'] ?? [])),
                'segment_ids' => array_values((array) ($row['segment_ids'] ?? [])),
                'last_visit_at' => self::time($row['last_visit_at'] ?? null),
                'remote_updated_at' => self::time($row['updated_at'] ?? null),
            ]
        );

        // حجوزاته التي نُسخت قبله بلا رقم.
        if ($client->phone_e164 !== null) {
            LumoraSyncedBooking::where('connection_id', $connection->id)->where('client_id', $client->client_id)
                ->whereNull('phone_e164')->update(['phone_e164' => $client->phone_e164]);
        }

        return $client;
    }

    /** يمسح عميلاً لم يعد في هذا الفرع (لامورا ردّت 404). */
    public function forgetClient(LumoraConnection $connection, string $branchId, string $clientId): void
    {
        LumoraSyncedClient::where('connection_id', $connection->id)->where('branch_id', $branchId)->where('client_id', $clientId)->delete();
    }

    /**
     * يمسح ما نسخناه لربط (تطبيق لامورا تغيّر) أو لفروع أُزيلت منه، ويلغي ما
     * ينتظر الإرسال لها.
     *
     * @param  array<int, string>|null  $branchIds  null = كل الفروع.
     */
    public static function forget(LumoraConnection $connection, ?array $branchIds = null): void
    {
        $scope = fn ($query) => $branchIds === null ? $query : $query->whereIn('branch_id', $branchIds);

        $scope(LumoraSyncedClient::where('connection_id', $connection->id))->delete();
        $scope(LumoraSyncedBooking::where('connection_id', $connection->id))->delete();
        $scope(\App\Models\LumoraSyncState::where('connection_id', $connection->id))->delete();
        if ($branchIds === null) {
            \App\Models\LumoraWebhookEvent::where('connection_id', $connection->id)->delete();
        }
        LumoraAutomations::cancelPending((int) $connection->organization_id, $branchIds, $branchIds === null ? 'connection_changed' : 'branch_removed');
    }

    /** جهة اتصال واتساب بالرقم. القنوات الأخرى رقمها كتبه صاحبه ولم يثبت. */
    public static function contactFor(int $organizationId, ?string $phone): ?Contact
    {
        if ($phone === null || $phone === '') {
            return null;
        }

        return Contact::where('organization_id', $organizationId)
            ->where('phone', $phone)
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', Channel::WHATSAPP))
            ->orderBy('id')
            ->first();
    }

    /**
     * لامورا ترجع الرقم محلياً («0551234567» ومعه «+966») أو دولياً.
     */
    public static function phone(?string $phone, ?string $countryCode): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        if (str_starts_with($phone, '+') || str_starts_with($phone, '00')) {
            return PhoneService::toE164($phone);
        }

        $code = preg_replace('/\D/', '', (string) $countryCode);

        return $code !== '' ? PhoneService::toE164('+' . $code . preg_replace('/^0/', '', preg_replace('/\D/', '', $phone))) : null;
    }

    private static function time(?string $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse($value)->utc() : null;
    }
}
