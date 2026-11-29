<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsOnOrganizationProvider;
use App\Models\Contact;
use App\Services\Chat\ChatChannelRecipients;
use App\Services\Chat\ReplyLock;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;

/**
 * موظف بدأ يكتب ردّاً في المحادثة أو توقّف («منع ردّين في الوقت نفسه»).
 *
 * من الطابور high كرسائل المحادثة (NewChatEvent): يصل بسرعة وصولها. لا داخل
 * الطلب (ShouldBroadcastNow): مكتبة Pusher تنتظر حتى 30 ثانية، فخادم بثّ
 * متعطّل كان سيحجز عاملاً مع كل تجديد من كل موظف يكتب. والخبر عونٌ لا حَكَم:
 * الخادم يرفض الردّ المكرّر وإن تأخّر الخبر.
 *
 * على قنوات {@see NewChatEvent} نفسها: من يرى المحادثة وحده يعرف من يكتب فيها.
 * locked يحمل expires_at، والصفحة تُخفي القفل عنده إن لم يصلها تجديد —
 * فالانتهاء لا يُبثّ.
 */
class ConversationReplyLockChanged implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use BroadcastsOnOrganizationProvider;

    public string $queue = 'high';

    public function __construct(
        public int $organizationId,
        public int $contactId,
        public string $contactUuid,
        public string $state,
        public int $userId,
        public ?string $name,
        public ?int $expiresAt,
        public int $at,
    ) {
    }

    /**
     * يُعلن الحجز أو الفكّ. لا يرمي أبداً: تعذّر البثّ لا يُسقط الكتابة ولا
     * الإرسال — الخادم يرفض الردّ المكرّر على أي حال.
     *
     * @param  string  $state  locked | released
     * @param  array{user_id: int, name: ?string, expires_at: ?int}  $lock
     */
    public static function announce(Contact $contact, string $state, array $lock, int $at): void
    {
        try {
            event(new self(
                (int) $contact->organization_id,
                (int) $contact->id,
                (string) $contact->uuid,
                $state,
                (int) $lock['user_id'],
                isset($lock['name']) && $lock['name'] !== '' ? (string) $lock['name'] : null,
                isset($lock['expires_at']) ? (int) $lock['expires_at'] : null,
                $at,
            ));
        } catch (\Throwable $e) {
            Log::warning('ConversationReplyLockChanged announce failed', [
                'organization_id' => $contact->organization_id,
                'contact_id' => $contact->id,
                'state' => $state,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array<int, PresenceChannel>
     */
    public function broadcastOn(): array
    {
        try {
            return array_map(
                fn (int $userId) => new PresenceChannel('chats.ch' . $this->organizationId . '.' . $userId),
                app(ChatChannelRecipients::class)->resolveUserIds($this->organizationId, $this->contactId)
            );
        } catch (\Throwable $e) {
            Log::error('ConversationReplyLockChanged broadcastOn failed', [
                'organization_id' => $this->organizationId,
                'contact_id' => $this->contactId,
                'exception' => $e,
            ]);

            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'contact_id' => $this->contactId,
            'contact_uuid' => $this->contactUuid,
            'state' => $this->state,
            'user_id' => $this->userId,
            'name' => $this->name,
            'expires_at' => $this->expiresAt,
            'at' => $this->at,
            'ttl_seconds' => ReplyLock::TTL_SECONDS,
        ];
    }
}
