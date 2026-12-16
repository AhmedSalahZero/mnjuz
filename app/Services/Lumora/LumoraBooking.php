<?php

namespace App\Services\Lumora;

use App\Models\LumoraBookingAttempt;
use App\Models\LumoraConnection;
use App\Services\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * حجز موعد في لامورا من المحادثة.
 *
 * لا يتكرر الحجز:
 * - المحاولة تُحفظ قبل الإرسال، بنصّ الطلب ومفتاحه.
 * - محاولة واحدة مفتوحة لكل عميل في الفرع (open_key فريد).
 * - أي رد غير قاطع = نتيجة غير معروفة. «تأكد» يعيد النصّ نفسه بالمفتاح نفسه.
 */
class LumoraBooking
{
    private const OPTIONS_SECONDS = 300;
    private const SIMPLE_FIELDS = ['text', 'textarea', 'url', 'email', 'phone', 'select', 'radio', 'checkbox', 'date', 'time', 'datetime'];
    private const LIVE_STATUSES = ['pending', 'confirmed', 'in_progress'];

    private LumoraConnection $connection;
    private LumoraCustomerFile $file;
    private LumoraClient $client;

    public function __construct(private LumoraBookingContext $context, ?LumoraClient $client = null)
    {
        $this->connection = $context->connection;
        $this->file = new LumoraCustomerFile($context->connection, $context->phone, $client);
        $this->client = $this->file->client();
    }

    // ───────────────────── الاختيار ─────────────────────

    /** الخدمات والموظفون والحقول الإلزامية لفرع. */
    public function options(string $branchId): array
    {
        return Cache::remember(
            "lumora_options_{$this->connection->id}_{$this->connection->version}_{$branchId}",
            self::OPTIONS_SECONDS,
            function () use ($branchId) {
                $query = ['branch_id' => $branchId, 'is_active' => 1];
                [$services, $allServices] = $this->client->all('/services', $query);
                [$employees, $allEmployees] = $this->client->all('/employees', $query);
                [$fields, $allFields] = $this->client->all('/custom-fields', $query + ['placement' => 'bookings']);
                $fields = array_filter($fields, fn ($f) => ($f['is_required'] ?? false) && ($f['is_active'] ?? true) && !($f['is_archived'] ?? false));

                return [
                    'services' => $this->services($services),
                    'employees' => array_values(array_map(
                        fn ($e) => ['id' => $e['id'], 'name' => $e['name'] ?? '', 'service_ids' => $e['service_ids'] ?? []],
                        array_filter($employees, fn ($e) => $e['is_active'] ?? true)
                    )),
                    'fields' => array_values(array_map([$this, 'field'], $fields)),
                    'blocked' => collect($fields)->contains(fn ($f) => !$this->canShow($f)),
                    'incomplete' => !($allServices && $allEmployees && $allFields),
                ];
            }
        );
    }

    /**
     * بلا إقامات (لها وحدة). خدمة بلا موظف مربوط تبقى: لامورا تعرض لها
     * مواعيد بموظفين (جُرّب 2026-12-16 على «قص شعر» في فرع جدة).
     */
    private function services(array $rows): array
    {
        $bookable = array_filter($rows, fn ($s) => ($s['is_active'] ?? true)
            && ($s['booking_unit'] ?? null) === null
            && in_array($s['duration_unit'] ?? 'minute', ['minute', 'hour'], true));

        return array_values(array_map(fn ($s) => [
            'id' => $s['id'],
            'name' => $s['name'] ?? '',
            'price' => $s['price'] ?? null,
            'duration_min' => (int) ($s['duration_min'] ?? 0),
            'employee_ids' => $s['employee_ids'] ?? [],
        ], $bookable));
    }

    private function canShow(array $field): bool
    {
        if (!in_array($field['type'] ?? '', self::SIMPLE_FIELDS, true) || ($field['allow_multiple'] ?? false)) {
            return false;
        }

        $hasOptions = !empty($field['options']);

        // checkbox بخيارات قيمته قائمة لا نعرف شكلها، وselect بلا خيارات لا يُختار منه.
        return in_array($field['type'], ['select', 'radio'], true) ? $hasOptions : !($field['type'] === 'checkbox' && $hasOptions);
    }

