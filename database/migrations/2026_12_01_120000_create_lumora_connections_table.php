<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ربط منشأة بحسابها في لامورا: ربط واحد لكل منشأة. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('lumora_connections')) {
            return;
        }

        Schema::create('lumora_connections', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 50)->unique();
            $table->unsignedBigInteger('organization_id')->unique();
            $table->string('client_id', 191);
            // مشفّر (cast: encrypted). TEXT لأن التشفير يطيل النص.
            $table->text('client_secret');
            $table->string('app_id', 64);
            $table->string('app_name', 191)->nullable();
            $table->json('scopes');
            $table->json('available_branches');
            $table->json('branches');
            $table->string('status', 32)->default('active');
            $table->string('last_error_code', 64)->nullable();
            // يزيد مع كل حفظ: يبطل الرموز والملفات المخزّنة قبله.
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('connected_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lumora_connections');
    }
};
