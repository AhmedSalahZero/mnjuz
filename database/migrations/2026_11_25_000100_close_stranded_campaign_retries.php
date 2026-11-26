<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;

return new class extends Migration
{
    /**
     * تنظيفٌ لمرّة واحدة عند الرفع: حملاتٌ «جارية» إلى الأبد تنتظر إعادةً
     * تلقائية لن تأتي. علقت قبل إصلاح ترقيم المحاولات في RetryCampaignLogJob
     * («إعادة إرسال الفاشل» اليدوية كانت تأخذ رقم الإعادة التلقائية فتتوقّف
     * هذه بلا إرسال ولا جدولة).
     *
     * campaigns:close-stranded-retries يُكمل ما لا نشاط فيه منذ أكثر من
     * (أطول فترة إعادة يسمح بها الإعداد + يوم)، ولا يمسّ الرسائل الفاشلة: تبقى
     * في «إعادة إرسال الفاشل» اليدوية. في الإنتاج يوم 25/11/2026: 15 حملة من
     * 18 جارية (1,823 رسالة فاشلة)، أقدمها من يوليو. ويسجّل معرّفاتها في السجلّ.
     *
     * بعد 2026_11_24_100100_keep_campaigns_created_at_on_update: حفظ الحملة لا
     * يكتب created_at، فلا تُعدّ الحملة المكتملة في حدّ حملات هذا الشهر.
     */
    public function up(): void
    {
        Artisan::call('campaigns:close-stranded-retries');
    }

    /** لا رجوع: «جارية» بلا شيء يُرسل ولا إعادة تنتظر ليست حالةً تُستعاد. */
    public function down(): void
    {
    }
};
