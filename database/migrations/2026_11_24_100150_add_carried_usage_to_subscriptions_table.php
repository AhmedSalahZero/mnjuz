<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ما استُهلك من الشهر الجاري حين يدفع التاجر والاشتراك ساري (ترقية،
     * إعادة شراء الباقة نفسها). الدفع يبدأ شهراً جديداً، وهذا يحمل إليه ما
     * سبق: {"anchor": start_date الجديد, "messages": n, "campaigns": n}.
     * يكتبه SubscriptionService::createBillingInvoice ويقرؤه PlanUsage::used.
     *
     * null للصفوف القائمة: لا شيء يُحمل، فيبقى سلوكها كما كان.
     *
     * قبل فهرس chats (100200) عمداً: بناؤه على الإنتاج دقائق (6.5 مليون
     * رسالة)، والكود الجديد يكتب هذا العمود في كل دفع، فلو تأخّر عنه لفشل
     * كل دفع طوال البناء.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->text('carried_usage')->nullable()->after('valid_until');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('carried_usage');
        });
    }
};
