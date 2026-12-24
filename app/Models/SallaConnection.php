<?php

namespace App\Models;

use App\Http\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** متجر سلة ثبّت تطبيق منجز. organization_id فارغ حتى يصل كود الربط. */
class SallaConnection extends Model
{
    use HasUuid;

    /** وصل الكود، ولم تصل رموز التثبيت بعد. */
    public const STATUS_WAITING = 'waiting';
    public const STATUS_ACTIVE = 'active';
    /** سلة رفضت تجديد الرموز: التاجر يثبت التطبيق من جديد. */
    public const STATUS_RECONNECT = 'reconnect_required';
    public const STATUS_UNINSTALLED = 'uninstalled';

    protected $guarded = [];

    protected $casts = [
        'merchant_id' => 'integer',
        'organization_id' => 'integer',
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'install_event_at' => 'datetime',
        'linked_at' => 'datetime',
    ];

    protected $hidden = ['access_token', 'refresh_token'];
}
