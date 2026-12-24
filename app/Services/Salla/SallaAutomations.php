<?php

namespace App\Services\Salla;

use App\Helpers\WhatsappConnectionHelper;
use App\Jobs\SendSallaAutomationRun;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\SallaAutomation;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Models\SallaWebhookEvent;
use App\Models\Subscription;
use App\Models\Template;
use App\Services\ContactService;
use App\Services\Lumora\LumoraMirror;
use App\Services\Lumora\LumoraTemplateRules;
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
 * قواعد سلة: حدث في المتجر ← قالب واتساب بعد مدة.
 *
 * - الحدث يكتب رسالة منتظرة لكل قاعدة تنطبق، مرة واحدة لكل طلب أو سلة أو شحنة.
 * - كل دقيقة: ما حان موعده يذهب لمهمة. المهمة تحجز الرسالة، وتقرأ الطلب من
 *   سلة لتتأكد أنه على الحال نفسها، ثم ترسل.
 * - سلة لا ترد، أو خطأ عندنا: نحاول كل 10 دقائق حتى 12 ساعة. بعد أن نكلم Meta لا إعادة،
 *   فقد تكون الرسالة وصلت.
 */
class SallaAutomations
{
    private const LATE_HOURS = 12;
    private const RETRY_MINUTES = 10;

    /** باقي القواعد: الطلب يُشحن بعد إنشائه بأيام، لكن طلباً أقدم من القاعدة بأكثر من هذا لا ينتظر صاحبه رسالة. */
    private const OLD_ORDER_DAYS = 30;
    /** ألغيت لأن الطلب أو الربط لم يكن مناسباً وقتها: تعود إن ناسب من جديد. */
    private const COMES_BACK = ['order_changed', 'cart_changed', 'link_missing', 'not_connected', 'order_old', 'shipment_done'];
    /** بدأ طلب الإرسال إلى Meta: الخطأ بعده لا يُعاد. */
    private bool $calledMeta = false;

    /** قواعد عن طلب جديد: طلب أقدم من القاعدة لا يخصها ولو وصل عنه حدث. */
    private const NEW_ORDERS_ONLY = [SallaAutomation::COD, SallaAutomation::PAYMENT, SallaAutomation::NEW_ORDER];

    // ------------------------------------------------- الأحداث

    public function fromOrder(SallaConnection $connection, SallaOrder $order, SallaWebhookEvent $event): void
    {
        if ($order->id() === 0) {
            return;
        }

        $kinds = array_values(array_filter(SallaAutomation::EVENTS, fn ($kind) => $kind !== SallaAutomation::CART && $order->fits($kind)));
        foreach ($this->rules($connection, $kinds, $event) as $rule) {
            if ($this->tooOld($rule, $order)) {
                continue;
            }

            if ($rule->event === SallaAutomation::TRACKING) {
                foreach (array_keys($order->trackingLinks()) as $shipmentId) {
                    $this->record($connection, $rule, $event, $shipmentId, $order->id(), $order->reference(), $order->phone(), $order->customerName());
                }

                continue;
            }

            $phone = $rule->event === SallaAutomation::NEW_ORDER ? $rule->notify_phone : $order->phone();
            if ($phone !== null) {
                $this->record($connection, $rule, $event, $order->id(), $order->id(), $order->reference(), $phone, $order->customerName());
            }
        }
    }

    private function tooOld(SallaAutomation $rule, SallaOrder $order): bool
    {
        $oldest = in_array($rule->event, self::NEW_ORDERS_ONLY, true) ? $rule->active_since : $rule->active_since->copy()->subDays(self::OLD_ORDER_DAYS);

        return $order->placedAt()?->lt($oldest) ?? false;
    }

    private function placedBefore(SallaAutomation $rule, SallaOrder $order): bool
    {
        return $order->placedAt()?->lt($rule->active_since) ?? false;
    }

