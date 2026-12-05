<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** حدث من لامورا كما وصل، قبل معالجته. */
class LumoraWebhookEvent extends Model
{
    public const PENDING = 'pending';
    /** عامل يعالجه الآن. */
    public const PROCESSING = 'processing';
    public const DONE = 'done';
    /** أقدم مما عالجناه للسجل نفسه. */
    public const STALE = 'stale';
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'payload' => 'encrypted:array',
        'occurred_at' => 'datetime',
        'processed_at' => 'datetime',
        'next_attempt_at' => 'datetime',
        'resource_version' => 'integer',
        'attempts' => 'integer',
    ];

    public function connection(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(LumoraConnection::class, 'connection_id');
    }
}
