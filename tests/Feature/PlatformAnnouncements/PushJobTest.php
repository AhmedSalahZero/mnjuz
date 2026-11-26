<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Jobs\SendPlatformAnnouncementPushJob;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Models\User;
use App\Services\Firebase\FcmNotification;

/**
 * إشعار الجوال: لكل جهاز من أجهزة المالك، وبيانات نصّية كلها (FCM يرفض
 * غير النصّ). يكفي أن يصل جهاز واحد. وإعادة التشغيل لا ترسل ثانية.
 */
class PushJobTest extends PlatformAnnouncementTestCase
{
    private PlatformAnnouncement $announcement;

    /** @var array<int, array{title: string, body: string, token: string, data: array}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->announcement = PlatformAnnouncement::create([
            'channel' => 'push',
            'title' => 'Update the app',
            'body' => 'Version 2 is out.',
            'audience' => ['type' => 'all'],
            'status' => 'sending',
            'created_by' => $this->admin->id,
        ])->fresh();
    }

    /** @param  array<string, array>  $results  نتيجة send() لكل رمز (الافتراضي نجاح) */
    private function fakeFcm(bool $configured = true, array $results = []): void
    {
        $test = $this;
        $this->app->instance(FcmNotification::class, new class($test, $configured, $results) extends FcmNotification {
            public function __construct(private $test, private bool $configured, private array $results)
            {
            }

            public function isConfigured(): bool
            {
                return $this->configured;
            }

            public function send(string $title, string $body, string $fcmToken, array $additionalData = []): array
            {
                $this->test->recordPush(compact('title', 'body', 'fcmToken', 'additionalData'));
                if (($this->results[$fcmToken] ?? null) instanceof \Throwable) {
                    throw $this->results[$fcmToken];
                }

                return $this->results[$fcmToken] ?? ['status' => true];
            }
        });
    }

    public function recordPush(array $push): void
    {
        $this->sent[] = $push;
    }

    private function pendingOwner(array $tokens): User
    {
        $owner = User::factory()->create(['role' => 'user']);
        foreach ($tokens as $token) {
            $this->deviceToken($owner, $token);
        }
        [$organization] = $this->organization(['owner' => $owner]);
        $this->signInToApp($owner, $organization);
        PlatformAnnouncementRecipient::create([
            'announcement_id' => $this->announcement->id,
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'status' => 'pending',
        ]);

        return $owner;
    }

    private function row(User $owner): PlatformAnnouncementRecipient
    {
        return PlatformAnnouncementRecipient::where('user_id', $owner->id)->sole();
    }

    private function handle(array $userIds): void
    {
        app()->call([new SendPlatformAnnouncementPushJob($this->announcement->id, $userIds), 'handle']);
    }

    public function test_every_device_gets_the_push_with_string_data(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner(['phone-a', 'phone-b']);

        $this->handle([$owner->id]);

        $this->assertSame(['phone-a', 'phone-b'], collect($this->sent)->pluck('fcmToken')->sort()->values()->all());
        $push = $this->sent[0];
        $this->assertSame('Update the app', $push['title']);
        $this->assertSame('Version 2 is out.', $push['body']);
        $this->assertSame('platform_announcement', $push['additionalData']['type']);
        $this->assertSame($this->announcement->uuid, $push['additionalData']['announcementUuid']);
        $this->assertSame('', $push['additionalData']['chatId']);
        foreach ($push['additionalData'] as $key => $value) {
            $this->assertIsString($value, "data.{$key} is not a string");
        }

        $row = $this->row($owner);
        $this->assertSame('sent', $row->status);
        $this->assertNotNull($row->sent_at);
    }

    /**
     * MOBILE_MESSAGE_TYPES.md: organizationId في كل إشعار ولا يكون فارغاً،
     * والتطبيق يقرؤه عند الضغط. منشأة من منشآت المالك في هذه الرسالة.
     */
    public function test_the_push_carries_the_organization_open_in_the_app(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner(['phone-a']);
        [$second] = $this->organization(['owner' => $owner]);
        PlatformAnnouncementRecipient::create(['announcement_id' => $this->announcement->id, 'organization_id' => $second->id, 'user_id' => $owner->id, 'status' => 'pending']);
        $this->signInToApp($owner, $second);

        $this->handle([$owner->id]);

        $this->assertCount(1, $this->sent);
        $this->assertSame((string) $second->id, $this->sent[0]['additionalData']['organizationId']);
    }

    /** المنشأة المفتوحة في التطبيق ليست في هذه الرسالة: أوّل منشآته فيها. */
    public function test_otherwise_the_push_carries_the_owners_first_organization_in_the_message(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner(['phone-a']);
        [$second] = $this->organization(['owner' => $owner]);
        PlatformAnnouncementRecipient::create(['announcement_id' => $this->announcement->id, 'organization_id' => $second->id, 'user_id' => $owner->id, 'status' => 'pending']);
        [$notInMessage] = $this->organization(['owner' => $owner]);
        $this->signInToApp($owner, $notInMessage);
        $first = PlatformAnnouncementRecipient::where('user_id', $owner->id)->min('organization_id');

        $this->handle([$owner->id]);

        $this->assertSame((string) $first, $this->sent[0]['additionalData']['organizationId']);
    }

