<?php

namespace App\Jobs;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\SallaAutomation;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Services\Messaging\Channel;
use App\Services\Salla\SallaClient;
use App\Services\Salla\SallaConnector;
use App\Services\Salla\SallaException;
use App\Services\Salla\SallaMessage;
use App\Services\Salla\SallaOrder;
use App\Services\Salla\SallaStaffLine;
use App\Services\Subscription\PlanChannels;
use App\Services\SubscriptionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * العميل ضغط زراً في رسالة تأكيد الدفع عند الاستلام.
 *
 * - «تأكيد»: الطلب الذي لم يبدأ ينتقل إلى «قيد التنفيذ».
 * - «إلغاء»: سطر للموظف، والطلب كما هو.
 *
 * تُنفّذ ولو بلغت المنشأة حد رسائلها: الرد على العميل وحده يتوقف. وسلة إن لم
 * ترد نعيد المحاولة، ثم يصل الموظف سطر، ولا نقول للعميل إن طلبه تأكد.
 */
class HandleSallaButtonTap implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** الانتظار قبل كل إعادة، بالثواني (نحو ربع ساعة كلها). */
    private const RETRY_AFTER = [20, 60, 180, 600];

    public $tries = 1;
    public $timeout = 120;

    public function __construct(public int $chatId, public string $runUuid, public int $button, public int $attempt = 0)
    {
    }

    public function handle(): void
    {
        [$run, $contact, $action] = $this->tapped();
        if ($action === null) {
            Log::info('Salla button tap matches no message', ['chat_id' => $this->chatId]);

            return;
        }

        // على كل رسائل الطلب: قاعدتان قد تسألان عن الطلب نفسه، وآخر ضغطة هي التي تُنفذ.
        SallaAutomationRun::where('organization_id', $run->organization_id)
            ->where('kind', SallaAutomation::COD)->where('object_id', $run->object_id)
            ->where(fn ($q) => $q->whereNull('last_tap_chat_id')->orWhere('last_tap_chat_id', '<', $this->chatId))
            ->update(['last_tap_chat_id' => $this->chatId]);

        $lock = Cache::lock("salla_tap_{$run->organization_id}_{$run->object_id}", $this->timeout);
        if (!$lock->get()) {
            $this->again($run, $contact, $action);

            return;
        }

        $retry = false;
        try {
            $run->refresh();
            // ضغطة أحدث منها وصلت وهي تنتظر.
            if ($run->last_tap_chat_id > $this->chatId) {
                return;
            }
            $action === 'confirm' ? $this->confirm($run, $contact) : $this->cancel($run, $contact);
        } catch (SallaException $e) {
            Log::warning('Salla order was not confirmed', ['run_id' => $run->id, 'state' => $e->state, 'attempt' => $this->attempt]);
            $e->temporary() ? $retry = true : $this->giveUp($run, $contact, $action);
        } catch (\Throwable $e) {
            Log::error('Salla button tap failed', ['run_id' => $run->id, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
            $retry = true;
        } finally {
            $lock->release();
        }

        // بعد ترك القفل: طابور sync ينفّذ الإعادة فوراً.
        if ($retry) {
            $this->again($run, $contact, $action);
        }
    }

    /**
     * المهمة ماتت أو تعطلت قبل أن تعيد نفسها، والطابور لا يعيدها.
     *
     * لا تقرأ قاعدة البيانات قبل الإعادة (قد تكون هي العطل): handle يعرف وحده ما تم.
     */
    public function failed(?\Throwable $e): void
    {
        if (isset(self::RETRY_AFTER[$this->attempt])) {
            $this->later();

            return;
        }

        [$run, $contact, $action] = $this->tapped();
        if ($action === null || $run->last_tap_chat_id > $this->chatId || ($action === 'confirm' && $run->outcome === SallaAutomationRun::CONFIRMED)) {
            return;
        }
        $this->giveUp($run, $contact, $action);
    }

    /**
     * الرسالة التي ضُغط زرها، ومن ضغط، ومعنى الزر: في منشأتها، ومن رقمها.
     *
     * بالرقم أيضاً: الموظف قد يحذف جهة الاتصال، فتُنشأ أخرى حين تكتب.
     *
     * @return array{0: ?SallaAutomationRun, 1: ?Contact, 2: ?string}
     */
    private function tapped(): array
    {
        $chat = Chat::find($this->chatId);
        $contact = $chat ? Contact::find($chat->contact_id) : null;
        $run = $contact ? SallaAutomationRun::where('uuid', $this->runUuid)
            ->where('organization_id', $chat->organization_id)
            ->where('kind', SallaAutomation::COD)
            ->where(fn ($q) => $q->where('contact_id', $contact->id)->when(filled($contact->phone), fn ($q) => $q->orWhere('phone_e164', $contact->phone)))
            ->first() : null;

        return [$run, $contact, $run?->buttons[$this->button] ?? null];
    }

    private function confirm(SallaAutomationRun $run, Contact $contact): void
    {
        if ($run->outcome === SallaAutomationRun::CONFIRMED) {
            return;
        }

        $connection = $run->connection;
        $ours = $connection !== null
            && (int) $connection->organization_id === (int) $run->organization_id
            && $connection->status === SallaConnection::STATUS_ACTIVE
            && SallaConnector::moduleEnabled((int) $run->organization_id);
        if (!$ours) {
            $this->giveUp($run, $contact, 'confirm');

            return;
        }

        $client = new SallaClient($connection);
        $order = new SallaOrder($client->order((int) $run->order_id));
        // المحاولة السابقة غيّرته ولم يصلنا رد سلة.
        $done = $run->outcome === SallaAutomationRun::CONFIRMING && $order->slug() === 'in_progress';

        if (!$done && $order->isWaiting() && !$order->fits(SallaAutomation::COD)) {
            $this->finish($run, $contact, ['outcome' => SallaAutomationRun::NOT_CONFIRMED], 'confirm_not_cod');
            $this->reply($run, $contact, 'received');

            return;
        }
        if (!$done && !$order->isWaiting()) {
            // «إلغاء» ثم «تأكيد» والطلب عندنا مؤكد: العميل يستحق جواباً صحيحاً.
            $inProgress = $order->slug() === 'in_progress';
            $this->finish($run, $contact, ['outcome' => $inProgress ? SallaAutomationRun::CONFIRMED : SallaAutomationRun::NOT_CONFIRMED], 'confirm_changed', ['status' => $order->statusName()]);
            $this->reply($run, $contact, $inProgress ? 'confirmed' : 'received');

            return;
        }

        if (!$done) {
            $this->save($run, ['outcome' => SallaAutomationRun::CONFIRMING]);
            $client->setOrderStatus($order->id(), 'in_progress', __('The customer confirmed the order on WhatsApp.', [], 'ar'));
        }

        $this->finish($run, $contact, ['outcome' => SallaAutomationRun::CONFIRMED, 'confirmed_at' => now()], 'confirmed');
        $this->reply($run, $contact, 'confirmed');
    }

    private function cancel(SallaAutomationRun $run, Contact $contact): void
    {
        if ($run->outcome === SallaAutomationRun::CANCEL_ASKED) {
            return;
        }

        $this->finish($run, $contact, ['outcome' => SallaAutomationRun::CANCEL_ASKED], 'cancel_asked');
        $this->reply($run, $contact, 'cancel_asked');
    }

    private function again(SallaAutomationRun $run, Contact $contact, string $action): void
    {
        isset(self::RETRY_AFTER[$this->attempt]) ? $this->later() : $this->giveUp($run, $contact, $action);
    }

    private function later(): void
    {
        // مهمة جديدة لا release: طابور sync يتجاهل release فتضيع الضغطة.
        self::dispatch($this->chatId, $this->runUuid, $this->button, $this->attempt + 1)->onQueue('autoreplies')->delay(now()->addSeconds(self::RETRY_AFTER[$this->attempt]));
    }

    private function giveUp(SallaAutomationRun $run, Contact $contact, string $action): void
    {
        // ضغطة أحدث وصلت: هي التي تكتب سطر الموظف وترد على العميل.
        if ($run->refresh()->last_tap_chat_id > $this->chatId) {
            return;
        }
        if ($action === 'cancel') {
            $this->cancel($run, $contact);

            return;
        }

        $this->finish($run, $contact, ['outcome' => SallaAutomationRun::NOT_CONFIRMED], 'confirm_failed');
        $this->reply($run, $contact, 'received');
    }

    /** النتيجة وسطر الموظف معاً: نتيجة محفوظة بلا سطر تجعل الإعادة تظن أن كل شيء تم. */
    private function finish(SallaAutomationRun $run, Contact $contact, array $result, string $line, array $values = []): void
    {
        DB::transaction(function () use ($run, $contact, $result, $line, $values) {
            $this->save($run, $result);
            SallaStaffLine::add((int) $run->organization_id, (int) $contact->id, $line, ['reference' => $run->reference] + $values);
        });
        $run->refresh();
    }

    /** النتيجة على آخر رسالة ضُغط زرها وحدها: زر ضُغط من قبل في رسالة أخرى للطلب يُنفذ من جديد. */
    private function save(SallaAutomationRun $run, array $result): void
    {
        SallaAutomationRun::where('organization_id', $run->organization_id)
            ->where('kind', SallaAutomation::COD)->where('object_id', $run->object_id)
            ->whereKeyNot($run->id)->whereNotNull('outcome')
            ->update(['outcome' => null]);
        SallaAutomationRun::whereKey($run->id)->update($result);
    }

    private const REPLIES = [
        'confirmed' => 'Your order :reference is confirmed. Thank you.',
        'cancel_asked' => 'We received your request to cancel order :reference. Our team will contact you.',
        'received' => 'We received your reply about order :reference. Our team will contact you.',
    ];

    private function reply(SallaAutomationRun $run, Contact $contact, string $kind): void
    {
        $organizationId = (int) $run->organization_id;
        if (SubscriptionService::isSubscriptionFeatureLimitReached($organizationId, 'message_limit') || !PlanChannels::allows($organizationId, Channel::WHATSAPP)) {
            return;
        }

        SendTextMessageJob::dispatch(
            $organizationId,
            (string) $contact->uuid,
            __(self::REPLIES[$kind], ['reference' => $run->reference], $run->language ?: 'ar'),
            // «طلبك تأكد» جواب كامل. ما عداه نعد فيه العميل بتواصل الفريق.
            chatMetadata: [SallaMessage::METADATA_MARKER => true] + ($kind === 'confirmed' ? [SallaMessage::ANSWERED_MARKER => true] : []),
        )->onQueue('autoreplies');
    }
}
