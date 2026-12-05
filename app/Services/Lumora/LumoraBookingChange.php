<?php

namespace App\Services\Lumora;

use App\Services\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * تغيير موعد حجز أو إلغاؤه.
 *
 * - الحجز يُقرأ من لامورا قبل كل تغيير، ويجب أن يكون للعميل الذي وجدناه
 *   برقم جهة الاتصال في هذا الفرع. رقم الحجز من المتصفح وحده لا يكفي.
 * - تغيير واحد على الحجز في كل مرة (قفل).
 * - انقطاع بعد الإرسال: نقرأ الحجز ثانية لنعرف هل تغيّر.
 */
class LumoraBookingChange
{
    /** الحالات التي يُغيَّر فيها الموعد أو يُلغى. */
    public const CHANGEABLE = ['pending', 'confirmed'];

    private const REASONS_SECONDS = 300;
    private const LOCK_SECONDS = 60;

    private LumoraCustomerFile $file;

    public function __construct(private LumoraBookingContext $context, ?LumoraClient $client = null)
    {
        $this->file = new LumoraCustomerFile($context->connection, $context->phone, $client);
    }

    /** يقبل التغيير: حالته تسمح، وموعده لم يأتِ بعد. */
    public static function changeable(array $row): bool
    {
        return in_array($row['status'] ?? null, self::CHANGEABLE, true)
            && !empty($row['start_at'])
            && CarbonImmutable::parse($row['start_at'])->isFuture();
    }

    /**
     * موعده يتغيّر من هنا: حجز قابل للتغيير بموظف واحد. حجز «قص» مع منى
     * و«أظافر» مع هبة يتغيّر من لامورا، فلم يُجرَّب حياً ما تفعله لامورا بموظف
     * كل خدمة حين يُرسل موظف واحد.
     */
    public static function movable(array $row): bool
    {
        return self::changeable($row) && !self::severalEmployees($row);
    }

    public static function severalEmployees(array $row): bool
    {
        return collect($row['services'] ?? [])->pluck('employee_id')->filter()->unique()->count() > 1;
    }

    /** @return array<int, array{id: string, label: string}> */
    public function reasons(string $branchId): array
    {
        $connection = $this->context->connection;

        $key = "lumora_reasons_{$connection->id}_{$connection->version}_{$branchId}";
        if (is_array($kept = Cache::get($key))) {
            return $kept;
        }

        $reasons = array_values(array_map(
            fn ($row) => ['id' => (string) $row['id'], 'label' => (string) ($row['label'] ?? '')],
            array_filter(
                $this->file->client()->all('/cancellation-reasons', ['branch_id' => $branchId, 'place' => 'booking_staff', 'is_active' => 1])[0],
                fn ($row) => ($row['is_active'] ?? true) && !empty($row['id'])
            )
        ));

        // قائمة فارغة لا تُحفظ: التاجر يضيف سبباً في لامورا ويعود فوراً.
        if ($reasons !== []) {
            Cache::put($key, $reasons, self::REASONS_SECONDS);
        }

        return $reasons;
    }

    // ───────────────────── تغيير الموعد ─────────────────────

