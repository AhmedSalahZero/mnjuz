<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsOnOrganizationProvider;
use App\Models\Contact;
use App\Models\Organization;
use App\Services\Chat\ChatChannelRecipients;
use App\Services\MarketingOptOut;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;

/**
 * موظف عدّل بيانات العميل: من صفحته، أو المفضّلة، أو الحظر، أو العروض.
 *
 * يُبثّ على قنوات {@see NewChatEvent} نفسها وللمستلمين أنفسهم
 * ({@see ChatChannelRecipients}): من يرى المحادثة يرى الاسم الجديد.
 *
 * الحمولة صورة العميل لحظة الحفظ، بلا الحقول المخصّصة ولا المجموعات: تصل
 * أسماؤها في changed فقط، ومن يحتاجها يطلب العميل من الـ API.
 *
 * المنشأة التي تُخفي الأرقام عن موظفيها لا يصلها رقم ولا بريد هنا: القناة
 * لا تعرف دور مستقبلها. contact_info_hidden يقول للتطبيق أن يطلبها.
 */
class ContactUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;
    use InteractsWithSockets;
    use BroadcastsOnOrganizationProvider;

    public const VIA_EDIT = 'edit';
    public const VIA_FAVORITE = 'favorite';
    public const VIA_BLOCK = 'block';
    public const VIA_MARKETING = 'marketing';

    /** كحدّ الاسم في ChatBroadcastPayloadBuilder: الحمولة تحت حدّ Pusher. */
    private const MAX_NAME_BYTES = 120;

    public string $queue = 'high';

    /**
     * @param  array<int, string>  $changed
     * @param  array<string, mixed>  $contact
     */
    public function __construct(
        public int $organizationId,
        public int $contactId,
        public string $contactUuid,
        public array $changed,
        public string $via,
        public array $contact,
        public bool $contactInfoHidden,
        public int $at,
    ) {
    }

    /**
     * يُعلن التعديل إن تغيّر شيء فعلاً. لا يرمي أبداً: تعذّر الإعلان لا يُسقط
     * تعديلاً حُفظ.
     *
     * @param  array<int, string>  $changed
     */
    public static function announce(Contact $contact, array $changed, string $via): void
    {
        $changed = array_values(array_unique($changed));
        if ($changed === []) {
            return;
        }

        try {
            $organizationId = (int) $contact->organization_id;
            $hidden = self::organizationHidesContactInfo($organizationId);

            event(new self(
                $organizationId,
                (int) $contact->id,
                (string) $contact->uuid,
                $changed,
                $via,
                self::snapshot($contact, $hidden),
                $hidden,
                (int) now()->getTimestampMs(),
            ));
        } catch (\Throwable $e) {
            Log::error('ContactUpdated announce failed', [
                'organization_id' => $contact->organization_id,
                'contact_id' => $contact->id,
                'exception' => $e,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private static function snapshot(Contact $contact, bool $hidden): array
    {
        $fullName = self::truncate(trim((string) $contact->full_name));

        return array_merge([
            'first_name' => self::nullableText($contact->first_name),
            'last_name' => self::nullableText($contact->last_name),
            'full_name' => $fullName !== '' ? $fullName : null,
            'phone' => $hidden ? null : $contact->phone,
            'formatted_phone_number' => $hidden ? null : $contact->formatted_phone_number,
            'email' => $hidden ? null : $contact->email,
            'avatar' => $contact->avatar,
            'is_blocked' => (bool) $contact->is_blocked,
            'is_favorite' => (bool) $contact->is_favorite,
            'channel' => $contact->channel,
            'channel_username' => $contact->channelUsername(),
        ], MarketingOptOut::payload($contact));
    }

    /**
     * إعداد المنشأة نفسه الذي يُخفي الأرقام عن الموظف في الويب والتطبيق
     * (Contact::contactPhoneNumberShouldEncrypted)، دون السؤال عن المستخدم.
     */
    private static function organizationHidesContactInfo(int $organizationId): bool
    {
        $metadata = json_decode((string) Organization::whereKey($organizationId)->value('metadata'), true);

        return (bool) ($metadata['tickets']['encrypt_contacts_for_agents'] ?? false);
    }

    private static function nullableText(?string $value): ?string
    {
        $value = $value === null ? '' : self::truncate(trim($value));

        return $value !== '' ? $value : null;
    }

    private static function truncate(string $value): string
    {
        return mb_strcut($value, 0, self::MAX_NAME_BYTES, 'UTF-8');
    }

    /**
     * @return array<int, PresenceChannel>
     */
    public function broadcastOn(): array
    {
        try {
            $userIds = app(ChatChannelRecipients::class)->resolveUserIds($this->organizationId, $this->contactId);

            return array_map(
                fn (int $userId) => new PresenceChannel('chats.ch' . $this->organizationId . '.' . $userId),
                $userIds
            );
        } catch (\Throwable $e) {
            Log::error('ContactUpdated broadcastOn failed', [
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
            'changed' => $this->changed,
            'via' => $this->via,
            'contact' => $this->contact,
            'contact_info_hidden' => $this->contactInfoHidden,
            'at' => $this->at,
        ];
    }
}
