<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * رسالة جماعية من أدمن المنصّة إلى ملّاك المنشآت، بقناة واحدة يختارها.
 *
 * audience: {type, plan_ids, plan_names, organization_ids}. أسماء الباقات
 * تُحفظ وقت الإرسال فيبقى السجلّ صحيحاً إن أُعيدت تسميتها أو حُذفت.
 */
class PlatformAnnouncement extends Model
{
    use HasUuid;

    public const CHANNEL_IN_APP = 'in_app';
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_PUSH = 'push';
    public const CHANNELS = [self::CHANNEL_IN_APP, self::CHANNEL_EMAIL, self::CHANNEL_PUSH];

    public const AUDIENCES = ['all', 'plans', 'active', 'trial', 'expired', 'custom'];

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /** حدود العنوان والنصّ: الإشعار يُقصّ على شاشة القفل، وحمولته محدودة. */
    public const LIMITS = [
        self::CHANNEL_IN_APP => ['title' => 150, 'body' => 5000],
        self::CHANNEL_EMAIL => ['title' => 150, 'body' => 5000],
        self::CHANNEL_PUSH => ['title' => 100, 'body' => 500],
    ];

    protected $guarded = [];

    protected $casts = [
        'audience' => 'array',
        'started_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function recipients(): HasMany
    {
        return $this->hasMany(PlatformAnnouncementRecipient::class, 'announcement_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