    public function reschedule(string $bookingId, string $branchId, string $startAt, ?string $employee): array
    {
        return $this->onOwnBooking($bookingId, $branchId, function (array $row, ?string $etag) use ($bookingId, $branchId, $startAt, $employee) {
            $start = CarbonImmutable::parse($startAt);

            if (!self::movable($row)) {
                return ['state' => 'not_changeable'];
            }
            // ضغطة ثانية بعد نجاح الأولى: الموعد والموظف كما طُلبا.
            $current = $row['services'][0]['employee_id'] ?? null;
            if (CarbonImmutable::parse($row['start_at'])->equalTo($start) && ($employee === null || $employee === $current)) {
                return $this->done('rescheduled', $row, false);
            }

            $employee = $this->freeEmployee($branchId, $row, $start, $employee);
            if ($employee === null) {
                return ['state' => 'slot_taken'];
            }
            // بعد انقطاع الرد يُقرأ الحجز: تمّ إن صار على الموعد والموظف المطلوبين.
            // الموعد وحده لا يكفي حين يتغيّر الموظف وحده.
            $moved = fn ($row) => CarbonImmutable::parse($row['start_at'])->equalTo($start)
                && ($row['services'][0]['employee_id'] ?? null) === $employee;

            try {
                $response = $this->file->client()->write('POST', "/bookings/{$bookingId}/reschedule", ['branch_id' => $branchId],
                    ['start_at' => $startAt, 'employee_id' => $employee], ['If-Match' => (string) $etag]);
            } catch (LumoraException $e) {
                return $e->state === LumoraException::DOWN
                    ? $this->checkAfterSilence($bookingId, $branchId, 'rescheduled', $moved)
                    : ['state' => $e->state, 'code' => $e->apiCode];
            }

            if ($response->status() === 412) {
                return ['state' => 'changed'];
            }

            return $this->judge($response, $bookingId, $branchId, 'rescheduled', $moved);
        });
    }

    /**
     * الموظف في الموعد الجديد: من اختاره الموظف إن كان متاحاً، وإلا موظف
     * الحجز الحالي، وإلا أول متاح.
     */
    private function freeEmployee(string $branchId, array $row, CarbonImmutable $start, ?string $chosen): ?string
    {
        $services = $this->serviceIds($row);
        $zone = $this->context->connection->branch($branchId)['timezone'] ?? 'Asia/Riyadh';

        // كأوقات الحجز: لامورا تذكر موظفين لا يقدّمون الخدمة، فتُحذف.
        $times = (new LumoraBooking($this->context, $this->file->client()))
            ->times($branchId, $services, $chosen, $start->setTimezone($zone)->toDateString());

        $slot = collect($times)->first(fn ($time) => !empty($time['start_at']) && CarbonImmutable::parse($time['start_at'])->equalTo($start));
        $free = $slot['employee_ids'] ?? [];

        if ($chosen !== null) {
            return in_array($chosen, $free, true) ? $chosen : null;
        }

        $current = $row['services'][0]['employee_id'] ?? null;

        return in_array($current, $free, true) ? $current : ($free[0] ?? null);
    }

    private function serviceIds(array $row): array
    {
        return array_values(array_unique(array_filter(array_column($row['services'] ?? [], 'service_id'))));
    }

    // ───────────────────── الإلغاء ─────────────────────

    /** @throws ValidationException سبب ليس من أسباب المنشأة. */
    public function cancel(string $bookingId, string $branchId, string $reasonId, ?string $note, string $formKey): array
    {
        if (!in_array($reasonId, array_column($this->reasons($branchId), 'id'), true)) {
            throw ValidationException::withMessages(['reason' => __('Choose a reason from the list.')]);
        }

        return $this->onOwnBooking($bookingId, $branchId, function (array $row) use ($bookingId, $branchId, $reasonId, $note, $formKey) {
            if (($row['status'] ?? null) === 'cancelled') {
                return $this->done('cancelled', $row, false);
            }
            if (!self::changeable($row)) {
                return ['state' => 'not_changeable'];
            }

            // المفتاح من الحجز ومفتاح النموذج: الضغطة الثانية من النموذج نفسه
            // ترسله كما هو، فلا يُلغى مرتين.
            $key = 'mnjz-cancel-' . substr(hash('sha256', "{$this->context->organizationId()}:{$bookingId}:{$formKey}"), 0, 48);
            $body = array_filter(['cancellation_reason_id' => $reasonId, 'cancellation_note' => $note], fn ($v) => $v !== null && $v !== '');
            $cancelled = fn ($row) => ($row['status'] ?? null) === 'cancelled';

            try {
                $response = $this->file->client()->write('POST', "/bookings/{$bookingId}/cancel", ['branch_id' => $branchId], $body, ['Idempotency-Key' => $key]);
            } catch (LumoraException $e) {
                return $e->state === LumoraException::DOWN
                    ? $this->checkAfterSilence($bookingId, $branchId, 'cancelled', $cancelled)
                    : ['state' => $e->state, 'code' => $e->apiCode];
            }

            return $this->judge($response, $bookingId, $branchId, 'cancelled', $cancelled);
        });
    }

