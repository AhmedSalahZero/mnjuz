<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * منشأة في جمهور رسالة جماعية، ومالكها الذي تصله.
 *
 * pending ← sending ← sent (← read في النافذة)، أو failed، أو skipped بسببه.
 * sending حجزٌ داخلي: مهمّتان على المالك نفسه لا ترسلان مرّتين.
 */
class PlatformAnnouncementRecipient extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_READ = 'read';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUSES = [
        self::STATUS_PENDING, self::STATUS_SENDING, self::STATUS_SENT,
        self::STATUS_READ, self::STATUS_FAILED, self::STATUS_SKIPPED,
    ];

    public const SKIP_NO_OWNER = 'no_owner';
    public const SKIP_NO_EMAIL = 'no_email';
    public const SKIP_INVALID_EMAIL = 'invalid_email';
    public const SKIP_NO_DEVICE = 'no_device';

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
        'read_at' => 'datetime',
    ];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(PlatformAnnouncement::class, 'announcement_id');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
