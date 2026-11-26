<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الرسائل الجماعية من أدمن المنصّة إلى ملّاك المنشآت.
 *
 * رسالة بقناة واحدة (نافذة في لوحة التحكم، أو بريد، أو إشعار جوال)، وصفّ
 * لكل منشأة في الجمهور: متى أُرسلت، ومتى قُرئت، أو لماذا تُخطّيت.
 *
 * الفهارس بأسماء قصيرة: الاسم التلقائي للفريد على (announcement_id,
 * organization_id) يتجاوز 64 حرفاً فيرفضه MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('platform_announcements')) {
            Schema::create('platform_announcements', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 50)->unique('platform_announcements_uuid_unique');
                $table->string('channel', 16);
                $table->string('title', 150);
                $table->text('body');
                $table->json('audience');
                $table->string('status', 16)->default('queued');
                $table->char('request_key', 36)->nullable()->unique('platform_announcements_request_key_unique');
                $table->unsignedBigInteger('created_by');
                $table->timestamp('started_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();

                $table->foreign('created_by', 'pa_created_by_fk')->references('id')->on('users');
            });
        }

        if (!Schema::hasTable('platform_announcement_recipients')) {
            Schema::create('platform_announcement_recipients', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('announcement_id');
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('status', 16);
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->string('error', 500)->nullable();
                $table->string('skip_reason', 32)->nullable();
                $table->timestamps();

                $table->foreign('announcement_id', 'par_announcement_fk')->references('id')->on('platform_announcements')->cascadeOnDelete();
                $table->foreign('organization_id', 'par_organization_fk')->references('id')->on('organizations')->cascadeOnDelete();
                $table->foreign('user_id', 'par_user_fk')->references('id')->on('users')->nullOnDelete();

                $table->unique(['announcement_id', 'organization_id'], 'par_announcement_org_unique');
                $table->index(['user_id', 'read_at'], 'par_user_read_index');
                $table->index(['announcement_id', 'status'], 'par_announcement_status_index');
                $table->index(['announcement_id', 'user_id'], 'par_announcement_user_index');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_announcement_recipients');
        Schema::dropIfExists('platform_announcements');
    }
};
