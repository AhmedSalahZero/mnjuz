<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قواعد سلة (حدث ← قالب بعد مدة) ورسائلها.
 *
 * الرسالة فريدة على (القاعدة، النوع، رقم الطلب أو السلة أو الشحنة): سلة
 * ترسل السلة المتروكة مع كل تعديل، والطلب مع كل ملاحظة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salla_automations', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('organization_id');
            $table->string('name', 100);
            $table->string('event', 32);
            $table->unsignedBigInteger('template_id');
            $table->json('variables')->nullable();
            // اسم الزر ← confirm أو cancel، لتأكيد الدفع عند الاستلام.
            $table->json('buttons')->nullable();
            $table->unsignedInteger('delay_minutes')->default(0);
            // «طلب جديد»: رقم صاحب المتجر.
            $table->string('notify_phone', 32)->nullable();
            $table->boolean('is_active')->default(true);
            // متى بدأت تعمل على حدثها الحالي: ما قبلها لا يخصها.
            $table->timestamp('active_since')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'event', 'is_active']);
        });

        Schema::create('salla_automation_runs', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('connection_id');
            // حذف القاعدة يبقي ما أُرسل: زر رسالة قديمة يظل يعمل، والتقرير لا ينقص.
            $table->foreignId('automation_id')->nullable()->constrained('salla_automations')->nullOnDelete();
            $table->string('kind', 32);
            $table->unsignedBigInteger('object_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('reference', 64)->nullable();
            $table->string('phone_e164', 32)->nullable();
            $table->string('customer_name', 191)->nullable();
            $table->timestamp('due_at')->nullable();
            // active_since للقاعدة يوم كُتبت الرسالة.
            $table->timestamp('rule_since')->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('reason', 64)->nullable();
            $table->unsignedBigInteger('contact_id')->nullable();
            $table->unsignedBigInteger('chat_id')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            // أزرار الرسالة كما أُرسلت: تعديل القاعدة بعدها لا يغيّر معنى زر وصل.
            $table->json('buttons')->nullable();
            $table->string('language', 16)->nullable();
            $table->unsignedBigInteger('last_tap_chat_id')->nullable();
            $table->string('outcome', 32)->nullable();
            // متى نقل زر «تأكيد» الطلب إلى «قيد التنفيذ».
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('purchased_at')->nullable();
            $table->decimal('purchased_amount', 14, 3)->nullable();
            $table->string('purchased_currency', 3)->nullable();
            $table->timestamps();

            $table->unique(['automation_id', 'kind', 'object_id']);
            $table->index(['status', 'due_at']);
            $table->index(['organization_id', 'id']);
            $table->index(['organization_id', 'kind', 'object_id']);
            $table->index(['organization_id', 'phone_e164']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salla_automation_runs');
        Schema::dropIfExists('salla_automations');
    }
};
