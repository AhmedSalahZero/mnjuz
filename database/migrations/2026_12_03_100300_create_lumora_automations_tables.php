<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قواعد لامورا (حدث ← قالب بعد مدة) وتشغيلاتها.
 *
 * التشغيل فريد على (القاعدة، الحدث): لامورا تعيد الحدث نفسه، ولا يصل
 * العميل القالب مرتين.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lumora_automations', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('organization_id');
            $table->foreignId('connection_id')->constrained('lumora_connections')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('event', 32);
            $table->json('branch_ids')->nullable();
            $table->unsignedBigInteger('template_id');
            $table->json('variables')->nullable();
            $table->json('buttons')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'event', 'is_active']);
        });

        Schema::create('lumora_automation_runs', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('organization_id');
            $table->foreignId('automation_id')->constrained('lumora_automations')->cascadeOnDelete();
            $table->string('lumora_event_id', 100);
            $table->string('kind', 32);
            $table->string('branch_id', 64);
            $table->string('booking_id', 64);
            $table->string('reference', 64)->nullable();
            $table->string('phone_e164', 32)->nullable();
            $table->timestamp('booking_start_at')->nullable();
            $table->timestamp('due_at')->index();
            $table->string('status', 16)->default('pending');
            $table->string('reason', 64)->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('chat_id')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['automation_id', 'lumora_event_id']);
            $table->index(['status', 'due_at']);
            $table->index(['organization_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lumora_automation_runs');
        Schema::dropIfExists('lumora_automations');
    }
};
