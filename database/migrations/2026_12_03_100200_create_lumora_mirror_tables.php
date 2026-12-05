<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * نسخة محلية من عملاء لامورا وحجوزاتهم: لجمهور الحملات وفحص القواعد.
 *
 * تُحدَّث من الأحداث ومن updated_since. ملف العميل في المحادثة يُقرأ من
 * لامورا مباشرة كما هو. الملف الصحي لا يُحفظ هنا.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('lumora_clients')) {
            Schema::create('lumora_clients', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->foreignId('connection_id')->constrained('lumora_connections')->cascadeOnDelete();
                $table->string('branch_id', 64);
                $table->string('client_id', 64);
                $table->string('phone_e164', 32)->nullable();
                $table->string('name', 191)->nullable();
                $table->json('tag_ids')->nullable();
                $table->json('group_ids')->nullable();
                $table->json('segment_ids')->nullable();
                $table->timestamp('last_visit_at')->nullable();
                $table->timestamp('remote_updated_at')->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'branch_id', 'client_id']);
                $table->index(['connection_id', 'last_visit_at']);
                $table->index(['connection_id', 'phone_e164']);
            });
        }

        if (!Schema::hasTable('lumora_bookings')) {
            Schema::create('lumora_bookings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->foreignId('connection_id')->constrained('lumora_connections')->cascadeOnDelete();
                $table->string('branch_id', 64);
                $table->string('booking_id', 64);
                $table->string('reference', 64)->nullable();
                $table->string('client_id', 64)->nullable();
                $table->string('phone_e164', 32)->nullable();
                $table->string('status', 32)->nullable();
                $table->timestamp('start_at')->nullable();
                $table->timestamp('end_at')->nullable();
                $table->json('service_names')->nullable();
                $table->json('employee_names')->nullable();
                // آخر resource.version عالجناه من الأحداث.
                $table->unsignedBigInteger('version')->nullable();
                // الموعد كما أعلنّاه آخر مرة من حدث: المزامنة لا تكتبه، فلا تُخفي «تغيّر الموعد».
                $table->timestamp('notified_start_at')->nullable();
                $table->timestamp('remote_updated_at')->nullable();
                $table->timestamp('deleted_at')->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'booking_id']);
                $table->index(['connection_id', 'status', 'start_at']);
                $table->index(['connection_id', 'client_id']);
            });
        }

        if (!Schema::hasTable('lumora_sync_state')) {
            Schema::create('lumora_sync_state', function (Blueprint $table) {
                $table->id();
                $table->foreignId('connection_id')->constrained('lumora_connections')->cascadeOnDelete();
                $table->string('branch_id', 64);
                $table->string('kind', 16);
                // ما تغيّر بعده لم يُقرأ بعد.
                $table->timestamp('since')->nullable();
                // الجولة الجارية: تكمل من الصفحة التي توقفت عندها.
                $table->text('cursor')->nullable();
                $table->timestamp('run_started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->string('last_error', 64)->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'branch_id', 'kind']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lumora_sync_state');
        Schema::dropIfExists('lumora_bookings');
        Schema::dropIfExists('lumora_clients');
    }
};
