<?php

namespace App\Services\Salla;

use App\Models\Organization;
use App\Models\SallaAutomation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** رسائل لا يطلبها العميل لا تصله من العاشرة مساءً حتى التاسعة صباحاً. */
final class SallaQuietHours
{
    private const FROM = 22;
    private const UNTIL = 9;
    private const EVENTS = [SallaAutomation::CART, SallaAutomation::PAYMENT, SallaAutomation::RATING];

    /** الوقت نفسه، أو التاسعة صباحاً التالية بتوقيت المنشأة. */
    public static function next(string $event, int $organizationId, CarbonInterface $time): CarbonImmutable
    {
        $time = CarbonImmutable::instance($time);
        if (!in_array($event, self::EVENTS, true)) {
            return $time;
        }

        $local = $time->setTimezone(self::timezone($organizationId));
        $morning = match (true) {
            $local->hour >= self::FROM => $local->addDay()->setTime(self::UNTIL, 0),
            $local->hour < self::UNTIL => $local->setTime(self::UNTIL, 0),
            default => null,
        };

        return $morning?->setTimezone($time->getTimezone()) ?? $time;
    }

    private static function timezone(int $organizationId): string
    {
        $metadata = json_decode((string) Organization::whereKey($organizationId)->value('metadata'), true);
        $timezone = $metadata['timezone'] ?? null;

        return is_string($timezone) && in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $timezone : 'Asia/Riyadh';
    }
}