    private function field(array $field): array
    {
        return [
            'id' => $field['id'],
            // لامورا ترفض الحقل الناقص باسمه هذا، لا بالـ id.
            'key' => (string) ($field['key'] ?? $field['id']),
            'name' => $field['name'] ?? '',
            'type' => $field['type'] ?? '',
            'help_text' => $field['help_text'] ?? null,
            'options' => array_values(array_map(
                fn ($o) => is_array($o)
                    ? ['value' => (string) ($o['value'] ?? $o['id'] ?? $o['label'] ?? ''), 'label' => (string) ($o['label'] ?? $o['name'] ?? $o['value'] ?? '')]
                    : ['value' => (string) $o, 'label' => (string) $o],
                (array) ($field['options'] ?? [])
            )),
        ];
    }

    public function days(string $branchId, array $services, ?string $employee, ?string $from): array
    {
        $today = CarbonImmutable::now($this->timezone($branchId))->startOfDay();
        $start = $from !== null ? CarbonImmutable::parse($from, $this->timezone($branchId)) : $today;
        $start = $start->max($today);

        $days = $this->client->get('/availability/days', array_filter([
            'branch_id' => $branchId,
            'service_ids' => $services,
            'employee_id' => $employee,
            'from' => $start->toDateString(),
            'to' => $start->addDays(6)->toDateString(),
        ]))['data']['days'] ?? [];

        return array_map(fn ($day) => ['date' => $day['date'], 'disabled' => (bool) ($day['disabled'] ?? false)], $days);
    }

    /** أوقات اليوم التي يخدمها موظف واحد يُختار للخدمات كلها (ableEmployees). */
    public function times(string $branchId, array $services, ?string $employee, string $date): array
    {
        $options = $this->options($branchId);
        $able = array_column(self::ableEmployees($options['employees'], $options['services'], $services), 'id');
        $times = $this->client->get('/availability/times', array_filter([
            'branch_id' => $branchId,
            'service_ids' => $services,
            'employee_id' => $employee,
            'date' => $date,
        ]))['data']['times'] ?? [];

        // المربوط بالخدمات أولاً: «أي موظف» لا يقع على من لا خدمات له وهناك مختص.
        $linked = array_column(array_filter(self::ableEmployees($options['employees'], $options['services'], $services), fn ($e) => ($e['service_ids'] ?? []) !== []), 'id');
        $order = fn (array $ids) => [...array_values(array_intersect($ids, $linked)), ...array_values(array_diff($ids, $linked))];

        return collect($times)->map(fn ($time) => [
            'time' => $time['time'],
            'start_at' => $time['start_at'],
            // الموظف المختار يُقبل إن كان يُختار للخدمات: الطلب قد لا يأتي من الواجهة.
            'employee_ids' => $order(array_values(array_intersect($time['employee_ids'] ?? [], $employee !== null ? array_intersect([$employee], $able) : $able))),
        ])->filter(fn ($time) => $time['employee_ids'] !== [])->values()->all();
    }

    /**
     * من يُعرض للاختيار: مربوط بالخدمات كلها، أو بلا خدمات مربوطة. القاعدة
     * نفسها في شاشة المحادثة (employeesFor في lumora.js). كلامورا (2026-12-16):
     * «Ahmed Salah» بلا خدمات يظهر في مواعيد كل خدمة وقبلت الحجز به، و«قص شعر»
     * بلا موظف مربوط لا تعرض إلا مثله، لا موظفاً مربوطاً بخدمات أخرى.
     *
     * @return array<int, array> الموظفون المفعّلون، أو لا أحد إن كانت خدمة غير معروفة.
     */
    public static function ableEmployees(array $employees, array $catalog, array $services): array
    {
        $chosen = collect($catalog)->whereIn('id', $services);
        if ($chosen->count() !== count(array_unique($services))) {
            return [];
        }

        return array_values(array_filter($employees, fn ($e) => ($e['service_ids'] ?? []) === []
            || $chosen->every(fn ($s) => in_array($e['id'], $s['employee_ids'] ?? [], true))));
    }

    /** الحقول تغيّرت في لامورا (رفضت حقلاً لا نعرفه): تُقرأ من جديد. */
    public function forgetOptions(string $branchId): void
    {
        Cache::forget("lumora_options_{$this->connection->id}_{$this->connection->version}_{$branchId}");
    }

    // ───────────────────── الحجز ─────────────────────

