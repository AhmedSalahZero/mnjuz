<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** من فتح الملف الصحي لأي عميل ومتى. بلا أي محتوى صحي. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lumora_health_views')) {
            return;
        }

        Schema::create('lumora_health_views', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lumora_health_views');
    }
};
