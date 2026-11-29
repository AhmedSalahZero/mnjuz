<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsOnOrganizationProvider;
use App\Models\Contact;
use App\Models\User;
use App\Services\Chat\ChatChannelRecipients;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * تغيّر من يحمل المحادثة (chat_tickets.assigned_to للتذكرة الأحدث).
 *
 * الإسناد يُكتب من أبواب كثيرة — رأس المحادثة على الويب، والتطبيق، والإسناد
 * التلقائي، وخطوة «تحويل إلى موظف» في الأتمتة، والإغلاق وإعادة الفتح — ولم يكن
 * أيّها يُبثّ: صفّ القائمة ورأس المحادثة يبقيان على من كان حتى تُحمَّل الصفحة.
 *
 * يُبثّ على قنوات {@see NewChatEvent} نفسها: من يرى المحادثة، ومعهم من فقدها
 * ومن استلمها — حين لا يرى الموظف إلا ما أُسند إليه يحتاج الأوّل أن يختفي
 * الصفّ عنده والثاني أن يعرف أنها صارت له.
 *
 * بعد الحفظ فقط (ShouldDispatchAfterCommit): إسنادٌ تراجعت معاملته لا يُعلَن.
 */
class ConversationAssigneeChanged implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;
    use BroadcastsOnOrganizationProvider;

    public string $queue = 'high';

    public function __construct(
        public int $organizationId,
        public int $contactId,
        public string $contactUuid,
        public ?int $assignedTo,
        public ?string $assignedToName,
        public ?string $assignedToFirstName,
        public ?int $previousAssignedTo,
        public string $via,
        public int $at,
    ) {
    }

    /**
     * يُعلن التغيير إن وقع فعلاً. لا يرمي أبداً: تعذّر الإعلان لا يُسقط إسناداً
     * حُفظ (ولا معالجة رسالة العميل التي أطلقت الإسناد التلقائي).
     *
     * @param  string  $via  manual | claim | auto | reopen | handoff | status
     */
    public static function announce(int $organizationId, int $contactId, ?int $before, ?int $after, string $via): void
    {
        if ($before === $after) {
            return;
        }

        try {
            $uuid = Contact::where('id', $contactId)->where('organization_id', $organizationId)->value('uuid');
            if ($uuid === null) {
                return;
            }

            $user = $after !== null ? User::withTrashed()->find($after, ['id', 'first_name', 'last_name']) : null;
            $name = $user ? trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) : null;

            event(new self(
                $organizationId,
                $contactId,
                (string) $uuid,
                $after,
                $name !== '' ? $name : null,
                $user?->first_name,
                $before,
                $via,
                (int) now()->getTimestampMs(),
            ));
        } catch (\Throwable $e) {
            Log::error('ConversationAssigneeChanged announce failed', [
                'organization_id' => $organizationId,
                'contact_id' => $contactId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * @return array<int, PresenceChannel>
     */
    public function broadcastOn(): array
    {
        try {
            $userIds = app(ChatChannelRecipients::class)->resolveUserIds($this->organizationId, $this->contactId);

            $involved = array_values(array_filter([$this->previousAssignedTo, $this->assignedTo], fn ($id) => $id !== null));
            if ($involved !== []) {
                // من فقدها ومن استلمها، ما داما في الفريق.
                $members = DB::table('teams')
                    ->where('organization_id', $this->organizationId)
                    ->whereNull('deleted_at')
                    ->whereIn('user_id', $involved)
                    ->pluck('user_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $userIds = array_values(array_unique(array_merge($userIds, $members)));
            }

            return array_map(
                fn (int $userId) => new PresenceChannel('chats.ch' . $this->organizationId . '.' . $userId),
                $userIds
            );
        } catch (\Throwable $e) {
            Log::error('ConversationAssigneeChanged broadcastOn failed', [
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
            'assigned_to' => $this->assignedTo,
            'assigned_to_name' => $this->assignedToName,
            'assigned_to_first_name' => $this->assignedToFirstName,
            'previous_assigned_to' => $this->previousAssignedTo,
            'via' => $this->via,
            'at' => $this->at,
        ];
    }
}
