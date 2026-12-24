<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** قاعدة سلة: حدث في المتجر ← قالب واتساب بعد مدة. */
class SallaAutomation extends Model
{
    use HasUuid;

    public const CART = 'cart_abandoned';
    public const COD = 'cod_confirm';
    public const PAYMENT = 'payment_pending';
    public const TRACKING = 'tracking';
    public const RATING = 'rating';
    public const NEW_ORDER = 'new_order';
    /** النوع هو نفسه حالة الطلب في سلة. */
    public const STATUSES = ['in_progress', 'shipped', 'delivered', 'canceled'];

    public const EVENTS = [self::CART, self::COD, self::PAYMENT, ...self::STATUSES, self::TRACKING, self::RATING, self::NEW_ORDER];

    /**
     * كُتبت من وثائق سلة، ولم نرَ لها حدثاً حقيقياً بعد (المتجر التجريبي في وضع
     * الصيانة، ولا بوليصة شحن فيه). تعمل، وإن ظهرت فيها مشكلة تُقفل من
     * SALLA_UNPROVEN_RULES.
     */
    public const UNPROVEN = [self::CART, self::TRACKING];

    /** حتى 7 أيام. */
    public const MAX_DELAY = 7 * 24 * 60;

    protected $guarded = [];

    protected $casts = [
        'variables' => 'array',
        'buttons' => 'array',
        'is_active' => 'boolean',
        'delay_minutes' => 'integer',
        'active_since' => 'datetime',
    ];

    protected static function booted(): void
    {
        // تشغيل بعد إيقاف، أو حدث آخر: بداية جديدة. حفظ الاسم أو المدة ليس كذلك.
        static::saving(function (self $rule) {
            if ($rule->is_active && !$rule->isDirty('active_since') && (!$rule->exists || $rule->isDirty('event') || !$rule->getOriginal('is_active'))) {
                $rule->active_since = now();
            }
        });
    }

    /**
     * معنى كل زر حيث هو في القالب الآن. القاعدة تحفظ اسم الزر لا مكانه: تعديل
     * القالب قد يبدل مكاني «تأكيد» و«إلغاء».
     *
     * @param list<array{index: int, text: string}> $buttons
     * @return array<int, string> رقم الزر ← confirm أو cancel.
     */
    public function buttonsIn(array $buttons): array
    {
        return array_filter(array_map(fn ($text) => $this->buttons[$text] ?? null, array_column($buttons, 'text', 'index')));
    }

    /** @return list<string> ما يختار منه التاجر الآن. */
    public static function events(): array
    {
        return config('services.salla.unproven_rules') ? self::EVENTS : array_values(array_diff(self::EVENTS, self::UNPROVEN));
    }
}
