<?php

namespace Tests\Feature\Chat;

use App\Events\ConversationAssigneeChanged;
use App\Events\NewChatEvent;
use App\Jobs\SendMediaJob;
use App\Models\Chat;
use App\Models\ChatLog;
use App\Models\ChatTicket;
use App\Models\ChatTicketLog;
use App\Models\Team;
use App\Models\Template;
use App\Models\User;
use App\Services\Chat\ReplyGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * «أول من يرد يستلم المحادثة» من صندوق الوارد على الويب.
 *
 * طلب التاجر: عشر رسائل وصلت، خليل ردّ على الأولى ⇒ يراها الباقون ويعرفون
 * أنها مع خليل، ولا يردّ عليها غيره. فحين يُفعَّل الخيار (في «يدوي» و«مشترك
 * للجميع») يستلم المحادثة أوّلُ موظف يرسل فيها، ولا يرسل فيها بعدها إلا هو —
 * ولا المالك ولا المدير حتى يُسندوها لأنفسهم.
 */
class ClaimOnReplyTest extends FlowBuilderTestCase
{
    private User $sara;
    private User $khalil;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([NewChatEvent::class, ConversationAssigneeChanged::class]);
        Storage::fake('local');
        // الملفات تُرسل من الطابور (SendMediaJob) كما في الصفحة: الإرسال هنا إلقاؤها فيه.
        Bus::fake([SendMediaJob::class]);

        $this->sara = $this->member('سارة', 'أحمد', 'agent');
        $this->khalil = $this->member('خليل', 'منصور', 'agent');
        $this->manager = $this->member('مدير', 'الفرع', 'manager');

