<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * زرّ «طلب الموقع» في القالب: نصّ الزرّ ونصّ رسالة الطلب.
 *
 * Meta لا تقبل طلب الموقع داخل القالب، فالزرّ يصلها QUICK_REPLY عادياً،
 * وما يميّزه عندنا هنا. عمود مستقلّ لا داخل metadata: المزامنة مع Meta
 * تكتب metadata من جديد بكائن Meta (السبب نفسه وراء carousel_media).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('templates', 'location_request')) {
            Schema::table('templates', function (Blueprint $table) {
                $table->text('location_request')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('templates', 'location_request')) {
            Schema::table('templates', function (Blueprint $table) {
                $table->dropColumn('location_request');
            });
        }
    }
};
