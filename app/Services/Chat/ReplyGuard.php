<?php

namespace App\Services\Chat;

use App\Events\ConversationAssigneeChanged;
use App\Models\ChatLog;
use App\Models\ChatTicketLog;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use App\Services\ActivityLogger;
use Closure;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * الباب الذي يمرّ منه كل ما يرسله موظف في محادثة (الويب والتطبيق: نصّ،
 * ملفات، قالب، موقع)، حين يعمل «أول من يرد يستلم المحادثة».
 *
 * - المحادثة لزميل نشط ⇒ رفض (ReplyRefusal) قبل أن يصل شيء للمنصّة.
 * - بلا أحد (أو لمن خرج من الفريق) ⇒ تُستلم قبل الإرسال بتحديث شرطي واحد:
 *   موظفان يرسلان معاً لا يستلمانها معاً، والثاني يُرفض قبل أن يُرسل.
 * - إذا كان الإرسال ينتظر ردّ المنصة وفشل: تُرجَع المحادثة كما كانت، إلا إذا
 *   أسندها أحد أثناء الإرسال. مثل القالب والموقع من شاشة المحادثة في الويب.
 * - إذا كان الإرسال في الخلفية (الطابور): نعدّه ناجحاً لحظة وضعه في الطابور،
 *   فتبقى المحادثة مع الموظف حتى لو رفض واتساب الرسالة بعدها. مثل النص
 *   والملفات من الويب والتطبيق، وقوالب التطبيق، وقالب التوثيق. ولا يصل هذا
 *   الرفض إلى الصفحة حالياً: تبقى الرسالة ظاهرة كأنها أُرسلت.
 * - إذا نجح الإرسال: يُكتب في المحادثة «أُسندت إلى …»، ويُسجَّل في سجل
 *   النشاط، ويُبلَّغ من يرى المحادثة. وإذا أسندها أحد لغيره أثناء الإرسال
 *   يبقى إسناده هو، ولا يُكتب شيء من هذا.
 *
 * وحين يعمل «منع ردّين في الوقت نفسه» (ReplyLock) — مع الخيار الأوّل أو
 * دونه، في كل الأوضاع: زميل يكتب ردّاً الآن ⇒ رفض (REPLY_LOCKED). والإرسال
 * الناجح يفكّ حجز صاحبه. إن اجتمع السببان فالأوّل أولاً: المحادثة مع زميل
 * لا تُفتح لغيره بانتهاء كتابته.
 *
 * ما ليس وراءه موظف من الفريق — الأتمتة والذكاء الاصطناعي والحملات ومفتاح
 * الـ API — لا يُرفض ولا يستلم: يمرّ كما كان.
 */
class ReplyGuard
{
    public const ASSIGNED_TO_OTHER = 'conversation_assigned_to_other';
    public const REPLY_LOCKED = 'conversation_reply_locked';

    /**
     * فحص بلا كتابة: هل يُرفض إرسال هذا المستخدم الآن؟
     *
     * @param  bool  $lock  false لما بدأ قبل أن يكتب الزميل: قطع رفعٍ بعد أولاها
     *                      تكمل، فلا تُرمى قطع رُفعت.
     */
    public function check(Contact $contact, ?User $user, bool $lock = true): ?ReplyRefusal
    {
        return $this->claimRefusal($contact, $user)
            ?? ($lock ? $this->lockRefusal($contact, $user) : null);
    }

    /**
     * يُرسل عبر $send إن جاز، ويستلم المحادثة إن كانت بلا أحد.
     *
     * @param  bool  $lock  انظر check().
     * @return mixed ما أرجعه $send، أو ReplyRefusal إن رُفض.
     */
    public function send(Contact $contact, ?User $user, Closure $send, bool $lock = true): mixed
    {
        $locked = $lock ? fn () => $this->lockRefusal($contact, $user) : fn () => null;

        $result = $this->claimAndSend($contact, $user, $locked, $send);

        // أُرسل ردّه: لا يبقى زملاؤه ينتظرون حتى ينتهي حجزه.
        if ($user !== null && !$result instanceof ReplyRefusal && !self::failed($result)) {
            app(ReplyLock::class)->release($contact, (int) $user->id);
        }

        return $result;
    }

    /**
     * يحجز المحادثة لمن بدأ يكتب (POST …/reply-lock من الويب والتطبيق).
     *
     * لا يحجز ما لا يملك الردّ عليه: المحادثة مع زميل تُرفض بسببها.
     *
     * @return ReplyRefusal|array{enabled: bool, acquired: bool, lock: array{user_id: int, name: string, expires_at: int}|null}
     */
    public function holdReplyLock(Contact $contact, User $user): ReplyRefusal|array
    {
        if (!$this->lockApplies($contact, $user)) {
            return ['enabled' => false, 'acquired' => false, 'lock' => null];
        }

        if ($refusal = $this->claimRefusal($contact, $user)) {
            return $refusal;
        }

        $result = app(ReplyLock::class)->touch($contact, $user);
        $lock = $result['lock'];

        if (!$result['acquired'] && $lock !== null && $lock['user_id'] !== (int) $user->id) {
            return $this->replyingRefusal($lock);
        }

        return ['enabled' => true, 'acquired' => $result['acquired'], 'lock' => $lock];
    }