        $this->contact->forceFill(['last_inbound_chat_created_at' => now(), 'latest_chat_created_at' => now()])->save();
        Chat::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'contact_id' => $this->contact->id,
            'type' => 'inbound',
            'status' => 'delivered',
            'metadata' => json_encode(['type' => 'text', 'text' => ['body' => 'السلام عليكم']]),
            'created_at' => now(),
        ]);
        ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => null, 'status' => 'open', 'is_latest' => true]);

        $this->tickets(['assignment_mode' => 'shared', 'claim_on_reply' => true]);
    }

    private function member(string $first, string $last, string $role, array $team = []): User
    {
        $user = User::factory()->create(['role' => 'user', 'first_name' => $first, 'last_name' => $last]);
        Team::factory()->create(array_merge([
            'user_id' => $user->id,
            'organization_id' => $this->organization->id,
            'role' => $role,
            'created_by' => $this->owner->id,
        ], $team));

        return $user;
    }

    private function tickets(array $settings, bool $active = true): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = array_merge(
            ['active' => $active, 'auto_assignment' => false, 'allow_agents_to_view_all_chats' => true],
            $settings
        );
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();
        Cache::forget("org_settings_{$this->organization->id}");
    }

    private function assignTo(?User $user): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $user?->id]);
    }

    private function assignee(): ?int
    {
        $id = ChatTicket::where('contact_id', $this->contact->id)->where('is_latest', true)->value('assigned_to');

        return $id !== null ? (int) $id : null;
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['current_organization' => $this->organization->id]);
    }

    private function replies(User $user, string $text = 'أهلاً بك'): TestResponse
    {
        return $this->as($user)->post('/chats', ['uuid' => (string) $this->contact->uuid, 'message' => $text, 'type' => 'text'], ['Accept' => 'application/json']);
    }

    private function assertRefusedFor(TestResponse $response, User $holder): void
    {
        $response->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', ReplyGuard::ASSIGNED_TO_OTHER)
            ->assertJsonPath('assignee.id', $holder->id);
        $this->assertStringContainsString($holder->first_name, (string) $response->json('message'));
    }

    /** @return array<int, array<string, mixed>> */
    private function claims(): array
    {
        return collect(Event::dispatched(ConversationAssigneeChanged::class))
            ->map(fn ($call) => $call[0]->broadcastWith())
            ->filter(fn ($payload) => $payload['via'] === 'claim')
            ->values()
            ->all();
    }

    // ───────────────────── الخيار مطفأ: كما كان ─────────────────────

    public function test_with_the_option_off_a_reply_assigns_nobody(): void
    {
        $this->tickets(['assignment_mode' => 'shared']);

        $this->replies($this->sara)->assertOk();
        $this->replies($this->khalil)->assertOk();

        $this->assertNull($this->assignee());
        $this->assertCount(2, $this->sentMessages());
    }

    // ───────────────────── الاستلام ─────────────────────

    /** @return array<string, array{0: string}> */
    public static function claimingModes(): array
    {
        return ['shared with everyone' => ['shared'], 'manual' => ['manual']];
    }

    /** @dataProvider claimingModes */
    public function test_the_first_reply_takes_the_conversation(string $mode): void
    {
        $this->tickets(['assignment_mode' => $mode, 'claim_on_reply' => true]);

        $this->replies($this->sara)->assertOk();

        $this->assertSame($this->sara->id, $this->assignee());
        $ticket = ChatTicket::where('contact_id', $this->contact->id)->first();
        $this->assertTrue((bool) $ticket->assigned_seen, 'she replied, so it is not new to her');
        $this->assertCount(1, $this->sentMessages());

        $log = ChatTicketLog::where('contact_id', $this->contact->id)->latest('id')->first();
        $this->assertSame('Conversation was assigned to سارة أحمد', $log->description);
        $this->assertTrue(ChatLog::where('contact_id', $this->contact->id)->where('entity_type', 'ticket')->where('entity_id', $log->id)->exists());

        $claims = $this->claims();
        $this->assertCount(1, $claims);
        $this->assertSame($this->sara->id, $claims[0]['assigned_to']);
        $this->assertNull($claims[0]['previous_assigned_to']);
    }

    /** @return array<string, array{0: string}> */
    public static function distributingModes(): array
    {
        return ['least busy' => ['auto'], 'take turns' => ['round_robin']];
    }

    /** @dataProvider distributingModes */
    public function test_modes_that_distribute_by_themselves_take_nothing_on_reply(string $mode): void
    {
        $this->tickets(['assignment_mode' => $mode, 'auto_assignment' => true, 'claim_on_reply' => true]);

        $this->replies($this->sara)->assertOk();
        $this->replies($this->khalil)->assertOk();

        $this->assertNull($this->assignee());
        $this->assertSame([], $this->claims());
    }

    public function test_with_ticketing_off_nothing_is_taken(): void
    {
        $this->tickets(['assignment_mode' => 'shared', 'claim_on_reply' => true], active: false);

        $this->replies($this->sara)->assertOk();
        $this->replies($this->khalil)->assertOk();

        $this->assertNull($this->assignee());
    }

    public function test_a_conversation_without_a_ticket_is_sent_and_nothing_is_taken(): void
    {
        ChatTicket::where('contact_id', $this->contact->id)->delete();

        $this->replies($this->sara)->assertOk();

        $this->assertSame(0, ChatTicket::where('contact_id', $this->contact->id)->count());
        $this->assertCount(1, $this->sentMessages());
    }

    // ───────────────────── بعد الاستلام: صاحبها وحده ─────────────────────

    public function test_another_employee_cannot_reply_after_it_was_taken(): void
    {
        $this->replies($this->sara)->assertOk();

        $this->assertRefusedFor($this->replies($this->khalil, 'رد مكرر'), $this->sara);

        $this->assertSame($this->sara->id, $this->assignee());
        $this->assertCount(1, $this->sentMessages(), 'the second reply never reached WhatsApp');
        $this->assertSame(1, Chat::where('contact_id', $this->contact->id)->where('type', 'outbound')->count());
    }

    public function test_the_owner_and_a_manager_cannot_reply_either_until_they_take_it(): void
    {
        $this->replies($this->sara)->assertOk();

        $this->assertRefusedFor($this->replies($this->owner), $this->sara);
        $this->assertRefusedFor($this->replies($this->manager), $this->sara);

        // يُسندها المدير لنفسه ثم يردّ.
        $this->as($this->manager)->put('/tickets/' . $this->contact->uuid . '/assign', ['id' => $this->manager->id])->assertRedirect();
        $this->replies($this->manager)->assertOk();
        $this->assertRefusedFor($this->replies($this->sara), $this->manager);
    }

    public function test_the_assignee_keeps_replying_and_is_taken_only_once(): void
    {
        $this->replies($this->sara)->assertOk();
        $this->replies($this->sara, 'رسالة ثانية')->assertOk();

        $this->assertCount(2, $this->sentMessages());
        $this->assertCount(1, $this->claims());
        $this->assertSame(1, ChatTicketLog::where('contact_id', $this->contact->id)->where('description', 'like', 'Conversation was assigned to%')->count());
    }

    public function test_a_conversation_assigned_before_the_option_belongs_to_its_assignee(): void
    {
        $this->assignTo($this->khalil);

        $this->assertRefusedFor($this->replies($this->sara), $this->khalil);
        $this->replies($this->khalil)->assertOk();
    }

    /** @return array<string, array{0: string}> */
    public static function staleAssignees(): array
    {
        return ['removed from the team' => ['removed'], 'suspended' => ['suspended'], 'account deleted' => ['deleted']];
    }

    /** @dataProvider staleAssignees */
    public function test_an_assignee_who_left_does_not_block_and_the_next_reply_takes_it(string $how): void
    {
        $this->assignTo($this->khalil);
        match ($how) {
            'removed' => Team::where('user_id', $this->khalil->id)->delete(),
            'suspended' => Team::where('user_id', $this->khalil->id)->update(['status' => 'suspended']),
            'deleted' => $this->khalil->delete(),
        };

        $this->replies($this->sara)->assertOk();

        $this->assertSame($this->sara->id, $this->assignee());
        $claims = $this->claims();
        $this->assertCount(1, $claims);
        $this->assertSame($this->khalil->id, $claims[0]['previous_assigned_to']);
    }

    public function test_turning_the_option_off_lets_everyone_reply_again(): void
    {
        $this->replies($this->sara)->assertOk();
        $this->tickets(['assignment_mode' => 'shared', 'claim_on_reply' => false]);

        $this->replies($this->khalil)->assertOk();

        $this->assertSame($this->sara->id, $this->assignee(), 'the earlier assignment stays');
    }

    // ───────────────────── فشل الإرسال ─────────────────────

    /** إرسال مباشر (القالب): رفض واتساب يعيدها كما كانت، ويبقى متاحاً لغيرها. */
    public function test_a_template_that_whatsapp_rejects_gives_the_conversation_back(): void
    {
        $this->fakeGraphSequence([132001]);

        $this->send('template', $this->sara)->assertSessionHas('status.type', 'error');

        $this->assertCount(1, $this->sentMessages(), 'WhatsApp was asked');
        $this->assertNull($this->assignee());
        $this->assertSame([], $this->claims());
        $this->assertSame(0, ChatTicketLog::where('contact_id', $this->contact->id)->where('description', 'like', 'Conversation was assigned to%')->count());

        $this->replies($this->khalil)->assertOk();
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    /**
     * الصفحة ترسل النص مع tempMessageId، فيُرسَل في الخلفية (الطابور). نعدّه
     * ناجحاً لحظة وضعه في الطابور، فتبقى المحادثة مع سارة حتى بعد أن يرفضه
     * واتساب. ولا يصل هذا الرفض إلى الصفحة حالياً.
     */
    public function test_a_queued_text_that_whatsapp_rejects_later_stays_with_its_sender(): void
    {
        $this->fakeGraphSequence([131000]);

        $this->as($this->sara)->post('/chats', [
            'uuid' => (string) $this->contact->uuid,
            'message' => 'تمام، هراجع طلبك',
            'type' => 'text',
            'tempMessageId' => (string) Str::uuid(),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertCount(1, $this->sentMessages(), 'WhatsApp was asked and rejected it');
        $this->assertSame($this->sara->id, $this->assignee());
        $this->assertRefusedFor($this->replies($this->khalil), $this->sara);
    }

    public function test_an_empty_message_takes_nothing(): void
    {
        $this->replies($this->sara, '   ')->assertStatus(422);

        $this->assertNull($this->assignee());
    }

    // ───────────────────── كل أبواب الإرسال من الويب ─────────────────────

    private function approvedTemplate(): Template
    {
        return Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '123',
            'name' => 'welcome',
            'category' => 'UTILITY',
            'language' => 'ar',
            'metadata' => json_encode(['components' => [['type' => 'BODY', 'text' => 'مرحباً']]]),
            'status' => 'APPROVED',
            'created_by' => $this->owner->id,
        ]);
    }

    /**
     * كل ما يرسله الموظف من المحادثة.
     *
     * @return array<string, array{0: string}>
     */
    public static function webSends(): array
    {
        return [
            'text' => ['text'],
            'file' => ['file'],
            'several files' => ['files'],
            'chunked file' => ['chunk'],
            'template' => ['template'],
            'location request' => ['request-location'],
            'location' => ['send-location'],
        ];
    }

    private function send(string $kind, User $user): TestResponse
    {
        $uuid = (string) $this->contact->uuid;
        $json = ['Accept' => 'application/json'];

        return match ($kind) {
            'text' => $this->replies($user),
            'file' => $this->as($user)->post('/chats', ['uuid' => $uuid, 'type' => 'document', 'tempMessageId' => (string) Str::uuid(), 'file' => UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf')], $json),
            'files' => $this->as($user)->post('/chats', ['uuid' => $uuid, 'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')], 'types' => ['document'], 'tempMessageIds' => [(string) Str::uuid()]], $json),
            'chunk' => $this->as($user)->post('/chats/upload/chunk', [
                'upload_id' => Str::random(12), 'index' => 0, 'total' => 1,
                'chunk' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf'),
                'contact_uuid' => $uuid, 'file_name' => 'c.pdf', 'file_type' => 'document',
            ], $json),
            'template' => $this->as($user)->from('/chats/' . $uuid)->post('/chat/' . $uuid . '/send/template', [
                'template' => (string) $this->approvedTemplate()->uuid,
                'header' => ['format' => null, 'parameters' => []],
                'body' => ['text' => 'مرحباً', 'parameters' => []],
                'footer' => ['text' => null],
                'buttons' => [],
            ]),
            'request-location' => $this->as($user)->post('/chat/' . $uuid . '/request-location', ['body' => 'شاركنا موقعك'], $json),
            'send-location' => $this->as($user)->post('/chat/' . $uuid . '/send-location', ['latitude' => 24.7, 'longitude' => 46.6, 'name' => 'المتجر'], $json),
        };
    }

    /** @dataProvider webSends */
    public function test_every_way_of_replying_takes_the_conversation(string $kind): void
    {
        $response = $this->send($kind, $this->sara);

        $this->assertLessThan(400, $response->status(), $kind . ': ' . $response->getContent());
        if ($kind === 'template') {
            $response->assertSessionHas('status.type', 'success');
        }
        $this->assertTrue(count($this->sentMessages()) === 1 || Bus::dispatched(SendMediaJob::class)->count() === 1, "{$kind} sent nothing");
        $this->assertSame($this->sara->id, $this->assignee(), "{$kind} did not take the conversation");
    }

    /** @dataProvider webSends */
    public function test_every_way_of_replying_is_refused_when_someone_else_has_it(string $kind): void
    {
        $this->assignTo($this->khalil);

        $response = $this->send($kind, $this->sara);

        if ($kind === 'template') {
            // صفحة القوالب طلب Inertia: الرفض رسالة خطأ في الجلسة.
            $response->assertRedirect()->assertSessionHas('status.type', 'error')->assertSessionHas('status.code', ReplyGuard::ASSIGNED_TO_OTHER);
        } else {
            $this->assertRefusedFor($response, $this->khalil);
        }

        $this->assertSame([], $this->sentMessages(), "{$kind} reached WhatsApp");
        Bus::assertNotDispatched(SendMediaJob::class);
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    // ───────────────────── السباق ─────────────────────

    /** الاستلام قبل الإرسال: من يصل ثانيةً وأولُهما ما زال يرسل يُرفض. */
    public function test_the_conversation_is_taken_before_the_message_goes_out(): void
    {
        $guard = app(ReplyGuard::class);
        $inner = null;

        $outer = $guard->send($this->contact, $this->sara, function () use ($guard, &$inner) {
            $inner = $guard->send($this->contact->fresh(), $this->khalil, fn () => (object) ['success' => true]);

            return (object) ['success' => true];
        });

        $this->assertSame(true, $outer->success);
        $this->assertInstanceOf(\App\Services\Chat\ReplyRefusal::class, $inner);
        $this->assertSame($this->sara->id, $inner->assignee['id']);
        $this->assertSame($this->sara->id, $this->assignee());
    }

    /**
     * بين قراءة التذكرة وكتابة الاستلام يستلمها غيرها: التحديث الشرطي لا يكتب
     * فوقه، فتُرفض ولا يُرسل شيء.
     */
    public function test_someone_taking_it_between_the_read_and_the_write_wins(): void
    {
        $fired = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$fired) {
            if (!$fired && str_starts_with($query->sql, 'select') && str_contains($query->sql, '`chat_tickets`') && str_contains($query->sql, 'limit 1')) {
                $fired = true;
                \Illuminate\Support\Facades\DB::table('chat_tickets')->where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);
            }
        });
        $sent = false;

        $outcome = app(ReplyGuard::class)->send($this->contact, $this->sara, function () use (&$sent) {
            $sent = true;

            return (object) ['success' => true];
        });

        $this->assertTrue($fired, 'the ticket read was not observed');
        $this->assertInstanceOf(\App\Services\Chat\ReplyRefusal::class, $outcome);
        $this->assertSame($this->khalil->id, $outcome->assignee['id']);
        $this->assertFalse($sent);
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    /** @return array<string, array{0: \Closure}> */
    public static function failedSends(): array
    {
        return [
            'json error' => [fn () => response()->json(['success' => false, 'message' => 'x'], 422)],
            'json success false' => [fn () => response()->json(['success' => false, 'message' => 'x'], 200)],
            'object success false' => [fn () => (object) ['success' => false, 'message' => 'x']],
            'array success false' => [fn () => ['success' => false]],
        ];
    }

    /** @dataProvider failedSends */
    public function test_a_failed_send_gives_the_conversation_back(\Closure $result): void
    {
        $outcome = app(ReplyGuard::class)->send($this->contact, $this->sara, $result);

        $this->assertNotInstanceOf(\App\Services\Chat\ReplyRefusal::class, $outcome);
        $this->assertNull($this->assignee());
        $this->assertSame([], $this->claims());
    }

    public function test_a_send_that_throws_gives_the_conversation_back_and_rethrows(): void
    {
        try {
            app(ReplyGuard::class)->send($this->contact, $this->sara, fn () => throw new \RuntimeException('graph down'));
            $this->fail('expected the exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('graph down', $e->getMessage());
        }

        $this->assertNull($this->assignee());
    }

    /**
     * المدير حوّلها لخليل وإرسال سارة لم ينتهِ بعد: الإسناد الأخير هو ما تعرضه
     * كل الشاشات وسجلّ المحادثة، لا «أُسندت إلى سارة» بعده.
     */
    public function test_a_reassign_during_the_claiming_send_is_what_every_screen_shows(): void
    {
        app(ReplyGuard::class)->send($this->contact, $this->sara, function () {
            $this->contact->fresh()->assignToUserThroughTicket($this->khalil);

            return (object) ['success' => true];
        });

        $this->assertSame($this->khalil->id, $this->assignee());
        $this->assertSame([], $this->claims(), 'no broadcast says Sara has it');
        $last = collect(Event::dispatched(ConversationAssigneeChanged::class))->map(fn ($call) => $call[0])->last();
        $this->assertSame($this->khalil->id, $last->assignedTo);
        $this->assertSame(
            'Conversation was assigned to خليل منصور',
            ChatTicketLog::where('contact_id', $this->contact->id)->orderByDesc('id')->value('description')
        );
    }

    public function test_giving_back_never_undoes_someone_elses_assignment(): void
    {
        app(ReplyGuard::class)->send($this->contact, $this->sara, function () {
            // في أثناء الإرسال أسندها المدير لخليل.
            $this->assignTo($this->khalil);

            return (object) ['success' => false];
        });

        $this->assertSame($this->khalil->id, $this->assignee());
    }

    public function test_a_user_outside_the_team_is_neither_refused_nor_takes_anything(): void
    {
        $this->assignTo($this->khalil);
        $stranger = User::factory()->create(['role' => 'user']);

        $outcome = app(ReplyGuard::class)->send($this->contact, $stranger, fn () => 'sent');
        $this->assertSame('sent', $outcome);
        $this->assertSame('sent', app(ReplyGuard::class)->send($this->contact, null, fn () => 'sent'));
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    // ───────────────────── من يُسند لمن ─────────────────────

    public function test_an_agent_can_take_an_unassigned_conversation_or_hand_his_own_to_a_colleague(): void
    {
        $this->as($this->sara)->put('/tickets/' . $this->contact->uuid . '/assign', ['id' => $this->sara->id])->assertRedirect();
        $this->assertSame($this->sara->id, $this->assignee());

        $this->as($this->sara)->put('/tickets/' . $this->contact->uuid . '/assign', ['id' => $this->khalil->id])->assertRedirect();
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    public function test_an_agent_cannot_take_a_colleagues_conversation(): void
    {
        $this->assignTo($this->khalil);

        $this->as($this->sara)->put('/tickets/' . $this->contact->uuid . '/assign', ['id' => $this->sara->id])
            ->assertRedirect()
            ->assertSessionHas('status.type', 'error')
            ->assertSessionHas('status.code', ReplyGuard::ASSIGNED_TO_OTHER);

        $this->assertSame($this->khalil->id, $this->assignee());
    }

    public function test_owners_and_managers_reassign_freely(): void
    {
        $this->assignTo($this->khalil);

        $this->as($this->owner)->put('/tickets/' . $this->contact->uuid . '/assign', ['id' => $this->sara->id])->assertRedirect();
        $this->assertSame($this->sara->id, $this->assignee());
        $this->as($this->manager)->put('/tickets/' . $this->contact->uuid . '/assign', ['id' => $this->khalil->id])->assertRedirect();
        $this->assertSame($this->khalil->id, $this->assignee());
    }

    public function test_with_the_option_off_an_agent_still_assigns_as_before(): void
    {
        $this->tickets(['assignment_mode' => 'shared']);
        $this->assignTo($this->khalil);

        $this->as($this->sara)->put('/tickets/' . $this->contact->uuid . '/assign', ['id' => $this->sara->id])->assertRedirect();

        $this->assertSame($this->sara->id, $this->assignee());
    }

    // ───────────────────── الإغلاق لا يسلب المحادثة ─────────────────────

    public function test_closing_or_reopening_keeps_the_assignee(): void
    {
        $this->assignTo($this->sara);

        $this->as($this->owner)->put('/tickets/' . $this->contact->uuid . '/update', ['status' => 'closed'])->assertRedirect();
        $this->assertSame($this->sara->id, $this->assignee());
        $this->assertSame('closed', ChatTicket::where('contact_id', $this->contact->id)->value('status'));

        $this->as($this->manager)->put('/tickets/' . $this->contact->uuid . '/update', ['status' => 'open'])->assertRedirect();
        $this->assertSame($this->sara->id, $this->assignee());
    }

    public function test_closing_an_unassigned_conversation_still_gives_it_to_the_closer(): void
    {
        $this->as($this->sara)->put('/tickets/' . $this->contact->uuid . '/update', ['status' => 'closed'])->assertRedirect();

        $this->assertSame($this->sara->id, $this->assignee());
    }

    public function test_with_the_option_off_closing_gives_it_to_the_closer_as_before(): void
    {
        $this->tickets(['assignment_mode' => 'shared']);
        $this->assignTo($this->sara);

        $this->as($this->owner)->put('/tickets/' . $this->contact->uuid . '/update', ['status' => 'closed'])->assertRedirect();

        $this->assertSame($this->owner->id, $this->assignee());
    }

    // ───────────────────── ما تعرفه الصفحة ─────────────────────

    /** @return array<string, mixed> */
    private function replyState(User $viewer): array
    {
        $props = $this->as($viewer)->get('/chats/' . $this->contact->uuid)->assertOk()->viewData('page')['props'];

        return json_decode(json_encode($props['contact']['reply_state']), true);
    }

    public function test_the_open_conversation_tells_each_viewer_whether_they_may_reply(): void
    {
        $this->assignTo($this->sara);

        $mine = $this->replyState($this->sara);
        $this->assertTrue($mine['claim_on_reply']);
        $this->assertSame($this->sara->id, $mine['assigned_to']);
        $this->assertSame('سارة أحمد', $mine['assigned_to_name']);
        $this->assertTrue($mine['can_send']);
        $this->assertNull($mine['blocked_code']);

        $other = $this->replyState($this->khalil);
        $this->assertFalse($other['can_send']);
        $this->assertSame(ReplyGuard::ASSIGNED_TO_OTHER, $other['blocked_code']);
        $this->assertFalse($other['can_assign_self'], 'an agent cannot take a colleague\'s conversation');
        $this->assertFalse($other['can_take_over']);

        $owner = $this->replyState($this->owner);
        $this->assertFalse($owner['can_send']);
        $this->assertTrue($owner['can_assign_self']);
        $this->assertTrue($owner['can_take_over']);
        $this->assertTrue($this->replyState($this->manager)['can_take_over']);
    }

    public function test_with_the_option_off_every_viewer_may_reply(): void
    {
        $this->tickets(['assignment_mode' => 'shared']);
        $this->assignTo($this->sara);

        $state = $this->replyState($this->khalil);
        $this->assertFalse($state['claim_on_reply']);
        $this->assertTrue($state['can_send']);
        $this->assertNull($state['blocked_code']);
    }

    public function test_with_the_option_on_agents_get_the_assign_list_to_hand_over(): void
    {
        $props = $this->as($this->sara)->get('/chats')->assertOk()->viewData('page')['props'];

        $this->assertTrue($props['chatTeam']['can_assign']);
    }
}
