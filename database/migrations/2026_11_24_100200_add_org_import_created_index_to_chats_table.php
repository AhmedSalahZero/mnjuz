<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * حدّ الرسائل صار شهرياً: يُعدّ ما أُنشئ من رسائل المنشأة بين بداية
     * دورتها ونهايتها بلا المستورد (PlanUsage):
     *   organization_id = ? AND chat_import_id IS NULL AND created_at في الشهر
     * والفهرس بهذا الترتيب يُغطّي العدّ كلّه (Using index). قيس على نسخة
     * الإنتاج المحلية، منشأة بـ 903 ألف رسالة في شهر واحد: بلا فهرس 4.0 ث،
     * (organization_id, created_at) 5.0 ث، (…, created_at, chat_import_id)
     * 1.0 ث، وهذا 0.6–0.75 ث.
     *
     * جدول chats ضخم (6.5 مليون صفّ على الإنتاج): الفهرس INPLACE بلا قفل،
     * فالقراءة والكتابة تستمرّان أثناء بنائه. ومهلة انتظار القفل مهلة الخادم
     * نفسها لا مهلة قصيرة (قرار المالك: الرفع في وقت هادئ، والترحيل لا
     * يفشل): ترحيلات 2026_11_22 قبله تضع على الاتصال نفسه 10 ثوانٍ، فتُعاد
     * هنا صراحةً. ويُتخطّى إن وُجد (أُضيف يدوياً على خادم).
     */
    public function up(): void
    {
        if ($this->hasIndex('chats', 'idx_chats_org_import_created')) {
            return;
        }

        if (DB::getDriverName() !== 'mysql') {
            Schema::table('chats', fn (Blueprint $table) => $table->index(['organization_id', 'chat_import_id', 'created_at'], 'idx_chats_org_import_created'));

            return;
        }

        DB::statement('SET SESSION lock_wait_timeout = @@GLOBAL.lock_wait_timeout');
        DB::statement('ALTER TABLE chats ADD INDEX idx_chats_org_import_created (organization_id, chat_import_id, created_at), ALGORITHM=INPLACE, LOCK=NONE');
    }

    public function down(): void
    {
        if ($this->hasIndex('chats', 'idx_chats_org_import_created')) {
            Schema::table('chats', fn (Blueprint $table) => $table->dropIndex('idx_chats_org_import_created'));
        }
    }

    /** من information_schema مباشرةً كما في 2026_11_04_130100: Schema::hasIndex متأخّر في Laravel 10. */
    private function hasIndex(string $table, string $index): bool
    {
        if (DB::getDriverName() === 'mysql') {
            return DB::table('information_schema.statistics')
                ->where('table_schema', DB::getDatabaseName())
                ->where('table_name', $table)
                ->where('index_name', $index)
                ->exists();
        }

        return method_exists(Schema::getFacadeRoot(), 'getIndexes')
            && collect(Schema::getIndexes($table))->contains(fn ($i) => ($i['name'] ?? null) === $index);
    }
};
