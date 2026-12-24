<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** كود يكتبه التاجر في إعدادات التطبيق داخل سلة ليعرف منجز منشأته. */
class SallaLinkCode extends Model
{
    /** المتجر مربوط بمنشأة أخرى. */
    public const ERROR_ELSEWHERE = 'store_linked_elsewhere';

    protected $guarded = [];

    protected $casts = [
        'code' => 'encrypted',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
    ];

    protected $hidden = ['code', 'code_hash'];

    public function usable(): bool
    {
        return $this->used_at === null && $this->expires_at !== null && $this->expires_at->isFuture();
    }
}
