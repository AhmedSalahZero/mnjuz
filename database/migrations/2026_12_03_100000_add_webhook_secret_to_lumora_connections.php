<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** سرّ توقيع أحداث لامورا (Webhooks)، وآخر حدث وصل. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('lumora_connections', 'webhook_secret')) {
            return;
        }

        Schema::table('lumora_connections', function (Blueprint $table) {
            // مشفّر (cast: encrypted).
            $table->text('webhook_secret')->nullable()->after('client_secret');
            $table->timestamp('webhook_received_at')->nullable()->after('webhook_secret');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('lumora_connections', 'webhook_secret')) {
            Schema::table('lumora_connections', function (Blueprint $table) {
                $table->dropColumn(['webhook_secret', 'webhook_received_at']);
            });
        }
    }
};
