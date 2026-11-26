<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * campaigns.created_at كان «CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP»
     * منذ الكود الأصلي: كل تعديل للحملة (تغيّر حالتها، إعادة إرسال، حذف)
     * يكتبه من جديد، فصار «آخر تعديل» لا «الإنشاء». وحدّ الحملات الشهري
     * يعدّ ما أُنشئ في الدورة، فحملة قديمة أُعيد إرسالها كانت ستُحسب جديدة.
     *
     * 1) يبقى الافتراضي CURRENT_TIMESTAMP ويسقط ON UPDATE.
     * 2) القديم يُصحَّح من scheduled_at حين يكون created_at بعده: الإرسال لا
     *    يسبق الإنشاء، فما بعد scheduled_at أثرُ تعديل. الحملة الفورية
     *    scheduled_at فيها وقت إنشائها بالضبط؛ والمجدولة التي لم تُمسّ بعد
     *    يبقى تاريخها كما هو.
     *
     * scheduled_at مكتوب بتوقيت UTC من PHP، وcreated_at يُقرأ ويُكتب بتوقيت
     * الجلسة نفسها، فالقيمة المنسوخة تُقرأ كما تُقرأ القيم التي يكتبها PHP.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE campaigns MODIFY created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        $this->backfill();
    }

    /** منفصل عن تغيير العمود: الاختبار يشغّله وحده (DDL داخل معاملة الاختبار يُنهيها). */
    public function backfill(): void
    {
        DB::statement('UPDATE campaigns SET created_at = scheduled_at WHERE scheduled_at IS NOT NULL AND created_at > scheduled_at');
    }

    /** التاريخ المصحَّح لا يُستعاد: الأصل كان أثر آخر تعديل لا قيمة لها. */
    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE campaigns MODIFY created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    }
};
