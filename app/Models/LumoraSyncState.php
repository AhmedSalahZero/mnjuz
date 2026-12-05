<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** إلى أين وصلت مزامنة نوع (clients أو bookings) في فرع. */
class LumoraSyncState extends Model
{
    protected $table = 'lumora_sync_state';

    protected $guarded = [];

    protected $casts = [
        'since' => 'datetime',
        'run_started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
