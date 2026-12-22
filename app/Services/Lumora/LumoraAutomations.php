<?php

namespace App\Services\Lumora;

use App\Jobs\SendLumoraAutomationRun;
use App\Models\Contact;
use App\Models\LumoraAutomation;
use App\Models\LumoraConnection;
use App\Models\LumoraAutomationRun;
use App\Models\LumoraSyncedBooking;
use App\Models\LumoraSyncedClient;
use App\Models\LumoraWebhookEvent;
use App\Models\Organization;
use App\Models\Template;
use App\Helpers\WhatsappConnectionHelper;
use App\Services\ContactService;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanChannels;
use App\Services\SubscriptionService;
use App\Services\TemplateDynamicFields;
use App\Services\WhatsappService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * قواعد لامورا: حدث ← قالب بعد مدة ← مسار من زر القالب.
 *
 * - الحدث (من الـ Webhook وحده، لا المزامنة) يكتب تشغيلاً لكل قاعدة تنطبق.
 * - كل دقيقة: التشغيلات المستحقة تُرسل لمهمة. المهمة تحجز التشغيل، وتتأكد
 *   أن الحجز ما زال على الحال نفسها، وأن الإرسال مسموح، ثم ترسل مرة واحدة.
 * - لا إعادة إرسال: Meta قد تكون أوصلت الرسالة ولو تعثّر ما بعدها.
 */
class LumoraAutomations
{
    /** رسالة تأخرت عن موعدها أكثر من هذا لم تعد في وقتها (عامل متوقف مثلاً). */
    private const LATE_HOURS = 12;

    /** الحال التي يجب أن يبقى عليها الحجز حتى الإرسال. */
    private const STILL = [
        'created' => ['pending', 'confirmed'],
        'confirmed' => ['confirmed'],
        'rescheduled' => ['pending', 'confirmed'],
        'cancelled' => ['cancelled'],
        'completed' => ['completed'],
        'no_show' => ['no_show'],
    ];

    public const BOOKING_FIELDS = ['reference', 'date', 'time', 'service', 'employee', 'branch'];

