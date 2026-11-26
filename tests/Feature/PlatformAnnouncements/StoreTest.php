<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Jobs\DispatchPlatformAnnouncementJob;
use App\Models\PlatformAnnouncement;
use Illuminate\Support\Facades\Bus;

/**
 * حفظ الرسالة وإطلاقها: قناة واحدة، عنوان ونصّ فقط، وجمهور يصله أحد.
 */
class StoreTest extends PlatformAnnouncementTestCase
{
    private function store(array $overrides = [])
    {
        return $this->asAdmin()->postJson('/admin/announcements', $this->payload($overrides));
    }

    public function test_it_saves_the_announcement_and_queues_the_fan_out(): void
    {
        Bus::fake();
        $plan = $this->plan('Pro');
        $this->organization(['subscription' => ['plan' => $plan, 'valid_until' => now()->addDay()]]);

        $response = $this->asAdmin()->post('/admin/announcements', $this->payload([
            'audience' => 'plans',
            'plan_uuids' => [$plan->uuid],
        ]));

        $announcement = PlatformAnnouncement::sole();
        $response->assertRedirect('/admin/announcements/' . $announcement->uuid);
        $this->assertSame('in_app', $announcement->channel);
        $this->assertSame('Update the app', $announcement->title);
        $this->assertSame("Please update the mobile app.\nThe old version stops on Friday.", $announcement->body);
        $this->assertSame(['type' => 'plans', 'plan_ids' => [$plan->id], 'plan_names' => ['Pro'], 'organization_ids' => []], $announcement->audience);
        $this->assertSame('queued', $announcement->status);
        $this->assertSame((int) $this->admin->id, (int) $announcement->created_by);

        Bus::assertDispatched(DispatchPlatformAnnouncementJob::class, fn ($job) => $job->announcementId === $announcement->id && $job->queue === 'default');
    }

    public function test_custom_accepts_a_json_list_and_stores_ids(): void
    {
        Bus::fake();
        [$first] = $this->organization();
        [$second] = $this->organization();

        $this->store(['audience' => 'custom', 'organization_uuids' => json_encode([$first->uuid, $second->uuid, $first->uuid])])->assertRedirect();

        $this->assertSame([$first->id, $second->id], PlatformAnnouncement::sole()->audience['organization_ids']);
    }

    public function test_the_same_request_key_twice_keeps_one_announcement(): void
    {
        Bus::fake();
        $this->organization();
        $payload = $this->payload();

        $first = $this->asAdmin()->postJson('/admin/announcements', $payload);
        $second = $this->asAdmin()->postJson('/admin/announcements', $payload);

        $announcement = PlatformAnnouncement::sole();
        $this->assertSame($first->headers->get('Location'), $second->headers->get('Location'));
        Bus::assertDispatched(DispatchPlatformAnnouncementJob::class, fn ($job) => $job->announcementId === $announcement->id);
        Bus::assertNotDispatched(DispatchPlatformAnnouncementJob::class, fn ($job) => $job->announcementId !== $announcement->id);
    }

    /**
     * حُفظت ثم سقط الإطلاق (الطابور غير متاح): تُحذف ويظهر الخطأ. لا تبقى
     * «بانتظار الإرسال» إلى الأبد إن حدّث الأدمن الصفحة بدل أن يعيد الضغط.
     */
    public function test_a_failed_dispatch_leaves_no_announcement_behind(): void
    {
        $this->organization();
        Bus::shouldReceive('dispatch')->andThrow(new \RuntimeException('Connection refused [tcp://127.0.0.1:6379]'));

        $this->asAdmin()->postJson('/admin/announcements', $this->payload())->assertStatus(500);

        $this->assertSame(0, PlatformAnnouncement::count());
    }

