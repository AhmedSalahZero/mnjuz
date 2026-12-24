<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أحداث سلة كما وصلت، قبل معالجتها.
 *
 * سلة لا ترسل معرّفاً للحدث، فالمكرر يُعرف ببصمة نصه لكل متجر.
 * المحتوى يُمسح بعد 7 أيام، والصف بعد 30 يوماً.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salla_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->char('body_hash', 64);
            $table->string('event', 64);
            $table->timestamp('occurred_at')->nullable();
            // مشفّر.
            $table->longText('payload')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['merchant_id', 'body_hash']);
            $table->index(['status', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salla_webhook_events');
    }
};
