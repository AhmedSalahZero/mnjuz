<?php

namespace App\Services\Lumora;

/** صلاحيات لامورا التي نطلبها، ولا نطلب غيرها ولو مُنحت. */
final class LumoraScopes
{
    /** بلا واحدة منها لا ربط. */
    public const BASIC = ['branches:read', 'clients:read', 'bookings:read'];

    /** بلا واحدة منها يختفي زر الحجز. */
    public const BOOKING = ['services:read', 'employees:read', 'availability:read', 'custom_fields:read', 'bookings:create'];

    /** بلا واحدة منها يختفي جزؤها وحده. */
    public const OPTIONAL = ['client_tags:read', 'client_groups:read'];

    public const HEALTH = 'client_health:read';

    /** ما يُحفظ من صلاحيات التطبيق. */
    public static function usable(array $granted): array
    {
        return array_values(array_intersect([...self::BASIC, ...self::BOOKING, ...self::OPTIONAL, self::HEALTH], $granted));
    }
}