    // ───────────────────── المشترك ─────────────────────

    /**
     * @param  callable(array, ?string): array  $work  الحجز كما في لامورا، وETag.
     */
    private function onOwnBooking(string $bookingId, string $branchId, callable $work): array
    {
        $customerId = $this->file->customerId($branchId);
        if ($customerId === null || $customerId === '') {
            return ['state' => $customerId === '' ? 'ambiguous' : 'not_found'];
        }

        $lock = Cache::lock("lumora_change_{$this->context->connection->id}_{$bookingId}", self::LOCK_SECONDS);
        if (!$lock->get()) {
            return ['state' => 'change_in_progress'];
        }

        ignore_user_abort(true);

        try {
            [$row, $etag] = $this->own($bookingId, $branchId, $customerId);
            if ($row === null) {
                return ['state' => 'booking_not_found'];
            }

            return $work($row, $etag);
        } finally {
            $lock->release();
            $this->file->forget($branchId);
        }
    }

    /** @return array{0: ?array, 1: ?string} الحجز إن كان لهذا العميل. */
    private function own(string $bookingId, string $branchId, string $customerId): array
    {
        try {
            [$json, $etag] = $this->file->client()->getWithEtag("/bookings/{$bookingId}", ['branch_id' => $branchId]);
        } catch (LumoraException $e) {
            if ($e->status === 404) {
                return [null, null];
            }
            throw $e;
        }

        $row = $json['data'] ?? [];
        $owner = (string) ($row['customer']['id'] ?? $row['customer_id'] ?? '');

        return $owner === $customerId && ($row['branch_id'] ?? $branchId) === $branchId ? [$row, $etag] : [null, null];
    }

    private function judge(Response $response, string $bookingId, string $branchId, string $state, callable $happened): array
    {
        $row = $response->json('data');

        if ($response->successful() && is_array($row) && !empty($row['id'])) {
            return $this->done($state, $row);
        }

        $error = LumoraClient::failure($response);

        if ($error->apiCode === 'slot_unavailable') {
            return ['state' => 'slot_taken'];
        }

        $unclear = in_array($error->state, [LumoraException::DOWN], true) || in_array($response->status(), [408, 425], true);

        return $unclear
            ? $this->checkAfterSilence($bookingId, $branchId, $state, $happened)
            : ['state' => $error->state, 'code' => $error->apiCode];
    }

    /**
     * لا نعرف هل وصل التغيير: نقرأ الحجز بعميل جديد، لأن مهلة القراءة
     * للعميل الأول ربما انتهت أثناء انتظار الإرسال.
     */
    private function checkAfterSilence(string $bookingId, string $branchId, string $state, callable $happened): array
    {
        try {
            $row = (new LumoraClient($this->context->connection))->get("/bookings/{$bookingId}", ['branch_id' => $branchId])['data'] ?? [];
        } catch (LumoraException) {
            return ['state' => 'unknown'];
        }

        return $happened($row) ? $this->done($state, $row) : ['state' => 'unknown'];
    }

    private function done(string $state, array $row, bool $changedNow = true): array
    {
        if ($changedNow) {
            ActivityLogger::log(
                $state === 'cancelled' ? ActivityLogger::LUMORA_BOOKING_CANCELLED : ActivityLogger::LUMORA_BOOKING_RESCHEDULED,
                $this->context->label(), 'contact', $this->context->contact->id, [], $this->context->organizationId()
            );
        }

        return ['state' => $state, 'booking' => LumoraCustomerFile::booking($row)];
    }
}