    /** ضغطة ثانية والأولى ما زالت في الطابور: تعود الأولى، ولا توزيع ثانٍ. */
    public function test_a_resubmit_of_a_queued_announcement_does_not_dispatch_again(): void
    {
        Bus::fake();
        $this->organization();
        $payload = $this->payload();
        $this->asAdmin()->postJson('/admin/announcements', $payload);
        Bus::fake();

        $this->asAdmin()->postJson('/admin/announcements', $payload)->assertRedirect();

        Bus::assertNotDispatched(DispatchPlatformAnnouncementJob::class);
        $this->assertSame(1, PlatformAnnouncement::count());
    }

    public function test_a_resubmit_does_not_dispatch_an_announcement_that_already_started(): void
    {
        Bus::fake();
        $this->organization();
        $payload = $this->payload();
        $this->asAdmin()->postJson('/admin/announcements', $payload);
        PlatformAnnouncement::sole()->update(['status' => 'sending', 'started_at' => now()]);
        Bus::fake();

        $this->asAdmin()->postJson('/admin/announcements', $payload)->assertRedirect();

        Bus::assertNotDispatched(DispatchPlatformAnnouncementJob::class);
    }

    /**
     * رجع الأدمن بزرّ «السابق» فاستعاد المتصفّح النموذج بمفتاحه القديم، وكتب
     * رسالة أخرى: تُرفض بسبب ظاهر، لا تُستبدل بالأولى في صمت.
     */
    public function test_the_same_key_with_different_content_is_refused(): void
    {
        Bus::fake();
        $this->enableSmtp();
        $this->organization();
        $payload = $this->payload();
        $this->asAdmin()->postJson('/admin/announcements', $payload);

        foreach ([['title' => 'Another message'], ['body' => 'Another body'], ['audience' => 'active'], ['channel' => 'email']] as $change) {
            $this->asAdmin()->postJson('/admin/announcements', $change + $payload)
                ->assertStatus(422)->assertJsonValidationErrors('request_key');
        }
        $this->assertSame(1, PlatformAnnouncement::count());
    }

    /** الجمهور نفسه نوعاً، بباقات أخرى أو منشآت أخرى: رسالة أخرى. */
    public function test_the_same_key_with_other_plans_or_organizations_is_refused(): void
    {
        Bus::fake();
        $pro = $this->plan('Pro');
        $basic = $this->plan('Basic');
        [$first] = $this->organization(['subscription' => ['plan' => $pro, 'valid_until' => now()->addDay()]]);
        [$second] = $this->organization(['subscription' => ['plan' => $basic, 'valid_until' => now()->addDay()]]);

        $plans = $this->payload(['audience' => 'plans', 'plan_uuids' => [$pro->uuid]]);
        $this->asAdmin()->postJson('/admin/announcements', $plans);
        $this->asAdmin()->postJson('/admin/announcements', ['plan_uuids' => [$basic->uuid]] + $plans)
            ->assertStatus(422)->assertJsonValidationErrors('request_key');

        $custom = $this->payload(['audience' => 'custom', 'organization_uuids' => [$first->uuid]]);
        $this->asAdmin()->postJson('/admin/announcements', $custom);
        $this->asAdmin()->postJson('/admin/announcements', ['organization_uuids' => [$second->uuid]] + $custom)
            ->assertStatus(422)->assertJsonValidationErrors('request_key');

        $this->assertSame(2, PlatformAnnouncement::count());
    }

