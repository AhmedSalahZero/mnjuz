<?php

namespace Tests\Feature\FlowBuilder;

use App\Models\Chat;
use App\Services\AutoReplyService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Modules\FlowBuilder\Jobs\ProcessDelayedFlowJob;
use Modules\FlowBuilder\Models\Flow;

/**
 * «إعادة تشغيل المسار لجهة الاتصال» بعد انقطاع (trigger_timeout).
 *
 * مسار الترحيب W (أول رسالة، إعادة تشغيل بعد 24 ساعة) يبدأ من جديد حين
 * تعود جهة الاتصال بعد صمت أطول من المدة. الثغرة: جلسة قديمة متوقّفة في
 * مسار آخر بلا مدة (مسار الكلمة «menu») كانت تبتلع تلك الرسالة، فلا يعمل
 * الترحيب معها ولا مع ما بعدها (الفجوة بعدها دقائق لا ساعات).
 */
class FlowRerunTest extends FlowBuilderTestCase
{
    private const WELCOME = 'أهلاً بك من جديد! كيف نخدمك؟';
    private const DAY = 1440;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function welcomeFlow(array $attributes = []): Flow
    {
        return $this->makeFlow(
            [$this->startNode('first_message', null, self::DAY), $this->textNode('2', self::WELCOME)],
            [['1', '2']],
            array_merge(['trigger_timeout' => self::DAY], $attributes),
        );
    }

    /** مسار «menu» ينتهي بنصّ (لا مخرج بعده): الجلسة تبقى متوقّفة عليه. */
    private function menuEndingFlow(): Flow
    {
        return $this->makeFlow(
            [$this->startNode('keywords', 'menu'), $this->textNode('2', 'هذه قائمتنا')],
            [['1', '2']],
        );
    }

    /** مسار «menu» يسأل بأزرار: الجلسة تنتظر الجواب. */
    private function menuQuestionFlow(): Flow
    {
        return $this->makeFlow([
            $this->startNode('keywords', 'menu'),
            $this->buttonsNode('2', 'اختر القسم', ['المبيعات', 'الدعم']),
            $this->textNode('3', 'قسم المبيعات'),
            $this->textNode('4', 'قسم الدعم'),
        ], [['1', '2'], ['2', '3', 'a'], ['2', '4', 'b']]);
    }

    /**
     * سجلّ جهة الاتصال: رسالة قديمة جداً (فلا تكون «menu» أوّل رسالة في
     * عمرها)، ثم «menu» قبل $hoursAgo ساعة تفتح جلسة المسار الآخر.
     */
    private function contactUsedMenu(int $hoursAgo): void
    {
        $this->stamp($this->inbound('رسالة قديمة'), now()->subDays(10));
        $this->receiveAt('menu', now()->subHours($hoursAgo));

        $this->assertNotNull($this->flowSession(), 'precondition: menu opened a session');
    }

    /**
     * رسالة واردة في وقتٍ معيّن، كما يحفظها الإنتاج: created_at بتوقيت UTC
     * يكتبه التطبيق (InboundMessageRecorder)، لا قيمة القاعدة الافتراضية
     * التي تتبع توقيت خادمها. الجلسة تُحدَّث في الوقت نفسه.
     */
    private function receiveAt(string $body, Carbon $at): Chat
    {
        return $this->deliverAt($this->inbound($body), $at);
    }

    private function pressAt(string $title, Carbon $at): Chat
    {
        $chat = Chat::create([
            'organization_id' => $this->organization->id,
            'contact_id' => $this->contact->id,
            'type' => 'inbound',
            'metadata' => json_encode(['type' => 'interactive', 'interactive' => [
                'type' => 'button_reply',
                'button_reply' => ['id' => 'button1', 'title' => $title],
            ]]),
            'status' => 'delivered',
        ]);

        return $this->deliverAt($chat, $at);
    }

    private function deliverAt(Chat $chat, Carbon $at): Chat
    {
        $at = $at->copy();
        $this->stamp($chat, $at);

        $this->travelTo($at);
        app(AutoReplyService::class)->checkAutoReply(Chat::find($chat->id), false);
        $this->travelBack();

        return $chat;
    }

    private function stamp(Chat $chat, Carbon $at): void
    {
        DB::table('chats')->where('id', $chat->id)->update(['created_at' => $at->copy()->utc()->toDateTimeString()]);
    }

    private function welcomeCount(): int
    {
        return count(array_filter($this->sentBodies(), fn ($body) => $body === self::WELCOME));
    }

    // ───────────────────── الثغرة ─────────────────────

    public function test_a_session_parked_on_the_last_step_of_another_flow_does_not_block_the_rerun(): void
    {
        $welcome = $this->welcomeFlow();
        $this->menuEndingFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(1, $this->welcomeCount(), 'العائد بعد يومين يجب أن يصله الترحيب');
        $this->assertSame($welcome->id, (int) $this->flowSession()?->flow_id);
    }

    public function test_a_stale_question_of_another_flow_yields_to_the_rerun(): void
    {
        $welcome = $this->welcomeFlow();
        $this->menuQuestionFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(['اختر القسم', self::WELCOME], $this->sentBodies(), 'لا يُعاد سؤال عمره يومان، بل يبدأ الترحيب');
        $this->assertSame($welcome->id, (int) $this->flowSession()?->flow_id);
    }

    public function test_the_welcome_is_sent_once_not_on_every_following_message(): void
    {
        $this->welcomeFlow();
        $this->menuEndingFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('مرحبا', now());
        $this->receiveAt('عندي سؤال', now()->addMinute());

        $this->assertSame(1, $this->welcomeCount());
    }

