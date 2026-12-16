<?php

namespace App\Services\Lumora;

use App\Jobs\LumoraFlowWriteJob;
use App\Models\Contact;
use App\Models\LumoraConnection;
use App\Services\Messaging\Channel;
use App\Services\PhoneService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Modules\FlowBuilder\Models\FlowUserData;

/**
 * خطوة لامورا في الـ flow: حجز، أو تغيير موعد، أو إلغاء، أو عرض الحجوزات.
 *
 * - تسأل العميل سؤالاً سؤالاً (قائمة أو أزرار) وتنتظر على الخطوة نفسها.
 *   ما اختاره يُحفظ في flow_user_data.state.
 * - كل سؤال له رقم، ومعرّف كل صف يحمله: ضغطة على سؤال قديم لا تُقرأ جواباً
 *   للسؤال الحالي.
 * - الكتابة في لامورا في مهمة مستقلة (LumoraFlowWriteJob)، والخطوة تنتظر
 *   نتيجتها. ثم يكمل الـ flow من المخرج «تم» أو «تعذّر».
 * - لجهات واتساب وحدها: رقمها ثبت من واتساب.
 */
class LumoraFlowAction
{
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const WAITING = 'waiting';
    /** الرد لا يطابق أي خيار. المحرّك يرى أولاً هل هو كلمة تبدأ مساراً آخر. */
    public const UNMATCHED = 'unmatched';
    /** الكتابة رُفضت لأن الوقت أُخذ أو يتداخل مع حجز للعميل: يختار وقتاً آخر. */
    public const RETIME = 'retime';
    /** لامورا طلبت موظفاً («إجبار العميل على اختيار المختص» مفتوح): يختار من الفاضيين. */
    public const PICK_EMPLOYEE = 'pick_employee';
    /** لامورا رفضت حقلاً مخصصاً: يُسأل من جديد ويُعاد الإرسال. */
    public const REFIELD = 'refield';
    /** نتائج كتابة يعود بها العميل إلى سؤال، إن كان ما زال ينتظر. */
    public const RESUMES = [self::RETIME, self::PICK_EMPLOYEE, self::REFIELD];

    public const MODES = ['book', 'reschedule', 'cancel', 'list'];
    public const MAX_SERVICES = 10;
    public const LANGUAGES = ['ar', 'en'];

    /** صفوف في القائمة قبل «المزيد»: واتساب يقبل 10 صفوف. */
    private const PAGE = 9;
    private const WINDOW_DAYS = 14;
    /** لا نعرض أياماً أبعد من هذا. */
    private const AHEAD_DAYS = 60;
    private const MORE = '__more';
    private const ANY = '__any';
    private const CHANGEABLE = ['pending', 'confirmed'];
    /** حقول يكتبها العميل، وما عداها يختار من قائمة أو زرين. */
    private const TYPED_FIELDS = ['text', 'textarea', 'url', 'email', 'phone', 'date', 'time', 'datetime'];
    /** واتساب يقبل 10 صفوف في القائمة. */
    private const MAX_FIELD_OPTIONS = 10;
    /** إجابة غير صحيحة لحقل: تُسأل حتى 3 مرات. */
    private const FIELD_TRIES = 3;
    /** الخطوة دخلت ولم تسأل بعد: رسالة في هذه اللحظة لا تُنهي المسار. */
    public const STARTING = 'starting';
    /** فوق مهلة مهمة الكتابة: لم تُبلغ بشيء، فالعميل يُحرَّر. */
    private const LATE_SECONDS = 300;

    private ?LumoraConnection $connection;
    private string $locale;
    private array $state;

    /**
     * @param  \Closure(string, string, array, ?string): bool  $send  النوع، النص، الأزرار أو الأقسام، نص زر القائمة.
     */
    public function __construct(
        private Contact $contact,
        private FlowUserData $session,
        private string $nodeId,
        private array $config,
        private \Closure $send,
    ) {
        $this->connection = LumoraAudience::connection((int) $contact->organization_id);
        $language = $config['language'] ?? null;
        $this->locale = in_array($language, self::LANGUAGES, true) ? $language : (str_starts_with(LumoraStaffLine::locale((int) $contact->organization_id), 'ar') ? 'ar' : 'en');
        $this->state = is_array($session->state) ? $session->state : [];
    }

    // ───────────────────── البداية والردود ─────────────────────

    public function start(): string
    {
        $this->state = ['phase' => null, 'step' => (int) ($this->state['step'] ?? 0), 'tries' => 0];

        if ($refusal = $this->refusal()) {
            Log::info('Lumora flow step refused', ['contact_id' => $this->contact->id, 'reason' => $refusal]);

            return $this->sorry();
        }

        return $this->guard(fn () => match ($this->config['mode']) {
            'book' => $this->startBooking(),
            'list' => $this->listBookings(),
            default => $this->askBooking(),
        });
    }

