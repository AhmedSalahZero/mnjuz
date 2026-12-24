<?php

namespace App\Services\Salla;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\SallaAutomation;
use App\Models\SallaAutomationRun;
use App\Models\SallaConnection;
use App\Models\User;
use App\Services\ChatService;
use App\Services\Messaging\Channel;
use App\Services\PhoneService;

/**
 * من يفتح طلبات سلة، ولأي جهة اتصال.
 *
 * - المستخدم يرى المحادثة، وقناتها واتساب.
 * - الرقم راسلنا، أو وصلته رسالة من قواعد سلة. بلا ذلك يستطيع أي موظف إضافة
 *   أي رقم ورؤية مشتريات صاحبه.
 */
class SallaContactGate
{
    private function __construct(
        public readonly ?SallaConnection $connection,
        public readonly ?string $phone,
        /** null = مسموح، وإلا الحالة التي تعرضها الواجهة. */
        public readonly ?string $refusal,
    ) {
    }

    /** prop صفحة المحادثات. */
    public static function chatProp(int $organizationId): array
    {
        return ['connected' => SallaConnector::moduleEnabled($organizationId) && SallaConnector::connectionOf($organizationId) !== null];
    }

    /** 404 و403 هنا، وما بعدهما حالة في refusal. */
    public static function open(string $uuid, User $user): self
    {
        $organizationId = (int) session('current_organization');
        abort_unless($organizationId && SallaConnector::moduleEnabled($organizationId), 404);

        $contact = Contact::where('uuid', $uuid)->where('organization_id', $organizationId)->whereNull('deleted_at')->first();
        abort_unless($contact !== null, 404);
        abort_unless((new ChatService($organizationId))->canAccessConversation($user, $contact), 403);

        $connection = SallaConnector::connectionOf($organizationId);
        // من القاعدة: encryptPhoneNumber يُخفي الرقم في الذاكرة للموظف.
        $phone = PhoneService::toE164($contact->getRawOriginal('phone'));

        return new self($connection, $phone, match (true) {
            $connection === null => 'not_connected',
            ($contact->channel ?: Channel::WHATSAPP) !== Channel::WHATSAPP => 'unsupported_channel',
            $phone === null => 'unsupported_phone',
            !self::known($contact, $phone) => 'no_message',
            default => null,
        });
    }

    private static function known(Contact $contact, string $phone): bool
    {
        return Chat::where('contact_id', $contact->id)->where('type', 'inbound')->whereNull('chat_import_id')->exists()
            // بالرقم لا بجهة الاتصال: الموظف قد يغيّر رقمها.
            || SallaAutomationRun::where('organization_id', $contact->organization_id)->where('phone_e164', $phone)
                ->where('status', SallaAutomationRun::SENT)->where('kind', '!=', SallaAutomation::NEW_ORDER)->exists();
    }
}
