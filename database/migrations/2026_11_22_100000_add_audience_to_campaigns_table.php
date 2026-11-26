<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * من تذهب إليه الحملة: group (contact_group_id، و0 = كل جهات الاتصال كما
 * كان) أو contacts (قائمة campaign_contacts).
 *
 * كل صفّ قائم يأخذ group فلا يتغيّر معناه. جملة INSTANT كما في
 * 2026_09_23_100300: بيانات وصفية فقط، بلا إعادة بناء الجدول.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('campaigns', 'audience')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->string('audience', 20)->default('group');
            });

            return;
        }

        DB::statement('SET SESSION lock_wait_timeout = 10');
        DB::statement("ALTER TABLE campaigns ADD COLUMN audience VARCHAR(20) NOT NULL DEFAULT 'group', ALGORITHM=INSTANT");
    }

    public function down(): void
    {
        if (!Schema::hasColumn('campaigns', 'audience')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            Schema::table('campaigns', fn (Blueprint $table) => $table->dropColumn('audience'));

            return;
        }

        DB::statement('SET SESSION lock_wait_timeout = 10');
        DB::statement('ALTER TABLE campaigns DROP COLUMN audience, ALGORITHM=INSTANT');
    }
};
