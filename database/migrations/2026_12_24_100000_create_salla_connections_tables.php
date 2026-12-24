<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * متاجر سلة وأكواد ربطها.
 *
 * المتجر يُحفظ عند تثبيت التطبيق بلا منشأة، ثم تُكتب المنشأة حين يصل الكود.
 * المتجر لمنشأة واحدة، والمنشأة لها متجر واحد.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salla_connections', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('merchant_id')->unique();
            $table->unsignedBigInteger('organization_id')->nullable()->unique();
            $table->string('store_name', 191)->nullable();
            // مشفّران (cast: encrypted). TEXT لأن التشفير يطيل النص.
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('status', 32)->default('waiting');
            // وقت آخر تثبيت أو إلغاء نفّذناه: الأقدم منه يُتجاهل.
            $table->timestamp('install_event_at')->nullable();
            $table->timestamp('linked_at')->nullable();
            $table->unsignedBigInteger('linked_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'token_expires_at']);
        });

        // كود واحد لكل منشأة، والجديد يحل محل القديم.
        Schema::create('salla_link_codes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->unique();
            $table->char('code_hash', 64)->unique();
            // مشفّر: الصفحة تعرضه لصاحبه حتى ينتهي.
            $table->text('code');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->string('error', 32)->nullable();
            $table->unsignedBigInteger('error_merchant_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salla_link_codes');
        Schema::dropIfExists('salla_connections');
    }
};
