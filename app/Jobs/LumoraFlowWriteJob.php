<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\LumoraBookingAttempt;
use App\Services\Lumora\LumoraAudience;
use App\Services\Lumora\LumoraBooking;
use App\Services\Lumora\LumoraBookingChange;
use App\Services\Lumora\LumoraClient;
use App\Services\Lumora\LumoraClientCreator;
use App\Services\Lumora\LumoraCustomerFile;
use App\Services\Lumora\LumoraException;
use App\Services\Lumora\LumoraFlowAction;
use App\Services\Lumora\LumoraStaffLine;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Services\Subscription\PlanChannels;
use App\Services\SubscriptionService;
use Modules\FlowBuilder\Models\Flow;
use Modules\FlowBuilder\Models\FlowUserData;
use Modules\FlowBuilder\Services\FlowExecutionService;

/**
 * الكتابة في لامورا التي طلبها العميل من الـ flow (حجز، تغيير موعد، إلغاء).
 *
 * - نتيجة غير معروفة (انقطاع): تُعاد بالمفتاح نفسه بعد 30 ثم 60 ثم 120 ثانية.
 * - بعد 10 دقائق بلا نتيجة: «تعذّر»، وسطر للموظف ليراجع لامورا.
 * - موظف ردّ أثناء الكتابة فانتهت الجلسة: الكتابة تكمل ويُبلَّغ العميل،
 *   والـ flow لا يكمل.
 */
class LumoraFlowWriteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const GIVE_UP_SECONDS = 600;
    private const DELAYS = [30, 60, 120];
    /** حد للمحاولات أيضاً: الطابور المتزامن لا ينتظر التأخير. */
    private const MAX_ATTEMPTS = 7;

    /** كُتب للموظف «لم نتأكد بعد»: لا سطر ثانٍ يناقضه. */
    private bool $unknownLineWritten = false;

    public int $tries = 1;
    public int $timeout = 90;

    public function __construct(
        public int $organizationId,
        public int $contactId,
        public int $flowId,
        public string $nodeId,
        public int $step,
        public array $write,
        public int $startedAt,
        public int $attempt = 1,
    ) {
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('lumora_flow_write_' . $this->write['form_key']))->releaseAfter(30)->expireAfter(120)];
    }

    public function handle(): void
    {
        $contact = Contact::where('organization_id', $this->organizationId)->whereKey($this->contactId)->first();
        $connection = LumoraAudience::connection($this->organizationId);

        if ($contact === null || $connection === null || $connection->branch((string) $this->write['branch']) === null) {
            $this->finish(LumoraFlowAction::FAILED, [], $contact);

            return;
        }

        $refused = [];
        try {
            [$outcome, $booking, $refused] = $this->run($contact, $connection) + [2 => []];
        } catch (LumoraException|ValidationException $e) {
            Log::warning('Lumora flow write failed', ['contact_id' => $this->contactId, 'error' => $e instanceof LumoraException ? ($e->apiCode ?? $e->state) : 'validation']);
            [$outcome, $booking] = [$e instanceof LumoraException && in_array($e->state, [LumoraException::DOWN, LumoraException::BUSY], true) ? 'again' : LumoraFlowAction::FAILED, null];

            // حقل صار إلزامياً بعد أن سُئل العميل: يُسأل قبل الإرسال.
            $keys = $e instanceof ValidationException ? array_keys($e->errors()) : [];
            if ($this->write['mode'] === 'book' && $keys !== [] && collect($keys)->every(fn ($k) => str_starts_with($k, 'custom_fields.'))) {
                [$outcome, $refused] = [LumoraFlowAction::REFIELD, $keys];
            }
        }

        if ($outcome === 'again') {
            if (now()->getTimestamp() - $this->startedAt < self::GIVE_UP_SECONDS && $this->attempt < self::MAX_ATTEMPTS) {
                self::dispatch($this->organizationId, $this->contactId, $this->flowId, $this->nodeId, $this->step, $this->write, $this->startedAt, $this->attempt + 1)
                    ->onQueue('autoreplies')
                    ->delay(now()->addSeconds(self::DELAYS[min($this->attempt, count(self::DELAYS)) - 1]));

                return;
            }

            [$outcome, $booking] = $this->lastLook($contact, $connection);
            if ($outcome === LumoraFlowAction::FAILED) {
                LumoraStaffLine::addText($this->organizationId, $this->contactId, $this->unknownLine());
                $this->unknownLineWritten = true;
            }
        }

        $values = $booking !== null ? LumoraFlowAction::values($connection, (string) $this->write['branch'], $booking, $this->locale()) : ($refused !== [] ? ['refused' => $refused] : []);
        $this->finish($outcome, $values, $contact);
    }

    /**
     * المهمة توقفت دون نتيجة (عامل أُوقف، أو خطأ غير متوقع): لا نعرف هل
     * وصل الطلب. الموظف يراجع لامورا، والعميل لا يبقى على «لحظة، نؤكد طلبك».
     */
    public function failed(?\Throwable $e): void
    {
        Log::error('Lumora flow write stopped', ['contact_id' => $this->contactId, 'error' => $e?->getMessage()]);
        // توقفت بعد أن عرف العميل النتيجة (رسالة بطيئة تجاوزت المهلة): لا اعتذار بعد «تم».
        if (Cache::has($this->toldKey())) {
            return;
        }
        // توقفت أثناء إرسال النتيجة أو إكمال المسار: ربما وصلت العميل، فلا
        // تُرسل ثانية. الموظف يتأكد ويخبره.
        if (Cache::has($this->sendingKey())) {
            // توقفت قبل أن يتحرك المسار: لا تبقى الجلسة على «لحظة، نؤكد طلبك».
            if ($session = $this->waitingSession()) {
                FlowUserData::whereKey($session->id)->delete();
            }
            LumoraStaffLine::addText($this->organizationId, $this->contactId, 'flow_unsent');
            $this->told();

            return;
        }
        $contact = Contact::where('organization_id', $this->organizationId)->whereKey($this->contactId)->first();

        // النتيجة عُرفت ثم توقفت قبل إرسالها: تصل العميل هي، دون إكمال المسار.
        $known = Cache::get($this->outcomeKey());
        if (is_array($known)) {
            $this->unknownLineWritten = (bool) ($known['unknown_line'] ?? false);
            $this->finish((string) $known['outcome'], (array) $known['values'], $contact, false);

            return;
        }

        LumoraStaffLine::addText($this->organizationId, $this->contactId, $this->unknownLine());
        $this->unknownLineWritten = true;
        $this->finish(LumoraFlowAction::FAILED, [], $contact);
    }

    /** النتيجة عُرفت (قبل أن تصل العميل). */
    private function outcomeKey(): string
    {
        return 'lumora_flow_outcome_' . $this->write['form_key'];
    }

    /** بدأ إرسال النتيجة للعميل، أو إكمال المسار منها. */
    private function sendingKey(): string
    {
        return 'lumora_flow_sending_' . $this->write['form_key'];
    }

    /** العميل عرف النتيجة، أو أكمل المسار منها، أو أُخبر الموظف بدلاً منه. */
    private function toldKey(): string
    {
        return 'lumora_flow_finished_' . $this->write['form_key'];
    }

    private function unknownLine(): string
    {
        return match ($this->write['mode']) {
            'reschedule' => 'flow_unknown_reschedule',
            'cancel' => 'flow_unknown_cancel',
            default => 'flow_unknown',
        };
    }

    /** @return array{0: string, 1: ?array} done | failed | again، والحجز. */
    private function run(Contact $contact, $connection): array
    {
        $context = LumoraFlowAction::context($contact, $connection);
        $client = LumoraClient::background($connection);
        $branch = (string) $this->write['branch'];

        if ($this->write['mode'] === 'book') {
            $booking = new LumoraBooking($context, $client);
            $attempt = LumoraBookingAttempt::where('organization_id', $this->organizationId)->where('contact_id', $this->contactId)
                ->where('form_key', $this->write['form_key'])->first();

            if ($attempt !== null) {
                $answer = $booking->retry($attempt);
            } else {
                // العميل لا يعرفه لامورا بعد: يُضاف باسم جهة الاتصال.
                if ((new LumoraCustomerFile($connection, $context->phone, $client))->customerId($branch) === null) {
                    if (!$connection->hasScopes(\App\Services\Lumora\LumoraScopes::CREATE_CLIENT)) {
                        return [LumoraFlowAction::FAILED, null];
                    }
                    $created = (new LumoraClientCreator($context, $client))->create($branch, $this->name($contact), null, $this->locale());
                    if (($created['state'] ?? null) !== 'created') {
                        // لا نعرف هل أُضيف، أو لم يُرسل لانشغال الخانات: نعيد.
                        return [in_array($created['state'] ?? null, ['unknown', LumoraException::BUSY, LumoraException::DOWN], true) ? 'again' : LumoraFlowAction::FAILED, null];
                    }
                }

                $answer = $booking->book([
                    'branch' => $branch,
                    'services' => $this->write['services'],
                    'employee' => $this->write['employee'] ?? null,
                    'start_at' => $this->write['start_at'],
                    'form_key' => $this->write['form_key'],
                    'custom_fields' => (array) ($this->write['custom_fields'] ?? []),
                    // مهمة من قبل هذا التغيير لا تحمله: تختار أول موظف فاضٍ كما كانت.
                    'lumora_picks' => (bool) ($this->write['lumora_picks'] ?? false),
                ]);

                // الخانات مشغولة (مزامنة أو أحداث): الطلب لم يخرج. تُحذف
                // المحاولة فتُعاد كاملة بعد قليل، ولا يصل العميل «تعذّر».
                if ($answer['state'] === 'refused' && ($answer['code'] ?? null) === LumoraException::BUSY) {
                    LumoraBookingAttempt::where('organization_id', $this->organizationId)->where('contact_id', $this->contactId)
                        ->where('form_key', $this->write['form_key'])->where('status', LumoraBookingAttempt::FAILED)->delete();

                    return ['again', null];
                }
            }

            // لامورا رفضت خانات بعينها: موظف ناقص، أو حقل مخصص.
            $refused = (array) ($answer['refused'] ?? []);
            if ($answer['state'] === 'refused' && collect($refused)->contains(fn ($k) => preg_match('/^(services\.\d+\.)?employee_id$/', (string) $k))) {
                return [LumoraFlowAction::PICK_EMPLOYEE, null, $refused];
            }
            if ($answer['state'] === 'refused' && $refused !== [] && collect($refused)->every(fn ($k) => str_starts_with((string) $k, 'custom_fields.'))) {
                return [LumoraFlowAction::REFIELD, null, $refused];
            }

            return match ($answer['state']) {
                'booked' => [LumoraFlowAction::DONE, $answer['booking']],
                'unknown', 'sending' => ['again', null],
                // الوقت أُخذ، أو للعميل حجز يتداخل معه: يختار وقتاً آخر.
                'overlap', 'slot_taken' => [LumoraFlowAction::RETIME, null],
                default => [LumoraFlowAction::FAILED, null],
            };
        }

        $change = new LumoraBookingChange($context, $client);
        $answer = $this->write['mode'] === 'reschedule'
            ? $change->reschedule((string) $this->write['booking_id'], $branch, (string) $this->write['start_at'], null)
            : $change->cancel((string) $this->write['booking_id'], $branch, (string) $this->write['reason_id'], null, (string) $this->write['form_key']);

        return match ($answer['state']) {
            'rescheduled', 'cancelled' => [LumoraFlowAction::DONE, $answer['booking']],
            'unknown', 'change_in_progress', LumoraException::DOWN, LumoraException::BUSY => ['again', null],
            'slot_taken' => [LumoraFlowAction::RETIME, null],
            default => [LumoraFlowAction::FAILED, null],
        };
    }

    /** بعد 10 دقائق: هل تمّ رغم أننا لم نعرف؟ */
    private function lastLook(Contact $contact, $connection): array
    {
        try {
            $context = LumoraFlowAction::context($contact, $connection);
            $file = new LumoraCustomerFile($connection, $context->phone, LumoraClient::background($connection));
            $customerId = $file->customerId((string) $this->write['branch']);
            if ($customerId === null || $customerId === '') {
                return [LumoraFlowAction::FAILED, null];
            }

            foreach ($file->futureBookings((string) $this->write['branch'], $customerId) as $row) {
                $sameTime = !empty($row['start_at']) && isset($this->write['start_at']) && CarbonImmutable::parse($row['start_at'])->equalTo(CarbonImmutable::parse($this->write['start_at']));
                $happened = match ($this->write['mode']) {
                    'book' => $sameTime && $row['status'] !== 'cancelled' && self::sameSet($row['service_ids'], $this->write['services']),
                    'reschedule' => $row['id'] === $this->write['booking_id'] && $sameTime,
                    default => $row['id'] === $this->write['booking_id'] && $row['status'] === 'cancelled',
                };
                if ($happened) {
                    if ($this->write['mode'] === 'book') {
                        LumoraBookingAttempt::where('organization_id', $this->organizationId)->where('form_key', $this->write['form_key'])->whereNotNull('open_key')
                            ->update(['status' => LumoraBookingAttempt::BOOKED, 'booking_id' => $row['id'], 'reference' => $row['reference'], 'result' => json_encode($row, JSON_UNESCAPED_UNICODE), 'open_key' => null, 'body' => encrypt('', false)]);
                    }

                    return [LumoraFlowAction::DONE, $row];
                }
            }
        } catch (LumoraException) {
            // تبقى المحاولة غير معروفة، والموظف يراها في ملف العميل.
        }

        return [LumoraFlowAction::FAILED, null];
    }

    /**
     * الجلسة ما زالت على الخطوة: يكمل الـ flow من المخرج. انتهت (موظف ردّ،
     * أو بدأ مساراً آخر): رسالة قصيرة للعميل فقط.
     */
    private function finish(string $outcome, array $values, ?Contact $contact, bool $continueFlow = true): void
    {
        Cache::put($this->outcomeKey(), ['outcome' => $outcome, 'values' => $values, 'unknown_line' => $this->unknownLineWritten], now()->addDay());

        $session = $this->waitingSession();
        $waiting = $session !== null;

        $flows = new FlowExecutionService($this->organizationId);
        // كـ ProcessDelayedFlowJob: حدّ رسائل الشهر يوقف الرسائل الآلية.
        $limitReached = SubscriptionService::hasReachedMonthlyMessageLimit($this->organizationId);
        // وقناةٌ أقفلتها الباقة أثناء الحجز مثله.
        $channelClosed = $contact !== null && !PlanChannels::allows($this->organizationId, $contact->channel);
        $silent = $limitReached || $channelClosed;

        if ($waiting) {
            // مسار ما زال منشوراً وله مخرج لهذه النتيجة: يكمل منه. وإلا تنتهي
            // الجلسة، والعميل يعرف النتيجة برسالة قصيرة.
            if ($continueFlow && !$silent && Flow::whereKey($this->flowId)->where('status', 'active')->exists() && $flows->hasLumoraExit($session, $outcome)) {
                Cache::put($this->sendingKey(), true, now()->addDay());
                $continued = $flows->continueAfterLumora($this->contactId, $session, $outcome, $values);
                // عاد إلى سؤال فانتهى بـ«تعذّر» غير موصول: الاعتذار من هنا كما في غيره.
                if ($continued !== LumoraFlowAction::FAILED) {
                    $this->told();

                    return;
                }
                $outcome = LumoraFlowAction::FAILED;
            } else {
                FlowUserData::whereKey($session->id)->delete();
            }
        }

        if ($contact === null) {
            $this->told();

            return;
        }

        // العميل لا تصله النتيجة: الموظف يخبره.
        if ($silent) {
            LumoraStaffLine::addText($this->organizationId, $this->contactId, $limitReached ? 'flow_limit' : 'flow_channel');
            $this->told();

            return;
        }

        if (in_array($outcome, LumoraFlowAction::RESUMES, true)) {
            $outcome = LumoraFlowAction::FAILED;
        }

        $text = $outcome === LumoraFlowAction::DONE
            ? match ($this->write['mode']) {
                'book' => ($values['total'] ?? '') !== ''
                    ? __('Your booking :reference is confirmed for :date at :time. Total: :total.', $values, $this->locale())
                    : __('Your booking :reference is confirmed for :date at :time.', $values, $this->locale()),
                'reschedule' => __('Your booking :reference was moved to :date at :time.', $values, $this->locale()),
                default => __('Your booking :reference was cancelled.', $values, $this->locale()),
            }
            : __('Sorry, we could not complete your request. Our team will contact you.', [], $this->locale());

        Cache::put($this->sendingKey(), true, now()->addDay());
        $sent = $flows->sendLumoraMessage($contact, 'text', $text);
        $this->told();

        // النتيجة برسالة من هنا لا من المسار (موظف ردّ، أو لا مخرج، أو أُوقف
        // المسار): الموظف يعرف ما وصل العميل. سطر «لم نتأكد» يكفي إن كُتب.
        if (!$sent) {
            LumoraStaffLine::addText($this->organizationId, $this->contactId, 'flow_unsent');
        } elseif (!$this->unknownLineWritten) {
            $outcome === LumoraFlowAction::DONE
                ? LumoraStaffLine::addText($this->organizationId, $this->contactId, 'flow_done', ['reference' => $values['reference'] ?? '—'])
                : LumoraStaffLine::addText($this->organizationId, $this->contactId, 'flow_failed');
        }
    }

    private function told(): void
    {
        Cache::put($this->toldKey(), true, now()->addDay());
    }

    /** جلسة العميل ما زالت على هذه الخطوة تنتظر الكتابة. */
    private function waitingSession(): ?FlowUserData
    {
        $session = FlowUserData::where('contact_id', $this->contactId)->first();
        $state = is_array($session?->state) ? $session->state : [];

        // form_key = flow:<الجلسة>:<السؤال>: جلسة بدأت من جديد ليست لهذه المهمة.
        $waiting = $session !== null && (int) $session->flow_id === $this->flowId && (string) $session->current_step === $this->nodeId
            && ($state['phase'] ?? null) === 'writing' && (int) ($state['step'] ?? 0) === $this->step
            && str_starts_with((string) $this->write['form_key'], "flow:{$session->id}:");

        return $waiting ? $session : null;
    }

    private static function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return array_values(array_map('strval', $a)) === array_values(array_map('strval', $b));
    }

    private function name(Contact $contact): string
    {
        return trim(($contact->first_name ?? '') . ' ' . ($contact->last_name ?? '')) ?: __('WhatsApp customer', [], $this->locale());
    }

    private function locale(): string
    {
        return (string) ($this->write['locale'] ?? 'ar');
    }
}