    /**
     * طلب بدأت حاله قبل القاعدة، وتعديل عليه اليوم أرسل حدثاً.
     *
     * الحدث لا يقول هل تغيّرت الحال، فنقرأ سجل الطلب. سجل لا يُقرأ أو لا يطابق:
     * نرسل، فالرسالة قد تكون عن حال جديدة.
     */
    private function statusBefore(SallaAutomation $rule, SallaOrder $order, SallaClient $client): bool
    {
        try {
            return $order->statusSince($client->orderHistory($order->id()))?->lt($rule->active_since) ?? false;
        } catch (SallaException $e) {
            if ($e->temporary() || $e->state === SallaException::RECONNECT) {
                throw $e;
            }
            Log::warning('Salla order history could not be read', ['organization_id' => $rule->organization_id, 'state' => $e->state]);

            return false;
        }
    }

    /** رابط التتبع قد يصل بعد «تم الشحن»: الرسالة تُكتب حين يصل. */
    public function fromShipment(SallaConnection $connection, array $shipment, SallaWebhookEvent $event): void
    {
        $orderId = (int) ($shipment['order_id'] ?? 0);
        if ($orderId === 0 || empty($shipment['id']) || SallaOrder::tracking($shipment) === null) {
            return;
        }

        foreach ($this->rules($connection, [SallaAutomation::TRACKING], $event) as $rule) {
            // الرقم والاسم من الطلب عند الإرسال: مستلم الشحنة قد يكون غير صاحب الطلب.
            $this->record($connection, $rule, $event, (int) $shipment['id'], $orderId, isset($shipment['order_reference_id']) ? (string) $shipment['order_reference_id'] : null, null, null);
        }
    }

    public function fromCart(SallaConnection $connection, array $cart, SallaWebhookEvent $event): void
    {
        $phone = SallaPhone::ofCustomer((array) ($cart['customer'] ?? []));
        // بلا رقم لا نكتب شيئاً، فالحدث التالي قد يحمله.
        if (empty($cart['id']) || $phone === null || ($cart['status'] ?? 'active') !== 'active') {
            return;
        }

        foreach ($this->rules($connection, [SallaAutomation::CART], $event) as $rule) {
            $this->record($connection, $rule, $event, (int) $cart['id'], null, null, $phone, $cart['customer']['name'] ?? null);
        }
    }

    private function rules(SallaConnection $connection, array $kinds, SallaWebhookEvent $event)
    {
        return SallaAutomation::where('organization_id', $connection->organization_id)
            ->whereIn('event', array_intersect($kinds, SallaAutomation::events()))
            ->where('is_active', true)
            ->where('active_since', '<=', $event->occurred_at)
            ->orderBy('id')
            ->get();
    }

    private function record(SallaConnection $connection, SallaAutomation $rule, SallaWebhookEvent $event, int $objectId, ?int $orderId, ?string $reference, ?string $phone, ?string $name): void
    {
        if ($this->sentByReplacedRule($rule, $objectId)) {
            return;
        }

        $due = CarbonImmutable::instance($event->occurred_at)->addMinutes($rule->delay_minutes);
        $due = SallaQuietHours::next($rule->event, (int) $rule->organization_id, $due->isPast() ? CarbonImmutable::now() : $due);

        $added = SallaAutomationRun::insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $rule->organization_id,
            'connection_id' => $connection->id,
            'automation_id' => $rule->id,
            'kind' => $rule->event,
            'object_id' => $objectId,
            'order_id' => $orderId,
            'reference' => $reference,
            'phone_e164' => $phone,
            'customer_name' => $name !== null ? mb_substr($name, 0, 191) : null,
            'due_at' => $due,
            'rule_since' => $rule->active_since,
            'status' => SallaAutomationRun::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($added === 0) {
            // الشرط في التحديث نفسه: مهمة أرسلتها في هذه اللحظة لا تُعاد.
            SallaAutomationRun::where('automation_id', $rule->id)->where('kind', $rule->event)->where('object_id', $objectId)
                ->where('status', SallaAutomationRun::CANCELLED)->whereIn('reason', self::COMES_BACK)
                ->update(['status' => SallaAutomationRun::PENDING, 'reason' => null, 'connection_id' => $connection->id, 'due_at' => $due, 'dispatched_at' => null, 'rule_since' => $rule->active_since, 'updated_at' => now()]);
        }
    }

