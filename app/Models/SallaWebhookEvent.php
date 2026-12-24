<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** حدث من سلة كما وصل، قبل معالجته. */
class SallaWebhookEvent extends Model
{
    public const PENDING = 'pending';
    /** عامل يعالجه الآن. */
    public const PROCESSING = 'processing';
    public const DONE = 'done';
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'merchant_id' => 'integer',
        'payload' => 'encrypted:array',
        'occurred_at' => 'datetime',
        'processed_at' => 'datetime',
        'next_attempt_at' => 'datetime',
        'attempts' => 'integer',
    ];
}