    /**
     * @param  string|null  $replyId  معرّف الصف أو الزر من واتساب، إن وُجد.
     */
    public function reply(string $message, ?string $replyId): string
    {
        // الخطوة تعطّلت قبل أول سؤال (عامل توقف): تبدأ من جديد.
        if (($this->state['phase'] ?? null) === self::STARTING) {
            return $this->start();
        }

        // مهمة الكتابة لم تُبلغ بنتيجة بعد مهلتها كلها (لم تُرسل، أو توقفت):
        // العميل لا يبقى عالقاً. إن وصلت النتيجة بعدها تُرسل له رسالة قصيرة.
        if (($this->state['phase'] ?? null) === 'writing'
            && now()->getTimestamp() - (int) ($this->state['writing_at'] ?? now()->getTimestamp()) > LumoraFlowWriteJob::GIVE_UP_SECONDS + self::LATE_SECONDS) {
            return $this->sorry();
        }

        if (($this->state['phase'] ?? null) === 'writing') {
            // رسالة واحدة تطمئنه، وما بعدها لا شيء: الكتابة لا تتكرر ولا يخرج.
            if (empty($this->state['noticed'])) {
                $this->state['noticed'] = true;
                $this->save();
                $this->text(__('One moment, we are confirming your request.', [], $this->locale));
            }

            return self::WAITING;
        }

        if ($this->refusal()) {
            return $this->sorry();
        }

        // حقل يكتبه العميل: الرسالة نفسها هي الإجابة.
        $typed = $this->typedField();
        if ($typed !== null && !($replyId !== null && preg_match('/^lf\d+_\d+$/', $replyId))) {
            $value = self::typedValue($typed['type'], $message);

            return $value === null ? self::UNMATCHED : $this->guard(fn () => $this->afterField($value));
        }

        $index = $this->choice($message, $replyId);
        if ($index === 'stale') {
            return self::WAITING;
        }
        if ($index === null) {
            return self::UNMATCHED;
        }

        $value = $this->state['options'][$index]['v'] ?? null;

        return $this->guard(fn () => $this->answer((string) $this->state['phase'], $value));
    }

    /** نتيجة الكتابة: الوقت أُخذ. الأيام من جديد، والسؤال التالي برقم جديد. */
    public function retime(): string
    {
        $this->state['phase'] = null;
        $this->text(__('This time is no longer free. Choose another time.', [], $this->locale));

        return $this->guard(fn () => $this->askDays(null));
    }

    /** رد لا يطابق: يُعاد السؤال مرة (وللحقل مرتين)، وبعدها «تعذّر». */
    public function unmatched(): string
    {
        $question = $this->state['question'] ?? null;
        $isField = ($this->state['phase'] ?? null) === 'field';
        $tries = (int) ($this->state['tries'] ?? 0);
        if ($tries >= ($isField ? self::FIELD_TRIES - 1 : 1) || !is_array($question)) {
            return $this->finish(self::FAILED);
        }

        $this->state['tries'] = $tries + 1;
        $this->save();
        $body = $isField ? mb_substr(__('The answer is not valid.', [], $this->locale) . "\n\n" . $question['body'], 0, 1024) : $question['body'];

        return ($this->send)($question['type'], $body, $question['buttons'], $question['label']) ? self::WAITING : $this->finish(self::FAILED);
    }

    /** نتيجة الكتابة تعيد العميل إلى سؤال: وقت آخر، أو موظف، أو حقل رفضته لامورا. */
    public function resume(string $outcome, array $values): string
    {
        return match ($outcome) {
            self::PICK_EMPLOYEE => $this->guard(fn () => $this->askFreeEmployee()),
            self::REFIELD => $this->guard(fn () => $this->askRefused(array_map('strval', (array) ($values['refused'] ?? [])))),
            default => $this->retime(),
        };
    }

    private function answer(string $phase, mixed $value): string
    {
        return match ($phase) {
            'service' => $this->afterService((string) $value),
            'employee' => $this->askDays(null, $value === self::ANY ? null : (string) $value),
            'day' => $value === self::MORE ? $this->askDays((string) $this->state['more_from']) : $this->askTimes((string) $value, 0),
            'time' => $value === self::MORE ? $this->askTimes((string) $this->state['date'], (int) $this->state['offset'] + self::PAGE) : $this->afterTime((string) $value),
            'field' => $this->afterField($value),
            'free_employee' => $this->afterFreeEmployee((string) $value),
            'booking' => $this->afterBooking((array) $value),
            'reason' => $this->askConfirm(null, (string) $value),
            'confirm' => match ($value) {
                'yes' => $this->write(),
                'change' => $this->askDays(null),
                default => $this->finish(self::FAILED),
            },
            default => $this->finish(self::FAILED),
        };
    }

    // ───────────────────── الحجز ─────────────────────

