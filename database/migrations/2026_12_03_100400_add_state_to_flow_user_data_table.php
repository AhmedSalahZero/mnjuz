<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ما تحفظه خطوة لامورا في الـ flow بين رسائل العميل: المرحلة، وما اختاره،
 * ورقم السؤال، ونتيجة الحجز للمتغيّرات بعدها.
 *
 * ترحيلات وحدة FlowBuilder لا تعمل مع `php artisan migrate`، فالعمود مضاف
 * في ترحيل إنشاء الجدول (للتثبيت الجديد) وهنا (للقواعد القائمة).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('flow_user_data') || Schema::hasColumn('flow_user_data', 'state')) {
            return;
        }

        Schema::table('flow_user_data', function (Blueprint $table) {
            $table->json('state')->nullable()->after('unmatched_replies');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('flow_user_data') || !Schema::hasColumn('flow_user_data', 'state')) {
            return;
        }

        Schema::table('flow_user_data', function (Blueprint $table) {
            $table->dropColumn('state');
        });
    }
};
