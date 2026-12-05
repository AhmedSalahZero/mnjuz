<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** قاعدة لامورا: حدث حجز ← قالب واتساب بعد مدة، وأزرار القالب ← مسارات. */
class LumoraAutomation extends Model
{
    use HasUuid;

    /** الأحداث التي يختار منها التاجر (LumoraEvents::KINDS). */
    public const EVENTS = ['created', 'confirmed', 'rescheduled', 'cancelled', 'completed', 'no_show'];

    /** حتى 7 أيام. */
    public const MAX_DELAY = 7 * 24 * 60;

    protected $guarded = [];

    protected $casts = [
        'branch_ids' => 'array',
        'variables' => 'array',
        'buttons' => 'array',
        'is_active' => 'boolean',
        'delay_minutes' => 'integer',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(LumoraConnection::class, 'connection_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function appliesToBranch(string $branchId): bool
    {
        return empty($this->branch_ids) || in_array($branchId, $this->branch_ids, true);
    }
}