    /** مسح ما كتب أو غادر المحادثة: يُفكّ حجزه هو وحده. */
    public function releaseReplyLock(Contact $contact, User $user): bool
    {
        return app(ReplyLock::class)->release($contact, (int) $user->id);
    }

    /** المحادثة لزميل نشط والخيار يعمل. */
    private function claimRefusal(Contact $contact, ?User $user): ?ReplyRefusal
    {
        if (!$this->applies($contact, $user)) {
            return null;
        }

        $holder = $this->holderOf((int) $contact->id);

        return $this->blocks((int) $contact->organization_id, $holder, (int) $user->id)
            ? $this->refusalFor($holder)
            : null;
    }

    /** زميل يكتب ردّاً الآن والخيار يعمل. */
    private function lockRefusal(Contact $contact, ?User $user): ?ReplyRefusal
    {
        if ($user === null || empty($contact->organization_id)) {
            return null;
        }

        // الكاش أوّلاً: بلا حجز (أغلب الإرسال) لا استعلام.
        $lock = app(ReplyLock::class)->holder((int) $contact->organization_id, (int) $contact->id);
        if ($lock === null || $lock['user_id'] === (int) $user->id) {
            return null;
        }

        return $this->lockApplies($contact, $user) ? $this->replyingRefusal($lock) : null;
    }

    /** الخيار مفعّل، ووراء الكتابة عضو في فريق المنشأة. */
    private function lockApplies(Contact $contact, User $user): bool
    {
        if (empty($contact->organization_id)) {
            return false;
        }

        $organizationId = (int) $contact->organization_id;

        return ReplyLock::enabledFor(Organization::find($organizationId))
            && ConversationOwnership::roleOf($organizationId, (int) $user->id) !== null;
    }

    /** @param array{user_id: int, name: string, expires_at: int} $lock */
    private function replyingRefusal(array $lock): ReplyRefusal
    {
        return new ReplyRefusal(
            self::REPLY_LOCKED,
            __(':name is replying to this conversation now. Wait until they send their reply.', ['name' => $lock['name']]),
            null,
            ['id' => $lock['user_id'], 'name' => $lock['name'], 'expires_at' => $lock['expires_at']],
        );
    }

    /**
     * الاستلام والإرسال. $locked يُسأل قبل أي إرسال وقبل الاستلام: من يُرفض
     * لأن زميلاً يكتب لا يأخذ المحادثة.
     */
    private function claimAndSend(Contact $contact, ?User $user, Closure $locked, Closure $send): mixed
    {
        if (!$this->applies($contact, $user)) {
            return $locked() ?? $send();
        }

        $organizationId = (int) $contact->organization_id;
        $me = (int) $user->id;

        $ticket = DB::table('chat_tickets')
            ->where('contact_id', $contact->id)
            ->where('is_latest', true)
            ->first(['id', 'assigned_to', 'assigned_seen']);

        // بلا تذكرة لا شيء يُستلم: التذاكر تُفتح مع الرسالة الواردة.
        if (!$ticket) {
            return $locked() ?? $send();
        }

        $holder = $ticket->assigned_to !== null ? (int) $ticket->assigned_to : null;

        if ($holder === $me) {
            return $locked() ?? $send();
        }

        if ($this->blocks($organizationId, $holder, $me)) {
            return $this->refusalFor($holder);
        }

        if ($refusal = $locked()) {
            return $refusal;
        }

        $claimed = DB::table('chat_tickets')
            ->where('id', $ticket->id)
            ->where('is_latest', true)
            ->when(
                $holder === null,
                fn ($query) => $query->whereNull('assigned_to'),
                fn ($query) => $query->where('assigned_to', $holder)
            )
            ->update(['assigned_to' => $me, 'assigned_seen' => true]);

        if ($claimed === 0) {
            // سبقنا غيرنا بين القراءة والكتابة.
            $now = $this->holderOf((int) $contact->id);
            if ($now !== null && $now !== $me && $this->blocks($organizationId, $now, $me)) {
                return $this->refusalFor($now);
            }

            return $send();
        }

        try {
            $result = $send();
        } catch (\Throwable $e) {
            $this->giveBack((int) $ticket->id, $me, $holder, (bool) $ticket->assigned_seen);

            throw $e;
        }

        if (self::failed($result)) {
            $this->giveBack((int) $ticket->id, $me, $holder, (bool) $ticket->assigned_seen);

            return $result;
        }

        // حوّلها أحدٌ في أثناء الإرسال: إسناده هو الأخير، فلا سطر ولا بثّ بعده يقول غيره.
        if ($this->holderOf((int) $contact->id) !== $me) {
            return $result;
        }

        $this->recordClaim($contact, $user, $holder);

        return $result;
    }