    /**
     * ضغطتان في اللحظة نفسها: الثانية لم ترَ الأولى عند الفحص، فاصطدمت بالمفتاح
     * الفريد عند الإدخال. تُعاد الأولى، ولا رسالة ثانية ولا خطأ.
     */
    public function test_a_concurrent_submit_with_the_same_key_returns_the_first(): void
    {
        Bus::fake();
        $this->organization();
        $payload = $this->payload();
        $raced = false;
        PlatformAnnouncement::creating(function () use (&$raced, $payload) {
            if ($raced) {
                return;
            }
            $raced = true;
            // الطلب الآخر بالمحتوى نفسه، أُدخل والفحص قد مضى؛ وقد بدأ توزيعه.
            \Illuminate\Support\Facades\DB::table('platform_announcements')->insert([
                'uuid' => (string) \Illuminate\Support\Str::uuid(), 'channel' => $payload['channel'], 'title' => $payload['title'], 'body' => $payload['body'],
                'audience' => json_encode(['type' => 'all', 'plan_ids' => [], 'plan_names' => [], 'organization_ids' => []]),
                'status' => 'sending', 'started_at' => now(), 'request_key' => $payload['request_key'],
                'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $response = $this->asAdmin()->postJson('/admin/announcements', $payload);

        $first = PlatformAnnouncement::sole();
        $this->assertSame('sending', $first->status);
        $response->assertRedirect('/admin/announcements/' . $first->uuid);
        Bus::assertNotDispatched(DispatchPlatformAnnouncementJob::class);
    }

    public function test_a_deleted_plan_cannot_be_chosen(): void
    {
        Bus::fake();
        $plan = $this->plan('Old');
        $this->organization(['subscription' => ['plan' => $plan, 'valid_until' => now()->addDay()]]);
        $plan->update(['status' => 'deleted']);

        $this->store(['audience' => 'plans', 'plan_uuids' => [$plan->uuid]])->assertStatus(422)->assertJsonValidationErrors('plan_uuids');
        $this->assertSame(0, PlatformAnnouncement::count());
    }

    public function test_an_image_field_is_ignored(): void
    {
        Bus::fake();
        $this->organization();

        $this->store(['image' => 'https://example.com/x.png'])->assertRedirect();

        $this->assertArrayNotHasKey('image', PlatformAnnouncement::sole()->getAttributes());
    }

    public function test_required_fields_and_limits(): void
    {
        Bus::fake();
        $this->organization();

        $this->store(['channel' => null])->assertStatus(422)->assertJsonValidationErrors('channel');
        $this->store(['channel' => 'whatsapp'])->assertStatus(422)->assertJsonValidationErrors('channel');
        $this->store(['title' => ''])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->store(['body' => ''])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->store(['title' => str_repeat('a', 151)])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->store(['body' => str_repeat('a', 5001)])->assertStatus(422)->assertJsonValidationErrors('body');
        // سطر جديد في العنوان يصير ترويسة في البريد.
        $this->store(['title' => "Hi\nBcc: x@y.z"])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->store(['request_key' => 'nope'])->assertStatus(422)->assertJsonValidationErrors('request_key');

        $this->store(['title' => str_repeat('a', 150), 'body' => str_repeat('a', 5000)])->assertRedirect();
        $this->assertSame(1, PlatformAnnouncement::count());
    }

    public function test_push_has_shorter_limits(): void
    {
        Bus::fake();
        $this->enablePush();
        [$organization, $owner] = $this->organization();
        $this->deviceToken($owner);
        $this->signInToApp($owner, $organization);

        $this->store(['channel' => 'push', 'title' => str_repeat('a', 101)])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->store(['channel' => 'push', 'body' => str_repeat('a', 501)])->assertStatus(422)->assertJsonValidationErrors('body');
        $this->store(['channel' => 'push', 'title' => str_repeat('a', 100), 'body' => str_repeat('a', 500)])->assertRedirect();
    }

    public function test_a_channel_that_is_not_ready_is_refused(): void
    {
        Bus::fake();
        $this->organization();
        $this->enableSmtp(false);
        $this->enablePush(false);

        $this->store(['channel' => 'email'])->assertStatus(422)->assertJsonValidationErrors('channel');
        $this->store(['channel' => 'push'])->assertStatus(422)->assertJsonValidationErrors('channel');
        $this->assertSame(0, PlatformAnnouncement::count());
    }

    public function test_an_audience_nobody_can_receive_is_refused(): void
    {
        Bus::fake();
        $this->enablePush();
        $this->organization();                       // مالك بلا جهاز
        $this->organization(['owner' => false]);     // بلا مالك

        $this->store(['channel' => 'push'])->assertStatus(422)->assertJsonValidationErrors('audience');
        $this->store(['audience' => 'trial'])->assertStatus(422)->assertJsonValidationErrors('audience');
        $this->assertSame(0, PlatformAnnouncement::count());
    }
}
