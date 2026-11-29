<?php

namespace App\Services\Chat;

use App\Models\Organization;
use App\Support\OrganizationRole;
use Illuminate\Support\Facades\DB;

/**
 * «أول من يرد يستلم المحادثة» (tickets.claim_on_reply) — ما يقرّره الخيار.
 *
 * مطفأ لكل منشأة لم تفعّله (طلب تاجر واحد لا يغيّر الافتراضي). ويعمل في وضعي
 * «يدوي» و«مشترك للجميع» وحدهما: في «الأقل انشغالاً» و«بالدور» يُسند النظام
 * المحادثة بنفسه فلا معنى لاستلامها بالرد.
 *
 * حين يعمل: لا يرسل في محادثة لها موظف إلا موظفها، ولا يُسند الموظفُ (agent)
 * محادثةَ زميله لنفسه. المالك والمدير يُسندان كما يريدان.
 */
final class ConversationOwnership
{
    public const MODES = ['manual', 'shared'];

    /** @param array<string, mixed>|null $metadata */
    public static function enabledIn(?array $metadata): bool
    {
        $tickets = is_array($metadata['tickets'] ?? null) ? $metadata['tickets'] : [];

        if (($tickets['active'] ?? false) !== true || ($tickets['claim_on_reply'] ?? false) !== true) {
            return false;
        }

        return in_array(self::mode($tickets), self::MODES, true);
    }

    public static function claimActive(?Organization $organization): bool
    {
        if (!$organization) {
            return false;
        }

        $metadata = $organization->metadata ? json_decode((string) $organization->metadata, true) : null;

        return self::enabledIn(is_array($metadata) ? $metadata : null);
    }

    /** كما يقرأ getTicketAssignmentMode: الإعداد القديم auto_assignment عند غياب الوضع. */
    private static function mode(array $tickets): string
    {
        $mode = $tickets['assignment_mode'] ?? null;
        if (in_array($mode, ['manual', 'auto', 'round_robin', 'shared'], true)) {
            return $mode;
        }

        return ($tickets['auto_assignment'] ?? false) ? 'auto' : 'manual';
    }

    /**
     * عضو يحمل محادثات الآن: في الفريق (غير محذوف)، ونشط، وحسابه قائم.
     * من خرج أو أُوقف لا يحجب محادثة عن زملائه.
     */
    public static function isActiveMember(int $organizationId, int $userId): bool
    {
        return DB::table('teams')
            ->join('users', 'users.id', '=', 'teams.user_id')
            ->where('teams.organization_id', $organizationId)
            ->where('teams.user_id', $userId)
            ->whereNull('teams.deleted_at')
            ->where('teams.status', 'active')
            ->whereNull('users.deleted_at')
            ->exists();
    }

    /** دور المستخدم في المنشأة، أو null إن لم يكن عضواً (محذوف من الفريق أو غريب). */
    public static function roleOf(int $organizationId, int $userId): ?string
    {
        $role = DB::table('teams')
            ->where('organization_id', $organizationId)
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->value('role');

        return $role !== null ? (string) $role : null;
    }

    /**
     * هل يرسل هذا المستخدم في المحادثة؟ لصندوق الكتابة في الويب والتطبيق —
     * يعرفان قبل أن يكتب الموظف. الخادم يرفض على أي حال (ReplyGuard).
     *
     * @return array{claim_on_reply: bool, assigned_to: ?int, assigned_to_name: ?string, assignee_active: bool, can_send: bool, blocked_code: ?string, can_assign_self: bool}
     */
    public static function replyState(Organization $organization, ?int $assignedTo, ?string $assigneeName, int $viewerId, ?string $viewerRole): array
    {
        $claim = self::claimActive($organization);
        $active = $assignedTo !== null
            && ($assignedTo === $viewerId || self::isActiveMember((int) $organization->id, $assignedTo));
        $blocked = $claim && $active && $assignedTo !== $viewerId;
        $name = $assigneeName !== null ? trim($assigneeName) : null;

        return [
            'claim_on_reply' => $claim,
            'assigned_to' => $assignedTo,
            'assigned_to_name' => $name !== '' ? $name : null,
            'assignee_active' => $active,
            'can_send' => !$blocked,
            'blocked_code' => $blocked ? ReplyGuard::ASSIGNED_TO_OTHER : null,
            // المالك والمدير يُسندانها لأنفسهما من القفل نفسه.
            'can_assign_self' => $blocked && !OrganizationRole::isAgent($viewerRole),
            // وكذلك إن أخذها زميل بعد فتح الصفحة (القفل يأتي من البثّ حينها).
            'can_take_over' => !OrganizationRole::isAgent($viewerRole),
        ];
    }

    /**
     * هل يملك هذا المستخدم إسناد المحادثة لمن اختار؟
     *
     * المالك والمدير دائماً. الموظف: المحادثة بلا أحد، أو له هو (يسلّمها لزميل)،
     * أو لمن خرج من الفريق — وإلا أخذ محادثة زميله بالإسناد بدل الرد.
     */
    public static function mayReassign(int $organizationId, ?string $actorRole, int $actorId, ?int $currentAssignee): bool
    {
        if (!OrganizationRole::isAgent($actorRole)) {
            return true;
        }

        return $currentAssignee === null
            || $currentAssignee === $actorId
            || !self::isActiveMember($organizationId, $currentAssignee);
    }
}
