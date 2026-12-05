<?php

namespace Modules\FlowBuilder\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FlowUserData extends Model
{
    use HasFactory;
    
    protected $guarded = [];
    public $timestamps = true;

    /** خطوة لامورا: المرحلة وما اختاره العميل ونتيجة الحجز. */
    protected $casts = ['state' => 'array'];

    public function incrementStep()
    {
		// logger('--from incrementStep'.$this->current_step);
        $this->current_step += 1;
        $this->save();
    }
}