    /** @throws ValidationException|LumoraException */
    public function book(array $input): array
    {
        if ($previous = $this->byFormKey($input['form_key'])) {
            return $this->answer($previous);
        }

        $branchId = $input['branch'];
        $services = array_values(array_unique($input['services']));
        $options = $this->options($branchId);

        if ($options['blocked']) {
            return ['state' => 'fields_blocked'];
        }

        $employee = $input['employee'] ?? null;
        $this->assertServices($options, $services, $employee);
        $fields = $this->customFields($options['fields'], $input['custom_fields'] ?? []);

        $customerId = $this->file->customerId($branchId);
        if ($customerId === null || $customerId === '') {
            return ['state' => $customerId === '' ? 'ambiguous' : 'not_found'];
        }

        // محاولة سابقة لم تُعرف نتيجتها: تُحسم أولاً.
        if ($open = $this->openAttempt($branchId, $customerId)) {
            return ['state' => 'attempt_open', 'open_attempt' => $open];
        }

        // من المسار: بلا موظف إن لم يختر العميل، ولامورا تختار أو ترفض
        // (حسب «إجبار العميل على اختيار المختص»). المحادثة تختار أول موظف فاضٍ.
        if ($employee === null && !($input['lumora_picks'] ?? false)) {
            $employee = $this->freeEmployee($branchId, $services, $input['start_at']);
            if ($employee === null) {
                return ['state' => 'slot_taken'];
            }
        }

        if (!($input['confirm_overlap'] ?? false)) {
            $overlap = $this->overlapping($branchId, $customerId, $input['start_at'], $options['services'], $services);
            if ($overlap !== []) {
                return ['state' => 'overlap', 'overlap' => $overlap];
            }
        }

        $this->client->ensureToken();

        $body = json_encode(array_filter([
            'customer_id' => $customerId,
            'services' => array_map(fn ($id) => ['service_id' => $id], $services),
            'employee_id' => $employee,
            'start_at' => $input['start_at'],
            'notes' => $input['notes'] ?? null,
            'source' => $this->context->source,
            'custom_fields' => $fields ?: null,
        ], fn ($value) => $value !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        try {
            $attempt = LumoraBookingAttempt::create([
                'organization_id' => $this->context->contact->organization_id,
                'contact_id' => $this->context->contact->id,
                'user_id' => $this->context->userId,
                'app_id' => $this->connection->app_id,
                'branch_id' => $branchId,
                'customer_id' => $customerId,
                'form_key' => $input['form_key'],
                'idempotency_key' => 'mnjz-' . Str::uuid(),
                'body' => $body,
                'status' => LumoraBookingAttempt::SENDING,
                'open_key' => $this->openKey($branchId, $customerId),
                'sent_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // ضغطة ثانية أو موظف آخر سبقنا بلحظة.
            $same = $this->byFormKey($input['form_key']);

            return $same ? $this->answer($same) : ['state' => 'attempt_open', 'open_attempt' => $this->openAttempt($branchId, $customerId)];
        }

        return $this->send($attempt, false);
    }

    /** يعيد المحاولة كما أُرسلت. لا يقرأ العميل ولا الخدمات من جديد. */
    public function retry(LumoraBookingAttempt $attempt): array
    {
        if ($attempt->open_key === null) {
            return $this->answer($attempt);
        }
        if ($attempt->isSending()) {
            return ['state' => 'sending'];
        }
        if (!$attempt->canRetry($this->connection)) {
            return ['state' => 'expired'];
        }

        // يرمي «مشغول» إن طلبت لامورا الانتظار، قبل أن تتغيّر المحاولة.
        $this->client->ensureToken();

        // موظف واحد يعيد الإرسال: يحجزها من يغيّر sent_at أولاً.
        $claimed = LumoraBookingAttempt::whereKey($attempt->id)
            ->whereNotNull('open_key')
            ->where(fn ($q) => $q->where('status', LumoraBookingAttempt::UNKNOWN)
                ->orWhere('sent_at', '<=', now()->subSeconds(LumoraBookingAttempt::SENDING_SECONDS)))
            ->update(['status' => LumoraBookingAttempt::SENDING, 'sent_at' => now()]);

        return $claimed ? $this->send($attempt->refresh(), true) : ['state' => 'sending'];
    }

    /** يُقفل محاولة لا يمكن إعادتها، بعد أن يراجع الموظف الحجوزات بنفسه. */
    public function close(LumoraBookingAttempt $attempt): array
    {
        if ($attempt->isSending()) {
            return ['state' => 'sending'];
        }
        if ($attempt->open_key !== null && $attempt->canRetry($this->connection)) {
            return ['state' => 'retry_first'];
        }

        LumoraBookingAttempt::whereKey($attempt->id)->whereNotNull('open_key')
            ->update(['status' => LumoraBookingAttempt::CLOSED, 'open_key' => null, 'body' => encrypt('', false)]);

        return ['state' => 'closed'];
    }

    private function send(LumoraBookingAttempt $attempt, bool $isRetry): array
    {
        // إغلاق المتصفح لا يقطع الحفظ بعد الرد.
        ignore_user_abort(true);
        $this->file->forget($attempt->branch_id);

        try {
            $response = $this->client->postBooking($attempt->branch_id, $attempt->body, $attempt->idempotency_key);
        } catch (LumoraException $e) {
            // «مشغول» قبل الإرسال في أول محاولة: لم يخرج شيء.
            if (!$isRetry && $e->state !== LumoraException::DOWN) {
                return $this->fail($attempt, $e);
            }

            return $this->unknown($attempt, $e->apiCode);
        } finally {
            $this->file->forget($attempt->branch_id);
        }

        return $this->judge($attempt, $response, $isRetry);
    }

    private function judge(LumoraBookingAttempt $attempt, Response $response, bool $isRetry): array
    {
        $booking = $response->json('data');

        if ($response->successful() && is_array($booking) && !empty($booking['id'])) {
            return $this->booked($attempt, LumoraCustomerFile::booking($booking));
        }

        $error = LumoraClient::failure($response);
        $unclear = in_array($error->state, [LumoraException::DOWN, LumoraException::BUSY], true)
            || in_array($response->status(), [408, 425], true);

        // عند الإعادة: رفض الدخول أو المفتاح لا يقول شيئاً عن المحاولة الأولى.
        $saysNothing = $isRetry && (!in_array($response->status(), [409, 422], true) || str_starts_with((string) $error->apiCode, 'idempotency_key'));

        return $unclear || $saysNothing ? $this->unknown($attempt, $error->apiCode) : $this->fail($attempt, $error);
    }

    private function booked(LumoraBookingAttempt $attempt, array $booking): array
    {
        $attempt->update([
            'status' => LumoraBookingAttempt::BOOKED,
            'booking_id' => $booking['id'],
            'reference' => $booking['reference'],
            'result' => $booking,
            'error_code' => null,
            'open_key' => null,
            'body' => '',
        ]);
        ActivityLogger::log(ActivityLogger::LUMORA_BOOKING_CREATED, $this->context->label(), 'contact', $this->context->contact->id, [], (int) $attempt->organization_id);

        return $this->answer($attempt);
    }

    private function fail(LumoraBookingAttempt $attempt, LumoraException $e): array
    {
        // الخانات التي رفضتها لامورا، كـ custom_fields.<key> أو services.0.employee_id.
        // unknown_fields يرسلها قائمة أسماء (["notes"])، لا خانات بأخطائها.
        $refused = array_values(array_filter(array_keys((array) ($e->details['fields'] ?? [])), 'is_string'));

        return $this->whileOpen($attempt, ['status' => LumoraBookingAttempt::FAILED, 'error_code' => $e->apiCode ?? $e->state, 'open_key' => null, 'body' => encrypt('', false)]
            + ($refused !== [] ? ['result' => json_encode(['refused' => $refused], JSON_UNESCAPED_UNICODE)] : []));
    }

    private function unknown(LumoraBookingAttempt $attempt, ?string $code): array
    {
        return $this->whileOpen($attempt, ['status' => LumoraBookingAttempt::UNKNOWN, 'error_code' => $code]);
    }

    /** ردّ متأخر لا يغيّر محاولة حُسمت قبله. */
    private function whileOpen(LumoraBookingAttempt $attempt, array $values): array
    {
        LumoraBookingAttempt::whereKey($attempt->id)->whereNotNull('open_key')->update($values);

        return $this->answer($attempt->refresh());
    }

    private function answer(LumoraBookingAttempt $attempt): array
    {
        return match ($attempt->status) {
            LumoraBookingAttempt::BOOKED => ['state' => 'booked', 'booking' => $attempt->result],
            LumoraBookingAttempt::FAILED => ['state' => $attempt->error_code === 'slot_unavailable' ? 'slot_taken' : 'refused', 'code' => $attempt->error_code, 'refused' => (array) ($attempt->result['refused'] ?? [])],
            LumoraBookingAttempt::CLOSED => ['state' => 'closed'],
            default => ['state' => $attempt->isSending() ? 'sending' : 'unknown', 'open_attempt' => $this->describe($attempt)],
        };
    }

    // ───────────────────── المساعدات ─────────────────────

    public function openAttempt(string $branchId, string $customerId): ?array
    {
        $attempt = LumoraBookingAttempt::where('open_key', $this->openKey($branchId, $customerId))->first();

        return $attempt ? $this->describe($attempt) : null;
    }

    private function describe(LumoraBookingAttempt $attempt): array
    {
        $body = json_decode($attempt->body, true) ?: [];
        // جهة أخرى بالرقم نفسه تراها، ولا تعيد إرسالها إلا من محادثتها.
        $isHere = (int) $attempt->contact_id === (int) $this->context->contact->id;

        return [
            'uuid' => (string) $attempt->uuid,
            'status' => $attempt->isSending() ? LumoraBookingAttempt::SENDING : LumoraBookingAttempt::UNKNOWN,
            'start_at' => $body['start_at'] ?? null,
            'can_retry' => $isHere && $attempt->canRetry($this->connection),
            'can_close' => $isHere && !$attempt->canRetry($this->connection),
        ];
    }

    private function byFormKey(string $key): ?LumoraBookingAttempt
    {
        return LumoraBookingAttempt::where('organization_id', $this->context->contact->organization_id)
            ->where('contact_id', $this->context->contact->id)
            ->where('form_key', $key)
            ->first();
    }

    private function openKey(string $branchId, string $customerId): string
    {
        return "{$this->context->contact->organization_id}:{$branchId}:{$customerId}";
    }

    private function timezone(string $branchId): string
    {
        return $this->connection->branch($branchId)['timezone'] ?? 'Asia/Riyadh';
    }

    private function assertServices(array $options, array $services, ?string $employee): void
    {
        $able = array_column(self::ableEmployees($options['employees'], $options['services'], $services), 'id');
        if ($able === []) {
            throw ValidationException::withMessages(['services' => __('No employee offers all the chosen services.')]);
        }
        if ($employee !== null && !in_array($employee, $able, true)) {
            throw ValidationException::withMessages(['employee' => __('This employee does not offer all the chosen services.')]);
        }
    }

    private function customFields(array $required, array $values): array
    {
        $clean = [];
        $errors = [];

        foreach ($required as $field) {
            $value = $values[$field['id']] ?? null;

            // كل الحقول هنا إلزامية، ولامورا ترفض checkbox إلزامياً غير مُعلَّم.
            $filled = $field['type'] === 'checkbox'
                ? filter_var($value, FILTER_VALIDATE_BOOLEAN)
                : is_scalar($value) && trim((string) $value) !== '';

            if ($filled) {
                $clean[$field['id']] = $field['type'] === 'checkbox' ? true : trim((string) $value);
            } else {
                $errors["custom_fields.{$field['id']}"] = __('The :name field is required.', ['name' => $field['name']]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    private function freeEmployee(string $branchId, array $services, string $startAt): ?string
    {
        $start = CarbonImmutable::parse($startAt);
        $date = $start->setTimezone($this->timezone($branchId))->toDateString();

        foreach ($this->times($branchId, $services, null, $date) as $time) {
            if (CarbonImmutable::parse($time['start_at'])->equalTo($start)) {
                return $time['employee_ids'][0];
            }
        }

        return null;
    }

    private function overlapping(string $branchId, string $customerId, string $startAt, array $catalog, array $services): array
    {
        $start = CarbonImmutable::parse($startAt);
        $end = $start->addMinutes((int) collect($catalog)->whereIn('id', $services)->sum('duration_min'));
        $zone = $this->timezone($branchId);

        $rows = $this->client->get('/bookings', [
            'branch_id' => $branchId,
            'customer_id' => $customerId,
            'from' => $start->setTimezone($zone)->subDay()->toDateString(),
            'to' => $end->setTimezone($zone)->addDay()->toDateString(),
            'per_page' => 100,
        ])['data'] ?? [];

        return collect($rows)
            ->filter(fn ($b) => in_array($b['status'] ?? '', self::LIVE_STATUSES, true)
                && !empty($b['start_at']) && !empty($b['end_at'])
                && CarbonImmutable::parse($b['start_at'])->lt($end)
                && CarbonImmutable::parse($b['end_at'])->gt($start))
            ->map(fn ($b) => LumoraCustomerFile::booking($b))
            ->values()->all();
    }
}
