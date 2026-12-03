<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** محاولة حجز في لامورا، محفوظة قبل الإرسال. */
class LumoraBookingAttempt extends Model
{
    use HasUuid;

    public const SENDING = 'sending';
    public const UNKNOWN = 'unknown';
    public const BOOKED = 'booked';
    public const FAILED = 'failed';
    public const CLOSED = 'closed';

    /** بعد هذه المدة يكون الطلب الذي أرسلها قد انتهى يقيناً (مهلته أقل منها). */
    public const SENDING_SECONDS = 60;

    /** لامورا تحفظ المفتاح 24 ساعة: نتوقّف قبلها بقليل. */
    public const KEY_MINUTES = 24 * 60 - 10;

    protected $guarded = [];

    protected $casts = [
        'body' => 'encrypted',
        'result' => 'array',
        'sent_at' => 'datetime',
    ];

    protected $hidden = ['body', 'idempotency_key'];

    public function isSending(): bool
    {
        return $this->status === self::SENDING && $this->sent_at?->gt(now()->subSeconds(self::SENDING_SECONDS));
    }

    /** إعادة الإرسال آمنة ما دام المفتاح محفوظاً عند لامورا وللتطبيق نفسه. */
    public function canRetry(?LumoraConnection $connection): bool
    {
        return $connection !== null
            && $connection->app_id === $this->app_id
            && $this->created_at->gt(now()->subMinutes(self::KEY_MINUTES));
    }
}
