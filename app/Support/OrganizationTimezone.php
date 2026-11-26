<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\Setting;
use Carbon\Carbon;

/**
 * توقيت المنشأة من بياناتها لا من الجلسة.
 *
 * DateTimeHelper يقدّم منشأة الجلسة على الوسيط، فيختلف الجواب بين الويب
 * والطابور ولوحة الأدمن (جلسة الأدمن قد تحمل منشأة دخلها). هنا المنشأة
 * المُمرَّرة وحدها: metadata.timezone، ثم إعداد المنصّة، ثم UTC.
 */
final class OrganizationTimezone
{
    public static function for(int $organizationId): string
    {
        // يُسأل مع كل فحص لحدّ الرسائل (مرّتين في فتح صندوق الوارد): مرّة لكل طلب ويب.
        return RequestLookupCache::remember('organization-timezone:' . $organizationId, fn () => self::resolve($organizationId));
    }

    private static function resolve(int $organizationId): string
    {
        $metadata = json_decode((string) Organization::whereKey($organizationId)->value('metadata'), true);
        $timezone = is_array($metadata) ? ($metadata['timezone'] ?? null) : null;
        $timezone = $timezone ?: Setting::where('key', 'timezone')->value('value') ?: 'UTC';

        try {
            new \DateTimeZone($timezone);

            return $timezone;
        } catch (\Throwable) {
            return 'UTC';
        }
    }

    /** تاريخ القاعدة (UTC) بتوقيت المنشأة بصيغة ISO 8601. */
    public static function iso(?string $utc, string $timezone): ?string
    {
        if (!$utc) {
            return null;
        }

        return Carbon::parse($utc, 'UTC')->setTimezone($timezone)->toIso8601String();
    }
}
