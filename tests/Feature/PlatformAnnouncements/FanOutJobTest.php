<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Jobs\DispatchPlatformAnnouncementJob;
use App\Jobs\SendPlatformAnnouncementEmailJob;
use App\Jobs\SendPlatformAnnouncementPushJob;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

/**
 * التوزيع: صفّ لكل منشأة بحالته الأولى، ثم مهمّة توصيل لكل مالك (لا لكل
 * منشأة) — مالك المنشأتين يصله بريد واحد. وإعادة التشغيل لا تضيف شيئاً.
 */
class FanOutJobTest extends PlatformAnnouncementTestCase
{
    private function announcement(string $channel, array $audience = ['type' => 'all']): PlatformAnnouncement
    {
        return PlatformAnnouncement::create([
            'channel' => $channel,
            'title' => 'Update the app',
            'body' => 'Please update.',
            'audience' => $audience,
            'status' => 'queued',
            'created_by' => $this->admin->id,
        ])->fresh();
    }

    private function fanOut(PlatformAnnouncement $announcement): void
    {
        app()->call([new DispatchPlatformAnnouncementJob($announcement->id), 'handle']);
    }

    private function statuses(PlatformAnnouncement $announcement): array
    {
        return PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)->orderBy('organization_id')
            ->get()->mapWithKeys(fn ($row) => [$row->organization_id => [$row->status, $row->skip_reason]])->all();
    }

    public function test_in_app_rows_are_delivered_at_once(): void
    {
        Queue::fake();
        [$withOwner, $owner] = $this->organization();
        [$withoutOwner] = $this->organization(['owner' => false]);
        $announcement = $this->announcement('in_app');

        $this->fanOut($announcement);

        $this->assertSame([
            $withOwner->id => ['sent', null],
            $withoutOwner->id => ['skipped', 'no_owner'],
        ], $this->statuses($announcement));
        $row = PlatformAnnouncementRecipient::where('organization_id', $withOwner->id)->sole();
        $this->assertSame((int) $owner->id, (int) $row->user_id);
        $this->assertNotNull($row->sent_at);
        $this->assertNull($row->read_at);
        Queue::assertNothingPushed();

        $announcement->refresh();
        $this->assertSame('sent', $announcement->status);
        $this->assertNotNull($announcement->started_at);
        $this->assertNotNull($announcement->sent_at);
    }

    public function test_email_queues_one_job_per_owner(): void
    {
        Queue::fake();
        $this->enableSmtp();
        $shared = User::factory()->create(['role' => 'user', 'email' => 'shared@test.sa']);
        [$first] = $this->organization(['owner' => $shared]);
        [$second] = $this->organization(['owner' => $shared]);
        [$noEmail] = $this->organization(['email' => '']);
        $announcement = $this->announcement('email');

        $this->fanOut($announcement);

        $this->assertSame([
            $first->id => ['pending', null],
            $second->id => ['pending', null],
            $noEmail->id => ['skipped', 'no_email'],
        ], $this->statuses($announcement));
        Queue::assertPushed(SendPlatformAnnouncementEmailJob::class, 1);
        Queue::assertPushed(SendPlatformAnnouncementEmailJob::class, fn ($job) => $job->userId === $shared->id
            && $job->announcementId === $announcement->id
            && $job->queue === config('messaging.email.queue', 'low'));
    }

    public function test_push_skips_owners_without_a_device_and_chunks_the_rest(): void
    {
        Queue::fake();
        $this->enablePush();
        [$withDevice, $owner] = $this->organization();
        $this->deviceToken($owner);
        $this->signInToApp($owner, $withDevice);
        [$noDevice] = $this->organization();
        [$signedOut, $signedOutOwner] = $this->organization();
        $this->deviceToken($signedOutOwner);              // خرج من التطبيق وبقي رمزه
        $announcement = $this->announcement('push');

        $this->fanOut($announcement);

        $this->assertSame([
            $withDevice->id => ['pending', null],
            $noDevice->id => ['skipped', 'no_device'],
            $signedOut->id => ['skipped', 'no_device'],
        ], $this->statuses($announcement));
        Queue::assertPushed(SendPlatformAnnouncementPushJob::class, fn ($job) => $job->userIds === [$owner->id] && $job->queue === 'low');
    }

    public function test_push_users_are_sent_in_chunks_of_a_hundred(): void
    {
        Queue::fake();
        $this->enablePush();
        for ($i = 0; $i < 101; $i++) {
            [$organization, $owner] = $this->organization();
            $this->deviceToken($owner);
            $this->signInToApp($owner, $organization);
        }

        $this->fanOut($this->announcement('push'));

        Queue::assertPushed(SendPlatformAnnouncementPushJob::class, 2);
        Queue::assertPushed(SendPlatformAnnouncementPushJob::class, fn ($job) => count($job->userIds) === 100);
        Queue::assertPushed(SendPlatformAnnouncementPushJob::class, fn ($job) => count($job->userIds) === 1);
    }

    /** كل منشأة لا الدفعة الأولى فقط: صفوف على أكثر من دفعة. */
    public function test_every_organization_across_chunks_gets_a_row(): void
    {
        Queue::fake();
        $this->enableSmtp();
        $owners = [];
        for ($i = 0; $i < 5; $i++) {
            [, $owners[]] = $this->organization();
        }
        $announcement = $this->announcement('email');
        $job = new DispatchPlatformAnnouncementJob($announcement->id);
        $job->chunkSize = 2;

        app()->call([$job, 'handle']);

        $this->assertSame(5, PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)->where('status', 'pending')->count());
        Queue::assertPushed(SendPlatformAnnouncementEmailJob::class, 5);
        foreach ($owners as $owner) {
            Queue::assertPushed(SendPlatformAnnouncementEmailJob::class, fn ($pushed) => $pushed->userId === $owner->id);
        }
    }

    /**
     * محاولة سقطت في المنتصف: الحالة sending وبعض الصفوف مُدخلة. الإعادة
     * تُكمل الباقي وتوزّعه وتنهي الرسالة، لا تتوقّف عند «بدأت».
     */
    public function test_a_retry_resumes_an_interrupted_fan_out(): void
    {
        Queue::fake();
        $this->enableSmtp();
        [$done, $doneOwner] = $this->organization();
        [, $secondOwner] = $this->organization();
        [, $thirdOwner] = $this->organization();
        $announcement = $this->announcement('email');
        $announcement->update(['status' => 'sending', 'started_at' => now()->subMinute()]);
        PlatformAnnouncementRecipient::create(['announcement_id' => $announcement->id, 'organization_id' => $done->id, 'user_id' => $doneOwner->id, 'status' => 'pending']);

        $this->fanOut($announcement);

        $this->assertSame(3, PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)->where('status', 'pending')->count());
        foreach ([$doneOwner, $secondOwner, $thirdOwner] as $owner) {
            Queue::assertPushed(SendPlatformAnnouncementEmailJob::class, fn ($job) => $job->userId === $owner->id);
        }
        $this->assertSame('sent', $announcement->fresh()->status);
    }

    public function test_a_second_run_adds_nothing(): void
    {
        Queue::fake();
        $this->enableSmtp();
        $this->organization();
        $this->organization();
        $announcement = $this->announcement('email');

        $this->fanOut($announcement);
        // إعادة محاولة بعد سقوطٍ في المنتصف: الحالة بقيت sending.
        $announcement->update(['status' => 'sending']);
        $this->fanOut($announcement);

        $this->assertSame(2, PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)->count());
    }

    public function test_a_sent_announcement_is_not_fanned_out_again(): void
    {
        Queue::fake();
        $this->enableSmtp();
        $this->organization();
        $announcement = $this->announcement('email');
        $announcement->update(['status' => 'sent']);

        $this->fanOut($announcement);

        $this->assertSame(0, PlatformAnnouncementRecipient::count());
        Queue::assertNothingPushed();
    }

    public function test_the_audience_is_read_when_sending(): void
    {
        Queue::fake();
        $pro = $this->plan();
        [$onPro] = $this->organization(['subscription' => ['plan' => $pro, 'valid_until' => now()->addDay()]]);
        $this->organization();
        $announcement = $this->announcement('in_app', ['type' => 'plans', 'plan_ids' => [$pro->id]]);

        $this->fanOut($announcement);

        $this->assertSame([$onPro->id => ['sent', null]], $this->statuses($announcement));
    }

    /**
     * سقط التوزيع بعد إدخال بعض الصفوف وقبل إطلاق مهامّها: لا يبقى صفّ
     * «بانتظار الإرسال» بلا مهمّة. ما أُرسل أو يُرسل الآن لا يُمسّ.
     */
    public function test_a_failure_closes_rows_still_waiting(): void
    {
        $announcement = $this->announcement('email');
        $other = $this->announcement('email');
        [$waiting] = $this->organization();
        [$sending] = $this->organization();
        [$sent] = $this->organization();
        foreach ([[$waiting, 'pending'], [$sending, 'sending'], [$sent, 'sent']] as [$organization, $status]) {
            PlatformAnnouncementRecipient::create(['announcement_id' => $announcement->id, 'organization_id' => $organization->id, 'status' => $status]);
        }
        // رسالة أخرى يجري توزيعها الآن: صفوفها ليست لهذه المهمّة.
        PlatformAnnouncementRecipient::create(['announcement_id' => $other->id, 'organization_id' => $waiting->id, 'status' => 'pending']);

        (new DispatchPlatformAnnouncementJob($announcement->id))->failed(new \RuntimeException('database went away'));

        $this->assertSame([
            $waiting->id => ['failed', null],
            $sending->id => ['sending', null],
            $sent->id => ['sent', null],
        ], $this->statuses($announcement));
        $this->assertSame('fan_out_failed', PlatformAnnouncementRecipient::where('announcement_id', $announcement->id)->where('organization_id', $waiting->id)->sole()->error);
        $this->assertSame([$waiting->id => ['pending', null]], $this->statuses($other));
    }

    /**
     * فشلت الرسالة (سُجّل سببها وأُغلقت صفوفها): تشغيلٌ لاحق (queue:retry
     * يدوي) لا يقلبها «أُرسلت» وصفوفها فاشلة، ولا يوزّعها من جديد.
     */
    public function test_a_failed_announcement_is_not_fanned_out_again(): void
    {
        Queue::fake();
        $this->enableSmtp();
        $this->organization();
        $announcement = $this->announcement('email');
        $announcement->update(['status' => 'failed', 'last_error' => 'database went away']);

        $this->fanOut($announcement);

        $this->assertSame('failed', $announcement->fresh()->status);
        $this->assertSame(0, PlatformAnnouncementRecipient::count());
        Queue::assertNothingPushed();
    }

    public function test_a_failure_marks_the_announcement_failed(): void
    {
        $announcement = $this->announcement('in_app');
        $job = new DispatchPlatformAnnouncementJob($announcement->id);

        $job->failed(new \RuntimeException('database went away'));

        $announcement->refresh();
        $this->assertSame('failed', $announcement->status);
        $this->assertStringContainsString('database went away', $announcement->last_error);
    }
}