    /**
     * قاعدة حلّت محل أخرى: من وصلته الرسالة لا تصله ثانية.
     *
     * - المحذوفة: ما أرسلته، وما لا نعرف هل وصل.
     * - الموقوفة، أو التي تغيّر حدثها: ما أرسلته قبل أن تبدأ هذه.
     *
     * قاعدتان تعملان معاً على الحدث نفسه: كل واحدة ترسل رسالتها.
     */
    private function sentByReplacedRule(SallaAutomation $rule, int $objectId): bool
    {
        return SallaAutomationRun::where('organization_id', $rule->organization_id)->where('kind', $rule->event)->where('object_id', $objectId)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', SallaAutomationRun::SENT)->where(fn ($q) => $q->whereNull('automation_id')->orWhere('sent_at', '<', $rule->active_since)))
                ->orWhere(fn ($q) => $q->whereNull('automation_id')->where('reason', 'unknown')))
            ->exists();
    }

    public static function cancelPending(int $connectionId, string $reason): void
    {
        SallaAutomationRun::where('connection_id', $connectionId)->where('status', SallaAutomationRun::PENDING)
            ->update(['status' => SallaAutomationRun::CANCELLED, 'reason' => $reason, 'updated_at' => now()]);
    }

    // ------------------------------------------------- الإرسال

    /** ما حان موعده، لمهمة لكل رسالة. @return int عدد ما أُرسل للمهام. */
    public static function dispatchDue(): int
    {
        // مهمة توقفت بعد الحجز: لا نعرف أوصلت Meta أم لا، فلا نعيد.
        SallaAutomationRun::where('status', SallaAutomationRun::SENDING)->where('updated_at', '<', now()->subMinutes(30))
            ->update(['status' => SallaAutomationRun::FAILED, 'reason' => 'unknown', 'updated_at' => now()]);

        $ids = SallaAutomationRun::where('status', SallaAutomationRun::PENDING)
            ->where('due_at', '<=', now())
            ->where(fn ($q) => $q->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subMinutes(self::RETRY_MINUTES)))
            ->orderBy('due_at')->limit(500)->pluck('id');

        foreach ($ids as $id) {
            SallaAutomationRun::whereKey($id)->update(['dispatched_at' => now()]);
            SendSallaAutomationRun::dispatch((int) $id)->onQueue('default');
        }

        return $ids->count();
    }

    /** يرسل رسالة مستحقة مرة واحدة على الأكثر. */
    public function send(int $runId): void
    {
        $claimed = SallaAutomationRun::whereKey($runId)->where('status', SallaAutomationRun::PENDING)
            ->where('due_at', '<=', now())
            ->update(['status' => SallaAutomationRun::SENDING, 'updated_at' => now()]);
        $run = $claimed ? SallaAutomationRun::with('automation', 'connection')->find($runId) : null;
        if ($run === null) {
            return;
        }

        $this->calledMeta = false;
        try {
            [$status, $reason, $extra] = $this->attempt($run) + [2 => []];
        } catch (SallaException $e) {
            // كل قراءة من سلة تسبق Meta، فالإعادة هنا لا تكرر رسالة.
            [$status, $reason, $extra] = match (true) {
                $e->temporary() => [SallaAutomationRun::PENDING, null, []],
                $e->state === SallaException::NOT_FOUND => [SallaAutomationRun::CANCELLED, self::changed($run), []],
                $e->state === SallaException::RECONNECT => [SallaAutomationRun::CANCELLED, 'not_connected', []],
                default => [SallaAutomationRun::FAILED, 'salla_refused', []],
            };
        } catch (\Throwable $e) {
            Log::error('Salla rule message failed', ['run_id' => $run->id, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
            [$status, $reason, $extra] = [$this->calledMeta ? SallaAutomationRun::FAILED : SallaAutomationRun::PENDING, 'error', []];
        }

        $run->update(['status' => $status, 'reason' => $reason, 'sent_at' => $status === SallaAutomationRun::SENT ? now() : null] + $extra);
    }

    private static function changed(SallaAutomationRun $run): string
    {
        return $run->kind === SallaAutomation::CART ? 'cart_changed' : 'order_changed';
    }

    /** @return array{0: string, 1: ?string, 2?: array} الحال، والسبب، وحقول أخرى للرسالة. */
    private function attempt(SallaAutomationRun $run): array
    {
        $cancel = fn (string $reason) => [SallaAutomationRun::CANCELLED, $reason];
        $rule = $run->automation;
        $organizationId = (int) $run->organization_id;

        if ($run->due_at->copy()->addHours(self::LATE_HOURS)->isPast()) {
            // محاولات فشلت بخطأ عندنا: سببها هو الخطأ لا التأخر.
            return $cancel($run->reason ?? 'too_late');
        }
        // قاعدة تغيّر حدثها: قالبها الآن عن حدث آخر.
        if ($rule === null || !$rule->is_active || $rule->event !== $run->kind || !in_array($run->kind, SallaAutomation::events(), true)) {
            return $cancel('rule_off');
        }
        // إعادة وقعت في الليل بعد أن كان الموعد قبله.
        $allowed = SallaQuietHours::next($run->kind, $organizationId, now());
        if ($allowed->isFuture()) {
            return [SallaAutomationRun::PENDING, null, ['due_at' => $allowed, 'dispatched_at' => null]];
        }
        if (($gate = $this->closedGate($organizationId, $run)) !== null) {
            return $cancel($gate);
        }

        $template = Template::where('organization_id', $organizationId)->whereKey($rule->template_id)->first();
        $shape = $template ? LumoraTemplateRules::shape($template) : null;
        if ($shape === null) {
            return $cancel('template_unavailable');
        }

        // الطلب يُقاس ببداية القاعدة يوم كُتبت الرسالة: إيقافها وتشغيلها بعد ذلك لا يلغي ما ينتظر.
        $rule->active_since = $run->rule_since ?? $rule->active_since;
        $client = new SallaClient($run->connection);
        $order = null;
        $cart = [];
        $tracking = null;
        if ($run->kind === SallaAutomation::CART) {
            $cart = $client->cart($run->object_id);
            if (($cart['status'] ?? null) !== 'active') {
                return $cancel('cart_changed');
            }
            $customer = (array) ($cart['customer'] ?? []);
            $this->address($run, SallaPhone::ofCustomer($customer), $customer['name'] ?? null);
        } else {
            $order = new SallaOrder($client->order((int) $run->order_id));
            if (!$order->fits($run->kind)) {
                return $cancel('order_changed');
            }
            if ($run->kind === SallaAutomation::COD && $this->cancelAsked($run)) {
                return $cancel('cancel_asked');
            }
            if ($run->kind === 'in_progress' && $this->confirmedByButton($run)) {
                return $cancel('confirmed_by_button');
            }
            if ($run->kind === SallaAutomation::TRACKING) {
                $shipment = collect($client->shipments($order->id()))->firstWhere('id', $run->object_id);
                $tracking = SallaOrder::tracking((array) $shipment);
                // حدث الشحنة لا يحمل تاريخ الطلب.
                if ($this->tooOld($rule, $order)) {
                    return $cancel('order_old');
                }
                if (SallaOrder::shipmentDone((array) $shipment) || ($order->slug() === 'delivered' && $this->placedBefore($rule, $order))) {
                    return $cancel('shipment_done');
                }
            } elseif ($this->placedBefore($rule, $order) && $this->statusBefore($rule, $order, $client)) {
                return $cancel('order_old');
            }
            // «طلب جديد» لصاحب المتجر، على رقمه المكتوب في القاعدة الآن.
            $this->address($run, $run->kind === SallaAutomation::NEW_ORDER ? $rule->notify_phone : $order->phone(), $order->customerName());
        }

        $locale = str_starts_with((string) $template->language, 'ar') ? 'ar' : 'en';
        $message = new SallaMessage($order, $cart, $tracking, fn () => $order ? $client->orderItems($order->id()) : [], $locale);
        if ($run->kind === SallaAutomation::TRACKING && $tracking === null) {
            return $cancel('link_missing');
        }
        $values = [];
        foreach (array_slice(array_values((array) $rule->variables), 0, $shape['variables']) as $variable) {
            $isSalla = ($variable['source'] ?? '') === 'salla';
            $value = $isSalla ? $message->value((string) $variable['value']) : null;
            // رسالة «ادفع من هنا» بلا رابط لا تفيد العميل.
            if ($isSalla && $value === null && SallaMessage::isLink((string) $variable['value'])) {
                return $cancel('link_missing');
            }
            $values[] = $value;
        }

        $buttons = $rule->buttonsIn($shape['buttons']);
        // زر حُذف أو تغيّر اسمه: لا نعرف ماذا يعني الآن.
        if (count($buttons) !== count((array) $rule->buttons)) {
            return $cancel('buttons_changed');
        }

        [$contact, $reason] = $this->contact($run);
        if ($contact === null) {
            return [SallaAutomationRun::SKIPPED, $reason];
        }
        if (strtoupper((string) $template->category) === 'MARKETING' && $contact->marketing_opted_out_at !== null) {
            return [SallaAutomationRun::SKIPPED, 'opted_out', ['contact_id' => $contact->id]];
        }

        // قبل Meta: العميل قد يضغط الزر قبل أن نحفظ النتيجة.
        $run->update(['contact_id' => $contact->id, 'buttons' => $buttons ?: null, 'language' => $locale]);

        $content = $this->content($template, $rule, $run, $values, $contact, $buttons);
        $whatsapp = $this->whatsapp($organizationId);
        $this->calledMeta = true;
        $result = $whatsapp->sendTemplateMessage($contact->uuid, $content);
        if (($result->success ?? false) !== true) {
            return [SallaAutomationRun::FAILED, 'send_failed'];
        }

        $chat = $result->data->chat ?? null;
        if ($chat instanceof Chat) {
            $this->mark($chat);
        }

        return [SallaAutomationRun::SENT, null, ['chat_id' => $chat?->id]];
    }

    /** الرقم والاسم كما هما الآن: التاجر قد يصحح رقماً خاطئاً بعد الحدث. */
    private function address(SallaAutomationRun $run, ?string $phone, ?string $name): void
    {
        $run->fill([
            'phone_e164' => $phone ?? $run->phone_e164,
            'customer_name' => filled($name) ? mb_substr($name, 0, 191) : $run->customer_name,
        ]);
    }

    /** سبب يمنع الإرسال الآن، أو null. */
    private function closedGate(int $organizationId, SallaAutomationRun $run): ?string
    {
        $subscription = Subscription::where('organization_id', $organizationId)->first();
        $connection = $run->connection;

        return match (true) {
            $subscription === null || $subscription->hasEnded() => 'subscription_ended',
            !SallaConnector::moduleEnabled($organizationId) => 'addon_off',
            // المتجر فُصل، أو انتقل لمنشأة أخرى بعد كتابة الرسالة.
            $connection === null || (int) $connection->organization_id !== $organizationId || $connection->status !== SallaConnection::STATUS_ACTIVE => 'not_connected',
            WhatsappConnectionHelper::errorFor($organizationId) !== null => 'whatsapp_not_connected',
            !PlanChannels::allows($organizationId, Channel::WHATSAPP) => PlanChannels::CODE,
            SubscriptionService::hasReachedMonthlyMessageLimit($organizationId) => 'message_limit',
            default => null,
        };
    }

    /** العميل أكد بالزر ووصله ردنا: «طلبك قيد التنفيذ» رسالة ثانية بالمعنى نفسه. */
    private function confirmedByButton(SallaAutomationRun $run): bool
    {
        return SallaAutomationRun::where('organization_id', $run->organization_id)
            ->where('kind', SallaAutomation::COD)->where('object_id', $run->order_id)
            ->where(fn ($q) => $q->whereNotNull('confirmed_at')->orWhere('outcome', SallaAutomationRun::CONFIRMING))
            ->exists();
    }

    /** ضغط «إلغاء» في رسالة قاعدة أخرى عن الطلب نفسه. */
    private function cancelAsked(SallaAutomationRun $run): bool
    {
        return SallaAutomationRun::where('organization_id', $run->organization_id)
            ->where('kind', SallaAutomation::COD)->where('object_id', $run->object_id)
            ->where('outcome', SallaAutomationRun::CANCEL_ASKED)
            ->exists();
    }

    /**
     * جهة اتصال واتساب بالرقم، أو تُنشأ ضمن حد الباقة.
     *
     * @return array{0: ?Contact, 1: ?string}
     */
    private function contact(SallaAutomationRun $run): array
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

        return DB::transaction(function () use ($organizationId, $phone, $run) {
            // قفل على المنشأة: رسالتان معاً لا تتجاوزان الحد معاً.
            Organization::whereKey($organizationId)->lockForUpdate()->first();
            if (SubscriptionService::isSubscriptionFeatureLimitReached($organizationId, 'contacts_limit')) {
                return [null, 'contacts_limit'];
            }

            // «طلب جديد» يذهب لصاحب المتجر، والاسم في الرسالة اسم المشتري.
            $name = $run->kind === SallaAutomation::NEW_ORDER ? null : $run->customer_name;

            return [(new ContactService($organizationId))->findOrCreateByPhone($phone, array_filter([
                'first_name' => $name ? mb_substr($name, 0, 128) : null,
                'channel' => Channel::WHATSAPP,
            ])), null];
        });
    }

    private function content(Template $template, SallaAutomation $rule, SallaAutomationRun $run, array $values, Contact $contact, array $buttons): array
    {
        $content = ['name' => $template->name, 'language' => ['code' => $template->language], 'components' => []];

        if ($values !== []) {
            $variables = array_values((array) $rule->variables);
            $content['components'][] = ['type' => 'body', 'parameters' => array_map(function ($value, $i) use ($variables, $contact) {
                $value ??= match ($variables[$i]['source'] ?? '') {
                    'contact' => TemplateDynamicFields::resolve($contact, (string) $variables[$i]['value']),
                    'text' => (string) $variables[$i]['value'],
                    default => null,
                };
                $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

                // Meta ترفض المتغيّر الفارغ.
                return ['type' => 'text', 'text' => $value !== '' ? $value : TemplateDynamicFields::EMPTY_VALUE];
            }, $values, array_keys($values))];
        }

        foreach (array_keys($buttons) as $index) {
            $content['components'][] = [
                'type' => 'button',
                'sub_type' => 'quick_reply',
                'index' => (int) $index,
                'parameters' => [['type' => 'payload', 'payload' => SallaTemplateButton::payload($run->uuid, (int) $index)]],
            ];
        }

        return $content;
    }

    /** رسالة آلية: لا تُحسب رد موظف، ولا توقف المساعد. */
    private function mark(Chat $chat): void
    {
        $metadata = json_decode((string) $chat->getRawOriginal('metadata'), true);
        if (is_array($metadata)) {
            Chat::whereKey($chat->id)->update(['metadata' => json_encode($metadata + [SallaMessage::METADATA_MARKER => true], JSON_UNESCAPED_UNICODE)]);
        }
    }

    private function whatsapp(int $organizationId): WhatsappService
    {
        $config = json_decode((string) Organization::whereKey($organizationId)->value('metadata'), true) ?: [];
        $whatsapp = $config['whatsapp'] ?? [];

        return new WhatsappService($whatsapp['access_token'] ?? null, config('graph.api_version'), $whatsapp['app_id'] ?? null, $whatsapp['phone_number_id'] ?? null, $whatsapp['waba_id'] ?? null, $organizationId);
    }
}