    private function startBooking(): string
    {
        $options = $this->booking()->options($this->branchId());
        // حقل إلزامي لا يُسأل من واتساب (ملف، موقع، أكثر من اختيار): الحجز يتم من الموظف.
        if ($options['blocked'] || !self::canAsk($options['fields'])) {
            Log::info('Lumora flow booking needs required fields', ['contact_id' => $this->contact->id]);

            return $this->finish(self::FAILED);
        }

        $chosen = array_map('strval', (array) ($this->config['service_ids'] ?? []));
        $services = array_values(array_filter($options['services'], fn ($s) => in_array((string) $s['id'], $chosen, true)));
        if ($services === []) {
            return $this->sorry();
        }

        $this->state['mode'] = 'book';
        $this->state['catalog'] = array_map(fn ($s) => ['id' => (string) $s['id'], 'name' => (string) $s['name']], $services);
        $this->state['fields'] = self::fieldsToAsk($options['fields']);
        $this->state['answers'] = [];

        if (count($services) === 1) {
            return $this->afterService((string) $services[0]['id'], true);
        }

        // بلا سعر: سعر القائمة لا يعرف خصم لامورا ولا سعر اليوم، والإجمالي يأتي مع الحجز.
        return $this->ask('service', 'interactive list', $this->intro(__('Choose the service', [], $this->locale)), array_map(fn ($s) => [
            't' => $s['name'],
            'v' => (string) $s['id'],
        ], $services));
    }

    private function afterService(string $serviceId, bool $first = false): string
    {
        $this->state['services'] = [$serviceId];
        $this->state['employee'] = null;

        if (empty($this->config['choose_employee'])) {
            return $this->askDays(null, null, $first);
        }

        $options = $this->booking()->options($this->branchId());
        $able = LumoraBooking::ableEmployees($options['employees'], $options['services'], [$serviceId]);

        $rows = array_map(fn ($e) => ['t' => $e['name'], 'v' => (string) $e['id']], array_slice($able, 0, self::PAGE));
        $rows[] = ['t' => __('Any employee', [], $this->locale), 'v' => self::ANY];

        return $this->ask('employee', 'interactive list', $first ? $this->intro(__('Choose the employee', [], $this->locale)) : __('Choose the employee', [], $this->locale), $rows);
    }

    // ───────────────────── تغيير الموعد والإلغاء ─────────────────────

    private function askBooking(): string
    {
        $upcoming = $this->upcoming();
        if ($upcoming === null || $upcoming === []) {
            return $this->finish(self::FAILED);
        }

        $this->state['mode'] = $this->config['mode'];

        return $this->ask('booking', 'interactive list', $this->intro(__('Choose the booking', [], $this->locale)), array_map(fn ($b) => [
            't' => $this->moment($b['start_at'], 'dddd D/M h:mm A'),
            'd' => implode('، ', $b['services']) ?: null,
            'v' => [
                'id' => $b['id'],
                'reference' => $b['reference'],
                'start_at' => $b['start_at'],
                'service_ids' => $b['service_ids'],
                'services' => $b['services'],
            ],
        ], $upcoming));
    }

    private function afterBooking(array $booking): string
    {
        $this->state['picked'] = $booking;

        if ($this->state['mode'] === 'cancel') {
            $reasons = array_slice($this->change()->reasons($this->branchId()), 0, 10);
            if ($reasons === []) {
                return $this->sorry();
            }

            return $this->ask('reason', 'interactive list', __('Choose the cancellation reason', [], $this->locale),
                array_map(fn ($r) => ['t' => $r['label'], 'v' => $r['id']], $reasons));
        }

        $this->state['services'] = array_values((array) ($booking['service_ids'] ?? []));
        $this->state['employee'] = null;

        return $this->askDays(null);
    }

    private function listBookings(): string
    {
        $upcoming = $this->upcoming();
        if ($upcoming === null || $upcoming === []) {
            return $this->finish(self::FAILED);
        }

        $lines = array_map(fn ($b) => '• ' . $this->moment($b['start_at'], 'dddd D MMMM h:mm A')
            . (($b['services'] ?? []) !== [] ? ' - ' . implode('، ', $b['services']) : '')
            . ($b['reference'] ? ' (' . $b['reference'] . ')' : ''), $upcoming);

        if (!$this->text(__('Your upcoming bookings:', [], $this->locale) . "\n" . implode("\n", $lines))) {
            return $this->finish(self::FAILED);
        }

        return $this->finish(self::DONE, self::values($this->connection, $this->branchId(), $upcoming[0], $this->locale));
    }

