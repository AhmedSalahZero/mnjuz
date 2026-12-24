<?php

namespace App\Services\Salla;

/**
 * زر «تأكيد» أو «إلغاء» في قالب أرسلته قاعدة سلة: payload محجوز
 * «mnjz:salla:<رسالة>:<زر>». الضغطة رمز داخلي لا كلام عميل، ولا تمر بالردود
 * الآلية ولا بالمساعد.
 */
final class SallaTemplateButton
{
    public const PREFIX = 'mnjz:salla:';

    private const PATTERN = '/^mnjz:salla:([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}):(\d{1,2})$/i';

    public static function payload(string $runUuid, int $index): string
    {
        return self::PREFIX . $runUuid . ':' . $index;
    }

    /** @return array{0: string, 1: int}|null الرسالة ورقم الزر. */
    public static function parse(mixed $payload): ?array
    {
        if (!is_string($payload) || preg_match(self::PATTERN, $payload, $m) !== 1) {
            return null;
        }

        return [strtolower($m[1]), (int) $m[2]];
    }

    public static function isReservedPayload(mixed $payload): bool
    {
        return is_string($payload) && str_starts_with($payload, self::PREFIX);
    }
}
