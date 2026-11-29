<?php

namespace Tests\Feature\Chat;

use App\Events\ConversationReplyLockChanged;
use App\Events\NewChatEvent;
use App\Jobs\SendMediaJob;
use App\Models\Chat;
use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Team;
use App\Models\Template;
use App\Models\User;
use App\Services\Chat\ReplyGuard;
use App\Services\Chat\ReplyLock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * «منع ردّين في الوقت نفسه» (chat.reply_lock) من صندوق الوارد على الويب.
 *
 * طلب التاجر: موظفان يكتبان الرد نفسه للعميل في اللحظة نفسها فيصله مرّتين.
 * حين يُفعَّل: أوّل من يكتب يحجز المحادثة لحظات (15 ثانية تتجدّد ما دام
 * يكتب)، ويرى غيره «فلان يكتب ردّاً الآن» وصندوقه مقفل، والخادم يرفض إرسال
 * غيره ما دام الحجز حيّاً. يُفكّ الحجز بإرسال صاحبه، أو بمسحه ما كتب، أو
 * بانتهاء وقته إن اختفى.
 */
class ReplyLockTest extends FlowBuilderTestCase
{
    private User $sara;
    private User $khalil;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([NewChatEvent::class, ConversationReplyLockChanged::class]);
        Storage::fake('local');
        // الملفات تُرسل من الطابور (SendMediaJob) كما في الصفحة: الإرسال هنا إلقاؤها فيه.
        Bus::fake([SendMediaJob::class]);
        Cache::flush();

        $this->sara = $this->member('سارة', 'أحمد', 'agent');
        $this->khalil = $this->member('خليل', 'منصور', 'agent');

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