    // ───────────────────── ما لا يتغيّر ─────────────────────

    /**
     * سؤال تحرّكت إليه الجلسة قبل ساعة (خطوة بعد تأخير مثلاً) ليس قديماً،
     * ولو صمتت جهة الاتصال 30 ساعة: جوابها يذهب للسؤال.
     */
    public function test_a_question_the_session_moved_to_recently_is_answered_not_hijacked(): void
    {
        $this->welcomeFlow();
        $this->menuQuestionFlow();
        $this->contactUsedMenu(30);
        DB::table('flow_user_data')->where('contact_id', $this->contact->id)->update(['updated_at' => now()->subHour()]);

        $this->pressAt('المبيعات', now());

        $this->assertSame(['اختر القسم', 'قسم المبيعات'], $this->sentBodies());
        $this->assertSame(0, $this->welcomeCount());
    }

    public function test_a_session_waiting_on_a_delay_is_left_for_its_job(): void
    {
        $this->welcomeFlow();
        $this->makeFlow([
            $this->startNode('keywords', 'menu'),
            $this->actionNode('3', 'delay', ['duration' => 3000]),
            $this->textNode('4', 'تذكير'),
        ], [['1', '3'], ['3', '4']]);
        $this->contactUsedMenu(48);
        $this->assertSame('3', (string) $this->flowSession()->current_step);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(0, $this->welcomeCount(), 'التذكير المنتظر لا يُلغى');
        $this->assertSame('3', (string) $this->flowSession()?->current_step);

        Queue::assertPushed(ProcessDelayedFlowJob::class, function (ProcessDelayedFlowJob $job) {
            $job->handle();

            return true;
        });
        $this->assertSame('تذكير', last($this->sentBodies()));
    }

    /**
     * طُلب موقع جهة الاتصال فأرسلته في اليوم التالي: هذا جواب الخطوة، لا
     * بداية محادثة جديدة. والموقع لا يبدأ مساراً أصلاً، فهجر جلسته يُضيعه.
     */
    public function test_a_location_shared_the_next_day_still_answers_its_request(): void
    {
        $this->welcomeFlow();
        $this->makeFlow([
            $this->startNode('keywords', 'menu'),
            [
                'id' => '2',
                'type' => 'location_request',
                'label' => 'location_request node',
                'position' => ['x' => 0, 'y' => 0],
                'data' => ['title' => 'location_request', 'metadata' => ['fields' => ['type' => 'location request', 'body' => 'شاركنا موقعك']]],
            ],
            $this->textNode('3', 'شكراً، وصلنا موقعك'),
        ], [['1', '2'], ['2', '3']]);
        $this->contactUsedMenu(30);

        $location = Chat::create([
            'organization_id' => $this->organization->id,
            'contact_id' => $this->contact->id,
            'type' => 'inbound',
            'metadata' => json_encode(['type' => 'location', 'location' => ['latitude' => 24.7136, 'longitude' => 46.6753]]),
            'status' => 'delivered',
        ]);
        $this->deliverAt($location, now());

        $this->assertSame(['شاركنا موقعك', 'شكراً، وصلنا موقعك'], $this->sentBodies());
        $this->assertSame(0, $this->welcomeCount());
    }

    public function test_a_keyword_still_wins_over_the_rerun(): void
    {
        $this->welcomeFlow();
        $this->menuEndingFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('menu', now());

        $this->assertSame(['هذه قائمتنا', 'هذه قائمتنا'], $this->sentBodies());
        $this->assertSame(0, $this->welcomeCount());
    }

    public function test_without_a_rerun_flow_a_stale_question_is_repeated_as_before(): void
    {
        $this->makeFlow(
            [$this->startNode('first_message'), $this->textNode('2', self::WELCOME)],
            [['1', '2']],
        ); // بلا مدة
        $this->menuQuestionFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(['اختر القسم', 'اختر القسم'], $this->sentBodies());
    }

    public function test_a_rerun_flow_of_another_organization_never_takes_over(): void
    {
        $other = $this->makeOrganization(\App\Models\User::factory()->create(['role' => 'user']));
        $this->welcomeFlow(['organization_id' => $other->id]);
        $this->menuQuestionFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(['اختر القسم', 'اختر القسم'], $this->sentBodies());
    }

    public function test_a_rerun_flow_of_another_channel_never_takes_over(): void
    {
        $this->welcomeFlow(['channels' => ['webchat']]);
        $this->menuQuestionFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(['اختر القسم', 'اختر القسم'], $this->sentBodies());
    }

    public function test_an_inactive_rerun_flow_never_takes_over(): void
    {
        $this->welcomeFlow(['status' => 'inactive']);
        $this->menuQuestionFlow();
        $this->contactUsedMenu(48);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(['اختر القسم', 'اختر القسم'], $this->sentBodies());
    }

    public function test_within_the_period_the_other_flow_keeps_its_session(): void
    {
        $this->welcomeFlow();
        $this->menuQuestionFlow();
        $this->contactUsedMenu(5);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(['اختر القسم', 'اختر القسم'], $this->sentBodies(), 'خمس ساعات أقل من المدة');
        $this->assertSame(0, $this->welcomeCount());
    }

    /** الترحيب نفسه بجلسة متوقّفة عمرها يومان: كما كان (sessionHasExpired). */
    public function test_the_welcome_flows_own_stale_session_still_restarts_it(): void
    {
        $welcome = $this->welcomeFlow();

        $this->receiveAt('السلام عليكم', now()->subDays(2));
        $this->assertSame($welcome->id, (int) $this->flowSession()->flow_id);

        $this->receiveAt('مرحبا', now());

        $this->assertSame(2, $this->welcomeCount());
    }
}
