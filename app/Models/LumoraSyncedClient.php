<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** نسخة محلية من عميل لامورا في فرع. */
class LumoraSyncedClient extends Model
{
    protected $table = 'lumora_clients';

    protected $guarded = [];

    protected $casts = [
        'tag_ids' => 'array',
        'group_ids' => 'array',
        'segment_ids' => 'array',
        'last_visit_at' => 'datetime',
        'remote_updated_at' => 'datetime',
    ];
}