    public function fromEvent(LumoraWebhookEvent $event, string $kind, LumoraSyncedBooking $booking): void
    {
        $occurred = $event->occurred_at ?? $event->created_at ?? now();

        $rules = LumoraAutomation::where('organization_id', $event->organization_id)
            ->where('connection_id', $event->connection_id)
            ->where('event', $kind)
            ->where('is_active', true)
            ->where('created_at', '<=', $occurred)
            ->get();

        foreach ($rules as $rule) {
            if (!$rule->appliesToBranch((string) $booking->branch_id)) {
                continue;
            }

            $due = CarbonImmutable::parse($occurred)->addMinutes($rule->delay_minutes);

            // مكرر الحدث نفسه لا يكتب تشغيلاً ثانياً (فريد على القاعدة والحدث).
            LumoraAutomationRun::insertOrIgnore([
                'uuid' => (string) Str::uuid(),
                'organization_id' => $rule->organization_id,
                'automation_id' => $rule->id,
                'lumora_event_id' => $event->event_id,
                'kind' => $kind,
                'branch_id' => (string) $booking->branch_id,
                'booking_id' => (string) $booking->booking_id,
                'reference' => $booking->reference,
                'phone_e164' => $booking->phone_e164,
                'booking_start_at' => $booking->start_at,
                'due_at' => $due->isPast() ? now() : $due,
                'status' => LumoraAutomationRun::PENDING,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** @param  array<int, string>|null  $branchIds null = كل فروع المنشأة. */
    public static function cancelPending(int $organizationId, ?array $branchIds, string $reason): void
    {
        LumoraAutomationRun::where('organization_id', $organizationId)
            ->where('status', LumoraAutomationRun::PENDING)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->update(['status' => LumoraAutomationRun::CANCELLED, 'reason' => $reason, 'updated_at' => now()]);
    }

    /** ما حان موعده، لمهمة لكل تشغيل. @return int عدد ما أُرسل للمهام. */
    public static function dispatchDue(): int
    {
        // مهمة توقفت بعد الحجز: لا نعرف أوصلت Meta أم لا، فلا نعيد.
        LumoraAutomationRun::where('status', LumoraAutomationRun::SENDING)->where('updated_at', '<', now()->subMinutes(30))
            ->update(['status' => LumoraAutomationRun::FAILED, 'reason' => 'unknown', 'updated_at' => now()]);

        $ids = LumoraAutomationRun::where('status', LumoraAutomationRun::PENDING)
            ->where('due_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinutes(10)))
            ->orderBy('due_at')->limit(500)->pluck('id');

        foreach ($ids as $id) {
            LumoraAutomationRun::whereKey($id)->update(['dispatched_at' => now()]);
            SendLumoraAutomationRun::dispatch((int) $id)->onQueue('default');
        }

        return $ids->count();
    }

    /** يرسل تشغيلاً مستحقاً مرة واحدة على الأكثر. */
    public function send(int $runId): void
    {
        $claimed = LumoraAutomationRun::whereKey($runId)->where('status', LumoraAutomationRun::PENDING)
            ->where('due_at', '<=', now())
            ->update(['status' => LumoraAutomationRun::SENDING, 'updated_at' => now()]);
        $run = $claimed ? LumoraAutomationRun::with('automation.connection')->find($runId) : null;
        if ($run === null) {
            return;
        }

        try {
            [$status, $reason, $contactId, $chatId] = $this->attempt($run);
        } catch (\Throwable $e) {
            Log::error('Lumora automation run failed', ['run_id' => $run->id, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
            [$status, $reason, $contactId, $chatId] = [LumoraAutomationRun::FAILED, 'error', null, null];
        }

        $run->update([
            'status' => $status,
            'reason' => $reason,
            'contact_id' => $contactId ?? $run->contact_id,
            'chat_id' => $chatId,
            'sent_at' => $status === LumoraAutomationRun::SENT ? now() : null,
        ]);
    }

    /** @return array{0: string, 1: ?string, 2: ?int, 3: ?int} */
    private function attempt(LumoraAutomationRun $run): array
    {
        $cancel = fn (string $reason) => [LumoraAutomationRun::CANCELLED, $reason, null, null];
        $skip = fn (string $reason, ?int $contactId = null) => [LumoraAutomationRun::SKIPPED, $reason, $contactId, null];
        $rule = $run->automation;
        $organizationId = (int) $run->organization_id;

        if ($run->due_at->copy()->addHours(self::LATE_HOURS)->isPast()) {
            return $cancel('too_late');
        }
        if ($rule === null || !$rule->is_active) {
            return $cancel('rule_off');
        }
        if (($gate = $this->closedGate($organizationId, $rule)) !== null) {
            return $cancel($gate);
        }

        $booking = LumoraSyncedBooking::where('connection_id', $rule->connection_id)->where('booking_id', $run->booking_id)->first();
        if (!$this->stillTrue($run, $booking)) {
            return $cancel('booking_changed');
        }

        $template = Template::where('organization_id', $organizationId)->whereKey($rule->template_id)->first();
        $shape = $template ? LumoraTemplateRules::shape($template) : null;
        if ($shape === null) {
            return $cancel('template_unavailable');
        }

        [$contact, $reason] = $this->contact($run, $rule);
        if ($contact === null) {
            return $skip($reason);
        }
        if (strtoupper((string) $template->category) === 'MARKETING' && $contact->marketing_opted_out_at !== null) {
            return $skip('opted_out', (int) $contact->id);
        }

        $content = $this->content($template, $shape, $rule, $run, $booking, $contact);
        $result = $this->whatsapp($organizationId)->sendTemplateMessage($contact->uuid, $content);

        if (($result->success ?? false) !== true) {
            return [LumoraAutomationRun::FAILED, 'send_failed', (int) $contact->id, null];
        }

        return [LumoraAutomationRun::SENT, null, (int) $contact->id, isset($result->data->chat->id) ? (int) $result->data->chat->id : null];
    }

    /** G.10: سبب يمنع الإرسال الآن، أو null. */
    private function closedGate(int $organizationId, LumoraAutomation $rule): ?string
    {
        $subscription = \App\Models\Subscription::where('organization_id', $organizationId)->first();

        return match (true) {
            $subscription === null || $subscription->hasEnded() => 'subscription_ended',
            !LumoraContactGate::moduleEnabled($organizationId) => 'addon_off',
            $rule->connection === null || $rule->connection->status === LumoraConnection::STATUS_RECONNECT => 'not_connected',
            // باقة لامورا لا تشمل الـ API الآن: لا يحتاج ربطاً جديداً.
            $rule->connection->status !== LumoraConnection::STATUS_ACTIVE => 'lumora_plan',
            WhatsappConnectionHelper::errorFor($organizationId) !== null => 'whatsapp_not_connected',
            !PlanChannels::allows($organizationId, Channel::WHATSAPP) => PlanChannels::CODE,
            SubscriptionService::hasReachedMonthlyMessageLimit($organizationId) => 'message_limit',
            default => null,
        };
    }

    private function stillTrue(LumoraAutomationRun $run, ?LumoraSyncedBooking $booking): bool
    {
        if ($booking === null || $booking->deleted_at !== null || !in_array($booking->status, self::STILL[$run->kind] ?? [], true)) {
            return false;
        }

        // «تغيّر الموعد»: الموعد الذي أعلنّاه ما زال هو.
        return $run->kind !== 'rescheduled'
            || ($booking->start_at !== null && $run->booking_start_at !== null && $booking->start_at->equalTo($run->booking_start_at));
    }

    /**
     * جهة اتصال واتساب بالرقم، أو تُنشأ ضمن حد الباقة.
     *
     * @return array{0: ?Contact, 1: ?string}
     */
    private function contact(LumoraAutomationRun $run, LumoraAutomation $rule): array
    {
        $organizationId = (int) $run->organization_id;
        $phone = $run->phone_e164;
        if ($phone === null || $phone === '') {
            return [null, 'no_phone'];
        }

        $contact = LumoraMirror::contactFor($organizationId, $phone);
        if ($contact !== null) {
            return [$contact, null];
        }

        // الموظف حذفها: لا نعيدها (findOrCreateByPhone كانت ستنشئها من جديد).
        if (Contact::withoutGlobalScopes()->where('organization_id', $organizationId)->where('phone', $phone)->whereNotNull('deleted_at')->exists()) {
            return [null, 'contact_deleted'];
        }
        // رقم جهة على قناة أخرى: لم يثبت أنه واتساب صاحبه.
        if (Contact::where('organization_id', $organizationId)->where('phone', $phone)->whereNull('deleted_at')->exists()) {
            return [null, 'contact_other_channel'];
        }

        return DB::transaction(function () use ($organizationId, $phone, $run, $rule) {
            // قفل على المنشأة: تشغيلان معاً لا يتجاوزان الحد معاً.
            Organization::whereKey($organizationId)->lockForUpdate()->first();
            if (SubscriptionService::isSubscriptionFeatureLimitReached($organizationId, 'contacts_limit')) {
                return [null, 'contacts_limit'];
            }

            $name = LumoraSyncedClient::where('connection_id', $rule->connection_id)->where('phone_e164', $phone)->orderBy('id')->value('name');

            return [(new ContactService($organizationId))->findOrCreateByPhone($phone, array_filter([
                'first_name' => $name ? mb_substr($name, 0, 128) : null,
                'channel' => Channel::WHATSAPP,
            ])), null];
        });
    }

    private function content(Template $template, array $shape, LumoraAutomation $rule, LumoraAutomationRun $run, LumoraSyncedBooking $booking, Contact $contact): array
    {
        $content = ['name' => $template->name, 'language' => ['code' => $template->language], 'components' => []];

        if ($shape['variables'] > 0) {
            $parameters = [];
            foreach (array_slice(array_values((array) $rule->variables), 0, $shape['variables']) as $variable) {
                $value = trim(preg_replace('/\s+/u', ' ', (string) $this->value($variable, $booking, $contact, $template, $rule)));
                // Meta ترفض المتغيّر الفارغ.
                $parameters[] = ['type' => 'text', 'text' => $value !== '' ? $value : TemplateDynamicFields::EMPTY_VALUE];
            }
            $content['components'][] = ['type' => 'body', 'parameters' => $parameters];
        }

        $flows = (array) ($rule->buttons ?? []);
        foreach ($shape['buttons'] as $button) {
            if (!empty($flows[(string) $button['index']] ?? $flows[$button['index']] ?? null)) {
                $content['components'][] = [
                    'type' => 'button',
                    'sub_type' => 'quick_reply',
                    'index' => $button['index'],
                    'parameters' => [['type' => 'payload', 'payload' => LumoraTemplateButton::payload($run->uuid, $button['index'])]],
                ];
            }
        }

        return $content;
    }

    private function value(array $variable, LumoraSyncedBooking $booking, Contact $contact, Template $template, LumoraAutomation $rule): ?string
    {
        $value = (string) ($variable['value'] ?? '');

        if (($variable['source'] ?? '') === 'contact') {
            return TemplateDynamicFields::resolve($contact, $value);
        }
        if (($variable['source'] ?? '') !== 'booking') {
            return $value;
        }

        $branch = $rule->connection?->branch((string) $booking->branch_id);
        $locale = str_starts_with((string) $template->language, 'ar') ? 'ar' : 'en';
        $start = $booking->start_at ? CarbonImmutable::parse($booking->start_at)->setTimezone($branch['timezone'] ?? 'Asia/Riyadh')->locale($locale) : null;

        return match ($value) {
            'reference' => $booking->reference,
            'date' => $start?->isoFormat('dddd D MMMM'),
            'time' => $start?->isoFormat('h:mm A'),
            'service' => implode($locale === 'ar' ? '، ' : ', ', (array) $booking->service_names),
            'employee' => implode($locale === 'ar' ? '، ' : ', ', (array) $booking->employee_names),
            'branch' => $branch['name'] ?? null,
            default => null,
        };
    }

    private function whatsapp(int $organizationId): WhatsappService
    {
        $config = json_decode((string) Organization::whereKey($organizationId)->value('metadata'), true) ?: [];
        $whatsapp = $config['whatsapp'] ?? [];

        return new WhatsappService($whatsapp['access_token'] ?? null, config('graph.api_version'), $whatsapp['app_id'] ?? null, $whatsapp['phone_number_id'] ?? null, $whatsapp['waba_id'] ?? null, $organizationId);
    }
}
