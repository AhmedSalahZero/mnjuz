<?php

namespace App\Services\Lumora;

use Illuminate\Support\Facades\Cache;
use Modules\FlowBuilder\Models\FlowUserData;

/**
 * زر قالب أرسلته قاعدة لامورا: payload محجوز «mnjz:lumora:<تشغيل>:<زر>».
 *
 * مثل زر «طلب الموقع» (TemplateLocationButton): الضغطة رمز داخلي لا كلام
 * عميل، ولا تمر بالردود الآلية. تبدأ المسار الذي اختارته القاعدة للزر.
 */
final class LumoraTemplateButton
{
    public const PREFIX = 'mnjz:lumora:';

    private const PATTERN = '/^mnjz:lumora:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}):(\d{1,2})$/i';

    public static function payload(string $runUuid, int $index): string
    {
        return self::PREFIX . $runUuid . ':' . $index;
    }

    /** @return array{0: string, 1: int}|null التشغيل ورقم الزر. */
    public static function parse(mixed $payload): ?array
    {
        if (!is_string($payload) || preg_match(self::PATTERN, $payload, $m) !== 1) {
            return null;
        }

        return [strtolower($m[1]), (int) $m[2]];
    }

    /**
     * المسار الذي بدأه الزر يكمل خارج ساعات العمل: العميل يرد على رسالة
     * التاجر. يُعرف بمعرّف الجلسة، فجلسة لاحقة (كلمة مفتاحية) لا تأخذه.
     * المدة ساعتان على الأكثر، وتنتهي مع الجلسة. وفيها تعمل كل الردود
     * الآلية لهذا العميل، لا المسار وحده.
     */
    public static function rememberSession(int $contactId): void
    {
        $sessionId = FlowUserData::where('contact_id', $contactId)->value('id');
        if ($sessionId !== null) {
            Cache::put(self::sessionKey($contactId), (int) $sessionId, now()->addHours(2));
        }
    }

    public static function continuesAfterHours(?int $contactId): bool
    {
        if (!$contactId) {
            return false;
        }

        $remembered = Cache::get(self::sessionKey($contactId));

        return $remembered !== null && (int) FlowUserData::where('contact_id', $contactId)->value('id') === (int) $remembered;
    }

    private static function sessionKey(int $contactId): string
    {
        return "lumora_button_session_{$contactId}";
    }

    public static function isReservedPayload(mixed $payload): bool
    {
        return is_string($payload) && str_starts_with($payload, self::PREFIX);
    }
}
