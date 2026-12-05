<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** تشغيل قاعدة لحدث واحد: ينتظر موعده، ثم يُرسل أو يُتخطى أو يُلغى بسبب. */
class LumoraAutomationRun extends Model
{
    use HasUuid;

    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    /** الحال لم تعد تستدعي الرسالة (الحجز تغيّر، الربط أو الباقة). */
    public const CANCELLED = 'cancelled';
    /** هذا العميل لا تصله الرسالة (انسحب، حُذف، الحد). */
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'booking_start_at' => 'datetime',
        'due_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function automation(): BelongsTo
    {
        return $this->belongsTo(LumoraAutomation::class, 'automation_id');
    }
}