    /** @return array<int, array>|null الحجوزات القادمة، الأقرب أولاً. null = العميل غير معروف. */
    private function upcoming(): ?array
    {
        $file = new LumoraCustomerFile($this->connection, $this->phone(), new LumoraClient($this->connection));
        $customerId = $file->customerId($this->branchId());
        if ($customerId === null || $customerId === '') {
            return null;
        }

        return collect($file->futureBookings($this->branchId(), $customerId))
            ->filter(fn ($b) => in_array($b['status'], self::CHANGEABLE, true) && $b['start_at'] && CarbonImmutable::parse($b['start_at'])->isFuture())
            // حجز بأكثر من موظف يتغيّر موعده من لامورا وحدها.
            ->filter(fn ($b) => ($this->config['mode'] ?? null) !== 'reschedule' || $b['movable'])
            ->sortBy(fn ($b) => CarbonImmutable::parse($b['start_at'])->getTimestamp())
            ->take(self::PAGE)->values()->all();
    }

    // ───────────────────── الأيام والأوقات ─────────────────────

    private function askDays(?string $from, ?string $employee = null, bool $first = false): string
    {
        if (func_num_args() >= 2) {
            $this->state['employee'] = $employee;
        }

        $today = CarbonImmutable::now($this->zone())->startOfDay();
        $start = $from !== null ? CarbonImmutable::parse($from, $this->zone()) : $today;
        $last = $today->addDays(self::AHEAD_DAYS);
        $days = [];

        // أسبوعاً أسبوعاً: أسبوعان على الأقل، وأربعة إن لم نجد شيئاً، ونتوقف
        // حين يزيد ما وجدناه على صفحة.
        $week = 0;
        for (; $week < 4; $week++) {
            $weekStart = $start->addDays(7 * $week);
            if ($weekStart->gt($last) || count($days) > self::PAGE || ($week >= self::WINDOW_DAYS / 7 && $days !== [])) {
                break;
            }
            foreach ($this->booking()->days($this->branchId(), $this->state['services'], $this->state['employee'] ?? null, $weekStart->toDateString()) as $day) {
                if (!$day['disabled'] && $day['date'] >= $start->toDateString() && $day['date'] <= $last->toDateString()) {
                    $days[$day['date']] = $day['date'];
                }
            }
        }

        $days = array_values($days);
        if ($days === []) {
            $this->text(__('There are no free times in the coming weeks.', [], $this->locale));

            return $this->finish(self::FAILED);
        }

        $rows = array_map(fn ($date) => ['t' => CarbonImmutable::parse($date, $this->zone())->locale($this->locale)->isoFormat('dddd D/M'), 'v' => $date], array_slice($days, 0, self::PAGE));
        $next = $days[self::PAGE] ?? $start->addDays(7 * $week)->toDateString();
        if ($next <= $last->toDateString()) {
            $this->state['more_from'] = $next;
            $rows[] = ['t' => __('Other days', [], $this->locale), 'v' => self::MORE];
        }

        $body = __('Choose the day', [], $this->locale);

        return $this->ask('day', 'interactive list', $first ? $this->intro($body) : $body, $rows);
    }

    private function askTimes(string $date, int $offset): string
    {
        $times = $this->booking()->times($this->branchId(), $this->state['services'], $this->state['employee'] ?? null, $date);
        $page = array_slice($times, $offset, self::PAGE);

        // اليوم امتلأ منذ عرضناه: نعرض الأيام من جديد.
        if ($page === []) {
            $this->text(__('This time is no longer free. Choose another time.', [], $this->locale));

            return $this->askDays(null);
        }

        $this->state['date'] = $date;
        $this->state['offset'] = $offset;
        $rows = array_map(fn ($t) => ['t' => $this->moment($t['start_at'], 'h:mm A'), 'v' => (string) $t['start_at']], $page);
        if (count($times) > $offset + self::PAGE) {
            $rows[] = ['t' => __('Other times', [], $this->locale), 'v' => self::MORE];
        }

        return $this->ask('time', 'interactive list', __('Choose the time', [], $this->locale), $rows);
    }

    // ───────────────────── الحقول المخصصة ─────────────────────

    private function afterTime(string $startAt): string
    {
        $this->state['start_at'] = $startAt;

        return $this->askField(0);
    }

    /** الحقل رقم $i، أو ما بعده مما لم يُجب. وبعد آخرها: التأكيد، أو الإرسال من جديد. */
    private function askField(int $i): string
    {
        $fields = $this->state['fields'] ?? [];
        while (isset($fields[$i]) && array_key_exists($fields[$i]['id'], (array) ($this->state['answers'] ?? []))) {
            $i++;
        }
        if (!isset($fields[$i])) {
            return !empty($this->state['resend']) ? $this->write() : $this->askConfirm(null);
        }

        $this->state['field_i'] = $i;
        $field = $fields[$i];

        return match ($field['type']) {
            'select', 'radio' => $this->ask('field', 'interactive list', $this->fieldBody(__('Choose :name', ['name' => $field['name']], $this->locale), $field),
                array_map(fn ($o) => ['t' => $o['label'], 'v' => $o['value']], $field['options'])),
            'checkbox' => $this->ask('field', 'interactive buttons', $this->fieldBody($field['name'], $field),
                [['t' => __('I agree', [], $this->locale), 'v' => 'yes'], ['t' => __('I do not agree', [], $this->locale), 'v' => 'no']]),
            default => $this->askTyped($field),
        };
    }

