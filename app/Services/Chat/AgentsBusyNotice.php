<?php

namespace App\Services\Chat;

use App\Jobs\SendTextMessageJob;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Team;
use App\Services\AgentPresence;
use App\Services\ContactPlaceholderService;
use App\Services\LocationRequest\TemplateLocationButton;
use App\Services\Messaging\AutomationChannels;
use App\Services\SubscriptionService;
use App\Services\WorkingHoursService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * «كل الموظفين مشغولون»: رسالة التاجر لعميلٍ فتح محادثة جديدة (أو عادت
 * محادثته المغلقة) وكل موظف متصل عنده N محادثة نشطة أو أكثر، أو لا أحد متصل.
 *
 * المحادثة النشطة: تذكرة مفتوحة (الأحدث) مُسندة للموظف، كتب فيها العميل خلال
 * آخر ACTIVE_WINDOW_MINUTES دقيقة. «مفتوحة» وحدها لا تكفي: التجّار لا يُغلقون
 * المحادثات (442 ألفاً من 444 ألف تذكرة أخيرة مفتوحة في نسخة الإنتاج)، فكان
 * كل موظف سيبقى «مشغولاً» أبداً.
 *
 * تُستدعى من ProcessTicketAssignmentJob بعد معاملته: هو وحده يعرف أن المحادثة
 * فُتحت الآن. مطفأة افتراضياً (organizations.metadata.tickets.busy_notice).
 */
class AgentsBusyNotice
{
    public const DEFAULT_MESSAGE = 'نظراً لانشغال جميع موظفينا بخدمة عملاء آخرين، سنتواصل معك قريباً.';

    public const DEFAULT_MAX_OPEN = 1;

    public const MAX_OPEN_LIMIT = 50;

    public const MESSAGE_MAX_LENGTH = 4096;

    /** نافذة «المحادثة النشطة»: آخر رسالة من العميل خلالها. */
    public const ACTIVE_WINDOW_MINUTES = 60;

    /** لا تتكرّر للعميل نفسه خلالها: «شكراً» بعد الإغلاق تُعيد فتح المحادثة. */
    public const THROTTLE_MINUTES = 60;

    /** عميلٌ سكت أكثر منها ثم كتب يبدأ محادثة جديدة، وإن بقيت تذكرته مفتوحة. */
    public const SILENCE_MINUTES = 60;

    /**
     * علامة في metadata الرسالة المحفوظة: هي «مشغولون» لا ردّ، فلا تُنهي انتظار
     * العميل في تقرير الأداء. كعلامة location_request: يتجاهلها ما لا يعرفها.
     */
    public const METADATA_MARKER = 'busy_notice';

    /** @var array<int, object|null> */
    private array $inboundCache = [];

    /**
     * الإعداد كما حُفظ، بقيمه الافتراضية. الرسالة الفارغة تبقى فارغة هنا؛
     * الإرسال يضع مكانها DEFAULT_MESSAGE.
     *
     * @param array<string, mixed> $metadata metadata المنشأة
     * @return array{active: bool, message: string, max_open: int}
     */
    public static function settings(array $metadata): array
    {
        $saved = $metadata['tickets']['busy_notice'] ?? [];
        $saved = is_array($saved) ? $saved : [];

        $maxOpen = filter_var($saved['max_open'] ?? null, FILTER_VALIDATE_INT);

        return [
            'active' => (bool) ($saved['active'] ?? false),
            'message' => is_string($saved['message'] ?? null) ? trim($saved['message']) : '',
            'max_open' => $maxOpen !== false && $maxOpen >= 1
                ? min($maxOpen, self::MAX_OPEN_LIMIT)
                : self::DEFAULT_MAX_OPEN,
        ];
    }

    /**
     * يكتب في metadata ما أُرسل وحده (active وmessage وmax_open بعد التحقّق).
     * الحقل الغائب يبقى كما حُفظ: صفحة أو تطبيق أقدم لا يرسله فلا يمسحه.
     *
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public static function applyChanges(array $metadata, array $changes): array
    {
        $casts = [
            'active' => fn ($value) => (bool) $value,
            // TrimStrings يقصّ المدخل في الويب والتطبيق؛ null (نصّ فارغ) يصير ''.
            'message' => fn ($value) => (string) $value,
            'max_open' => fn ($value) => (int) $value,
        ];

        foreach ($casts as $field => $cast) {
            if (array_key_exists($field, $changes)) {
                $metadata['tickets']['busy_notice'][$field] = $cast($changes[$field]);
            }
        }

        return $metadata;
    }

    /** النص الذي يصل العميل: نصّ التاجر، أو الافتراضي إن تركه فارغاً. */
    public static function messageToSend(string $message): string
    {
        return $message !== '' ? $message : self::DEFAULT_MESSAGE;
    }