    /**
     * هل يُرفض إسناد هذه المحادثة من هذا المستخدم؟ (رأس المحادثة والتطبيق)
     *
     * حين يعمل الخيار لا يأخذ الموظفُ محادثةَ زميله بالإسناد بدل الرد. يُسند
     * ما ليس لأحد، ويسلّم ما له لزميل. المالك والمدير يُسندان كما يريدان.
     */
    public function reassignRefusal(Contact $contact, ?User $actor): ?ReplyRefusal
    {
        if (!$this->applies($contact, $actor)) {
            return null;
        }

        $organizationId = (int) $contact->organization_id;
        $holder = $this->holderOf((int) $contact->id);

        if (ConversationOwnership::mayReassign($organizationId, ConversationOwnership::roleOf($organizationId, (int) $actor->id), (int) $actor->id, $holder)) {
            return null;
        }

        $refusal = $this->refusalFor($holder);

        return new ReplyRefusal(
            $refusal->code,
            __('This conversation is with :name. Ask an owner or a manager to reassign it.', ['name' => $refusal->assignee['name']]),
            $refusal->assignee,
        );
    }

    /** يعمل «أول من يرد يستلم»: الخيار مفعّل، ووراء الإرسال عضو في فريق المنشأة. */
    private function applies(Contact $contact, ?User $user): bool
    {
        if ($user === null || empty($contact->organization_id)) {
            return false;
        }

        $organizationId = (int) $contact->organization_id;

        return ConversationOwnership::claimActive(Organization::find($organizationId))
            && ConversationOwnership::roleOf($organizationId, (int) $user->id) !== null;
    }

    private function holderOf(int $contactId): ?int
    {
        $holder = DB::table('chat_tickets')->where('contact_id', $contactId)->where('is_latest', true)->value('assigned_to');

        return $holder !== null ? (int) $holder : null;
    }

    /** المحادثة لزميل ما زال يحمل محادثات (نشط في الفريق). */
    private function blocks(int $organizationId, ?int $holder, int $me): bool
    {
        return $holder !== null
            && $holder !== $me
            && ConversationOwnership::isActiveMember($organizationId, $holder);
    }

    private function refusalFor(int $holder): ReplyRefusal
    {
        $user = User::withTrashed()->find($holder, ['id', 'first_name', 'last_name']);
        $name = $user ? trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) : '';

        return new ReplyRefusal(
            self::ASSIGNED_TO_OTHER,
            __('This conversation is with :name. Only they can reply to it.', ['name' => $name]),
            ['id' => $holder, 'name' => $name],
        );
    }

    /** يُعيدها لمن كانت له، ما لم يُسندها أحد في أثناء الإرسال. */
    private function giveBack(int $ticketId, int $me, ?int $holder, bool $seen): void
    {
        DB::table('chat_tickets')
            ->where('id', $ticketId)
            ->where('assigned_to', $me)
            ->update(['assigned_to' => $holder, 'assigned_seen' => $seen]);
    }

    /** كما يكتب الإسناد من رأس المحادثة (Contact::assignToUserThroughTicket). */
    private function recordClaim(Contact $contact, User $user, ?int $previous): void
    {
        $name = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));

        $ticketLogId = ChatTicketLog::insertGetId([
            'contact_id' => $contact->id,
            'description' => 'Conversation was assigned to ' . $user->first_name . ' ' . $user->last_name,
            'created_at' => now(),
        ]);

        ChatLog::insert([
            'contact_id' => $contact->id,
            'entity_type' => 'ticket',
            'entity_id' => $ticketLogId,
            'created_at' => now(),
        ]);

        ActivityLogger::log(
            ActivityLogger::TICKET_ASSIGNED,
            trim(($contact->first_name ?? '') . ' ' . ($contact->last_name ?? '')) ?: $contact->phone,
            'contact',
            $contact->id,
            ['assigned_to' => $name !== '' ? $name : $user->email, 'via' => 'claim'],
            (int) $contact->organization_id
        );

        ConversationAssigneeChanged::announce((int) $contact->organization_id, (int) $contact->id, $previous, (int) $user->id, 'claim');
    }

    /**
     * هل فشل الإرسال؟ المسارات تُرجع أشكالاً مختلفة: ردّ HTTP، أو كائن/مصفوفة
     * فيها success، أو null حين يُلقى الإرسال في الطابور (نجاح).
     */
    public static function failed(mixed $result): bool
    {
        if ($result instanceof Response) {
            if ($result->getStatusCode() >= 400) {
                return true;
            }

            if ($result instanceof \Illuminate\Http\JsonResponse) {
                $data = $result->getData(true);

                return is_array($data) && array_key_exists('success', $data) && $data['success'] === false;
            }

            return false;
        }

        if (is_object($result) && property_exists($result, 'success')) {
            return $result->success === false;
        }

        if (is_array($result) && array_key_exists('success', $result)) {
            return $result['success'] === false;
        }

        return false;
    }
}