    private function askTyped(array $field): string
    {
        $example = match ($field['type']) {
            'date' => '25/12/1995',
            'time' => '17:30',
            'datetime' => '25/12/2026 17:30',
            default => null,
        };
        $body = $this->fieldBody(__('Write :name', ['name' => $field['name']], $this->locale), $field)
            . ($example !== null ? "\n" . __('In this format: :example', ['example' => $example], $this->locale) : '');
        $body = mb_substr($body, 0, 1024);

        if (!$this->text($body)) {
            return $this->finish(self::FAILED);
        }

        $this->state = array_merge($this->state, [
            'phase' => 'field',
            'step' => (int) ($this->state['step'] ?? 0) + 1,
            'tries' => 0,
            'options' => [],
            'question' => ['type' => 'text', 'body' => $body, 'buttons' => [], 'label' => null],
        ]);
        $this->save();

        return self::WAITING;
    }

    private function afterField(mixed $value): string
    {
        $i = (int) ($this->state['field_i'] ?? 0);
        $field = $this->state['fields'][$i] ?? null;
        if ($field === null) {
            return $this->finish(self::FAILED);
        }
        // لامورا ترفض حقل موافقة إلزامياً غير مُعلَّم.
        if ($field['type'] === 'checkbox') {
            if ($value !== 'yes') {
                return $this->finish(self::FAILED);
            }
            $value = true;
        }

        $answers = (array) ($this->state['answers'] ?? []);
        $answers[$field['id']] = $value;
        $this->state['answers'] = $answers;

        return $this->askField($i + 1);
    }

    /** الحقل الذي يكتبه العميل الآن، إن كان السؤال الحالي حقلاً مكتوباً. */
    private function typedField(): ?array
    {
        if (($this->state['phase'] ?? null) !== 'field') {
            return null;
        }
        $field = $this->state['fields'][(int) ($this->state['field_i'] ?? 0)] ?? null;

        return is_array($field) && in_array($field['type'], self::TYPED_FIELDS, true) ? $field : null;
    }

    /** الإجابة بالشكل الذي تقبله لامورا (كشاشة المحادثة)، أو null إن لم تصح. */
    public static function typedValue(string $type, string $message): ?string
    {
        $text = trim($message);
        // أرقام عربية مثل ١٤/٣/١٩٩٥.
        $plain = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $date = function (string $value): ?string {
            if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $value, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
                return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            }
            if (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
            }

            return null;
        };
        $time = fn (string $value): ?string => preg_match('/^(\d{1,2})[:.](\d{2})$/', $value, $m) && (int) $m[1] < 24 && (int) $m[2] < 60
            ? sprintf('%02d:%02d', $m[1], $m[2]) : null;

