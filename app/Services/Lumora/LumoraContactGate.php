<?php

namespace App\Services\Lumora;

use App\Helpers\CustomHelper;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\LumoraConnection;
use App\Models\Organization;
use App\Models\Team;
use App\Models\User;
use App\Services\ChatService;
use App\Services\Messaging\Channel;
use App\Services\PhoneService;
use App\Support\OrganizationRole;

/**
 * من يفتح ملف لامورا، ولأي جهة اتصال.
 *
 * - المستخدم يرى المحادثة.
 * - القناة واتساب: رقم القنوات الأخرى كتبه صاحبه بنفسه ولم يثبت أنه له.
 * - العميل راسلنا مرّة على الأقل: أي موظف يستطيع فتح محادثة بأي رقم.
 */
class LumoraContactGate
{
    public const MODULE = 'Lumora';

    private function __construct(
        public readonly Contact $contact,
        public readonly User $user,
        public readonly ?LumoraConnection $connection,
        public readonly ?string $phone,
        /** null = مسموح، وإلا الحالة التي تعرضها الواجهة. */
        public readonly ?string $refusal,
    ) {
    }

    public static function moduleEnabled(int $organizationId): bool
    {
        return CustomHelper::isModuleEnabled(self::MODULE, $organizationId);
    }

    /** prop صفحة المحادثات. */
    public static function chatProp(int $organizationId): array
    {
        return [
            'connected' => self::moduleEnabled($organizationId)
                && LumoraConnection::where('organization_id', $organizationId)->exists(),
        ];
    }

    /** 404 و403 هنا، وما بعدهما حالة في refusal. */
    public static function open(string $uuid, User $user): self
    {
        $organizationId = (int) session('current_organization');
        abort_unless($organizationId && self::moduleEnabled($organizationId), 404);

        $contact = Contact::where('uuid', $uuid)->where('organization_id', $organizationId)->whereNull('deleted_at')->first();
        abort_unless($contact !== null, 404);
        abort_unless((new ChatService($organizationId))->canAccessConversation($user, $contact), 403);

        $connection = LumoraConnection::where('organization_id', $organizationId)->first();
        // من القاعدة: encryptPhoneNumber يُخفي الرقم في الذاكرة للموظف.
        $phone = PhoneService::toE164($contact->getRawOriginal('phone'));

        $refusal = match (true) {
            $connection === null => 'not_connected',
            ($contact->channel ?: Channel::WHATSAPP) !== Channel::WHATSAPP => 'unsupported_channel',
            !self::wroteToUs($contact) => 'no_message',
            $phone === null => 'unsupported_phone',
            default => null,
        };

        return new self($contact, $user, $connection, $phone, $refusal);
    }

    private static function wroteToUs(Contact $contact): bool
    {
        return Chat::where('contact_id', $contact->id)->where('type', 'inbound')->whereNull('chat_import_id')->exists();
    }

    /** مالك أو مدير بدور صريح. مدير النظام داخل حساب التاجر لا. */
    public function canViewHealth(): bool
    {
        if (session('admin_org_impersonation')) {
            return false;
        }

        $role = Team::where('organization_id', $this->contact->organization_id)->where('user_id', $this->user->id)->value('role');

        return OrganizationRole::isPrivileged($role);
    }

    public function hidesNumbers(): bool
    {
        return Contact::contactPhoneNumberShouldEncrypted(Organization::find($this->contact->organization_id));
    }

    /** اسم جهة الاتصال لسجل النشاط، بلا رقم. */
    public function label(): ?string
    {
        return trim(($this->contact->first_name ?? '') . ' ' . ($this->contact->last_name ?? '')) ?: null;
    }

    /** للكتابة في لامورا باسم هذا الموظف. يُستدعى بعد التأكد من refusal. */
    public function context(): LumoraBookingContext
    {
        return new LumoraBookingContext($this->contact, $this->connection, (string) $this->phone, $this->user->id, LumoraBookingContext::SOURCE_STAFF);
    }
}
