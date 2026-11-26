<?php

namespace App\Models;

use App\Helpers\DateTimeHelper;
use App\Http\Traits\HasUuid;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Subscription extends Model {
    use HasFactory;
    use HasUuid;

    protected $guarded = [];
    public $timestamps = true;

    /** حسابٌ داخلي لحدود الشهر (PlanUsage::carryOver)، لا يُرسل مع الاشتراك إلى الصفحات. */
    protected $hidden = ['carried_usage'];

    /** الاشتراك يُقرأ مرّة لكل طلب (SubscriptionService::subscriptionWithPlan): الكتابة تُسقط تلك النسخة. */
    protected static function booted(): void
    {
        static::saved(fn () => \App\Support\RequestLookupCache::forget('subscription:'));
        static::deleted(fn () => \App\Support\RequestLookupCache::forget('subscription:'));
    }

    public function getCreatedAtAttribute($value)
    {
        return DateTimeHelper::convertToOrganizationTimezone($value)->toDateTimeString();
    }

    public function getUpdatedAtAttribute($value)
    {
        return DateTimeHelper::convertToOrganizationTimezone($value)->toDateTimeString();
    }

    public function getValidUntilAttribute($value)
    {
        return DateTimeHelper::convertToOrganizationTimezone($value,$this->attributes['organization_id'])->toDateTimeString();
    }

    public function getStartDateAttribute($value)
    {
        return DateTimeHelper::convertToOrganizationTimezone($value)->toDateTimeString();
    }

    /**
     * انتهى الاشتراك؟ valid_until الخام (UTC) قبل اللحظة.
     *
     * لا الـ accessor: ذاك نصٌّ بتوقيت المنشأة، ومقارنته بـ now() (UTC)
     * مقارنة نصّين، فبقي اشتراك الرياض سارياً ثلاث ساعات بعد نهايته. وبلا
     * valid_until لا ينتهي، كما كان يقرؤه الـ accessor.
     */
    public function hasEnded(?\DateTimeInterface $at = null): bool
    {
        $validUntil = $this->attributes['valid_until'] ?? null;

        return $validUntil !== null
            && \Carbon\Carbon::parse($validUntil, 'UTC')->lessThan($at ?? now());
    }

    public function plan()
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id', 'id');
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'organization_id', 'id');
    }

}