        return match ($type) {
            'email' => filter_var($text, FILTER_VALIDATE_EMAIL) !== false ? $text : null,
            'url' => filter_var(preg_match('#^https?://#i', $text) ? $text : "https://{$text}", FILTER_VALIDATE_URL) !== false && str_contains($text, '.')
                ? (preg_match('#^https?://#i', $text) ? $text : "https://{$text}") : null,
            'phone' => preg_match('/^\+?\d{7,15}$/', preg_replace('/[\s\-()]/', '', $plain)) ? preg_replace('/[\s\-()]/', '', $plain) : null,
            'date' => $date($plain),
            'time' => $time($plain),
            'datetime' => (function () use ($plain, $date, $time) {
                $parts = preg_split('/\s+/', $plain);
                $day = count($parts) === 2 ? $date($parts[0]) : null;
                $at = count($parts) === 2 ? $time($parts[1]) : null;

                return $day !== null && $at !== null ? "{$day} {$at}" : null;
            })(),
            default => $text !== '' && mb_strlen($text) <= 1000 ? $text : null,
        };
    }

    /** هل يُسأل كل حقل منها من واتساب؟ قائمة فوق 10 خيارات لا تُعرض. */
    public static function canAsk(array $fields): bool
    {
        return collect($fields)->every(fn ($f) => !in_array($f['type'], ['select', 'radio'], true) || count($f['options']) <= self::MAX_FIELD_OPTIONS);
    }

    private static function fieldsToAsk(array $fields): array
    {
        return array_values(array_map(fn ($f) => [
            'id' => (string) $f['id'],
            'key' => (string) ($f['key'] ?? $f['id']),
            'name' => (string) $f['name'],
            'type' => (string) $f['type'],
            'help' => (string) ($f['help_text'] ?? ''),
            'options' => $f['options'] ?? [],
        ], $fields));
    }

    private function fieldBody(string $title, array $field): string
    {
        return trim($field['help']) !== '' ? $title . "\n" . trim($field['help']) : $title;
    }

    /** لامورا رفضت حقولاً: تُقرأ الحقول من جديد، وتُسأل المرفوضة مرة واحدة ثم يُعاد الإرسال. */
    private function askRefused(array $refused): string
    {
        if (!empty($this->state['refielded'])) {
            return $this->finish(self::FAILED);
        }

        $booking = $this->booking();
        $booking->forgetOptions($this->branchId());
        $options = $booking->options($this->branchId());
        // حقل لا يُسأل من واتساب (ملف، موقع، أكثر من اختيار): كما في البداية.
        if ($options['blocked']) {
            return $this->finish(self::FAILED);
        }
        $fields = array_values(array_filter(self::fieldsToAsk($options['fields']),
            fn ($f) => in_array("custom_fields.{$f['key']}", $refused, true) || in_array("custom_fields.{$f['id']}", $refused, true)));
        if ($fields === [] || !self::canAsk($fields)) {
            return $this->finish(self::FAILED);
        }

        $answers = (array) ($this->state['answers'] ?? []);
        $known = array_column((array) ($this->state['fields'] ?? []), null, 'id');
        foreach ($fields as $field) {
            unset($answers[$field['id']]);
            $known[$field['id']] = $field;
        }
        $this->state['fields'] = array_values($known);
        $this->state['answers'] = $answers;
        $this->state['refielded'] = true;
        $this->state['resend'] = true;

        return $this->askField(0);
    }

    // ───────────────────── الموظف بعد رفض لامورا ─────────────────────

    /** لامورا طلبت موظفاً: الفاضون في الوقت نفسه كما تعرضهم. اختار العميل موظفاً قبلها: «تعذّر». */
    private function askFreeEmployee(): string
    {
        if (($this->state['employee'] ?? null) !== null) {
            return $this->finish(self::FAILED);
        }

        $start = CarbonImmutable::parse((string) $this->state['start_at']);
        $booking = $this->booking();
        $slot = collect($booking->times($this->branchId(), $this->state['services'], null, $start->setTimezone($this->zone())->toDateString()))
            ->first(fn ($t) => CarbonImmutable::parse($t['start_at'])->equalTo($start));
        if ($slot === null) {
            return $this->retime();
        }

        $names = array_column($booking->options($this->branchId())['employees'], 'name', 'id');
        $rows = array_map(fn ($id) => ['t' => (string) $names[$id], 'v' => (string) $id], array_slice($slot['employee_ids'], 0, self::MAX_FIELD_OPTIONS));

        return $this->ask('free_employee', 'interactive list', __('This booking needs an employee.', [], $this->locale) . "\n\n" . __('Choose the employee', [], $this->locale), $rows);
    }

    private function afterFreeEmployee(string $employeeId): string
    {
        $this->state['employee'] = $employeeId;

        return $this->write();
    }

    // ───────────────────── التأكيد والكتابة ─────────────────────

    private function askConfirm(?string $startAt, ?string $reasonId = null): string
    {
        if ($startAt !== null) {
            $this->state['start_at'] = $startAt;
        }
        if ($reasonId !== null) {
            $this->state['reason'] = $reasonId;
        }

        $picked = $this->state['picked'] ?? [];
        $when = fn (string $at) => ['day' => $this->moment($at, 'dddd D MMMM'), 'time' => $this->moment($at, 'h:mm A')];

        [$body, $buttons] = match ($this->state['mode']) {
            'book' => [
                __("Confirm your booking:\n:services\n:day at :time", ['services' => $this->serviceNames()] + $when($this->state['start_at']), $this->locale),
                [['t' => __('Confirm', [], $this->locale), 'v' => 'yes'], ['t' => __('Change time', [], $this->locale), 'v' => 'change']],
            ],
            'reschedule' => [
                __('Move booking :reference to :day at :time?', ['reference' => $picked['reference'] ?? ''] + $when($this->state['start_at']), $this->locale),
                [['t' => __('Confirm', [], $this->locale), 'v' => 'yes'], ['t' => __('Change time', [], $this->locale), 'v' => 'change']],
            ],
            default => [
                __('Cancel booking :reference on :day at :time?', ['reference' => $picked['reference'] ?? ''] + $when((string) ($picked['start_at'] ?? now()->toIso8601String())), $this->locale),
                [['t' => __('Cancel the booking', [], $this->locale), 'v' => 'yes'], ['t' => __('Keep the booking', [], $this->locale), 'v' => 'keep']],
            ],
        };

        return $this->ask('confirm', 'interactive buttons', $body, $buttons);
    }

    private function write(): string
    {
        $step = (int) $this->state['step'];
        $formKey = "flow:{$this->session->id}:{$step}";
        $picked = $this->state['picked'] ?? [];

        $write = match ($this->state['mode']) {
            'book' => ['services' => $this->state['services'], 'employee' => $this->state['employee'] ?? null, 'start_at' => $this->state['start_at'],
                'custom_fields' => (array) ($this->state['answers'] ?? []), 'lumora_picks' => true],
            'reschedule' => ['booking_id' => $picked['id'], 'start_at' => $this->state['start_at']],
            default => ['booking_id' => $picked['id'], 'reason_id' => $this->state['reason']],
        } + ['mode' => $this->state['mode'], 'branch' => $this->branchId(), 'form_key' => $formKey, 'locale' => $this->locale];

        $this->state['phase'] = 'writing';
        $this->state['noticed'] = false;
        // الإرسال بعد إعادة الحقول مرة واحدة: وقت جديد بعده يُعرض للتأكيد.
        unset($this->state['resend']);
        $this->state['writing_at'] = now()->getTimestamp();
        $this->save();

        $this->text(__('One moment, we are confirming your request.', [], $this->locale));

        try {
            LumoraFlowWriteJob::dispatch(
                (int) $this->contact->organization_id,
                (int) $this->contact->id,
                (int) $this->session->flow_id,
                $this->nodeId,
                $step,
                $write,
                now()->getTimestamp()
            )->onQueue('autoreplies');
        } catch (\Throwable $e) {
            // لم يُرسل شيء إلى لامورا: «تعذّر» الآن خير من انتظار بلا نهاية.
            Log::error('Lumora flow write was not queued', ['contact_id' => $this->contact->id, 'error' => $e->getMessage()]);

            return $this->sorry();
        }

        return self::WAITING;
    }

    // ───────────────────── الأسئلة ─────────────────────

    /**
     * @param  array<int, array{t: string, d?: ?string, v: mixed}>  $options
     */
    private function ask(string $phase, string $type, string $body, array $options): string
    {
        $step = (int) ($this->state['step'] ?? 0) + 1;
        $options = $this->distinct($options, $type === 'interactive buttons' ? 20 : 24);

        if ($type === 'interactive buttons') {
            $buttons = array_map(fn ($o, $i) => ['id' => "lf{$step}_{$i}", 'title' => $o['t']], $options, array_keys($options));
            $label = null;
        } else {
            $buttons = [['title' => mb_substr(__('Options', [], $this->locale), 0, 24), 'rows' => array_map(fn ($o, $i) => array_filter([
                'id' => "lf{$step}_{$i}",
                'title' => $o['t'],
                'description' => isset($o['d']) && $o['d'] !== '' ? mb_substr((string) $o['d'], 0, 72) : null,
            ], fn ($v) => $v !== null), $options, array_keys($options))]];
            $label = mb_substr(__('Choose', [], $this->locale), 0, 20);
        }

        $body = mb_substr($body, 0, 1024);
        if (!($this->send)($type, $body, $buttons, $label)) {
            return $this->finish(self::FAILED);
        }

        $this->state = array_merge($this->state, [
            'phase' => $phase,
            'step' => $step,
            'tries' => 0,
            'options' => array_map(fn ($o) => ['t' => $o['t'], 'v' => $o['v']], $options),
            'question' => ['type' => $type, 'body' => $body, 'buttons' => $buttons, 'label' => $label],
        ]);
        $this->save();

        return self::WAITING;
    }

    /** عناوين بحد واتساب ولا تتكرر: واتساب يرفض صفين بعنوان واحد، والرد يُطابق بالعنوان. */
    private function distinct(array $options, int $max): array
    {
        $seen = [];

        return array_values(array_map(function ($o) use (&$seen, $max) {
            $title = trim(mb_substr(trim((string) $o['t']), 0, $max)) ?: '-';
            for ($n = 2; isset($seen[mb_strtolower($title)]); $n++) {
                $suffix = " ({$n})";
                $title = trim(mb_substr(trim((string) $o['t']), 0, $max - mb_strlen($suffix))) . $suffix;
            }
            $seen[mb_strtolower($title)] = true;

            return ['t' => $title] + $o;
        }, $options));
    }

    /** @return int|string|null رقم الخيار، أو 'stale' لضغطة على سؤال سابق، أو null. */
    private function choice(string $message, ?string $replyId): int|string|null
    {
        if ($replyId !== null && preg_match('/^lf(\d+)_(\d+)$/', $replyId, $m)) {
            if ((int) $m[1] !== (int) ($this->state['step'] ?? -1)) {
                return 'stale';
            }

            return isset($this->state['options'][(int) $m[2]]) ? (int) $m[2] : null;
        }

        $reply = mb_strtolower(trim($message));
        foreach ($this->state['options'] ?? [] as $index => $option) {
            if ($reply !== '' && mb_strtolower((string) $option['t']) === $reply) {
                return $index;
            }
        }

        return null;
    }

    // ───────────────────── النهاية ─────────────────────

    /** يخرج من الخطوة ويبقي النتيجة للمتغيّرات بعدها. */
    private function finish(string $outcome, array $result = []): string
    {
        // رقم السؤال يبقى: خطوة لامورا ثانية في المسار نفسه تبدأ بعده.
        $this->state = ['result' => $result, 'step' => (int) ($this->state['step'] ?? 0)];
        $this->save();

        return $outcome;
    }

    private function sorry(): string
    {
        $this->text(__('Sorry, we cannot complete this here. Our team will help you.', [], $this->locale));

        return $this->finish(self::FAILED);
    }

    /** لامورا متوقفة أو رفضت: اعتذار و«تعذّر». */
    private function guard(callable $work): string
    {
        try {
            return $work();
        } catch (LumoraException|ValidationException $e) {
            Log::warning('Lumora flow step failed', ['contact_id' => $this->contact->id, 'error' => $e instanceof LumoraException ? ($e->apiCode ?? $e->state) : 'validation']);

            return $this->sorry();
        }
    }

    private function refusal(): ?string
    {
        $mode = $this->config['mode'] ?? null;

        return match (true) {
            !in_array($mode, self::MODES, true) => 'mode',
            ($this->contact->channel ?: Channel::WHATSAPP) !== Channel::WHATSAPP => 'unsupported_channel',
            $this->connection === null => 'not_connected',
            $this->connection->branch((string) ($this->config['branch_id'] ?? '')) === null => 'branch',
            $this->phone() === '' => 'unsupported_phone',
            !$this->connection->hasScopes(self::scopesFor($mode)) => 'scope',
            default => null,
        };
    }

    public static function scopesFor(string $mode): array
    {
        return match ($mode) {
            'book' => [...LumoraScopes::BASIC, ...LumoraScopes::BOOKING],
            'reschedule' => [...LumoraScopes::BASIC, ...LumoraScopes::MOVE],
            'cancel' => [...LumoraScopes::BASIC, ...LumoraScopes::CANCEL],
            default => LumoraScopes::BASIC,
        };
    }

    // ───────────────────── المساعدات ─────────────────────

    /** قيم المتغيّرات بعد الخطوة: {lumora_reference} وأخواتها. */
    public static function values(LumoraConnection $connection, string $branchId, array $booking, string $locale): array
    {
        $zone = $connection->branch($branchId)['timezone'] ?? 'Asia/Riyadh';
        $start = !empty($booking['start_at']) ? CarbonImmutable::parse($booking['start_at'])->setTimezone($zone)->locale($locale) : null;

        return [
            'reference' => (string) ($booking['reference'] ?? ''),
            'date' => $start?->isoFormat('dddd D MMMM') ?? '',
            'time' => $start?->isoFormat('h:mm A') ?? '',
            'service' => implode('، ', (array) ($booking['services'] ?? [])),
            // الإجمالي من لامورا بعد الخصم وسعر اليوم.
            'total' => isset($booking['total']) && is_numeric($booking['total']) ? (string) (0 + $booking['total']) : '',
        ];
    }

    public static function context(Contact $contact, LumoraConnection $connection): LumoraBookingContext
    {
        return new LumoraBookingContext($contact, $connection, (string) PhoneService::toE164($contact->getRawOriginal('phone')), null, LumoraBookingContext::SOURCE_ONLINE);
    }

    private function booking(): LumoraBooking
    {
        // العميل ينتظر الجواب كما في المحادثة: خانات المحادثة الأربع وميزانية
        // قراءتها. خانتا الخلفية للمزامنة والأحداث والكتابة.
        return new LumoraBooking(self::context($this->contact, $this->connection), new LumoraClient($this->connection));
    }

    private function change(): LumoraBookingChange
    {
        return new LumoraBookingChange(self::context($this->contact, $this->connection), new LumoraClient($this->connection));
    }

    private function phone(): string
    {
        return (string) PhoneService::toE164($this->contact->getRawOriginal('phone'));
    }

    private function branchId(): string
    {
        return (string) $this->config['branch_id'];
    }

    private function zone(): string
    {
        return $this->connection->branch($this->branchId())['timezone'] ?? 'Asia/Riyadh';
    }

    private function moment(string $at, string $format): string
    {
        return CarbonImmutable::parse($at)->setTimezone($this->zone())->locale($this->locale)->isoFormat($format);
    }

    private function serviceNames(): string
    {
        return collect($this->state['catalog'] ?? [])->whereIn('id', $this->state['services'] ?? [])->pluck('name')->implode('، ');
    }

    private function intro(string $fallback): string
    {
        $intro = trim((string) ($this->config['intro'] ?? ''));

        return $intro !== '' ? $intro . "\n\n" . $fallback : $fallback;
    }

    private function text(string $body): bool
    {
        return ($this->send)('text', mb_substr($body, 0, 4096), [], null);
    }

    private function save(): void
    {
        FlowUserData::whereKey($this->session->id)->update(['state' => json_encode($this->state, JSON_UNESCAPED_UNICODE)]);
        $this->session->state = $this->state;
    }
}
