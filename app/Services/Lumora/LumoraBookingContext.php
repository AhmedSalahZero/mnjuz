<?php

namespace App\Services\Lumora;

use App\Models\Contact;
use App\Models\LumoraConnection;

/**
 * لمن يُكتب في لامورا ومن يكتب.
 *
 * من المحادثة: موظف بعينه. من الـ flow: بلا موظف، والعميل نفسه هو من طلب.
 */
final class LumoraBookingContext
{
    public const SOURCE_STAFF = 'staff';
    public const SOURCE_ONLINE = 'online';

    public function __construct(
        public readonly Contact $contact,
        public readonly LumoraConnection $connection,
        /** E.164 من قاعدة البيانات، لا مما يرسله المتصفح. */
        public readonly string $phone,
        public readonly ?int $userId,
        public readonly string $source,
    ) {
    }

    public function organizationId(): int
    {
        return (int) $this->contact->organization_id;
    }

    /** اسم جهة الاتصال لسجل النشاط، بلا رقم. */
    public function label(): ?string
    {
        return trim(($this->contact->first_name ?? '') . ' ' . ($this->contact->last_name ?? '')) ?: null;
    }
}