        $this->settings(['chat' => ['reply_lock' => true], 'tickets' => ['active' => true, 'assignment_mode' => 'shared', 'allow_agents_to_view_all_chats' => true]]);
    }

    private function member(string $first, string $last, string $role): User
    {
        $user = User::factory()->create(['role' => 'user', 'first_name' => $first, 'last_name' => $last]);
        Team::factory()->create(['user_id' => $user->id, 'organization_id' => $this->organization->id, 'role' => $role, 'created_by' => $this->owner->id]);

        return $user;
    }

    private function settings(array $merge): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
        $this->organization->forceFill(['metadata' => json_encode(array_replace_recursive($metadata, $merge))])->save();
        Cache::forget("org_settings_{$this->organization->id}");
    }

    private function as(User $user): static
    {
        return $this->actingAs($user)->withSession(['current_organization' => $this->organization->id]);
    }

    private function typing(User $user, ?Contact $contact = null): TestResponse
    {
        return $this->as($user)->postJson('/chats/' . ($contact ?? $this->contact)->uuid . '/reply-lock');
    }

    private function stops(User $user): TestResponse
    {
        return $this->as($user)->deleteJson('/chats/' . $this->contact->uuid . '/reply-lock');
    }

    private function replies(User $user, string $text = 'أهلاً بك'): TestResponse
    {
        return $this->as($user)->postJson('/chats', ['uuid' => (string) $this->contact->uuid, 'message' => $text, 'type' => 'text']);
    }

    /** سجل النشاط ميزة في الباقة: بدونها لا يُكتب سطر أبداً، فلا يثبت «لم يُسجَّل» شيئاً. */
    private function withActivityLog(): void
    {
        $plan = \App\Models\Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $plan->update(['metadata' => json_encode(json_decode($plan->metadata, true) + ['activity_log' => true])]);
        Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
    }

    private function templateSentLogs(): int
    {
        return \App\Models\ActivityLog::where('organization_id', $this->organization->id)
            ->where('event', \App\Services\ActivityLogger::TEMPLATE_SENT)
            ->count();
    }

    private function holderId(): ?int
    {
        return app(ReplyLock::class)->holder($this->organization->id, $this->contact->id)['user_id'] ?? null;
    }

    /** @return array<int, array<string, mixed>> */
    private function broadcasts(): array
    {
        return collect(Event::dispatched(ConversationReplyLockChanged::class))->map(fn ($call) => $call[0]->broadcastWith())->values()->all();
    }

    // ───────────────────── مطفأ: كما كان ─────────────────────

    public function test_with_the_option_off_nothing_is_locked(): void
    {
        $this->settings(['chat' => ['reply_lock' => false]]);

        $this->typing($this->sara)->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('acquired', false);
        $this->assertNull($this->holderId());
        $this->replies($this->khalil)->assertOk();

        $this->assertCount(1, $this->sentMessages());
        $this->assertSame([], $this->broadcasts());
    }

    public function test_an_organization_that_never_turned_it_on_is_unaffected(): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true);
        unset($metadata['chat']);
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();

        $this->typing($this->sara)->assertOk()->assertJsonPath('enabled', false);
        $this->replies($this->khalil)->assertOk();
    }

    // ───────────────────── الحجز ─────────────────────

    public function test_the_first_to_type_holds_the_conversation_and_others_are_told_who(): void
    {
        $this->typing($this->sara)->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('acquired', true)
            ->assertJsonPath('lock.user_id', $this->sara->id)
            ->assertJsonPath('lock.name', 'سارة أحمد')
            ->assertJsonPath('ttl_seconds', ReplyLock::TTL_SECONDS)
            ->assertJsonPath('ping_seconds', ReplyLock::PING_SECONDS);

        $refused = $this->typing($this->khalil)->assertStatus(409)
            ->assertJsonPath('code', ReplyGuard::REPLY_LOCKED)
            ->assertJsonPath('replying.id', $this->sara->id)
            ->assertJsonPath('replying.name', 'سارة أحمد');
        $this->assertStringContainsString('سارة', (string) $refused->json('message'));
        $this->assertIsInt($refused->json('replying.expires_at'));
        $this->assertIsInt($refused->json('server_time'));
        $this->assertSame($this->sara->id, $this->holderId(), 'the refused ping did not take it');

        $broadcasts = $this->broadcasts();
        $this->assertCount(1, $broadcasts);
        $this->assertSame('locked', $broadcasts[0]['state']);
        $this->assertSame($this->sara->id, $broadcasts[0]['user_id']);
        $this->assertSame('سارة أحمد', $broadcasts[0]['name']);
        $this->assertSame($this->contact->id, $broadcasts[0]['contact_id']);
        $this->assertSame((string) $this->contact->uuid, $broadcasts[0]['contact_uuid']);
        $this->assertSame(ReplyLock::TTL_SECONDS, $broadcasts[0]['ttl_seconds']);
        $this->assertSame(ReplyLock::TTL_SECONDS * 1000, $broadcasts[0]['expires_at'] - $broadcasts[0]['at']);
    }

    public function test_the_server_refuses_anyone_else_s_reply_while_the_lock_is_alive(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->replies($this->khalil, 'رد مكرر')->assertStatus(409)
            ->assertJsonPath('code', ReplyGuard::REPLY_LOCKED)
            ->assertJsonPath('replying.id', $this->sara->id);
        $this->as($this->owner)->postJson('/chats', ['uuid' => (string) $this->contact->uuid, 'message' => 'المالك', 'type' => 'text'])->assertStatus(409);

        $this->assertSame([], $this->sentMessages(), 'the duplicate reply never reached WhatsApp');
        $this->assertSame($this->sara->id, $this->holderId());
    }

    public function test_the_holder_sends_and_the_lock_is_released(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->replies($this->sara)->assertOk();

        $this->assertNull($this->holderId());
        $this->assertSame(['locked', 'released'], array_column($this->broadcasts(), 'state'));
        $this->assertSame($this->sara->id, $this->broadcasts()[1]['user_id']);
        $this->replies($this->khalil)->assertOk();
        $this->assertCount(2, $this->sentMessages());
    }

    public function test_a_send_that_whatsapp_rejects_keeps_the_lock_for_the_retry(): void
    {
        $this->fakeGraphSequence([131000]);
        $this->typing($this->sara)->assertOk();

        $this->replies($this->sara);

        $this->assertSame($this->sara->id, $this->holderId());
        $this->assertSame(['locked'], array_column($this->broadcasts(), 'state'));
    }

    public function test_clearing_the_text_releases_it_and_only_the_holder_can(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->stops($this->khalil)->assertOk();
        $this->assertSame($this->sara->id, $this->holderId());
        $this->assertSame(['locked'], array_column($this->broadcasts(), 'state'), 'a release that freed nothing is not told');

        $this->stops($this->sara)->assertOk();
        $this->assertNull($this->holderId());
        $this->assertSame(['locked', 'released'], array_column($this->broadcasts(), 'state'));
        $this->typing($this->khalil)->assertOk()->assertJsonPath('acquired', true);
    }

    public function test_typing_keeps_it_alive_without_a_broadcast_on_every_ping(): void
    {
        $this->typing($this->sara)->assertOk();
        $this->travel(5)->seconds();
        $this->typing($this->sara)->assertOk();
        $this->assertCount(1, $this->broadcasts(), 'a refresh within the gap is silent');

        $this->travel(6)->seconds();
        $this->typing($this->sara)->assertOk();
        $this->assertCount(2, $this->broadcasts(), 'a refresh after the gap tells the others it is still alive');

        // 24 ثانية بعد أول حرف: أكثر من 15، لكن آخر تجديد (عند 11) يمدّه إلى 26.
        $this->travel(13)->seconds();
        $this->typing($this->khalil)->assertStatus(409);
    }

    public function test_a_holder_who_disappears_frees_it_after_the_ttl(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->travel(ReplyLock::TTL_SECONDS - 1)->seconds();
        $this->replies($this->khalil)->assertStatus(409);

        $this->travel(2)->seconds();
        $this->assertNull($this->holderId());
        $this->replies($this->khalil)->assertOk();
    }

    public function test_after_the_ttl_another_employee_takes_it_and_everyone_is_told(): void
    {
        $this->typing($this->sara)->assertOk();
        $this->travel(ReplyLock::TTL_SECONDS + 1)->seconds();

        $this->typing($this->khalil)->assertOk()->assertJsonPath('acquired', true)->assertJsonPath('lock.user_id', $this->khalil->id);

        $this->assertSame([$this->sara->id, $this->khalil->id], array_column($this->broadcasts(), 'user_id'));
    }

    public function test_the_same_employee_in_two_tabs_is_one_holder(): void
    {
        $this->typing($this->sara)->assertOk();
        $this->typing($this->sara)->assertOk()->assertJsonPath('acquired', true);

        $this->replies($this->sara)->assertOk();
    }

    public function test_locks_are_per_conversation(): void
    {
        $other = Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'first_name' => 'عميل',
            'phone' => '+966500000002',
            'created_by' => $this->owner->id,
        ]);

        $this->typing($this->sara)->assertOk();
        $this->typing($this->khalil, $other)->assertOk()->assertJsonPath('acquired', true);
    }

    public function test_turning_the_option_off_frees_a_live_lock(): void
    {
        $this->typing($this->sara)->assertOk();
        $this->settings(['chat' => ['reply_lock' => false]]);

        $this->replies($this->khalil)->assertOk();
    }

    /** طلبان متزامنان: من لم يحصل على القفل الداخلي في وقته لا يُعلَّق ولا يأخذ. */
    public function test_a_busy_mutex_answers_without_taking_the_lock(): void
    {
        $mutex = Cache::lock('reply_lock_mutex:' . $this->organization->id . ':' . $this->contact->id, 10);
        $this->assertTrue($mutex->get());

        $this->typing($this->sara)->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('acquired', false);

        $mutex->release();
        $this->assertNull($this->holderId());
        $this->typing($this->sara)->assertOk()->assertJsonPath('acquired', true);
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

    /** @return array<string, array{0: string}> */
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
            'chunk' => $this->chunk($user, Str::random(12), 0, 1),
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

    private function chunk(User $user, string $uploadId, int $index, int $total): TestResponse
    {
        return $this->as($user)->post('/chats/upload/chunk', [
            'upload_id' => $uploadId, 'index' => $index, 'total' => $total,
            'chunk' => UploadedFile::fake()->create('c.pdf', 10, 'application/pdf'),
            'contact_uuid' => (string) $this->contact->uuid, 'file_name' => 'c.pdf', 'file_type' => 'document',
        ], ['Accept' => 'application/json']);
    }

    /** @dataProvider webSends */
    public function test_every_way_of_replying_is_refused_while_a_colleague_types(string $kind): void
    {
        $this->withActivityLog();
        $this->typing($this->sara)->assertOk();

        $response = $this->send($kind, $this->khalil);

        if ($kind === 'template') {
            $response->assertRedirect()->assertSessionHas('status.type', 'error')->assertSessionHas('status.code', ReplyGuard::REPLY_LOCKED);
            $this->assertSame(0, $this->templateSentLogs(), 'a refused template is not logged as sent');
        } else {
            $response->assertStatus(409)
                ->assertJsonPath('success', false)
                ->assertJsonPath('code', ReplyGuard::REPLY_LOCKED)
                ->assertJsonPath('replying.id', $this->sara->id);
        }

        $this->assertSame([], $this->sentMessages(), "{$kind} reached WhatsApp");
        Bus::assertNotDispatched(SendMediaJob::class);
        $this->assertSame($this->sara->id, $this->holderId());
    }

    /** @dataProvider webSends */
    public function test_every_way_of_replying_goes_out_when_nobody_types(string $kind): void
    {
        $this->withActivityLog();
        $response = $this->send($kind, $this->khalil);

        $this->assertLessThan(400, $response->status(), $kind . ': ' . $response->getContent());
        if ($kind === 'template') {
            $response->assertSessionHas('status.type', 'success');
            $this->assertSame(1, $this->templateSentLogs(), 'a template that went out is logged');
        }
        $this->assertTrue(count($this->sentMessages()) === 1 || Bus::dispatched(SendMediaJob::class)->count() === 1, "{$kind} sent nothing");
    }

    /** رفعٌ بدأ قبل أن يكتب الزميل يكمل: لا تُرمى قطع رُفعت. يُفحص عند أول قطعة وحدها. */
    public function test_a_chunked_upload_that_started_before_the_colleague_typed_finishes(): void
    {
        $upload = Str::random(12);
        $this->chunk($this->khalil, $upload, 0, 2)->assertOk()->assertJsonPath('completed', false);

        $this->typing($this->sara)->assertOk();

        $this->chunk($this->khalil, $upload, 1, 2)->assertOk();
        $this->assertSame(1, Bus::dispatched(SendMediaJob::class)->count(), 'the started upload was sent');
        $this->assertSame($this->sara->id, $this->holderId(), 'the colleague still holds her lock');
    }

    public function test_with_claim_on_reply_the_assignment_refusal_comes_first(): void
    {
        $this->settings(['tickets' => ['claim_on_reply' => true]]);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);
        $this->typing($this->khalil)->assertOk();

        $this->replies($this->sara)->assertStatus(409)->assertJsonPath('code', ReplyGuard::ASSIGNED_TO_OTHER);
    }

    public function test_the_claim_and_the_lock_together_let_the_holder_send_and_take_it(): void
    {
        $this->settings(['tickets' => ['claim_on_reply' => true]]);
        $this->typing($this->sara)->assertOk();

        $this->replies($this->khalil)->assertStatus(409)->assertJsonPath('code', ReplyGuard::REPLY_LOCKED);
        $this->assertNull(ChatTicket::where('contact_id', $this->contact->id)->value('assigned_to'), 'the refused reply took nothing');

        $this->replies($this->sara)->assertOk();
        $this->assertSame($this->sara->id, (int) ChatTicket::where('contact_id', $this->contact->id)->value('assigned_to'));
        $this->assertNull($this->holderId());
    }

    /** «المحادثة مع زميل» تُفحص قبل قبول أول قطعة: لا يُخزَّن ما لن يُرسل. */
    public function test_with_claim_on_reply_the_first_chunk_of_a_colleagues_conversation_is_refused(): void
    {
        $this->settings(['tickets' => ['claim_on_reply' => true]]);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        $this->chunk($this->sara, Str::random(12), 0, 3)->assertStatus(409)->assertJsonPath('code', ReplyGuard::ASSIGNED_TO_OTHER);

        $this->assertSame([], Storage::disk('local')->allFiles(), 'no chunk was stored');
    }

    public function test_with_claim_on_reply_and_no_ticket_a_colleague_typing_still_blocks(): void
    {
        $this->settings(['tickets' => ['claim_on_reply' => true]]);
        ChatTicket::where('contact_id', $this->contact->id)->delete();
        $this->typing($this->sara)->assertOk();

        $this->replies($this->khalil)->assertStatus(409)->assertJsonPath('code', ReplyGuard::REPLY_LOCKED);
        $this->assertSame([], $this->sentMessages());
    }

    /**
     * سارة بدأت تكتب ثم أُسندت المحادثة لخليل: لا يرسل أحد ما دام حجزها حيّاً
     * (15 ثانية على الأكثر — صندوقها يُقفل بالإسناد فلا تجدّده).
     */
    public function test_a_conversation_reassigned_while_a_colleague_types_waits_for_her_lock(): void
    {
        $this->settings(['tickets' => ['claim_on_reply' => true]]);
        $this->typing($this->sara)->assertOk();
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        $this->replies($this->khalil)->assertStatus(409)->assertJsonPath('code', ReplyGuard::REPLY_LOCKED);

        $this->travel(ReplyLock::TTL_SECONDS + 1)->seconds();
        $this->replies($this->khalil)->assertOk();
    }

    public function test_the_api_key_endpoint_has_no_employee_behind_it_and_is_never_refused(): void
    {
        $this->typing($this->sara)->assertOk();

        $this->assertNull(app(ReplyGuard::class)->check($this->contact, null));
    }

    public function test_a_user_outside_the_team_is_never_refused_and_cannot_hold(): void
    {
        $this->typing($this->sara)->assertOk();
        $outsider = User::factory()->create(['role' => 'user']);

        $this->assertNull(app(ReplyGuard::class)->check($this->contact, $outsider));
    }

    // ───────────────────── الحدود ─────────────────────

    public function test_a_conversation_of_another_organization_is_not_found(): void
    {
        $stranger = User::factory()->create(['role' => 'user']);
        $elsewhere = Organization::factory()->create(['created_by' => $stranger->id, 'metadata' => json_encode(['chat' => ['reply_lock' => true]])]);
        $foreign = Contact::create(['uuid' => (string) Str::uuid(), 'organization_id' => $elsewhere->id, 'first_name' => 'غريب', 'phone' => '+966500000009', 'created_by' => $stranger->id]);

        $this->typing($this->sara, $foreign)->assertNotFound();
        $this->as($this->sara)->deleteJson('/chats/' . $foreign->uuid . '/reply-lock')->assertNotFound();
        $this->assertNull(app(ReplyLock::class)->holder($elsewhere->id, $foreign->id));
    }

    public function test_an_agent_who_cannot_see_the_conversation_cannot_lock_it(): void
    {
        $this->settings(['tickets' => ['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => false]]);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        $this->typing($this->sara)->assertForbidden();
        $this->assertNull($this->holderId());
        $this->typing($this->khalil)->assertOk()->assertJsonPath('acquired', true);
    }

    public function test_with_claim_on_reply_a_colleagues_conversation_cannot_be_locked(): void
    {
        $this->settings(['tickets' => ['claim_on_reply' => true]]);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->khalil->id]);

        $this->typing($this->sara)->assertStatus(409)->assertJsonPath('code', ReplyGuard::ASSIGNED_TO_OTHER);
        $this->assertNull($this->holderId());
    }

    public function test_a_broadcast_failure_never_fails_the_typing_ping(): void
    {
        Event::fake([NewChatEvent::class]);
        $this->mock(\Illuminate\Contracts\Broadcasting\Factory::class)->shouldReceive('queue')->andThrow(new \RuntimeException('pusher down'));

        $this->typing($this->sara)->assertOk()->assertJsonPath('acquired', true);
        $this->stops($this->sara)->assertOk();
        $this->assertNull($this->holderId());
    }

    /**
     * الخبر من الطابور high كرسائل المحادثة (NewChatEvent)، لا داخل الطلب: مكتبة
     * Pusher تنتظر حتى 30 ثانية، فخادم بثّ متعطّل كان سيحجز عاملاً مع كل تجديد.
     */
    public function test_the_lock_is_broadcast_from_the_high_queue_not_inside_the_request(): void
    {
        Event::fake([NewChatEvent::class]);
        \Illuminate\Support\Facades\Queue::fake();

        $this->typing($this->sara)->assertOk()->assertJsonPath('acquired', true);

        \Illuminate\Support\Facades\Queue::assertPushedOn('high', \Illuminate\Broadcasting\BroadcastEvent::class, function ($job) {
            return $job->event instanceof ConversationReplyLockChanged && $job->event->state === 'locked';
        });
    }

    /** يصل الخبر من يرى المحادثة وحده — كرسائلها (ChatChannelRecipients). */
    public function test_the_lock_is_told_to_those_who_see_the_conversation(): void
    {
        $this->settings(['tickets' => ['assignment_mode' => 'manual', 'allow_agents_to_view_all_chats' => false]]);
        ChatTicket::where('contact_id', $this->contact->id)->update(['assigned_to' => $this->sara->id]);

        $this->typing($this->sara)->assertOk();

        $event = Event::dispatched(ConversationReplyLockChanged::class)->first()[0];
        $channels = array_map(fn ($channel) => $channel->name, $event->broadcastOn());
        $org = $this->organization->id;
        $this->assertContains("presence-chats.ch{$org}.{$this->owner->id}", $channels);
        $this->assertContains("presence-chats.ch{$org}.{$this->sara->id}", $channels);
        $this->assertNotContains("presence-chats.ch{$org}.{$this->khalil->id}", $channels);
    }

    public function test_the_lock_routes_are_rate_limited(): void
    {
        foreach (['POST', 'DELETE'] as $method) {
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/chats/' . $this->contact->uuid . '/reply-lock', $method));
            $this->assertContains('throttle:120,1,reply-lock', $route->gatherMiddleware(), $method);
        }
    }

    /**
     * تجديد الحجز وهو يكتب له عدّاده. حدٌّ بلا اسم يتشارك عدّاداً واحداً لكل
     * مستخدم، فكانت ستّ دفعات كتابة تكفي ليُرفض «تجربة إرسال الإيميل» (5 في الدقيقة).
     */
    public function test_typing_pings_do_not_use_up_other_routes_limits(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->typing($this->owner)->assertOk();
        }

        $response = $this->as($this->owner)->postJson('/settings/channels/email/test', []);

        $this->assertNotSame(429, $response->status(), 'the email test was throttled by typing pings');
    }

    // ───────────────────── ما تعرفه الصفحة ─────────────────────

    public function test_opening_the_conversation_tells_who_is_replying(): void
    {
        $this->typing($this->sara)->assertOk();

        $props = $this->as($this->khalil)->get('/chats/' . $this->contact->uuid)->assertOk()->viewData('page')['props'];
        $state = json_decode(json_encode($props['contact']['reply_state']), true);

        $this->assertTrue($state['reply_lock_enabled']);
        $this->assertSame($this->sara->id, $state['reply_lock']['user_id']);
        $this->assertSame('سارة أحمد', $state['reply_lock']['name']);
        $this->assertIsInt($state['reply_lock']['expires_at']);
        $this->assertIsInt($state['server_time']);
        $this->assertSame(ReplyLock::PING_SECONDS, $state['reply_lock_ping_seconds']);
    }

    public function test_opening_a_conversation_nobody_types_in(): void
    {
        $props = $this->as($this->khalil)->get('/chats/' . $this->contact->uuid)->assertOk()->viewData('page')['props'];
        $state = json_decode(json_encode($props['contact']['reply_state']), true);

        $this->assertTrue($state['reply_lock_enabled']);
        $this->assertNull($state['reply_lock']);
    }

    public function test_with_the_option_off_the_page_gets_no_lock(): void
    {
        $this->typing($this->sara)->assertOk();
        $this->settings(['chat' => ['reply_lock' => false]]);

        $props = $this->as($this->khalil)->get('/chats/' . $this->contact->uuid)->assertOk()->viewData('page')['props'];
        $state = json_decode(json_encode($props['contact']['reply_state']), true);

        $this->assertFalse($state['reply_lock_enabled']);
        $this->assertNull($state['reply_lock']);
    }
}