    /**
     * هل بدأ العميل كلاماً جديداً في محادثةٍ ما زالت مفتوحة؟ نعم إن لم يكتب
     * هو ولا أيّ موظف خلال SILENCE_MINUTES قبل رسالته هذه (ومنه: لم يكتب قبلها
     * قطّ، كمن وصلته حملة فصارت له تذكرة مفتوحة قبل أن يكتب).
     *
     * تُقاس من وقت الرسالة نفسها لا من الآن: رسالةٌ تأخّر وصولها (تيليجرام
     * يحفظ وقت إرسالها) تُقارن بسابقتها. و«قبلها» بالوقت ثم بالمعرّف: رسالتان
     * في الثانية نفسها يعالجهما عاملان معاً، فلا ترى إحداهما الأخرى «سابقة».
     *
     * بلا رسالة معروفة (null) لا يُعرف من أين يُقاس: لا ترسل.
     */
    public function customerReturnedAfterSilence(int $contactId, ?int $chatId = null): bool
    {
        $current = $this->currentInbound($contactId, $chatId);

        if ($current === null) {
            return false;
        }

        $at = Carbon::parse($current->created_at);
        $since = $at->copy()->subMinutes(self::SILENCE_MINUTES);

        // تفاعل 👍 قبل سؤاله بدقيقتين ليس كلاماً، كما لا يبدأ هو محادثة.
        $customerWrote = DB::table('chats')
            ->where('contact_id', $contactId)
            ->where('type', 'inbound')
            ->whereBetween('created_at', [$since, $at])
            ->where(fn ($query) => $query->where('created_at', '<', $at)->orWhere('id', '<', $current->id))
            ->pluck('metadata')
            ->contains(fn ($metadata) => self::isCustomerSpeech($metadata));

        if ($customerWrote) {
            return false;
        }

        // موظفٌ راسله خلال الساعة: يردّ عليه، لا يبدأ كلاماً جديداً. ورسالته
        // وصلت (محاولة حملة أُعيدت تبقى failed). والموظف أحد اثنين:
        // - من المنصّة: user_id > 0 (الـ flow ومفتاح الـ API يكتبان 0)، وليست
        //   حملة (تُحفظ باسم منشئها).
        // - من تطبيق واتساب للأعمال أو سجلٍّ مستورد: بلا user_id ومقروءة
        //   (ProcessMessageEchoJob، InboundMessageRecorder::recordEcho،
        //   ChatImportWriter). الآليّ (ردّ، مساعد، دوام) يُحفظ غير مقروء.
        return !DB::table('chats')
            ->where('contact_id', $contactId)
            ->where('type', 'outbound')
            ->where(fn ($query) => $query
                ->where(fn ($platform) => $platform->where('user_id', '>', 0)
                    ->whereNotExists(fn ($campaign) => $campaign->selectRaw('1')->from('campaign_logs')->whereColumn('campaign_logs.chat_id', 'chats.id')))
                ->orWhere(fn ($phoneApp) => $phoneApp->whereNull('user_id')->where('is_read', 1)))
            ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '<>', 'failed'))
            ->whereBetween('created_at', [$since, $at])
            ->exists();
    }

    /**
     * لعميلٍ بدأ كلاماً: محادثة فُتحت للتوّ ($conversationOpened)، أو محادثة
     * مفتوحة عاد إليها بعد سكوت. $chatId رسالته التي وصلت الآن.
     */
    public function handle(int $organizationId, int $contactId, ?int $chatId, bool $conversationOpened): void
    {
        $organization = Organization::find($organizationId);
        $metadata = $organization && $organization->metadata ? json_decode($organization->metadata, true) : [];
        $settings = self::settings(is_array($metadata) ? $metadata : []);

        if (!$settings['active']) {
            return;
        }

        // تفاعل 👍 أو إشعار من واتساب أو ضغطة «طلب الموقع» ليست كلام عميل.
        $current = $this->currentInbound($contactId, $chatId);
        if ($current !== null && !self::isCustomerSpeech($current->metadata)) {
            return;
        }

        if (!$conversationOpened && !$this->customerReturnedAfterSilence($contactId, $chatId)) {
            return;
        }

        $contact = Contact::where('id', $contactId)->where('organization_id', $organizationId)->first(['id', 'uuid', 'channel', 'organization_id']);

        if (!$contact || !AutomationChannels::allows($contact)) {
            return;
        }

        // خارج أوقات العمل تكفي رسالة الدوام: لا رسالتان لعميل واحد.
        if (WorkingHoursService::isOutsideConfiguredHours($organizationId)) {
            return;
        }

        if (SubscriptionService::isSubscriptionFeatureLimitReached($organizationId, 'message_limit')) {
            return;
        }

        if (!$this->allAgentsBusy($organizationId, $contactId, $settings['max_open'])) {
            return;
        }

        $body = trim(ContactPlaceholderService::replace(
            $organizationId,
            $contact->uuid,
            self::messageToSend($settings['message'])
        ));

        // نصٌّ صار فارغاً بعد الحقول: لا يُرسل ولا يستهلك «مرّة في الساعة».
        // كان يصل إلى مسار الإرسال فيرفضه، ويُطلق webhook «message.sent» فاشلاً
        // على تيليجرام والمحادثة المباشرة.
        if ($body === '') {
            return;
        }

        if (!Cache::add($this->throttleKey($organizationId, $contactId), 1, now()->addMinutes(self::THROTTLE_MINUTES))) {
            return;
        }

        SendTextMessageJob::dispatch($organizationId, $contact->uuid, $body, chatMetadata: [self::METADATA_MARKER => true])
            ->onQueue('high');
    }

    /**
     * هل كل موظف متاح عنده $maxOpen محادثة نشطة أو أكثر؟ لا أحد متاحاً ⇒ نعم.
     *
     * المتاح: عضو نشط في الفريق (مالك أو مدير أو موظف، كما في الإسناد) متصل
     * الآن. إن لم يُسجَّل حضور هذه المنشأة فكل الأعضاء النشطين متاحون.
     */
    private function allAgentsBusy(int $organizationId, int $currentContactId, int $maxOpen): bool
    {
        // Team بـ SoftDeletes: المحذوفون خارج الاستعلام أصلاً.
        $candidates = Team::where('organization_id', $organizationId)
            ->where('status', 'active')
            ->pluck('user_id')
            ->map(fn ($userId) => (int) $userId)
            ->unique()
            ->values()
            ->all();

        if (AgentPresence::recordedFor($organizationId)) {
            $candidates = array_values(array_intersect($candidates, array_keys(AgentPresence::liveMap($organizationId))));
        }

        if ($candidates === []) {
            return true;
        }

        $activeCounts = DB::table('chat_tickets')
            ->join('contacts', 'contacts.id', '=', 'chat_tickets.contact_id')
            ->whereIn('chat_tickets.assigned_to', $candidates)
            ->where('chat_tickets.status', 'open')
            ->where('chat_tickets.is_latest', true)
            // المحادثة الجديدة نفسها قد أُسندت لأحدهم للتوّ.
            ->where('chat_tickets.contact_id', '<>', $currentContactId)
            ->where('contacts.organization_id', $organizationId)
            ->whereNull('contacts.deleted_at')
            ->where('contacts.last_inbound_chat_created_at', '>=', now()->subMinutes(self::ACTIVE_WINDOW_MINUTES))
            ->groupBy('chat_tickets.assigned_to')
            ->selectRaw('chat_tickets.assigned_to AS user_id, COUNT(*) AS active_count')
            ->pluck('active_count', 'user_id');

        foreach ($candidates as $userId) {
            if ((int) ($activeCounts[$userId] ?? 0) < $maxOpen) {
                return false;
            }
        }

        return true;
    }

    /**
     * رسالة العميل التي وصلت الآن (تُقرأ مرّة لكل وظيفة).
     *
     * @return object{id: int, created_at: string, metadata: ?string}|null
     */
    private function currentInbound(int $contactId, ?int $chatId): ?object
    {
        if ($chatId === null) {
            return null;
        }

        if (!array_key_exists($chatId, $this->inboundCache)) {
            $this->inboundCache[$chatId] = DB::table('chats')
                ->where('id', $chatId)
                ->where('contact_id', $contactId)
                ->where('type', 'inbound')
                ->first(['id', 'created_at', 'metadata']);
        }

        return $this->inboundCache[$chatId];
    }

    /** ما يحفظه واتساب ولا يقوله العميل: تفاعل، تعديل، حذف، إشعار تغيّر الرقم. */
    private const NOT_SPEECH_TYPES = ['reaction', 'edit', 'revoke', 'system'];

    private static function isCustomerSpeech(?string $metadata): bool
    {
        $data = json_decode((string) $metadata, true);
        $type = is_array($data) ? ($data['type'] ?? null) : null;

        if (in_array($type, self::NOT_SPEECH_TYPES, true)) {
            return false;
        }

        // زرّ «طلب الموقع» في قالب: payload رمزٌ داخلي، وجوابه طلب الموقع وحده.
        // وزر قالب قاعدة لامورا: جوابه مسار الزر. وزر طلب سلة: جوابه تأكيد الطلب أو إلغاؤه.
        return !($type === 'button' && (TemplateLocationButton::isReservedPayload($data['button']['payload'] ?? null)
            || \App\Services\Lumora\LumoraTemplateButton::isReservedPayload($data['button']['payload'] ?? null)
            || \App\Services\Salla\SallaTemplateButton::isReservedPayload($data['button']['payload'] ?? null)));
    }

    private function throttleKey(int $organizationId, int $contactId): string
    {
        return 'agents_busy_notice_' . $organizationId . '_' . $contactId;
    }
}