    /** MOBILE_MESSAGE_TYPES.md §8: هذه المفاتيح في كل إشعار، وقد تكون فارغة. */
    public function test_the_push_keeps_every_documented_data_key(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner(['phone-a']);

        $this->handle([$owner->id]);

        $data = $this->sent[0]['additionalData'];
        foreach (['contactFullName', 'phone', 'chatId', 'organizationId', 'createdAt', 'userId'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }
        $this->assertSame('', $data['contactFullName']);
        $this->assertSame('', $data['phone']);
    }

    /** خرج المالك من التطبيق بعد التوزيع: رمزه باقٍ، لكن الجهاز قد صار لغيره. */
    public function test_an_owner_signed_out_of_the_app_is_skipped(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner(['shared-phone']);
        $owner->forceFill(['current_mobile_organization_id' => null])->save();

        $this->handle([$owner->id]);

        $this->assertSame([], $this->sent);
        $row = $this->row($owner);
        $this->assertSame(['skipped', 'no_device'], [$row->status, $row->skip_reason]);
    }

    /**
     * بيانات Firebase موجودة لكن رمز OAuth لم يُجلب (انقطاع، ساعة الخادم):
     * عابر. لا يُفشَّل أحد بعد، والمهمّة تُعاد.
     */
    public function test_a_transient_auth_failure_is_retried(): void
    {
        $this->enablePush();
        $this->fakeFcm(false);
        $owner = $this->pendingOwner(['phone-a']);
        $job = $this->onAttempt(new SendPlatformAnnouncementPushJob($this->announcement->id, [$owner->id]), 1);

        try {
            app()->call([$job, 'handle']);
            $this->fail('a transient auth failure was not retried');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('FCM', $exception->getMessage());
        }

        $this->assertSame('pending', $this->row($owner)->status);
        $this->assertSame([], $this->sent);
    }

    public function test_the_last_attempt_records_the_auth_failure(): void
    {
        $this->enablePush();
        $this->fakeFcm(false);
        $owner = $this->pendingOwner(['phone-a']);
        $job = new SendPlatformAnnouncementPushJob($this->announcement->id, [$owner->id]);

        app()->call([$this->onAttempt($job, $job->tries), 'handle']);

        $row = $this->row($owner);
        $this->assertSame(['failed', 'push_auth_failed'], [$row->status, $row->error]);
    }

    /**
     * حجزٌ أقدم من مهلة المهمّة: قُتل من حجزه (لا مهمّة تعيش بعد مهلتها). لا
     * يُعاد له (قد يكون وصله)، ويُغلق «انقطع»؛ والباقي يُرسل.
     */
    public function test_a_claim_older_than_the_job_timeout_is_closed_and_the_rest_sent(): void
    {
        $this->fakeFcm();
        $interrupted = $this->pendingOwner(['phone-a']);
        $waiting = $this->pendingOwner(['phone-b']);
        $job = new SendPlatformAnnouncementPushJob($this->announcement->id, [$interrupted->id, $waiting->id]);
        PlatformAnnouncementRecipient::where('user_id', $interrupted->id)->update(['status' => 'sending', 'updated_at' => now()->subSeconds($job->timeout + 61)]);

        app()->call([$job, 'handle']);

        $this->assertSame(['failed', 'interrupted'], [$this->row($interrupted)->status, $this->row($interrupted)->error]);
        $this->assertSame('sent', $this->row($waiting)->status);
        $this->assertSame(['phone-b'], collect($this->sent)->pluck('fcmToken')->all());
    }

    /** الهامش بين مهلة المهمّة وأقلّ عمر للحجز حين يعيد الطابور مهمّةً قُتلت. */
    public function test_the_stale_claim_age_sits_between_the_timeout_and_the_retry(): void
    {
        $job = new SendPlatformAnnouncementPushJob($this->announcement->id, [1]);
        $stale = $job->timeout + SendPlatformAnnouncementPushJob::CLAIM_GRACE_SECONDS;
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        $this->assertGreaterThan($job->timeout, $stale);
        $this->assertLessThan($retryAfter - $job->timeout, $stale);
    }

    /** حجزٌ عمره مهلة المهمّة نفسها: قد تكون حيّة في آخر ثانية منها، فلا يُمسّ. */
    public function test_a_claim_as_old_as_the_job_timeout_is_left_alone(): void
    {
        $this->fakeFcm();
        $busy = $this->pendingOwner(['phone-a']);
        $job = new SendPlatformAnnouncementPushJob($this->announcement->id, [$busy->id]);
        PlatformAnnouncementRecipient::where('user_id', $busy->id)->update(['status' => 'sending', 'updated_at' => now()->subSeconds($job->timeout)]);

        app()->call([$job, 'handle']);

        $this->assertSame('sending', $this->row($busy)->status);
        $this->assertSame([], $this->sent);
    }

    /** حُذف حساب المالك بعد التوزيع: «بلا مالك». */
    public function test_an_owner_deleted_after_the_fan_out_is_skipped_as_no_owner(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner(['phone-a']);
        $owner->delete();

        $this->handle([$owner->id]);

        $this->assertSame([], $this->sent);
        $row = $this->row($owner);
        $this->assertSame(['skipped', 'no_owner'], [$row->status, $row->skip_reason]);
    }

    /** حجزٌ حديث لمهمّة مكرّرة تعمل الآن: لا يُمسّ، حتى من محاولة إعادة. */
    public function test_a_fresh_claim_of_another_job_is_left_alone(): void
    {
        $this->fakeFcm();
        $busy = $this->pendingOwner(['phone-a']);
        PlatformAnnouncementRecipient::where('user_id', $busy->id)->update(['status' => 'sending', 'updated_at' => now()->subSeconds(30)]);

        app()->call([$this->onAttempt(new SendPlatformAnnouncementPushJob($this->announcement->id, [$busy->id]), 2), 'handle']);

        $this->assertSame('sending', $this->row($busy)->status);
        $this->assertSame([], $this->sent);
    }

    public function test_one_working_device_is_enough(): void
    {
        $this->fakeFcm(true, ['old-phone' => ['status' => false, 'message' => 'UNREGISTERED', 'token_unregistered' => true]]);
        $owner = $this->pendingOwner(['old-phone', 'new-phone']);

        $this->handle([$owner->id]);

        $this->assertSame('sent', $this->row($owner)->status);
    }

    public function test_every_device_failing_fails_the_row(): void
    {
        $this->fakeFcm(true, [
            'old-phone' => ['status' => false, 'message' => 'UNREGISTERED', 'token_unregistered' => true],
            'broken-phone' => new \RuntimeException('cURL error 28'),
        ]);
        $owner = $this->pendingOwner(['old-phone', 'broken-phone']);

        $this->handle([$owner->id]);

        $row = $this->row($owner);
        $this->assertSame('failed', $row->status);
        $this->assertNotEmpty($row->error);
    }

    public function test_devices_removed_after_the_fan_out_skip_the_row(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner([]);

        $this->handle([$owner->id]);

        $row = $this->row($owner);
        $this->assertSame(['skipped', 'no_device'], [$row->status, $row->skip_reason]);
        $this->assertSame([], $this->sent);
    }

    public function test_push_not_configured_fails_the_rows_without_sending(): void
    {
        // لا ملف حساب خدمة ولا معرّف مشروع: ليس عابراً، فلا إعادة.
        $this->enablePush(false);
        $this->fakeFcm(false);
        $owner = $this->pendingOwner(['phone-a']);

        $this->handle([$owner->id]);

        $row = $this->row($owner);
        $this->assertSame(['failed', 'push_not_configured'], [$row->status, $row->error]);
        $this->assertSame([], $this->sent);
    }

    public function test_a_second_run_sends_nothing(): void
    {
        $this->fakeFcm();
        $owner = $this->pendingOwner(['phone-a']);

        $this->handle([$owner->id]);
        $this->handle([$owner->id]);

        $this->assertCount(1, $this->sent);
    }

    public function test_only_the_owners_in_the_chunk_are_sent(): void
    {
        $this->fakeFcm();
        $inChunk = $this->pendingOwner(['phone-in']);
        $outside = $this->pendingOwner(['phone-out']);

        $this->handle([$inChunk->id]);

        $this->assertSame(['phone-in'], collect($this->sent)->pluck('fcmToken')->all());
        $this->assertSame('pending', $this->row($outside)->status);
    }

    public function test_not_configured_touches_only_the_chunk(): void
    {
        // لا ملف حساب خدمة ولا معرّف مشروع: ليس عابراً، فلا إعادة.
        $this->enablePush(false);
        $this->fakeFcm(false);
        $inChunk = $this->pendingOwner(['phone-in']);
        $outside = $this->pendingOwner(['phone-out']);

        $this->handle([$inChunk->id]);

        $this->assertSame('failed', $this->row($inChunk)->status);
        $this->assertSame('pending', $this->row($outside)->status);
    }

    /** سقطت المهمّة: المحجوز وما لم يبلغه الدور في دفعتها يفشل، وغيرها يبقى. */
    public function test_failed_closes_the_chunk_rows_still_waiting(): void
    {
        $sending = $this->pendingOwner(['phone-a']);
        $waiting = $this->pendingOwner(['phone-b']);
        $done = $this->pendingOwner(['phone-c']);
        $outside = $this->pendingOwner(['phone-d']);
        PlatformAnnouncementRecipient::where('user_id', $sending->id)->update(['status' => 'sending']);
        PlatformAnnouncementRecipient::where('user_id', $done->id)->update(['status' => 'sent', 'sent_at' => now()]);

        (new SendPlatformAnnouncementPushJob($this->announcement->id, [$sending->id, $waiting->id, $done->id]))->failed(new \RuntimeException('killed'));

        $this->assertSame('failed', $this->row($sending)->status);
        $this->assertSame('failed', $this->row($waiting)->status);
        $this->assertSame('killed', $this->row($waiting)->error);
        $this->assertSame('sent', $this->row($done)->status);
        $this->assertSame('pending', $this->row($outside)->status);
    }
}
