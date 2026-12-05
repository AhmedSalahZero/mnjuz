<?php

namespace Tests\Feature\Lumora;

use App\Jobs\LumoraFlowWriteJob;
use App\Models\Chat;
use App\Models\ChatTicketLog;
use App\Models\LumoraBookingAttempt;
use App\Models\LumoraConnection;
use App\Services\Lumora\LumoraScopes;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Queue;
use Modules\FlowBuilder\Models\Flow;
use Modules\FlowBuilder\Models\FlowUserData;

/**
 * خطوة لامورا في الـ flow.
 *
 * سارة (+966500000001) تكتب «احجز» على واتساب، والمسار يسألها الخدمة ثم
 * اليوم ثم الوقت، ثم يحجز في لامورا ويكمل من «تم» أو «تعذّر».
 */
class LumoraFlowTest extends LumoraTestCase
{
    private LumoraConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->planAddons(['Lumora' => true, 'Flow builder' => true]);
        $this->grantedScopes = [...self::ALL_SCOPES, ...LumoraScopes::RESCHEDULE, ...LumoraScopes::CANCEL, ...LumoraScopes::CREATE_CLIENT];
        $this->connection = $this->connect(['scopes' => array_values(array_diff($this->grantedScopes, ['payments:confirm', 'clients:delete']))]);
    }

    // ------------------------------------------------- أدوات

    private function lumoraFlow(array $config = [], string $keyword = 'احجز'): Flow
    {
        return $this->makeFlow([
            $this->startNode('keywords', $keyword),
            $this->actionNode('2', 'lumora', array_merge([
                'mode' => 'book',
                'branch_id' => self::BRANCH,
                'service_ids' => [self::SERVICE, self::SERVICE_2],
                'choose_employee' => false,
                'intro' => '',
                'language' => 'ar',
            ], $config)),
            $this->textNode('3', 'تم {lumora_reference} يوم {lumora_date} الساعة {lumora_time} ({lumora_service})'),
            $this->textNode('4', 'نعتذر، سيتواصل معك فريقنا'),
        ], [['1', '2'], ['2', '3', 'done'], ['2', '4', 'failed']]);
    }

    /** آخر رسالة تفاعلية: عناوين صفوفها أو أزرارها. */
    private function lastChoices(): array
    {
        $message = collect($this->sentMessages())->last(fn ($m) => ($m['type'] ?? null) === 'interactive');
        $interactive = $message['interactive'] ?? [];

        if (($interactive['type'] ?? null) === 'button') {
            return array_map(fn ($b) => $b['reply'], $interactive['action']['buttons']);
        }

        return collect($interactive['action']['sections'] ?? [])->flatMap(fn ($s) => $s['rows'])->map(fn ($r) => ['id' => $r['id'], 'title' => $r['title']])->all();
    }

    /** سارة تضغط الصف أو الزر الذي عنوانه $title في آخر رسالة. */
    private function choose(string $title): Chat
    {
        $choice = collect($this->lastChoices())->firstWhere('title', $title);
        $this->assertNotNull($choice, "No choice «{$title}» in " . json_encode($this->lastChoices(), JSON_UNESCAPED_UNICODE));

        return $this->tap($choice['id'], $title);
    }

    private function tap(string $id, string $title): Chat
    {
        $isButton = str_starts_with($id, 'lf') && collect($this->lastChoices())->contains('id', $id)
            && (collect($this->sentMessages())->last(fn ($m) => ($m['type'] ?? null) === 'interactive')['interactive']['type'] ?? null) === 'button';
        $kind = $isButton ? 'button_reply' : 'list_reply';

        $chat = Chat::create([
            'organization_id' => $this->contact->organization_id,
            'contact_id' => $this->contact->id,
            'type' => 'inbound',
            'metadata' => json_encode(['type' => 'interactive', 'interactive' => ['type' => $kind, $kind => ['id' => $id, 'title' => $title]]], JSON_UNESCAPED_UNICODE),
            'status' => 'delivered',
        ]);
        app(\App\Services\AutoReplyService::class)->checkAutoReply($chat, false);

        return $chat;
    }

    private function lastBody(): ?string
    {
        $bodies = $this->sentBodies();

        return end($bodies) ?: null;
    }

    private function posts(string $path): array
    {
        return array_values(array_filter($this->lumora, fn (HttpRequest $r) => $r->method() === 'POST' && $this->path($r) === $path));
    }

    /** حتى شاشة التأكيد: الخدمة صبغة، أول يوم، أول وقت. */
    private function upToConfirm(): void
    {
        $this->receive('احجز');
        $this->choose('صبغة');
        $this->choose('الثلاثاء 1/12');
        $this->choose('5:00 م');
    }

    // ------------------------------------------------- الحجز

    public function test_booking_from_the_flow_ends_in_done_with_the_booking_values(): void
    {
        $this->lumoraFlow();

        $this->receive('احجز');
        $this->assertSame('اختر الخدمة', $this->lastBody());
        $this->assertSame(['قص شعر', 'صبغة'], array_column($this->lastChoices(), 'title'));

        $this->choose('صبغة');
        $this->assertSame('اختر اليوم', $this->lastBody());
        $this->assertSame(['الثلاثاء 1/12', 'الثلاثاء 8/12', 'أيام أخرى'], array_column($this->lastChoices(), 'title'));

        $this->choose('الثلاثاء 1/12');
        $this->assertSame(['5:00 م'], array_column($this->lastChoices(), 'title'));

        $this->choose('5:00 م');
        $this->assertStringContainsString('صبغة', $this->lastBody());
        $this->assertSame(['تأكيد', 'تغيير الموعد'], array_column($this->lastChoices(), 'title'));

        $this->choose('تأكيد');

        $post = $this->posts('/bookings')[0];
        $this->assertSame('online', $post->data()['source']);
        $this->assertSame(self::CUSTOMER, $post->data()['customer_id']);
        $this->assertSame([['service_id' => self::SERVICE_2]], $post->data()['services']);
        $this->assertSame('2026-12-03T17:00:00+03:00', $post->data()['start_at']);

        $attempt = LumoraBookingAttempt::sole();
        $this->assertNull($attempt->user_id);
        $this->assertSame('booked', $attempt->status);
        $this->assertStringStartsWith('flow:', $attempt->form_key);

        $bodies = $this->sentBodies();
        $this->assertContains('لحظة، نؤكد طلبك الآن.', $bodies);
        $this->assertSame('تم LUM-2026-000001 يوم الأحد 20 ديسمبر الساعة 8:30 م (صبغة)', end($bodies));
        // خرجت من خطوة لامورا إلى رسالة «تم».
        $this->assertSame(3, (int) $this->flowSession()->current_step);
        $this->assertNull($this->flowSession()->state['phase'] ?? null);
    }

    public function test_one_service_skips_the_service_question_and_shows_the_intro(): void
    {
        $this->lumoraFlow(['service_ids' => [self::SERVICE], 'intro' => 'أهلاً بك في صالون الورد']);

        $this->receive('احجز');

        $this->assertSame("أهلاً بك في صالون الورد\n\nاختر اليوم", $this->lastBody());
    }

    public function test_other_days_and_other_times_show_the_next_page(): void
    {
        $this->lumoraFlow();
        $this->times = array_map(fn ($h) => ['time' => "{$h}:00", 'start_at' => "2026-12-03T{$h}:00:00+03:00", 'employee_ids' => [self::EMPLOYEE]], range(10, 21));

        $this->receive('احجز');
        $this->choose('صبغة');
        $this->choose('أيام أخرى');
        $this->assertSame('الثلاثاء 15/12', $this->lastChoices()[0]['title']);

        $this->choose('الثلاثاء 15/12');
        $this->assertCount(10, $this->lastChoices());
        $this->assertSame('أوقات أخرى', $this->lastChoices()[9]['title']);

        $this->choose('أوقات أخرى');
        $this->assertSame(['7:00 م', '8:00 م', '9:00 م'], array_column($this->lastChoices(), 'title'));
    }

    public function test_two_replies_that_match_nothing_end_in_failed(): void
    {
        $this->lumoraFlow();
        $this->receive('احجز');

        $this->receive('بكرة لو سمحت');
        $this->assertSame('اختر الخدمة', $this->lastBody());

        $this->receive('أي وقت');
        $this->assertSame('نعتذر، سيتواصل معك فريقنا', $this->lastBody());
        $this->assertSame(4, (int) $this->flowSession()->current_step);
    }

    public function test_a_typed_title_counts_as_a_choice(): void
    {
        $this->lumoraFlow();
        $this->receive('احجز');

        $this->receive('صبغة');

        $this->assertSame('اختر اليوم', $this->lastBody());
    }

    public function test_a_tap_on_an_older_question_is_ignored(): void
    {
        $this->lumoraFlow();
        $this->receive('احجز');
        $oldId = collect($this->lastChoices())->firstWhere('title', 'قص شعر')['id'];
        $this->choose('صبغة');
        $sent = count($this->sentMessages());

        $this->tap($oldId, 'قص شعر');

        $this->assertCount($sent, $this->sentMessages());
        $this->assertSame('day', $this->flowSession()->state['phase']);
    }

    public function test_a_customer_lumora_does_not_know_is_added_first(): void
    {
        $this->clients = [];
        $this->lumoraFlow();

        $this->upToConfirm();
        $this->choose('تأكيد');

        $client = $this->posts('/clients')[0]->data();
        $this->assertSame('Maitha', $client['name']);
        $this->assertSame('+966500000001', $client['phone']);
        $this->assertSame('created-1', $this->posts('/bookings')[0]->data()['customer_id']);
    }

    public function test_without_the_create_client_scope_an_unknown_customer_ends_in_failed(): void
    {
        $this->clients = [];
        $this->connection->update(['scopes' => array_values(array_diff($this->connection->scopes, LumoraScopes::CREATE_CLIENT))]);
        $this->lumoraFlow();

        $this->upToConfirm();
        $this->choose('تأكيد');

        $this->assertSame([], $this->posts('/bookings'));
        $this->assertSame('نعتذر، سيتواصل معك فريقنا', $this->lastBody());
    }

    public function test_a_branch_with_required_booking_fields_ends_in_failed(): void
    {
        $this->customFields = [['id' => 'f-1', 'name' => 'رقم الهوية', 'type' => 'text', 'is_required' => true, 'is_active' => true]];
        $this->lumoraFlow();

        $this->receive('احجز');

        $this->assertSame('نعتذر، سيتواصل معك فريقنا', $this->lastBody());
    }

    public function test_a_telegram_contact_ends_in_failed(): void
    {
        $this->contact->update(['channel' => 'telegram']);
        $this->organization->update(['metadata' => json_encode(json_decode($this->organization->metadata, true) + ['telegram' => ['bot_token' => 't']])]);
        $this->lumoraFlow();

        $this->receive('احجز');

        $this->assertSame([], $this->lumora);
        $this->assertNull($this->flowSession()->state['phase'] ?? null);
    }

    public function test_the_addon_off_ends_in_failed_without_calling_lumora(): void
    {
        $this->lumoraFlow();
        $this->planAddons(['Lumora' => false, 'Flow builder' => true]);

        $this->receive('احجز');

        $this->assertSame([], $this->lumora);
        $this->assertSame('نعتذر، سيتواصل معك فريقنا', $this->lastBody());
    }

    public function test_a_taken_time_asks_for_another_time(): void
    {
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->when('POST', '/bookings', fn () => $this->error(409, 'slot_unavailable'));

        $this->choose('تأكيد');

        $this->assertContains('هذا الوقت لم يعد متاحاً. اختر وقتاً آخر.', $this->sentBodies());
        $this->assertSame('اختر اليوم', $this->lastBody());
        $this->assertSame('day', $this->flowSession()->state['phase']);
    }

    public function test_messages_while_writing_get_one_notice_and_change_nothing(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $sent = count($this->sentMessages());

        $this->receive('؟');
        $this->receive('تأكيد');

        $this->assertCount($sent + 1, $this->sentMessages());
        $this->assertSame('لحظة، نؤكد طلبك الآن.', $this->lastBody());
        Queue::assertPushed(LumoraFlowWriteJob::class, 1);
        $this->assertSame('writing', $this->flowSession()->state['phase']);
    }

    /** انقطاع بعد الإرسال: يعاد بالمفتاح نفسه، ولامورا تحجز مرة واحدة. */
    public function test_a_timeout_is_sent_again_with_the_same_key(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');

        $first = null;
        Queue::assertPushed(LumoraFlowWriteJob::class, function ($job) use (&$first) {
            $first = $job;

            return true;
        });

        $this->when('POST', '/bookings', fn () => $this->timeout());
        $first->handle();
        $this->assertSame('unknown', LumoraBookingAttempt::sole()->status);
        $this->assertSame('writing', $this->flowSession()->state['phase']);

        $this->override = null;
        $this->travel(61)->seconds();
        $second = new LumoraFlowWriteJob(...[$first->organizationId, $first->contactId, $first->flowId, $first->nodeId, $first->step, $first->write, $first->startedAt, 2]);
        $second->handle();

        $keys = array_map(fn ($r) => $r->header('Idempotency-Key')[0], $this->posts('/bookings'));
        $this->assertCount(2, $keys);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame('booked', LumoraBookingAttempt::sole()->status);
        $this->assertStringStartsWith('تم LUM-2026-000001', $this->lastBody());
    }

    public function test_ten_minutes_without_an_answer_end_in_failed_with_a_staff_line(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $job = null;
        Queue::assertPushed(LumoraFlowWriteJob::class, function ($pushed) use (&$job) {
            $job = $pushed;

            return true;
        });
        $this->when('POST', '/bookings', fn () => $this->timeout());

        $this->travel(11)->minutes();
        $job->handle();

        $this->assertSame('نعتذر، سيتواصل معك فريقنا', $this->lastBody());
        $this->assertSame('Lumora: a booking from the flow is not confirmed yet. Check the customer bookings in Lumora.', ChatTicketLog::latest('id')->value('description'));
    }

    /** نورة ردّت بين «تأكيد» والمهمة: الحجز يتم ويُبلَّغ العميل، والمسار لا يكمل. */
    public function test_a_staff_reply_midway_finishes_the_booking_but_not_the_flow(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $job = null;
        Queue::assertPushed(LumoraFlowWriteJob::class, function ($pushed) use (&$job) {
            $job = $pushed;

            return true;
        });

        FlowUserData::where('contact_id', $this->contact->id)->delete();
        $job->handle();

        $this->assertSame('booked', LumoraBookingAttempt::sole()->status);
        $this->assertSame('تم تأكيد حجزك LUM-2026-000001 يوم الأحد 20 ديسمبر الساعة 8:30 م.', $this->lastBody());
        $this->assertSame('Lumora: the customer request from the flow was completed (LUM-2026-000001), and the customer got the result.', ChatTicketLog::latest('id')->value('description'));
        $this->assertNotContains('تم LUM-2026-000001 يوم الأحد 20 ديسمبر الساعة 8:30 م (صبغة)', $this->sentBodies());
    }

    private function pushedJob(): LumoraFlowWriteJob
    {
        $job = null;
        Queue::assertPushed(LumoraFlowWriteJob::class, function ($pushed) use (&$job) {
            $job = $pushed;

            return true;
        });

        return $job;
    }

    /** العامل توقف أثناء الكتابة: سارة لا تبقى عالقة، والموظف يصله سطر. */
    public function test_a_write_job_that_dies_ends_in_failed_with_a_staff_line(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');

        $this->pushedJob()->failed(new \RuntimeException('worker stopped'));

        $this->assertSame('نعتذر، سيتواصل معك فريقنا', $this->lastBody());
        $this->assertNotSame('writing', $this->flowSession()?->state['phase'] ?? null);
        $this->assertSame('Lumora: a booking from the flow is not confirmed yet. Check the customer bookings in Lumora.', ChatTicketLog::latest('id')->value('description'));
    }

    /** الحجز تمّ ووصلت سارة «تم»، ثم تجاوزت المهمة مهلتها: لا اعتذار بعد التأكيد. */
    public function test_a_job_that_fails_after_telling_the_result_sends_nothing_more(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $job = $this->pushedJob();
        $job->handle();
        $sent = count($this->sentMessages());

        $job->failed(new \RuntimeException('timed out'));

        $this->assertCount($sent, $this->sentMessages());
        $this->assertSame(0, ChatTicketLog::count());
    }

    /** الحجز تمّ، ثم توقفت المهمة قبل أن تعرف سارة: تصلها النتيجة، لا الصمت ولا «تعذّر». */
    public function test_a_job_that_stops_before_telling_the_result_still_tells_it(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $job = $this->pushedJob();
        $sent = count($this->sentMessages());

        // أول قراءة للمسار بعد الحجز (هل للخطوة مخرج؟) تتوقف.
        Flow::retrieved(fn () => throw new \RuntimeException('worker stopped'));
        try {
            $job->handle();
            $this->fail('The job should stop.');
        } catch (\RuntimeException) {
        }
        Flow::flushEventListeners();
        $this->assertSame('booked', LumoraBookingAttempt::sole()->status);
        $this->assertCount($sent, $this->sentMessages());

        $job->failed(new \RuntimeException('worker stopped'));

        $this->assertSame('تم تأكيد حجزك LUM-2026-000001 يوم الأحد 20 ديسمبر الساعة 8:30 م.', $this->lastBody());
        $this->assertNotSame('writing', $this->flowSession()?->state['phase'] ?? null);
        $this->assertSame('Lumora: the customer request from the flow was completed (LUM-2026-000001), and the customer got the result.', ChatTicketLog::latest('id')->value('description'));
    }

    /** توقفت المهمة أثناء إكمال المسار (رسالة بطيئة تجاوزت المهلة): لا تُرسل النتيجة مرة ثانية، والموظف يراجع. */
    public function test_a_job_that_stops_while_telling_the_result_does_not_send_it_twice(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $job = $this->pushedJob();
        // failed() تعمل على نسخة جديدة من المهمة، كما في العامل.
        $fresh = unserialize(serialize($job));

        // القراءة الأولى للمسار: هل للخطوة مخرج؟ الثانية: داخل إكمال المسار.
        $reads = 0;
        Flow::retrieved(function () use (&$reads) {
            if (++$reads === 2) {
                throw new \RuntimeException('timed out');
            }
        });
        try {
            $job->handle();
            $this->fail('The job should stop.');
        } catch (\RuntimeException) {
        }
        Flow::flushEventListeners();
        $sent = count($this->sentMessages());

        $fresh->failed(new \RuntimeException('timed out'));

        $this->assertCount($sent, $this->sentMessages());
        $this->assertNotSame('writing', $this->flowSession()?->state['phase'] ?? null);
        $this->assertSame('Lumora: we could not confirm that the customer got the result of their request from the flow. Check the request in Lumora and contact the customer.', ChatTicketLog::latest('id')->value('description'));
    }

    /** سطر «لم نتأكد» كُتب ثم توقفت المهمة: لا يُضاف سطر يناقضه. */
    public function test_a_job_that_stops_after_the_unknown_line_adds_no_other_line(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $job = $this->pushedJob();
        $fresh = unserialize(serialize($job));
        $this->when('POST', '/bookings', fn () => $this->timeout());
        $this->travel(11)->minutes();

        Flow::retrieved(fn () => throw new \RuntimeException('timed out'));
        try {
            $job->handle();
            $this->fail('The job should stop.');
        } catch (\RuntimeException) {
        }
        Flow::flushEventListeners();

        $fresh->failed(new \RuntimeException('timed out'));

        $this->assertSame(['Lumora: a booking from the flow is not confirmed yet. Check the customer bookings in Lumora.'], ChatTicketLog::pluck('description')->all());
        $this->assertNotSame('writing', $this->flowSession()?->state['phase'] ?? null);
    }

    /** رسالة النتيجة لم تصل (خطأ واتساب): الموظف لا يُقال له إنها وصلت. */
    public function test_a_result_that_was_not_sent_tells_the_staff(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $job = $this->pushedJob();
        FlowUserData::where('contact_id', $this->contact->id)->delete();
        $this->fakeGraphSequence([131026]);

        $job->handle();

        $this->assertSame('booked', LumoraBookingAttempt::sole()->status);
        $this->assertSame('Lumora: we could not confirm that the customer got the result of their request from the flow. Check the request in Lumora and contact the customer.', ChatTicketLog::latest('id')->value('description'));
    }

    /** بلغت المنشأة حد رسائل الشهر أثناء الكتابة: لا رسالة لسارة، وسطر للموظف ليخبرها. */
    public function test_the_monthly_limit_during_the_write_leaves_a_staff_line(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $sent = count($this->sentMessages());
        \App\Models\Subscription::where('organization_id', $this->organization->id)->first()->plan
            ->update(['metadata' => json_encode(['addons' => ['Lumora' => true, 'Flow builder' => true], 'message_limit' => 0])]);
        \Illuminate\Support\Facades\Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');

        $this->pushedJob()->handle();

        $this->assertCount($sent, $this->sentMessages());
        $this->assertSame('Lumora: the monthly message limit is reached, so the customer did not get the result of their request from the flow. Check the request in Lumora and contact the customer.', ChatTicketLog::latest('id')->value('description'));
    }

    /** الخانات مشغولة لحظة الحجز نفسها (بعد القراءات): يُعاد الحجز ولا تصل سارة «تعذّر». */
    public function test_busy_slots_at_the_booking_itself_retry_the_booking(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        // آخر قراءة قبل الإرسال: حجوزات سارة (فحص التداخل). بعدها تنشغل خانتا
        // الخلفية (مزامنة وأحداث)، فيُرفض الإرسال نفسه بـ BUSY.
        $this->override = function (HttpRequest $r) {
            if ($r->method() === 'GET' && $this->path($r) === '/bookings') {
                foreach ([4, 5] as $n) {
                    $key = "lumora_slot_{$this->connection->id}_{$n}";
                    \Illuminate\Support\Facades\Cache::lock($key)->forceRelease();
                    \Illuminate\Support\Facades\Cache::lock($key, 120)->get();
                }
            }

            return null;
        };

        $this->pushedJob()->handle();

        Queue::assertPushed(LumoraFlowWriteJob::class, 2);
        $this->assertSame([], $this->posts('/bookings'));
        $this->assertSame('writing', $this->flowSession()->state['phase']);
        $this->assertSame(0, LumoraBookingAttempt::count());
    }

    /** مهمة الكتابة لم تُرسل أصلاً: بعد 15 دقيقة رسالة سارة لا تُبتلع. */
    public function test_a_write_that_never_reports_back_frees_the_customer(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');

        $this->travel(16)->minutes();
        $this->receive('مرحبا');

        $this->assertContains('نعتذر، سيتواصل معك فريقنا', $this->sentBodies());
        $this->assertNotSame('writing', $this->flowSession()?->state['phase'] ?? null);
    }

    /** المزامنة والأحداث تشغل خانتي الخلفية: أسئلة سارة تعمل، والحجز ينتظر ولا يفشل. */
    public function test_busy_background_slots_do_not_send_the_customer_to_failed(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $held = [];
        foreach ([4, 5] as $n) {
            $held[] = $lock = \Illuminate\Support\Facades\Cache::lock("lumora_slot_{$this->connection->id}_{$n}", 120);
            $this->assertTrue($lock->get());
        }

        $this->upToConfirm();
        $this->choose('تأكيد');
        $this->pushedJob()->handle();

        Queue::assertPushed(LumoraFlowWriteJob::class, 2);
        $this->assertSame('writing', $this->flowSession()->state['phase']);
        $this->assertSame([], $this->posts('/bookings'));

        foreach ($held as $lock) {
            $lock->release();
        }
        $retry = collect(Queue::pushed(LumoraFlowWriteJob::class))->last();
        $retry->handle();

        $this->assertSame('booked', LumoraBookingAttempt::sole()->status);
        $this->assertStringStartsWith('تم LUM-2026-000001', $this->lastBody());
    }

    /** أول سؤال تعطّل في منتصفه: رسالة سارة التالية تبدأ الخطوة من جديد ولا تنهي المسار. */
    public function test_a_step_that_broke_while_starting_starts_again(): void
    {
        $this->lumoraFlow();
        $this->override = fn (HttpRequest $r) => $this->path($r) === '/services' ? throw new \RuntimeException('worker stopped') : null;
        try {
            $this->receive('احجز');
        } catch (\RuntimeException) {
        }
        $this->override = null;

        $this->receive('مرحبا');

        $this->assertSame(['قص شعر', 'صبغة'], array_column($this->lastChoices(), 'title'));
        $this->assertSame('service', $this->flowSession()->state['phase']);
    }

    /** سارة بدأت المسار من جديد ووصلت للتأكيد ثانية: المهمة القديمة لا تكمل جلستها الجديدة. */
    public function test_an_old_write_does_not_continue_a_new_session(): void
    {
        Queue::fake();
        $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $old = $this->pushedJob();

        $session = $this->flowSession();
        $session->delete();
        FlowUserData::create(['contact_id' => $session->contact_id, 'flow_id' => $session->flow_id, 'current_step' => $session->current_step, 'state' => $session->state]);

        $old->handle();

        $this->assertSame('writing', $this->flowSession()->state['phase']);
        $this->assertNotContains('تم LUM-2026-000001 يوم الأحد 20 ديسمبر الساعة 8:30 م (صبغة)', $this->sentBodies());
    }

    /** التاجر لم يوصل «تعذّر»: سارة تعرف النتيجة رغم ذلك. */
    public function test_an_unconnected_exit_still_tells_the_customer(): void
    {
        Queue::fake();
        $this->makeFlow([
            $this->startNode('keywords', 'احجز'),
            $this->actionNode('2', 'lumora', ['mode' => 'book', 'branch_id' => self::BRANCH, 'service_ids' => [self::SERVICE, self::SERVICE_2], 'choose_employee' => false, 'intro' => '', 'language' => 'ar']),
            $this->textNode('3', 'تم {lumora_reference}'),
        ], [['1', '2'], ['2', '3', 'done']]);
        $this->upToConfirm();
        $this->choose('تأكيد');
        $this->when('POST', '/bookings', fn () => $this->error(422, 'validation_failed'));

        $this->pushedJob()->handle();

        $this->assertSame('عذراً، لم نتمكن من إكمال طلبك. سيتواصل معك فريقنا.', $this->lastBody());
        $this->assertSame('Lumora: the customer request from the flow could not be completed, and the customer got an apology.', ChatTicketLog::latest('id')->value('description'));
        $this->assertNull($this->flowSession());
    }

    /** المسار أُوقف أثناء الكتابة: النتيجة تصل لسارة، وما بعد الخطوة لا يُرسل. */
    public function test_a_flow_stopped_during_the_write_only_sends_the_result(): void
    {
        Queue::fake();
        $flow = $this->lumoraFlow();
        $this->upToConfirm();
        $this->choose('تأكيد');
        $flow->update(['status' => 'inactive']);

        $this->pushedJob()->handle();

        $this->assertSame('تم تأكيد حجزك LUM-2026-000001 يوم الأحد 20 ديسمبر الساعة 8:30 م.', $this->lastBody());
        $this->assertNotContains('تم LUM-2026-000001 يوم الأحد 20 ديسمبر الساعة 8:30 م (صبغة)', $this->sentBodies());
        $this->assertNull($this->flowSession());
    }

    /** لسارة 26 حجزاً في 2027 وحجز واحد قريب: القائمة تبدأ بالأقرب. */
    public function test_the_nearest_bookings_come_first_beyond_the_first_page(): void
    {
        $this->bookings = [$this->booking('b-near', ['reference' => 'LUM-2026-000005'])];
        for ($i = 1; $i <= 26; $i++) {
            $this->bookings[] = $this->booking("b-{$i}", ['reference' => sprintf('LUM-2027-%06d', $i), 'start_at' => sprintf('2027-01-%02dT07:00:00Z', $i), 'end_at' => sprintf('2027-01-%02dT07:30:00Z', $i)]);
        }
        $this->modeFlow('list');

        $this->receive('احجز');

        $this->assertSame('تم LUM-2026-000005 يوم الأحد 20 ديسمبر الساعة 8:30 م (صبغة)', $this->lastBody());
    }

    /** حجز الساعة 11:55 م بتوقيت الرياض، والخادم بتوقيت UTC: اليوم والوقت للفرع. */
    public function test_booking_values_use_the_branch_time_zone(): void
    {
        $this->lumoraFlow();
        $this->override = fn (HttpRequest $r) => $r->method() === 'POST' && $this->path($r) === '/bookings'
            ? $this->data($this->booking('late', ['reference' => 'LUM-2026-000002', 'start_at' => '2026-12-03T20:55:00Z', 'end_at' => '2026-12-03T21:25:00Z']), 201)
            : null;

        $this->upToConfirm();
        $this->choose('تأكيد');

        $this->assertSame('تم LUM-2026-000002 يوم الخميس 3 ديسمبر الساعة 11:55 م (صبغة)', $this->lastBody());
    }

    public function test_long_service_names_are_cut_to_whatsapp_limits_and_stay_distinct(): void
    {
        $this->services[0]['name'] = 'قص شعر مع استشوار وتصفيف كامل';
        $this->services[1]['name'] = 'قص شعر مع استشوار وتصفيف كامل للعروس';
        $this->lumoraFlow();

        $this->receive('احجز');

        $titles = array_column($this->lastChoices(), 'title');
        $this->assertSame(2, count(array_unique($titles)));
        foreach ($titles as $title) {
            $this->assertLessThanOrEqual(24, mb_strlen($title));
        }
    }

    public function test_choosing_the_employee(): void
    {
        $this->lumoraFlow(['choose_employee' => true]);

        $this->receive('احجز');
        $this->choose('قص شعر');
        $this->assertSame(['منى', 'هند', 'أي موظف'], array_column($this->lastChoices(), 'title'));

        $this->choose('هند');
        $this->choose('الثلاثاء 1/12');
        $this->choose('5:00 م');
        $this->choose('تأكيد');

        $this->assertSame(self::EMPLOYEE_2, $this->posts('/bookings')[0]->data()['employee_id']);
    }

    // ------------------------------------------------- تغيير الموعد والإلغاء والعرض

    private function modeFlow(string $mode): Flow
    {
        return $this->lumoraFlow(['mode' => $mode]);
    }

    public function test_reschedule_moves_the_chosen_booking(): void
    {
        $this->bookings = [
            $this->booking('b-far', ['reference' => 'LUM-2026-000004', 'start_at' => '2026-12-20T17:30:00Z', 'end_at' => '2026-12-20T18:00:00Z']),
            $this->booking('b-past', ['start_at' => '2026-11-20T17:30:00Z', 'end_at' => '2026-11-20T18:00:00Z']),
            $this->booking('b-cancelled', ['status' => 'cancelled', 'start_at' => '2026-12-22T17:30:00Z', 'end_at' => '2026-12-22T18:00:00Z']),
        ];
        $this->modeFlow('reschedule');

        $this->receive('احجز');
        $this->assertSame(['الأحد 20/12 8:30 م'], array_column($this->lastChoices(), 'title'));

        $this->choose('الأحد 20/12 8:30 م');
        $this->choose('الثلاثاء 1/12');
        $this->choose('5:00 م');
        $this->assertSame('نقل الحجز LUM-2026-000004 إلى الخميس 3 ديسمبر الساعة 5:00 م؟', $this->lastBody());
        $this->choose('تأكيد');

        $this->assertSame('2026-12-03T14:00:00Z', $this->bookings[0]['start_at']);
        $this->assertSame('تم LUM-2026-000004 يوم الخميس 3 ديسمبر الساعة 5:00 م (صبغة)', $this->lastBody());
    }

    public function test_cancel_with_a_reason(): void
    {
        $this->bookings = [$this->booking('b-1', ['reference' => 'LUM-2026-000005'])];
        $this->reasons = [$this->reason('r-1', 'ظرف طارئ'), $this->reason('r-2', 'غيّرت رأيي')];
        $this->modeFlow('cancel');

        $this->receive('احجز');
        $this->choose('الأحد 20/12 8:30 م');
        $this->assertSame(['ظرف طارئ', 'غيّرت رأيي'], array_column($this->lastChoices(), 'title'));
        $this->choose('غيّرت رأيي');
        $this->assertSame(['إلغاء الحجز', 'إبقاء الحجز'], array_column($this->lastChoices(), 'title'));
        $this->choose('إلغاء الحجز');

        $this->assertSame('cancelled', $this->bookings[0]['status']);
        $this->assertSame('r-2', $this->bookings[0]['cancellation_reason_id']);
        $this->assertSame('تم LUM-2026-000005 يوم الأحد 20 ديسمبر الساعة 8:30 م (صبغة)', $this->lastBody());
    }

    public function test_keeping_the_booking_ends_in_failed_without_cancelling(): void
    {
        $this->bookings = [$this->booking('b-1')];
        $this->reasons = [$this->reason('r-1', 'ظرف طارئ')];
        $this->modeFlow('cancel');

        $this->receive('احجز');
        $this->choose('الأحد 20/12 8:30 م');
        $this->choose('ظرف طارئ');
        $this->choose('إبقاء الحجز');

        $this->assertSame('pending', $this->bookings[0]['status']);
        $this->assertSame([], $this->posts('/bookings/b-1/cancel'));
    }

    public function test_list_shows_the_upcoming_bookings(): void
    {
        $this->bookings = [
            $this->booking('b-2', ['reference' => 'LUM-2026-000006', 'start_at' => '2026-12-22T07:00:00Z', 'end_at' => '2026-12-22T07:30:00Z']),
            $this->booking('b-1', ['reference' => 'LUM-2026-000005']),
        ];
        $this->modeFlow('list');

        $this->receive('احجز');

        $bodies = $this->sentBodies();
        $this->assertSame("حجوزاتك القادمة:\n• الأحد 20 ديسمبر 8:30 م - صبغة (LUM-2026-000005)\n• الثلاثاء 22 ديسمبر 10:00 ص - صبغة (LUM-2026-000006)", $bodies[count($bodies) - 2]);
        $this->assertSame('تم LUM-2026-000005 يوم الأحد 20 ديسمبر الساعة 8:30 م (صبغة)', end($bodies));
    }

    /** حجز بموظفتين لا يُعرض لتغيير الموعد، ويُعرض للإلغاء. */
    public function test_a_booking_with_two_employees_is_not_offered_for_a_new_time(): void
    {
        $two = $this->booking('b-two', ['reference' => 'LUM-2026-000006', 'start_at' => '2026-12-22T07:00:00Z', 'end_at' => '2026-12-22T08:00:00Z', 'services' => [
            ['service_id' => self::SERVICE, 'service_name' => 'قص', 'employee_id' => self::EMPLOYEE, 'employee_name' => 'منى', 'quantity' => 1, 'price' => 100],
            ['service_id' => self::SERVICE_2, 'service_name' => 'صبغة', 'employee_id' => self::EMPLOYEE_2, 'employee_name' => 'هبة', 'quantity' => 1, 'price' => 290],
        ]]);
        $this->bookings = [$this->booking('b-far', ['reference' => 'LUM-2026-000004']), $two];
        $this->modeFlow('reschedule');
        $this->receive('احجز');
        $this->assertSame(['الأحد 20/12 8:30 م'], array_column($this->lastChoices(), 'title'));
    }

    public function test_only_bookings_with_two_employees_end_in_failed_for_a_new_time(): void
    {
        $this->bookings = [$this->booking('b-two', ['services' => [
            ['service_id' => self::SERVICE, 'service_name' => 'قص', 'employee_id' => self::EMPLOYEE, 'employee_name' => 'منى', 'quantity' => 1, 'price' => 100],
            ['service_id' => self::SERVICE_2, 'service_name' => 'صبغة', 'employee_id' => self::EMPLOYEE_2, 'employee_name' => 'هبة', 'quantity' => 1, 'price' => 290],
        ]])];
        $this->modeFlow('reschedule');
        $this->receive('احجز');
        $this->assertSame(['نعتذر، سيتواصل معك فريقنا'], $this->sentBodies());
    }

    public function test_a_booking_with_two_employees_can_still_be_cancelled(): void
    {
        $this->bookings = [$this->booking('b-two', ['services' => [
            ['service_id' => self::SERVICE, 'service_name' => 'قص', 'employee_id' => self::EMPLOYEE, 'employee_name' => 'منى', 'quantity' => 1, 'price' => 100],
            ['service_id' => self::SERVICE_2, 'service_name' => 'صبغة', 'employee_id' => self::EMPLOYEE_2, 'employee_name' => 'هبة', 'quantity' => 1, 'price' => 290],
        ]])];
        $this->modeFlow('cancel');
        $this->receive('احجز');
        $this->assertSame(['الأحد 20/12 8:30 م'], array_column($this->lastChoices(), 'title'));
    }

    public function test_no_upcoming_bookings_end_in_failed(): void
    {
        $this->bookings = [$this->booking('b-past', ['start_at' => '2026-11-20T17:30:00Z', 'end_at' => '2026-11-20T18:00:00Z'])];
        $this->modeFlow('reschedule');

        $this->receive('احجز');

        $this->assertSame(['نعتذر، سيتواصل معك فريقنا'], $this->sentBodies());
    }

    public function test_a_keyword_for_another_flow_leaves_the_lumora_step(): void
    {
        $this->lumoraFlow();
        $this->makeFlow([$this->startNode('keywords', 'menu'), $this->textNode('2', 'القائمة')], [['1', '2']]);
        $this->receive('احجز');

        $this->receive('menu');

        $this->assertSame('القائمة', $this->lastBody());
    }

    // ------------------------------------------------- المحرّر

    public function test_the_editor_offers_the_lumora_step_only_when_connected(): void
    {
        $flow = $this->lumoraFlow();

        $this->as($this->owner)->get("/automation/flows/{$flow->uuid}")
            ->assertInertia(fn ($page) => $page->where('availableActions', fn ($actions) => collect($actions)->contains('lumora'))
                ->where('lumora.branches.0.id', self::BRANCH));

        $this->connection->delete();
        $this->as($this->owner)->get("/automation/flows/{$flow->uuid}")
            ->assertInertia(fn ($page) => $page->where('availableActions', fn ($actions) => !collect($actions)->contains('lumora'))->where('lumora', null));
    }

    public function test_the_editor_lists_a_branch_services(): void
    {
        $this->as($this->owner)->getJson('/automation/flows/lumora/services?branch_id=' . self::BRANCH)
            ->assertOk()->assertJsonPath('services.*.name', ['قص شعر', 'صبغة'])->assertJsonPath('required_fields', false);

        $this->as($this->owner)->getJson('/automation/flows/lumora/services?branch_id=other')->assertStatus(422);
    }

    public function test_saving_a_lumora_step_checks_its_settings(): void
    {
        $flow = $this->lumoraFlow(['service_ids' => []]);
        $save = fn (array $metadata) => $this->as($this->owner)->putJson("/automation/flows/{$flow->uuid}", ['name' => $flow->name, 'metadata' => json_encode($metadata)]);
        $metadata = json_decode($flow->metadata, true);

        $save($metadata)->assertJsonPath('success', false)->assertJsonPath('errors.0.message', 'Choose 1 to 10 services for the booking.');

        $metadata['nodes'][1]['data']['config']['service_ids'] = [self::SERVICE];
        $save($metadata)->assertJsonPath('success', true);
    }
}
