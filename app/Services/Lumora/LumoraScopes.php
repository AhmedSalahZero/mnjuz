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
    public const OPTIONAL = ['client_tags:read', 'client_groups:read', 'client_segments:read'];

    /** تغيير موعد حجز. */
    public const RESCHEDULE = ['bookings:update'];

    /** تغيير الموعد مع ما يلزم لاختيار وقت جديد. */
    public const MOVE = [...self::RESCHEDULE, 'services:read', 'employees:read', 'availability:read', 'custom_fields:read'];

    /** إلغاء حجز بسبب من أسباب المنشأة. */
    public const CANCEL = ['bookings:cancel', 'cancellation_reasons:read'];

    /** إضافة عميل جديد. */
    public const CREATE_CLIENT = ['clients:create'];

    /**
     * بلا واحدة منها يُرفض الربط ويُذكر الناقص بالاسم.
     * الاختيارية والملف الصحي لا تمنع الربط.
     */
    public const REQUIRED = [...self::BASIC, ...self::BOOKING, ...self::RESCHEDULE, ...self::CANCEL, ...self::CREATE_CLIENT];

    public const HEALTH = 'client_health:read';

    /**
     * القسم والمربع كما تعرضهما لامورا للتاجر، مثل «العملاء: إنشاء».
     * مطابق لـ guideScopes في resources/js/Composables/lumoraGuide.js.
     */
    private const LABELS = [
        'branches:read' => ['Branches', 'View'],
        'clients:read' => ['Clients', 'View'],
        'clients:create' => ['Clients', 'Create'],
        'bookings:read' => ['Bookings', 'View'],
        'bookings:create' => ['Bookings', 'Create'],
        'bookings:update' => ['Bookings', 'Edit'],
        'bookings:cancel' => ['Bookings', 'Cancel'],
        'services:read' => ['Services', 'View'],
        'employees:read' => ['Employees', 'View'],
        'availability:read' => ['Available times', 'View'],
        'custom_fields:read' => ['Custom fields', 'View'],
        'cancellation_reasons:read' => ['Cancellation reasons', 'View'],
    ];

    /** اسم الصلاحية بلغة الواجهة، وإلا رمزها. */
    public static function label(string $scope): string
    {
        $place = self::LABELS[$scope] ?? null;

        return $place ? __($place[0]) . ': ' . __($place[1]) : $scope;
    }

    /** ما يُحفظ من صلاحيات التطبيق. */
    public static function usable(array $granted): array
    {
        return array_values(array_intersect([...self::BASIC, ...self::BOOKING, ...self::OPTIONAL, ...self::RESCHEDULE, ...self::CANCEL, ...self::CREATE_CLIENT, self::HEALTH], $granted));
    }
}
