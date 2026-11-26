<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\RetryCampaignLogJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\ChannelAccount;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Subscription;
use App\Services\Email\MerchantSmtpTransportFactory;
use App\Services\Messaging\Channel;
use App\Services\Subscription\CampaignMessageLimit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeSmtpTransportFactory;

/**
 * الحملة وحدّ رسائل الشهر.
 *
 * حملةٌ أكبر من المتبقّي تُرفض عند إنشائها. وإن نفد الحدّ وهي تُرسل (رسائل
 * أخرى استهلكته) فالباقي يفشل بسبب واضح، لا يُعاد تلقائياً ولا يُنقل صاحبه
 * لمجموعة الفاشلين، ويُعاد يدوياً في الشهر التالي. البريد خارج الحدّ.
 */
class CampaignMessageLimitTest extends CampaignTestCase
{
    private const LIMIT = 5;

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $plan->update(['metadata' => json_encode(array_merge(json_decode($plan->metadata, true), ['message_limit' => self::LIMIT]))]);
    }

    /** رسائل هذا الشهر (وارد من العملاء). */
    private function usedThisMonth(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            Chat::create([
                'organization_id' => $this->organization->id,
                'contact_id' => $this->contact->id,
                'wam_id' => 'wamid.' . Str::random(12),
                'type' => 'inbound',
                'status' => 'delivered',
                'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'مرحبا']]),
                'created_at' => now(),
            ]);
        }

        Cache::flush();
    }

    private int $nextPhone = 1000;

    /** @return array<int, Contact> */
    private function customers(int $count): array
    {
        return array_map(fn ($i) => $this->customer('+96650000' . ($this->nextPhone++), 'عميل ' . $i), range(1, $count));
    }

    // ───────────────────── الإنشاء ─────────────────────

    public function test_a_campaign_bigger_than_the_remaining_messages_is_refused(): void
    {
        $this->usedThisMonth(3);
        $group = $this->group($this->customers(3));

        $this->createFromWeb($this->webForm($this->template(), (string) $group->uuid))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contacts' => __('This campaign goes to :count contacts, but only :remaining messages are left this month.', ['count' => 3, 'remaining' => 2])]);

        $this->assertSame(0, Campaign::count());
    }

    public function test_a_campaign_within_the_remaining_messages_is_created(): void
    {
        $this->usedThisMonth(2);
        $group = $this->group($this->customers(3));

        $this->createFromWeb($this->webForm($this->template(), (string) $group->uuid))->assertRedirect();

        $this->assertSame(1, Campaign::count());
    }

    public function test_selected_contacts_are_checked_too(): void
    {
        $this->usedThisMonth(4);
        $uuids = array_map(fn (Contact $contact) => (string) $contact->uuid, $this->customers(2));

        $this->createFromWeb($this->webForm($this->template(), '', [
            'contacts' => null,
            'audience' => 'contacts',
            'contact_uuids' => json_encode($uuids),
        ]))->assertStatus(422)->assertJsonValidationErrors(['contact_uuids']);
    }

    /** موعدٌ في شهر قادم يُقاس بحدّ ذلك الشهر كاملاً، لا بمتبقّي هذا. */
    public function test_a_campaign_scheduled_for_next_month_is_checked_against_the_full_limit(): void
    {
        $this->usedThisMonth(4);
        $group = $this->group($this->customers(3));

        $this->createFromWeb($this->webForm($this->template(), (string) $group->uuid, [
            'skip_schedule' => false,
            'time' => now()->addMonth()->addDay()->format('Y-m-d H:i'),
        ]))->assertRedirect();

        // وحملةٌ في شهر قادم لا مجدول فيه، أكبر من الحدّ كلّه، تُرفض.
        $big = $this->group($this->customers(6), 'كبيرة');
        $this->createFromWeb($this->webForm($this->template(), (string) $big->uuid, [
            'skip_schedule' => false,
            'time' => now()->addMonths(2)->addDay()->format('Y-m-d H:i'),
        ]))->assertStatus(422)->assertJsonValidationErrors(['contacts' => __('This campaign goes to :count contacts, but the plan allows :limit messages a month.', ['count' => 6, 'limit' => 5])]);
    }

    /** البريد يُرسل من SMTP التاجر ولا يُكتب في المحادثات: خارج حدّ الرسائل. */
    public function test_email_campaigns_ignore_the_message_limit(): void
    {
        $this->app->instance(MerchantSmtpTransportFactory::class, new FakeSmtpTransportFactory());
        ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => Channel::EMAIL, 'external_id' => 'org:' . $this->organization->id,
            'name' => 'متجر', 'username' => 'sales@shop.example',
            'credentials' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'sales@shop.example', 'password' => 'pw'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => $this->owner->id,
        ]);
        $this->usedThisMonth(self::LIMIT);
        $this->customer('+966500001111', 'نورة', ['email' => 'noura@example.com']);

        $this->createFromWeb([
            'name' => 'نشرة', 'channel' => 'email', 'subject' => 'عرض', 'message_text' => 'أهلاً',
            'contacts' => 'all', 'skip_schedule' => true,
        ])->assertRedirect();
    }

    // ───────────────────── أثناء الإرسال ─────────────────────

    public function test_logs_fail_with_a_clear_reason_when_the_limit_runs_out_mid_send(): void
    {
        $failedGroup = $this->group([], 'الفاشلون');
        $this->setRetrySettings(true, [1], (string) $failedGroup->uuid);
        $customers = $this->customers(2);
        $original = $this->group($customers, 'الأصلية');
        $campaign = $this->ongoingCampaign($this->template(), $customers);
        $this->usedThisMonth(self::LIMIT);
        Queue::fake([RetryCampaignLogJob::class]);

        $this->dispatcherTick();

        $this->assertSame([], $this->templatesSent());
        foreach (CampaignLog::where('campaign_id', $campaign->id)->get() as $log) {
            $this->assertSame('failed', $log->status);
            $this->assertTrue(CampaignMessageLimit::isLimitFailure($log->getRawOriginal('metadata')));
        }

        // لا إعادة تلقائية تنتظر، فالحملة تكتمل؛ ولا نقل لمجموعة الفاشلين.
        Queue::assertNotPushed(RetryCampaignLogJob::class);
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame(0, DB::table('contact_contact_group')->where('contact_group_id', $failedGroup->id)->count());
        $this->assertSame(2, DB::table('contact_contact_group')->where('contact_group_id', $original->id)->count());
    }

    /**
     * الباقي كلّه يفشل في دورة واحدة، لا رسالةً رسالة بإيقاع الدفعات: مع
     * «انتظار 60 دقيقة بين كل 10» كانت 25 رسالة تحتاج ساعتين، وقد يتصفّر
     * الحدّ قبلها فتُرسل على الشهر التالي.
     */
    public function test_the_whole_remainder_fails_in_one_tick_even_with_a_send_pause(): void
    {
        $metadata = json_decode((string) \App\Models\Organization::find($this->organization->id)->metadata, true) ?: [];
        $metadata['campaigns'] = ['send_pause_minutes' => 60];
        \App\Models\Organization::where('id', $this->organization->id)->update(['metadata' => json_encode($metadata)]);
        $campaign = $this->ongoingCampaign($this->template(), $this->customers(25));
        $this->usedThisMonth(self::LIMIT);

        $this->dispatcherTick();

        $this->assertSame(25, CampaignLog::where('campaign_id', $campaign->id)->where('status', 'failed')->count());
        $this->assertSame(0, CampaignLog::where('campaign_id', $campaign->id)->whereIn('status', ['pending', 'ongoing'])->count());
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame([], $this->templatesSent());
    }

    /** منشأة أخرى بلغت حدّها لا تُغلق حملات هذه. */
    public function test_another_organizations_limit_does_not_close_this_campaign(): void
    {
        $otherOwner = \App\Models\User::factory()->create(['role' => 'user']);
        $other = $this->makeOrganization($otherOwner);
        $otherPlan = Subscription::where('organization_id', $other->id)->first()->plan;
        $otherPlan->update(['metadata' => json_encode(array_merge(json_decode($otherPlan->metadata, true), ['message_limit' => 1]))]);
        Chat::create([
            'organization_id' => $other->id, 'contact_id' => 0, 'wam_id' => 'wamid.other', 'type' => 'inbound',
            'status' => 'delivered', 'metadata' => '{}', 'created_at' => now(),
        ]);
        // للمنشأة الأخرى حملة جارية أيضاً: إغلاقها لا يمتدّ إلى حملات هذه.
        $otherCampaign = $this->ongoingCampaign($this->template('other_offer'), [$this->customer('+966500009999', 'غريب', [], $other)], [
            'organization_id' => $other->id,
        ]);
        // أكبر من دفعة واحدة: يبقى منها معلّقٌ حين يصل الموزِّع إلى المنشأة الأخرى.
        $campaign = $this->ongoingCampaign($this->template(), $this->customers(15));
        Cache::flush();

        $this->dispatcherTick();

        $this->assertSame(0, CampaignLog::where('campaign_id', $campaign->id)->where('status', 'failed')->count());
        $this->assertGreaterThan(0, CampaignLog::where('campaign_id', $campaign->id)->where('status', 'pending')->count());
        $this->assertTrue(CampaignMessageLimit::isLimitFailure(CampaignLog::where('campaign_id', $otherCampaign->id)->first()->getRawOriginal('metadata')));
    }

    public function test_a_telegram_campaign_stops_at_the_limit_too(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
        $bot = ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => 'telegram', 'external_id' => 'bot-9',
            'credentials' => ['bot_token' => 'tok', 'webhook_updates' => 'callback_query'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => 0,
        ]);
        $salem = $this->customer('', 'سالم', ['channel' => 'telegram', 'channel_identifier' => '5551', 'channel_account_id' => $bot->id, 'phone' => null]);
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'تيليجرام',
            'channel' => 'telegram', 'channel_account_id' => $bot->id, 'template_id' => null, 'contact_group_id' => 0,
            'metadata' => '[]', 'message_payload' => json_encode(['text' => 'عرض', 'media' => null], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id, 'status' => 'ongoing', 'scheduled_at' => now(),
        ]);
        $log = CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $salem->id, 'status' => 'pending']);
        $this->usedThisMonth(self::LIMIT);

        $this->dispatcherTick();

        Http::assertNothingSent();
        $this->assertTrue(CampaignMessageLimit::isLimitFailure($log->fresh()->getRawOriginal('metadata')));
    }

    /**
     * سجلٌّ أغلقه الحدّ لا يُجدول له إعادة تلقائية من أيّ مُتّصل
     * (مهمّة الإرسال، بلاغ الـ webhook، السجلّات العالقة) — كالمنسحب.
     */
    public function test_a_limit_failure_is_never_retried_automatically(): void
    {
        $this->setRetrySettings(true, [1]);
        [$customer] = $this->customers(1);
        $campaign = $this->ongoingCampaign($this->template(), []);
        $log = CampaignLog::create([
            'campaign_id' => $campaign->id, 'contact_id' => $customer->id, 'status' => 'failed',
            'metadata' => CampaignMessageLimit::failureMetadata(),
        ]);
        Queue::fake([RetryCampaignLogJob::class]);

        $this->assertFalse(app(\App\Services\CampaignRetryService::class)->scheduleNextRetry($log));
        Queue::assertNotPushed(RetryCampaignLogJob::class);
    }

    /** إعادةٌ تلقائية موعدها بعد نفاد الحدّ: تُغلق بسببه ولا تُرسل. */
    public function test_a_scheduled_retry_stops_at_the_limit(): void
    {
        $this->setRetrySettings(true, [1]);
        [$customer] = $this->customers(1);
        $campaign = $this->ongoingCampaign($this->template(), []);
        $log = CampaignLog::create([
            'campaign_id' => $campaign->id, 'contact_id' => $customer->id, 'status' => 'failed',
            'metadata' => json_encode(['error' => ['message' => 'temporary', 'code' => 131000]]),
        ]);
        $this->usedThisMonth(self::LIMIT);

        (new RetryCampaignLogJob($this->organization->id, $log->id, 0))->handle();

        $this->assertSame([], $this->templatesSent());
        $this->assertTrue(CampaignMessageLimit::isLimitFailure($log->fresh()->getRawOriginal('metadata')));
        $this->assertSame('completed', $campaign->fresh()->status);
    }

    /** البريد يُرسل من SMTP التاجر: حدّ الرسائل لا يوقفه وهو يُرسل. */
    public function test_an_email_campaign_keeps_sending_at_the_limit(): void
    {
        $smtp = new FakeSmtpTransportFactory();
        $this->app->instance(MerchantSmtpTransportFactory::class, $smtp);
        $mailbox = ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => Channel::EMAIL, 'external_id' => 'org:' . $this->organization->id,
            'name' => 'متجر', 'username' => 'sales@shop.example',
            'credentials' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'sales@shop.example', 'password' => 'pw'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => $this->owner->id,
        ]);
        $noura = $this->customer('+966500002222', 'نورة', ['email' => 'noura@example.com']);
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'نشرة',
            'channel' => 'email', 'channel_account_id' => $mailbox->id, 'template_id' => null, 'contact_group_id' => 0,
            'metadata' => '[]', 'message_payload' => json_encode(['text' => 'أهلاً', 'media' => null, 'subject' => 'عرض'], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id, 'status' => 'ongoing', 'scheduled_at' => now(),
        ]);
        $log = CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $noura->id, 'status' => 'pending']);
        $this->usedThisMonth(self::LIMIT);

        $this->dispatcherTick();

        $this->assertCount(1, $smtp->sent());
        $this->assertSame('success', $log->fresh()->status);
    }

    /** الشهر التالي: «إعادة إرسال الفاشل» تعيدها فتُرسل. */
    public function test_limit_failures_are_resent_next_month(): void
    {
        $customers = $this->customers(2);
        $campaign = $this->ongoingCampaign($this->template(), $customers);
        $this->usedThisMonth(self::LIMIT);
        $this->dispatcherTick();
        $this->assertSame('completed', $campaign->fresh()->status);

        $this->travelTo(now()->addMonth()->addMinute());
        Cache::flush();

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/campaigns/' . $campaign->uuid . '/resend-failed')
            ->assertSessionHas('status.type', 'success');

        $this->dispatcherTick();

        $this->assertCount(2, $this->templatesSent());
    }

    /** إعادة إرسال أكبر من المتبقّي تُرفض كالإنشاء. */
    public function test_a_resend_bigger_than_the_remaining_messages_is_refused(): void
    {
        $customers = $this->customers(3);
        $campaign = $this->ongoingCampaign($this->template(), $customers);
        $this->usedThisMonth(self::LIMIT);
        $this->dispatcherTick();

        $this->travelTo(now()->addMonth()->addMinute());
        // الشهر الجديد: 3 رسائل مستهلكة، فالمتبقّي 2 والفاشل 3.
        $this->usedThisMonth(3);

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/campaigns/' . $campaign->uuid . '/resend-failed')
            ->assertSessionHas('status.type', 'error');

        $this->assertSame(3, CampaignLog::where('campaign_id', $campaign->id)->where('status', 'failed')->count());
    }

    // ─────────────── حملات قُبلت ولم تُرسل بعد ───────────────

    /**
     * حملة تُرسل الآن ببطء (فواصل الدفعات): ما لم يُرسل منها بعد يأخذ نصيبه
     * من الشهر. كانت تُقبل حملة ثانية على المتبقّي كلّه فيفشل نصفها.
     */
    public function test_an_ongoing_campaign_still_sending_takes_its_share_of_the_month(): void
    {
        $this->usedThisMonth(1);
        $sending = $this->ongoingCampaign($this->template(), $this->customers(2));
        // واحدة منهما تُرسل في هذه اللحظة (ongoing): لم تصر صفاً في المحادثات بعد.
        CampaignLog::where('campaign_id', $sending->id)->limit(1)->update(['status' => 'ongoing']);
        $group = $this->group($this->customers(3));

        // 5 − 1 مستهلكة − 2 تنتظر = 2، والحملة لثلاثة.
        $this->createFromWeb($this->webForm($this->template(), (string) $group->uuid))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contacts' => __('This campaign goes to :count contacts, but only :remaining messages are left this month after the campaigns already waiting to be sent.', ['count' => 3, 'remaining' => 2])]);

        $this->assertSame(1, Campaign::count());
    }

    /**
     * حملة «أرسل الآن» لا سجلّات لها حتى دقيقة المُجدول التالية
     * (CreateCampaignLogsJob): جمهورها هو نصيبها. حملتان متتاليتان كانتا
     * تُقبلان معاً.
     */
    public function test_a_campaign_that_has_not_started_yet_takes_its_share(): void
    {
        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(3), 'الأولى')->uuid))->assertRedirect();
        $this->assertSame(0, CampaignLog::count());

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(3), 'الثانية')->uuid))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contacts']);

        // واثنان يتّسعان.
        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(2), 'الثالثة')->uuid))->assertRedirect();
        $this->assertSame(2, Campaign::count());
    }

    /**
     * العدّ المخزَّن (دقيقة) دافئ أثناء الإرسال: الموزّع يسأل الحدّ كل خمس
     * ثوانٍ. الرسائل التي خرجت في الدقيقة الأخيرة تركت «الانتظار» ولم يرها
     * العدّ المخزَّن بعد، فلا تُعدّ في أيٍّ منهما. الفحص يعدّ من الجدول.
     */
    public function test_messages_sent_in_the_last_minute_are_counted(): void
    {
        $this->usedThisMonth(1);
        $this->assertSame(1, \App\Services\Subscription\PlanUsage::used($this->organization->id, 'message_limit'));

        // ثلاث رسائل بعد آخر عدّ، والعدّ المخزَّن ما زال 1.
        foreach (range(1, 3) as $i) {
            Chat::create([
                'organization_id' => $this->organization->id, 'contact_id' => $this->contact->id,
                'wam_id' => 'wamid.' . Str::random(12), 'type' => 'outbound', 'status' => 'sent',
                'metadata' => '{}', 'created_at' => now(),
            ]);
        }

        // 5 − 4 = 1، والحملة لاثنين.
        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(2))->uuid))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contacts']);
    }

    /**
     * حملةٌ «مجدولة» فات موعدها بأكثر من ساعة عالقة: المُجدول يلتقط كل دقيقة
     * ومهلة مهمّته ساعة. لا تُعدّ وإلّا أكلت من كل شهر إلى الأبد.
     */
    public function test_a_campaign_stuck_as_scheduled_takes_nothing(): void
    {
        $this->ongoingCampaign($this->template(), [], [
            'status' => 'scheduled',
            'contact_group_id' => $this->group($this->customers(3), 'عالقة')->id,
            'scheduled_at' => now()->subHours(2),
        ]);

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(5))->uuid))->assertRedirect();
    }

    /** وموعدٌ فات قبل دقائق ولم يلتقطه المُجدول بعد يُعدّ. */
    public function test_a_campaign_due_minutes_ago_still_takes_its_share(): void
    {
        $this->ongoingCampaign($this->template(), [], [
            'status' => 'scheduled',
            'contact_group_id' => $this->group($this->customers(3), 'تنتظر')->id,
            'scheduled_at' => now()->subMinutes(30),
        ]);

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(3))->uuid))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contacts']);
    }

    /** ما ينتظر في حملة جارية يُرسل الآن: لا يأخذ من شهر قادم. */
    public function test_an_ongoing_campaign_takes_nothing_from_a_later_month(): void
    {
        $this->ongoingCampaign($this->template(), $this->customers(3));

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(5), 'القادم')->uuid, [
            'skip_schedule' => false,
            'time' => now()->addMonth()->addDay()->format('Y-m-d H:i'),
        ]))->assertRedirect();
    }

    /** ما أُرسل محسوبٌ في المحادثات: لا يُعدّ مرّة ثانية مع الحملة. */
    public function test_messages_already_sent_by_a_campaign_count_once(): void
    {
        $campaign = $this->ongoingCampaign($this->template(), $this->customers(3));
        CampaignLog::where('campaign_id', $campaign->id)->limit(2)->update(['status' => 'success']);
        // الرسالتان المرسلتان صفّان في المحادثات.
        $this->usedThisMonth(2);

        // 5 − 2 مرسلة − 1 تنتظر = 2.
        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(2))->uuid))->assertRedirect();
    }

    /** البريد خارج الحدّ، والمحذوفة والمنتهية لا ترسل شيئاً بعد. */
    public function test_email_deleted_and_finished_campaigns_take_nothing(): void
    {
        $this->ongoingCampaign($this->template(), $this->customers(2), ['channel' => Channel::EMAIL]);
        $this->ongoingCampaign($this->template(), $this->customers(2), ['deleted_at' => now()]);
        $this->ongoingCampaign($this->template(), $this->customers(2), ['status' => 'completed']);
        Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'بريد مجدول',
            'channel' => Channel::EMAIL, 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'status' => 'scheduled', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(5))->uuid))->assertRedirect();
    }

    /** حملة مجدولة في الشهر القادم لا تأخذ من هذا الشهر. */
    public function test_a_campaign_scheduled_next_month_takes_nothing_from_this_month(): void
    {
        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(3), 'القادم')->uuid, [
            'skip_schedule' => false,
            'time' => now()->addMonth()->addDay()->format('Y-m-d H:i'),
        ]))->assertRedirect();

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(5), 'الآن')->uuid))->assertRedirect();
    }

    /** حملةٌ مجدولة في هذا الشهر لا تأخذ من حدّ الشهر القادم. */
    public function test_a_campaign_scheduled_this_month_takes_nothing_from_next_month(): void
    {
        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(3), 'هذا الشهر')->uuid, [
            'skip_schedule' => false,
            'time' => now()->addDay()->format('Y-m-d H:i'),
        ]))->assertRedirect();

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(5), 'القادم')->uuid, [
            'skip_schedule' => false,
            'time' => now()->addMonth()->addDay()->format('Y-m-d H:i'),
        ]))->assertRedirect();
    }

    /** حملتان في الشهر القادم نفسه تتقاسمان حدّه. */
    public function test_campaigns_scheduled_in_the_same_later_month_share_it(): void
    {
        $later = ['skip_schedule' => false, 'time' => now()->addMonth()->addDay()->format('Y-m-d H:i')];

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(3), 'أ')->uuid, $later))->assertRedirect();

        $this->createFromWeb($this->webForm($this->template(), (string) $this->group($this->customers(3), 'ب')->uuid, $later))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contacts' => __('This campaign goes to :count contacts, but only :remaining messages are left in the month it is scheduled for, after the campaigns already scheduled in it.', ['count' => 3, 'remaining' => 2])]);
    }

    /** «إعادة إرسال الفاشل» تُقاس بما يبقى بعد الحملات التي تنتظر أيضاً. */
    public function test_a_resend_counts_the_campaigns_waiting_to_send(): void
    {
        $failed = $this->ongoingCampaign($this->template(), $this->customers(2), ['status' => 'completed']);
        CampaignLog::where('campaign_id', $failed->id)->update(['status' => 'failed']);
        $this->ongoingCampaign($this->template(), $this->customers(2));
        $this->usedThisMonth(2);

        // 5 − 2 − 2 تنتظر = 1، والفاشل 2.
        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->post('/campaigns/' . $failed->uuid . '/resend-failed')
            ->assertSessionHas('status.type', 'error')
            ->assertSessionHas('status.message', __('Resending goes to :count contacts, but only :remaining messages are left this month after the campaigns already waiting to be sent.', ['count' => 2, 'remaining' => 1]));

        $this->assertSame(2, CampaignLog::where('campaign_id', $failed->id)->where('status', 'failed')->count());
    }
}
