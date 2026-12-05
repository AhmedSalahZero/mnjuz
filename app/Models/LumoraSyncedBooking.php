<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** نسخة محلية من حجز في لامورا. */
class LumoraSyncedBooking extends Model
{
    protected $table = 'lumora_bookings';

    protected $guarded = [];

    protected $casts = [
        'service_names' => 'array',
        'employee_names' => 'array',
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'notified_start_at' => 'datetime',
        'remote_updated_at' => 'datetime',
        'deleted_at' => 'datetime',
        'version' => 'integer',
    ];
}
