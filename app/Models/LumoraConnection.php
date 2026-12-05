<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** حساب لامورا المربوط بمنشأة. */
class LumoraConnection extends Model
{
    use HasUuid;

    public const STATUS_ACTIVE = 'active';
    /** البيانات أو الصلاحيات لم تعد صالحة: التاجر يربط من جديد. */
    public const STATUS_RECONNECT = 'reconnect_required';
    /** اشتراك التاجر في لامورا توقّف: يعود وحده مع أول طلب ناجح. */
    public const STATUS_UNAVAILABLE = 'unavailable';

    protected $guarded = [];

    protected $casts = [
        'client_secret' => 'encrypted',
        'webhook_secret' => 'encrypted',
        'webhook_received_at' => 'datetime',
        'scopes' => 'array',
        'available_branches' => 'array',
        'branches' => 'array',
        'version' => 'integer',
    ];

    protected $hidden = ['client_secret', 'webhook_secret'];

    public function hasScopes(array $scopes): bool
    {
        return array_diff($scopes, $this->scopes ?? []) === [];
    }

    /** @return array{id: string, name: string, timezone: string}|null فرع اختاره التاجر. */
    public function branch(string $id): ?array
    {
        return collect($this->branches)->firstWhere('id', $id);
    }
}
