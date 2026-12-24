<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** رسالة قاعدة لطلب أو سلة واحدة: تنتظر موعدها، ثم تُرسل أو تُلغى بسبب. */
class SallaAutomationRun extends Model
{
    use HasUuid;

    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    /** الحال لم تعد تستدعي الرسالة (الطلب تغيّر، الربط أو الباقة). */
    public const CANCELLED = 'cancelled';
    /** هذا العميل لا تصله الرسالة (انسحب، حُذف، الحد). */
    public const SKIPPED = 'skipped';
    public const FAILED = 'failed';

    /** نتيجة زر تأكيد الدفع عند الاستلام. */
    public const CONFIRMING = 'confirming';
    public const CONFIRMED = 'confirmed';
    public const CANCEL_ASKED = 'cancel_asked';
    public const NOT_CONFIRMED = 'not_confirmed';

    protected $guarded = [];

    protected $casts = [
        'organization_id' => 'integer',
        'object_id' => 'integer',
        'order_id' => 'integer',
        'due_at' => 'datetime',
        'dispatched_at' => 'datetime',
        'sent_at' => 'datetime',
        'buttons' => 'array',
        'confirmed_at' => 'datetime',
        'purchased_at' => 'datetime',
    ];

    public function automation(): BelongsTo
    {
        return $this->belongsTo(SallaAutomation::class, 'automation_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SallaConnection::class, 'connection_id');
    }
}
