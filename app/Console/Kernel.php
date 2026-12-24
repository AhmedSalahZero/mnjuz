<?php

namespace App\Console;

use App\Jobs\CreateCampaignLogsJob;
use App\Jobs\ProcessCampaignMessagesJob;
use App\Models\CampaignLog;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {

        // القطع المتروكة تُحذف يومياً: من يُغلق صفحته في منتصف الرفع يترك
        // قطعاً لا شيء يحذفها، فتتراكم حتى يمتلئ القرص — وامتلاؤه يُسقط
        // النظام كلّه لا الرفع وحده.
        $schedule->call(fn () => \App\Services\Chat\ChunkedUploadService::pruneStale())
            ->dailyAt('03:20')
            ->name('prune-chunked-uploads')
            ->withoutOverlapping();

        // ملفات استيراد المحادثات المنتهية وتقارير أخطائها.
        $schedule->command('chat-imports:prune')
            ->dailyAt('03:35')
            ->withoutOverlapping();

        $schedule->job(new CreateCampaignLogsJob(), 'campaign-logs')
            ->everyMinute()
            ->withoutOverlapping();

        // الموظف الذي انهار تبويبه أو انقطعت شبكته لا يرسل «غادرتُ»: المنظّف
        // يحذف العملاء المنقطعين ويُبثّ للمدير «غير متصل». كل ثلاثين ثانية كي
        // لا يتأخّر ذلك عن دقيقتين.
        $schedule->call(fn () => \App\Services\AgentPresence::sweep())
            ->everyThirtySeconds()
            ->name('agent-presence-sweep')
            ->withoutOverlapping();

        // الرصيد المشحون قبل انتهاء الاشتراك لا يستهلكه شيء: الخصم يجري لحظة
        // الدفع فقط وبشرط أن يكون منتهياً وقتها.
        //
        // كل دقيقة لا كل ساعة: المنشأة مقفلة من نهاية اشتراكها إلى أن يعمل
        // هذا الأمر. وتجديد الساعة 16:00:01 ينتهي بعد شهر 16:00:01، فكان أمر
        // 16:00:00 يسبقه بثانية وتبقى المنشأة مقفلة ساعة كاملة.
        //
        // القفل عشر دقائق: لو قُتلت العملية لا يتوقّف التجديد يوماً كاملاً.
        $schedule->command('subscriptions:renew-from-credits')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->runInBackground();

        // توكن تيك توك يعيش يوماً واحداً، و refresh token يموت بعد ثلاثين
        // يوماً من الخمول. كل ساعة مع هامش ساعتين في الأمر نفسه: يكفي
        // لتجديد كل توكن قبل انتهائه ولو تعثّرت دورة، ولا يُثقل شيئاً —
        // الاستعلام على فهرس (status, token_expires_at) ويُرجع لا شيء غالباً.
        $schedule->command('channels:refresh-tokens')
            ->hourly()
            ->withoutOverlapping()
            ->runInBackground();

        // المحادثة المباشرة: زوّار بلا رسائل وملفات مؤقّتة. يومياً في وقت هادئ.
        $schedule->command('webchat:prune')
            ->dailyAt('04:40')
            ->withoutOverlapping()
            ->runInBackground();

        // نسخة لامورا المحلية: ما فات الأحداث، والأحداث المعلقة.
        $schedule->command('lumora:sync')
            ->everyThirtyMinutes()
            ->withoutOverlapping(60)
            ->runInBackground();

        // قواعد لامورا: رسائل حان موعدها (التقييم بعد الزيارة وغيره).
        $schedule->command('lumora:automations')
            ->everyMinute()
            ->withoutOverlapping(5);

        // قواعد سلة: رسائل حان موعدها، والأحداث المعلقة، ورموز تقترب من نهايتها.
        $schedule->command('salla:automations')
            ->everyMinute()
            ->withoutOverlapping(5);
        $schedule->command('salla:events')
            ->everyTenMinutes()
            ->withoutOverlapping(30)
            ->runInBackground();
        $schedule->command('salla:refresh-tokens')
            ->dailyAt('05:10')
            ->withoutOverlapping()
            ->runInBackground();

        // الصورة عند Meta لا تنتهي — الذي ينتهي هو **الرابط الموقَّع** الذي
        // نخزّنه (`oe=` بعد نحو ثلاثين يوماً)، فيردّ CDN واتساب 403 والصورة
        // سليمة في مكانها. والمزامنة تُجدّد الإذن لا الصورة.
        //
        // يومياً في وقت هادئ: نداء أو اثنان لكل منشأة مربوطة — لا يُذكر
        // مقابل ١٣٥ قالباً معاينته مكسورة اليوم على الإنتاج.
        $schedule->command('templates:sync')
            ->dailyAt('04:10')
            ->withoutOverlapping()
            ->runInBackground();

        $campaignSendInterval = max(1, (int) config('campaigns.send_interval_seconds', 5));
        $overlapSeconds = max(1, $campaignSendInterval - 1);

        $campaignMessageSchedule = $schedule->job(new ProcessCampaignMessagesJob(), 'campaign-messages');

        if ($campaignSendInterval === 5) {
            $campaignMessageSchedule->everyFiveSeconds();
        } elseif ($campaignSendInterval === 10) {
            $campaignMessageSchedule->everyTenSeconds();
        } elseif ($campaignSendInterval === 30) {
            $campaignMessageSchedule->everyThirtySeconds();
        } else {
            $campaignMessageSchedule->cron("*/{$campaignSendInterval} * * * * *");
        }

        $campaignMessageSchedule->withoutOverlapping($overlapSeconds);

        /*$schedule->command('queue:work --queue=campaign-messages,campaign-logs --stop-when-empty')
            ->everyMinute()
            ->withoutOverlapping();*/
        
        // Monitor queue health
        // $schedule->command('queue:restart')
        //     ->hourly()
        //     ->evenInMaintenanceMode();
        
        // Clean failed jobs table
        $schedule->command('queue:prune-failed --hours=24')
            ->daily()
            ->evenInMaintenanceMode();

        $schedule->command('queue:prune-batches --hours=48 --unfinished=72')
            ->daily();

        // سجلّ النشاط يُحفظ سبعة أيام ثم يُحذف — والصفحة تُعلن ذلك للمستخدم.
        $schedule->command('activity:prune')
            ->dailyAt('03:30')
            ->withoutOverlapping();

        // رموز الوصول المُبطَلة تبقى شهراً لتُفسّر سبب الخروج لتطبيق الجوال،
        // ثم تُحذف. من يعود بعد الشهر يصله 401 عاماً — وهو صحيح على أي حال.
        $schedule->command('sanctum:prune-expired --hours=720')
            ->dailyAt('03:45')
            ->withoutOverlapping();
        
        // $schedule->command('model:prune', [
        //     '--model' => [CampaignLog::class],
        // ])->daily();
		
		// logger('inside schedule');

        // Monitor queue size
        //$schedule->command('monitor:queue-size')->everyFiveMinutes();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
