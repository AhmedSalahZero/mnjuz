<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جهات الاتصال التي اختارها التاجر لحملة «جهات اتصال محددة».
 *
 * تُكتب مع الحملة في المعاملة نفسها، ويقرؤها CreateCampaignLogsJob عند
 * الإرسال (عبر CampaignAudienceService) فيُستبعد من انسحب بعد الحفظ.
 * المفتاح الفريد يمنع تكرار جهة في الحملة الواحدة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('campaign_contacts')) {
            return;
        }

        Schema::create('campaign_contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['campaign_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_contacts');
    }
};
