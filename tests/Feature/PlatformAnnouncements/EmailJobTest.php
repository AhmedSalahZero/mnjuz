<?php

namespace Tests\Feature\PlatformAnnouncements;

use App\Jobs\SendPlatformAnnouncementEmailJob;
use App\Mail\PlatformAnnouncementMail;
use App\Models\PlatformAnnouncement;
use App\Models\PlatformAnnouncementRecipient;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * بريد مالك واحد: يُرسل داخل المهمّة (لا يُطابَر ثانية) فيُسجَّل وقت إرساله
 * الفعلي، وعلى كل صفوف ذلك المالك في الرسالة. ولا يُرسل مرّتين.
 */
class EmailJobTest extends PlatformAnnouncementTestCase
{
    private PlatformAnnouncement $announcement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableSmtp();

        $this->announcement = PlatformAnnouncement::create([
            'channel' => 'email',
            'title' => 'Update the app',
            'body' => "Line one <script>alert(1)</script>\nLine two",
            'audience' => ['type' => 'all'],
            'status' => 'sending',
            'created_by' => $this->admin->id,
        ])->fresh();
    }

    /** صفّ pending لكل منشأة من منشآت المالك. */
    private function pendingRows(User $owner, int $organizations = 1): void
    {
        for ($i = 0; $i < $organizations; $i++) {
            [$organization] = $this->organization(['owner' => $owner]);
            PlatformAnnouncementRecipient::create([
                'announcement_id' => $this->announcement->id,
                'organization_id' => $organization->id,
                'user_id' => $owner->id,
                'status' => 'pending',
            ]);
        }
    }

    private function rows(User $owner)
    {
        return PlatformAnnouncementRecipient::where('user_id', $owner->id)->get();
    }

    private function useThrowingMailer(): void
    {
        Mail::extend('throwing', fn () => new class extends AbstractTransport {
            protected function doSend(SentMessage $message): void
            {
                throw new \RuntimeException('451 4.4.2 Timeout waiting for data');
            }

            public function __toString(): string
            {
                return 'throwing://';
            }
        });
        config(['mail.mailers.throwing' => ['transport' => 'throwing'], 'mail.default' => 'throwing']);
    }

    public function test_it_sends_once_and_marks_every_row_of_the_owner(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user', 'email' => 'owner@test.sa', 'language' => 'ar']);
        $this->pendingRows($owner, 2);

        $job = new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);

        Mail::assertSent(PlatformAnnouncementMail::class, 1);
        Mail::assertSent(PlatformAnnouncementMail::class, fn ($mail) => $mail->hasTo('owner@test.sa') && $mail->locale === 'ar');
        Mail::assertNothingQueued();
        foreach ($this->rows($owner) as $row) {
            $this->assertSame('sent', $row->status);
            $this->assertNotNull($row->sent_at);
        }
    }

    /** لغة المستخدم بحروف كبيرة (التطبيق يقبل أي نصّ) تُطبَّع كما في Localization. */
    public function test_the_locale_is_lower_cased(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user', 'email' => 'owner@test.sa', 'language' => 'AR']);
        $this->pendingRows($owner);

        app()->call([new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 'handle']);

        Mail::assertSent(PlatformAnnouncementMail::class, fn ($mail) => $mail->locale === 'ar');
    }

    /**
     * حجزٌ أقدم من مهلة المهمّة: قُتل العامل أثناء الإرسال (لا مهمّة تعيش بعد
     * مهلتها). لا يُرسل ثانية (قد يكون وصل) ولا يبقى «يُرسل» — «انقطع».
     */
    public function test_a_claim_older_than_the_job_timeout_is_closed_as_interrupted(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        $job = new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id);
        PlatformAnnouncementRecipient::where('user_id', $owner->id)->update(['status' => 'sending', 'updated_at' => now()->subSeconds($job->timeout + 61)]);

        app()->call([$job, 'handle']);

        Mail::assertNothingSent();
        $row = $this->rows($owner)->sole();
        $this->assertSame(['failed', 'interrupted'], [$row->status, $row->error]);
    }

    /**
     * الهامش بين حدّين: أكبر من مهلة المهمّة (لا يُغلق حجز مهمّة حيّة)، وأصغر
     * من أقلّ عمر للحجز حين يعيد الطابور مهمّةً قُتلت (retry_after − المهلة)،
     * وإلا بقي حجزها «يُرسل» إلى الأبد.
     */
    public function test_the_stale_claim_age_sits_between_the_timeout_and_the_retry(): void
    {
        $job = new SendPlatformAnnouncementEmailJob($this->announcement->id, 1);
        $stale = $job->timeout + SendPlatformAnnouncementEmailJob::CLAIM_GRACE_SECONDS;
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        $this->assertGreaterThan($job->timeout, $stale);
        $this->assertLessThan($retryAfter - $job->timeout, $stale);
    }

    /** حجزٌ عمره مهلة المهمّة نفسها: قد تكون حيّة في آخر ثانية منها، فلا يُمسّ. */
    public function test_a_claim_as_old_as_the_job_timeout_is_left_alone(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        $job = new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id);
        PlatformAnnouncementRecipient::where('user_id', $owner->id)->update(['status' => 'sending', 'updated_at' => now()->subSeconds($job->timeout)]);

        app()->call([$job, 'handle']);

        $this->assertSame('sending', $this->rows($owner)->sole()->status);
    }

    /** حُذف حساب المالك بعد التوزيع: «بلا مالك»، لا «بريد غير صالح». */
    public function test_an_owner_deleted_after_the_fan_out_is_skipped_as_no_owner(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        $owner->delete();

        app()->call([new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 'handle']);

        Mail::assertNothingSent();
        $row = $this->rows($owner)->sole();
        $this->assertSame(['skipped', 'no_owner'], [$row->status, $row->skip_reason]);
    }

    /** حجزٌ حديث لمهمّة مكرّرة ترسل الآن: لا يُمسّ، حتى من محاولة إعادة. */
    public function test_a_fresh_claim_of_another_job_is_left_alone(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        PlatformAnnouncementRecipient::where('user_id', $owner->id)->update(['status' => 'sending', 'updated_at' => now()->subSeconds(30)]);

        app()->call([$this->onAttempt(new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 2), 'handle']);

        Mail::assertNothingSent();
        $this->assertSame('sending', $this->rows($owner)->sole()->status);
    }

    /**
     * القاعدة تعثّرت عند قراءة المستخدم: لم يُحجز شيء بعد، فالإعادة ترسل.
     * القراءة بعد الحجز كانت تترك الصفّ «يُرسل» ثم «انقطع» بلا إرسال.
     */
    public function test_a_failure_before_sending_leaves_the_rows_waiting_for_the_retry(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        User::retrieved(function (User $user) use ($owner) {
            if ($user->id === $owner->id) {
                throw new \RuntimeException('MySQL server has gone away');
            }
        });

        try {
            app()->call([new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 'handle']);
            $this->fail('the database error was swallowed');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('gone away', $exception->getMessage());
        }

        Mail::assertNothingSent();
        $this->assertSame('pending', $this->rows($owner)->sole()->status);
    }

    /** وصل البريد، ثم أُطفئ SMTP وجاءت مهمّة مكرّرة: ما أُرسل يبقى «أُرسل». */
    public function test_a_duplicate_job_after_smtp_is_off_keeps_sent_rows(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        PlatformAnnouncementRecipient::where('user_id', $owner->id)->update(['status' => 'sent', 'sent_at' => now()]);
        $this->enableSmtp(false);

        app()->call([new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 'handle']);

        $this->assertSame('sent', $this->rows($owner)->sole()->status);
    }

    public function test_a_row_that_is_not_pending_is_left_alone(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        PlatformAnnouncementRecipient::where('user_id', $owner->id)->update(['status' => 'sent', 'sent_at' => now()->subHour()]);

        app()->call([new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 'handle']);

        Mail::assertNothingSent();
    }

    public function test_an_invalid_address_is_skipped(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user', 'email' => 'not an email']);
        $this->pendingRows($owner);

        app()->call([new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 'handle']);

        Mail::assertNothingSent();
        $row = $this->rows($owner)->sole();
        $this->assertSame(['skipped', 'invalid_email'], [$row->status, $row->skip_reason]);
    }

    public function test_smtp_turned_off_after_queueing_fails_the_row(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        $this->enableSmtp(false);

        app()->call([new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id), 'handle']);

        Mail::assertNothingSent();
        $row = $this->rows($owner)->sole();
        $this->assertSame(['failed', 'smtp_disabled'], [$row->status, $row->error]);
    }

    public function test_a_transient_failure_returns_the_rows_to_pending_and_retries(): void
    {
        $this->useThrowingMailer();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        $job = new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id);

        try {
            app()->call([$job, 'handle']);
            $this->fail('the job swallowed a retryable failure');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('451', $e->getMessage());
        }

        $this->assertSame('pending', $this->rows($owner)->sole()->status);
    }

    public function test_the_last_attempt_records_the_failure(): void
    {
        $this->useThrowingMailer();
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        $job = new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id);
        $job->tries = 1;

        app()->call([$job, 'handle']);

        $row = $this->rows($owner)->sole();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('451', $row->error);
        $this->assertNull($row->sent_at);
    }

    public function test_failed_marks_sending_rows_failed(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        PlatformAnnouncementRecipient::where('user_id', $owner->id)->update(['status' => 'sending']);

        (new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id))->failed(new \RuntimeException('worker timed out'));

        $row = $this->rows($owner)->sole();
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('worker timed out', $row->error);
    }

    /** أُعيد الصفّ للانتظار ثم لم تأتِ محاولة: لا يبقى «بانتظار الإرسال» إلى الأبد. */
    public function test_failed_also_closes_rows_released_for_a_retry(): void
    {
        $owner = User::factory()->create(['role' => 'user']);
        $other = User::factory()->create(['role' => 'user']);
        $this->pendingRows($owner);
        $this->pendingRows($other);

        (new SendPlatformAnnouncementEmailJob($this->announcement->id, $owner->id))->failed(new \RuntimeException('max attempts'));

        $this->assertSame('failed', $this->rows($owner)->sole()->status);
        $this->assertSame('pending', $this->rows($other)->sole()->status);
    }

    public function test_the_mail_escapes_the_text_and_keeps_line_breaks(): void
    {
        $html = (new PlatformAnnouncementMail('Update <b>now</b>', "Line one <script>alert(1)</script>\nLine two", 'Mnjz', null))->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>now</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertMatchesRegularExpression('/Line one .*<br\s*\/?>\s*Line two/s', $html);
    }

    public function test_the_mail_subject_is_the_title(): void
    {
        $mail = new PlatformAnnouncementMail('Update the app', 'Body', 'Mnjz', null);

        $mail->assertHasSubject('Update the app');
    }
}
