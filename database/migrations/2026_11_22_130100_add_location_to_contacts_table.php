<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * آخر موقع شاركه العميل على واتساب: {latitude, longitude, name?, address?, shared_at, chat_id}.
 *
 * عمود مستقلّ لا داخل address: address يكتبه نموذج جهة الاتصال كاملاً، فكان
 * أوّل حفظ للنموذج سيمسح الإحداثيات.
 *
 * contacts جدول كبير على الإنتاج، فالإضافة في آخر الجدول (لا after()) لتمرّ
 * INSTANT بلا إعادة بناء، وإلّا INPLACE مع LOCK=NONE. ولا COPY أبداً — نفس
 * قاعدة 2026_09_23_100100_add_channel_to_contacts_table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('contacts', 'location')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            Schema::table('contacts', function (Blueprint $table) {
                $table->text('location')->nullable();
            });

            return;
        }

        DB::statement('SET SESSION lock_wait_timeout = 10');
        $this->alterOnline('ADD COLUMN location TEXT NULL');
    }

    public function down(): void
    {
        if (!Schema::hasColumn('contacts', 'location')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            Schema::table('contacts', function (Blueprint $table) {
                $table->dropColumn('location');
            });

            return;
        }

        DB::statement('SET SESSION lock_wait_timeout = 10');
        $this->alterOnline('DROP COLUMN location');
    }

    /** INSTANT ثم INPLACE مع LOCK=NONE، وبلا COPY أبداً. */
    protected function alterOnline(string $body): void
    {
        $failures = [];

        foreach (['INSTANT', 'INPLACE, LOCK=NONE'] as $algorithm) {
            try {
                DB::statement("ALTER TABLE contacts {$body}, ALGORITHM={$algorithm}");

                return;
            } catch (\Throwable $e) {
                $failures[$algorithm] = $e->getMessage();
            }
        }

        throw new RuntimeException(
            "تعذّر تعديل contacts بلا حجب الكتابة. المحاولات:\n"
            . collect($failures)->map(fn ($m, $a) => "  [{$a}] {$m}")->implode("\n")
        );
    }
};
