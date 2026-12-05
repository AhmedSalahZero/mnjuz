<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أحداث لامورا كما وصلت، قبل معالجتها.
 *
 * فريد على الربط ومعرّف الحدث: لامورا تعيد الحدث نفسه أحياناً.
 * المحتوى يُمسح بعد 7 أيام، والصف بعد 30 يوماً.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lumora_webhook_events')) {
            return;
        }

        Schema::create('lumora_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('connection_id')->constrained('lumora_connections')->cascadeOnDelete();
            $table->unsignedBigInteger('organization_id');
            $table->string('event_id', 100);
            $table->string('event', 64);
            $table->string('branch_id', 64)->nullable();
            $table->string('resource_type', 32)->nullable();
            $table->string('resource_id', 64)->nullable();
            $table->unsignedBigInteger('resource_version')->nullable();
            $table->string('origin_channel', 32)->nullable();
            $table->timestamp('occurred_at', 3)->nullable();
            // مشفّر، وبلا الملف الصحي.
            $table->longText('payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            // بعد فشل مؤقت: متى تعاد المعالجة. lumora:sync يعيد ما تأخّر عنها.
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['connection_id', 'event_id']);
            $table->index(['status', 'created_at']);
            $table->index(['connection_id', 'resource_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lumora_webhook_events');
    }
};
