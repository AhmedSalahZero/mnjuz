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

    /** رد لا يطابق: يُعاد السؤال مرة، وفي الثانية «تعذّر». */
    public function unmatched(): string
    {
        $question = $this->state['question'] ?? null;
        if ((int) ($this->state['tries'] ?? 0) >= 1 || !is_array($question)) {
            return $this->finish(self::FAILED);
        }

        $this->state['tries'] = 1;
        $this->save();

        return ($this->send)($question['type'], $question['body'], $question['buttons'], $question['label']) ? self::WAITING : $this->finish(self::FAILED);
    }

    private function answer(string $phase, mixed $value): string
    {
        return match ($phase) {
            'service' => $this->afterService((string) $value),
            'employee' => $this->askDays(null, $value === self::ANY ? null : (string) $value),
            'day' => $value === self::MORE ? $this->askDays((string) $this->state['more_from']) : $this->askTimes((string) $value, 0),
            'time' => $value === self::MORE ? $this->askTimes((string) $this->state['date'], (int) $this->state['offset'] + self::PAGE) : $this->askConfirm((string) $value),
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
        // حقل إلزامي لا يسأله الـ flow: الحجز يتم من الموظف.
        if ($options['fields'] !== [] || $options['blocked']) {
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

        if (count($services) === 1) {
            return $this->afterService((string) $services[0]['id'], true);
        }

        return $this->ask('service', 'interactive list', $this->intro(__('Choose the service', [], $this->locale)), array_map(fn ($s) => [
            't' => $s['name'],
            'd' => $s['price'] !== null ? (string) $s['price'] : null,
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
        $service = collect($options['services'])->firstWhere('id', $serviceId);
        $able = array_values(array_filter($options['employees'], fn ($e) => in_array($e['id'], $service['employee_ids'] ?? [], true)));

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
            'book' => ['services' => $this->state['services'], 'employee' => $this->state['employee'] ?? null, 'start_at' => $this->state['start_at']],
            'reschedule' => ['booking_id' => $picked['id'], 'start_at' => $this->state['start_at']],
            default => ['booking_id' => $picked['id'], 'reason_id' => $this->state['reason']],
        } + ['mode' => $this->state['mode'], 'branch' => $this->branchId(), 'form_key' => $formKey, 'locale' => $this->locale];

        $this->state['phase'] = 'writing';
        $this->state['noticed'] = false;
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
