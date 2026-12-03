<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * كل حجز يُحفظ هنا قبل إرساله إلى لامورا.
 *
 * لو انقطع الاتصال لا نعرف هل حُجز: نعيد الطلب نفسه بالمفتاح نفسه، فلا يتكرر.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lumora_booking_attempts')) {
            return;
        }

        Schema::create('lumora_booking_attempts', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 50)->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('contact_id');
            $table->unsignedBigInteger('user_id');
            $table->string('app_id', 64);
            $table->string('branch_id', 64);
            $table->string('customer_id', 64);
            // مفتاح النموذج من المتصفح: الضغطة الثانية تُرجع نتيجة الأولى.
            $table->string('form_key', 64);
            $table->string('idempotency_key', 100)->unique();
            // نص الطلب كما أُرسل حرفياً، مشفّراً.
            $table->text('body');
            $table->string('status', 20);
            $table->string('error_code', 64)->nullable();
            $table->string('booking_id', 64)->nullable();
            $table->string('reference', 64)->nullable();
            $table->json('result')->nullable();
            // منشأة:فرع:عميل ما دامت النتيجة غير معروفة، وnull بعدها.
            // فريد، فلا تُفتح محاولتان لعميل واحد في فرع واحد.
            $table->string('open_key', 160)->nullable()->unique();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'form_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lumora_booking_attempts');
    }
};
