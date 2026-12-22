<?php

namespace Tests\Feature\MobileApi;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\Chat;
use App\Models\Subscription;
use App\Services\Messaging\Channel;
use App\Services\Subscription\CampaignMessageLimit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * الاستهلاك وحدّ رسائل الشهر في تطبيق الجوال: صفحة الاستهلاك، ورفض
 * الإرسال عند الحدّ بشكل ردود التطبيق، وسبب فشل سجلّ الحملة.
 */
class MobileUsageTest extends MobileChannelsTestCase
{
    protected function planMetadata(): array
    {
        return array_merge(parent::planMetadata(), [
            'message_limit' => 3,
            'campaign_limit' => 10,
            'contacts_limit' => 1000,
            'team_limit' => 5,
            'canned_replies_limit' => -1,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200)]);
        Subscription::where('organization_id', $this->organization->id)->update(['start_date' => '2026-11-15 07:30:00']);
        $this->travelTo('2026-11-24 09:00:00');
        Cache::flush();
    }

    private function reachTheLimit(): void
    {
        $contact = $this->whatsappContact();

        for ($i = 0; $i < 3; $i++) {
            Chat::create([
                'organization_id' => $this->organization->id,
                'contact_id' => $contact->id,
                'wam_id' => 'wamid.' . Str::random(12),
                'type' => 'inbound',
                'status' => 'delivered',
                'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'مرحبا']]),
                'created_at' => now(),
            ]);
        }

        Cache::flush();
    }

    public function test_the_usage_screen(): void
    {
        $this->reachTheLimit();

        $data = $this->getJson('/api/v1/settings/usage')->assertOk()->json('data');

        $this->assertSame('Test Plan', $data['plan']['name']);
        $this->assertTrue($data['plan']['is_active']);
        // التواريخ بتوقيت المنشأة (الرياض).
        $this->assertSame('2026-11-15T10:30:00+03:00', $data['cycle']['start']);
        $this->assertSame('2026-12-15T10:30:00+03:00', $data['cycle']['end']);

        $limits = collect($data['limits'])->keyBy('key');
        $this->assertSame(['messages', 'campaigns', 'contacts', 'users', 'automated_replies'], array_column($data['limits'], 'key'));
        $this->assertSame(['key' => 'messages', 'period' => 'monthly', 'used' => 3, 'limit' => 3, 'remaining' => 0, 'resets_at' => '2026-12-15T10:30:00+03:00'], $limits['messages']);
        $this->assertSame('monthly', $limits['campaigns']['period']);
        $this->assertSame('total', $limits['contacts']['period']);
        $this->assertNull($limits['contacts']['resets_at']);
        // -1 في الباقة = بلا حدّ.
        $this->assertNull($limits['automated_replies']['limit']);
        $this->assertNull($limits['automated_replies']['remaining']);
    }

    /** كالويب: الاستهلاك للمالك والمدير. */
    public function test_an_agent_cannot_open_the_usage_screen(): void
    {
        $this->actAs($this->agent());

        $this->getJson('/api/v1/settings/usage')->assertForbidden()->assertJsonPath('statusCode', 403);

        $this->actAs($this->member('manager'));
        $this->getJson('/api/v1/settings/usage')->assertOk();
    }

    public function test_sending_is_refused_at_the_limit(): void
    {
        $this->telegramAccount();
        $contact = $this->channelContact(Channel::TELEGRAM);
        $this->reachTheLimit();

        $this->postJson('/api/v1/send-msg', ['contact_uuid' => $contact->uuid, 'type' => 'text', 'message' => 'أهلاً'])
            ->assertForbidden()
            ->assertJsonPath('statusCode', 403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'message_limit_reached');
        $this->postJson('/api/v1/send-template', ['contact_uuid' => $contact->uuid, 'template_uuid' => (string) Str::uuid()])->assertForbidden();
        $this->postJson('/api/v1/send-location', ['uuid' => $contact->uuid, 'latitude' => 24.7, 'longitude' => 46.6])->assertForbidden();

        Http::assertNothingSent();
    }

    /** اشتراك ينتهي قبل نهاية الشهر (تجربة مثلاً): لا موعد عودة لن يأتي. */
    public function test_the_refusal_promises_no_date_after_the_subscription_ends(): void
    {
        $this->telegramAccount();
        $contact = $this->channelContact(Channel::TELEGRAM);
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => '2026-11-30 07:30:00']);
        $this->reachTheLimit();

        $this->postJson('/api/v1/send-msg', ['contact_uuid' => $contact->uuid, 'type' => 'text', 'message' => 'أهلاً'])
            ->assertForbidden()
            ->assertJsonPath('code', 'message_limit_reached')
            ->assertJsonPath('message', __("You have reached this month's message limit. Upgrade your plan to keep sending."));

        // ولا موعد تصفير في صفحة الاستهلاك ونموذج الحملة: الاشتراك ينتهي قبله.
        $usage = $this->getJson('/api/v1/settings/usage')->assertOk()->json('data');
        $limits = collect($usage['limits'])->keyBy('key');
        // نهاية الشهر نفسها تبقى: هي مدى الشهر المعروض، لا وعد بعودة.
        $this->assertSame('2026-12-15T10:30:00+03:00', $usage['cycle']['end']);
        $this->assertNull($limits['messages']['resets_at']);
        $this->assertNull($limits['campaigns']['resets_at']);
        $this->assertNull($this->getJson('/api/v1/campaigns/options')->assertOk()->json('data.limits.resets_at'));
    }

    private function messagesResetAt(): ?string
    {
        return collect($this->getJson('/api/v1/settings/usage')->assertOk()->json('data.limits'))
            ->keyBy('key')['messages']['resets_at'];
    }

    /**
     * باقة شهرية: valid_until = الدفع + شهر بتوقيت UTC، والشهر يُحسب بالحساب
     * نفسه، فالتصفير لحظة التجديد بالضبط حتى بعد انتهاء التوقيت الصيفي في
     * القاهرة (11:00 لا 12:00).
     */
    public function test_a_monthly_plan_resets_at_valid_until_across_a_clock_change(): void
    {
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $this->organization->update(['metadata' => json_encode(array_merge($metadata, ['timezone' => 'Africa/Cairo']))]);
        Subscription::where('organization_id', $this->organization->id)->update([
            'start_date' => '2026-10-05 09:00:00',
            'valid_until' => date('Y-m-d H:i:s', strtotime('+1 month', strtotime('2026-10-05 09:00:00'))),
        ]);
        $this->travelTo('2026-10-20 09:00:00');

        $this->assertSame('2026-11-05T11:00:00+02:00', $this->messagesResetAt());
    }

    /**
     * دفعٌ بعد منتصف الليل بقليل في نيويورك: الاشتراك ينتهي 23:30 بعد انتهاء
     * التوقيت الصيفي، والتصفير معه في اللحظة نفسها لا 00:30 من الغد.
     */
    public function test_a_payment_just_after_midnight_resets_at_valid_until_across_a_clock_change(): void
    {
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $this->organization->update(['metadata' => json_encode(array_merge($metadata, ['timezone' => 'America/New_York']))]);
        Subscription::where('organization_id', $this->organization->id)->update([
            'start_date' => '2026-10-05 04:30:00',
            'valid_until' => date('Y-m-d H:i:s', strtotime('+1 month', strtotime('2026-10-05 04:30:00'))),
        ]);
        $this->travelTo('2026-10-20 12:00:00');

        $this->assertSame('2026-11-04T23:30:00-05:00', $this->messagesResetAt());
    }

    /** ينتهي الاشتراك في اللحظة التي يتصفّر فيها الشهر: الموعد قائم. */
    public function test_a_subscription_ending_exactly_at_the_reset_keeps_the_date(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => '2026-12-15 07:30:00']);

        $this->assertSame('2026-12-15T10:30:00+03:00', $this->messagesResetAt());
    }

    /**
     * ينتهي قبل التصفير بساعة ونصف في يوم التصفير نفسه: لا تاريخ. والقيمة
     * الخام (UTC) هي المقروءة: الـ accessor يزيدها ثلاث ساعات فتتجاوز الموعد.
     */
    public function test_a_subscription_ending_hours_before_the_reset_promises_no_date(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => '2026-12-15 06:00:00']);

        $this->assertNull($this->messagesResetAt());
    }

    /** اشتراك انتهى (داخل فرق الساعة نفسه): «غير فعّال» لا يجاوره موعد تصفير. */
    public function test_an_ended_subscription_promises_no_date(): void
    {
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $this->organization->update(['metadata' => json_encode(array_merge($metadata, ['timezone' => 'Africa/Cairo']))]);
        Subscription::where('organization_id', $this->organization->id)->update([
            'start_date' => '2026-10-05 09:00:00',
            'valid_until' => '2026-11-05 09:00:00',
        ]);
        $this->travelTo('2026-11-05 09:30:00');

        $this->assertNull($this->messagesResetAt());
    }

    /** 20:00 UTC هي 23:00 من اليوم السابق للتصفير في الرياض: لا تاريخ. */
    public function test_a_subscription_ending_the_day_before_the_reset_promises_no_date(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => '2026-12-14 20:00:00']);

        $this->assertNull($this->messagesResetAt());
    }

    public function test_a_subscription_without_an_end_keeps_the_date(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => null]);

        $this->assertSame('2026-12-15T10:30:00+03:00', $this->messagesResetAt());
    }

    public function test_sending_works_below_the_limit(): void
    {
        $this->telegramAccount();
        $contact = $this->channelContact(Channel::TELEGRAM);

        $this->postJson('/api/v1/send-msg', ['contact_uuid' => $contact->uuid, 'type' => 'text', 'message' => 'أهلاً'])
            ->assertOk()
            ->assertJsonPath('data.channel', 'telegram');
    }

    public function test_a_campaign_bigger_than_the_remaining_messages_is_refused(): void
    {
        $this->telegramAccount();
        $this->channelContact(Channel::TELEGRAM);
        $this->channelContact(Channel::TELEGRAM);
        $contact = $this->whatsappContact();
        Chat::create([
            'organization_id' => $this->organization->id, 'contact_id' => $contact->id, 'wam_id' => 'wamid.x1',
            'type' => 'inbound', 'status' => 'delivered', 'metadata' => '{}', 'created_at' => now(),
        ]);
        Cache::flush();

        // المتبقّي 2، والحملة لاثنين: تُقبل.
        $this->postJson('/api/v1/campaigns', [
            'name' => 'تيليجرام', 'channel' => 'telegram', 'message_text' => 'عرض', 'contacts' => 'all', 'skip_schedule' => true,
        ])->assertOk();

        $this->channelContact(Channel::TELEGRAM);

        // ثلاثة والمتبقّي 2: تُرفض.
        $this->postJson('/api/v1/campaigns', [
            'name' => 'تيليجرام 2', 'channel' => 'telegram', 'message_text' => 'عرض', 'contacts' => 'all', 'skip_schedule' => true,
        ])->assertStatus(400)->assertJsonStructure(['errors' => ['contacts']]);
    }

    public function test_options_show_this_months_campaigns_and_when_they_reset(): void
    {
        Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'شهر سابق',
            'channel' => 'telegram', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'status' => 'completed', 'scheduled_at' => '2026-11-01 07:00:00', 'created_by' => $this->owner->id,
            'created_at' => '2026-11-01 07:00:00',
        ]);
        Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'هذا الشهر',
            'channel' => 'telegram', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);

        $limits = $this->getJson('/api/v1/campaigns/options')->assertOk()->json('data.limits');

        $this->assertSame(['campaign_limit' => 10, 'used' => 1, 'remaining' => 9, 'period' => 'monthly', 'resets_at' => '2026-12-15T10:30:00+03:00'], $limits);
    }

    /** الحدود في نموذج الحملة تقرأ الاشتراك مرّة واحدة لعدّ الشهر وموعد تصفيره. */
    public function test_options_read_the_subscription_a_bounded_number_of_times(): void
    {
        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            if (preg_match('/\bfrom\W+subscriptions\W/i', $query->sql)) {
                $reads++;
            }
        });

        $this->getJson('/api/v1/campaigns/options')->assertOk();

        // مسارات الـ API بلا RequestLookupCache: featureLimit وisSubscriptionActive
        // وغيرهما يقرأ كلٌّ منها بنفسه كما كان. الإضافة هنا قراءة واحدة لا اثنتان،
        // وقراءة واحدة لقنوات الباقة مهما كان عدد القنوات.
        $this->assertLessThanOrEqual(5, $reads);
    }

    /** «إعادة إرسال الفاشل» من التطبيق: أكبر من المتبقّي تُرفض، وفي حدوده تُقبل. */
    public function test_a_resend_bigger_than_the_remaining_messages_is_refused(): void
    {
        $this->telegramAccount();
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'تيليجرام',
            'channel' => 'telegram', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'message_payload' => json_encode(['text' => 'عرض', 'media' => null]),
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);
        foreach ([1, 2] as $i) {
            CampaignLog::create([
                'campaign_id' => $campaign->id,
                'contact_id' => $this->channelContact(Channel::TELEGRAM)->id,
                'status' => 'failed',
                'metadata' => CampaignMessageLimit::failureMetadata(),
            ]);
        }

        // المتبقّي 1 (حدّ 3، رسالتان هذا الشهر) والفاشل 2.
        $contact = $this->whatsappContact();
        foreach (['a', 'b'] as $suffix) {
            Chat::create([
                'organization_id' => $this->organization->id, 'contact_id' => $contact->id, 'wam_id' => 'wamid.r' . $suffix,
                'type' => 'inbound', 'status' => 'delivered', 'metadata' => '{}', 'created_at' => now(),
            ]);
        }
        Cache::flush();

        $this->postJson('/api/v1/campaigns/' . $campaign->uuid . '/resend-failed')
            ->assertStatus(422)
            ->assertJsonPath('statusCode', 422);
        $this->assertSame(2, CampaignLog::where('campaign_id', $campaign->id)->where('status', 'failed')->count());

        // الشهر التالي: الحدّ اتّسع.
        $this->travelTo('2026-12-15 08:00:00');
        Cache::flush();

        $this->postJson('/api/v1/campaigns/' . $campaign->uuid . '/resend-failed')
            ->assertOk()
            ->assertJsonPath('data.queued', 2);
    }

    public function test_a_log_closed_by_the_limit_explains_why(): void
    {
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'تيليجرام',
            'channel' => 'telegram', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'message_payload' => json_encode(['text' => 'عرض', 'media' => null]),
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);
        CampaignLog::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $this->channelContact(Channel::TELEGRAM)->id,
            'status' => 'failed',
            'metadata' => CampaignMessageLimit::failureMetadata(),
        ]);

        $error = $this->withHeader('Accept-Language', 'ar')
            ->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs')
            ->assertOk()
            ->json('data.items.0.error');

        $this->assertNull($error['code']);
        $this->assertSame(__(CampaignMessageLimit::EXPLANATION, [], 'ar'), $error['reason']);
    }
}
