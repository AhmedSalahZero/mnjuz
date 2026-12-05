<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** الحجز من الـ flow يطلبه العميل نفسه، فلا موظف وراءه. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lumora_booking_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // صفوف الـ flow بلا موظف تبقى، فلا يُعاد NOT NULL.
    }
};
