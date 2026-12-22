<?php

namespace Tests\Feature\Lumora;

use App\Jobs\ProcessIncomingMessageJob;
use App\Jobs\SendLumoraAutomationRun;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\LumoraAutomation;
use App\Models\LumoraAutomationRun;
use App\Models\LumoraConnection;
use App\Models\LumoraSyncedClient;
use App\Models\Template;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\FlowBuilder\Models\FlowUserData;

/**
 * قاعدة لامورا: حدث ← قالب واتساب بعد مدة ← زر القالب يبدأ مساراً.
 *
 * سارة (+966500000001) لها جهة اتصال. هدى (+966511112222) حجزت من موقع
 * لامورا ولم تكلّم المنشأة قط.
 */
class LumoraAutomationTest extends LumoraTestCase
{
    private const HOOK_SECRET = 'whsec_test_secret';
    private const HUDA = '+966511112222';

    private LumoraConnection $connection;
    private Template $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->planAddons(['Lumora' => true, 'Flow builder' => true]);
        $this->connection = $this->connect(['webhook_secret' => self::HOOK_SECRET]);
        $this->bookings = [$this->booking('b-1', ['status' => 'completed', 'start_at' => '2026-12-01T17:30:00Z'])];
        $this->template = $this->template();
    }

    // ------------------------------------------------- أدوات

    private function template(array $merge = [], array $components = null): Template
    {
        return Template::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '901',
            'name' => 'lumora_review',
            'language' => 'ar',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'metadata' => json_encode(['components' => $components ?? [
                ['type' => 'BODY', 'text' => 'أهلاً {{1}}، كيف كانت زيارتك {{2}} يوم {{3}}؟'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'احجز مرة ثانية'], ['type' => 'QUICK_REPLY', 'text' => 'لا شكراً']]],
            ]], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id,
        ], $merge));
    }

    private function rule(array $merge = []): LumoraAutomation
    {
        return LumoraAutomation::create(array_merge([
            'organization_id' => $this->organization->id,
            'connection_id' => $this->connection->id,
            'name' => 'تقييم بعد الزيارة',
            'event' => 'completed',
            'template_id' => $this->template->id,
            'variables' => [['source' => 'contact', 'value' => 'first name'], ['source' => 'booking', 'value' => 'reference'], ['source' => 'booking', 'value' => 'date']],
            'buttons' => [],
            'delay_minutes' => 120,
            'is_active' => true,
            'created_by' => $this->owner->id,
            'created_at' => now()->subDay(),
        ], $merge));
    }

    private function deliver(string $type = 'booking.status_changed', array $merge = [])
    {
        $event = array_replace_recursive([
            'event_id' => (string) Str::uuid(),
            'event' => $type,
            'schema_version' => 1,
            'occurred_at' => now()->subMinute()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'branch_id' => self::BRANCH,
            'resource' => ['type' => 'booking', 'id' => 'b-1', 'version' => now()->getTimestampMs()],
            'origin' => ['channel' => 'panel', 'app_id' => null],
            'data' => ['booking' => ['id' => 'b-1'], 'from' => 'confirmed', 'to' => 'completed'],
        ], $merge);
        $raw = json_encode($event);
        $timestamp = now()->timestamp;

        $this->call('POST', "/webhook/lumora/{$this->connection->uuid}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_LUMORA_EVENT_ID' => $event['event_id'],
            'HTTP_LUMORA_TIMESTAMP' => (string) $timestamp,
            'HTTP_LUMORA_SIGNATURE' => 'v1=' . hash_hmac('sha256', "{$timestamp}.{$event['event_id']}.{$raw}", self::HOOK_SECRET),
        ], $raw)->assertOk();

        return $event;
    }

    private function runDue(): void
    {
        $this->artisan('lumora:automations')->assertSuccessful();
    }

    private function templatesSent(): array
    {
        return array_values(array_filter($this->sentMessages(), fn ($m) => $m['type'] === 'template'));
    }

    private function tap(string $payload, string $text, string $from = '966500000001'): void
    {
        ProcessIncomingMessageJob::dispatchSync([
            'from' => $from,
            'id' => 'wamid.TAP-' . Str::random(6),
            'timestamp' => (string) now()->timestamp,
            'type' => 'button',
            'button' => ['payload' => $payload, 'text' => $text],
            'context' => ['from' => '966500000000', 'id' => 'wamid.TEMPLATE'],
        ], [['profile' => ['name' => 'سارة'], 'wa_id' => ltrim($from, '+')]], $this->organization->id);
    }

    // ------------------------------------------------- الإرسال

    /** الحجز خلص، وبعد ساعتين يصل سارة قالب التقييم بقيم الحجز بتوقيت الفرع. */
    public function test_a_completed_booking_sends_the_template_after_the_delay(): void
    {
        $this->contact->update(['first_name' => 'سارة']);
        $this->rule();
        $this->deliver();

        $run = LumoraAutomationRun::sole();
        $this->assertSame('pending', $run->status);

        // المدة من وقت الحدث في لامورا (قبل دقيقة).
        $this->travel(118)->minutes();
        $this->runDue();
        $this->assertSame([], $this->templatesSent());

        $this->travel(1)->minutes();
        $this->runDue();

        $sent = $this->templatesSent();
        $this->assertCount(1, $sent);
        $this->assertSame('+966500000001', $sent[0]['to']);
        $this->assertSame('lumora_review', $sent[0]['template']['name']);
        $body = collect($sent[0]['template']['components'])->firstWhere('type', 'body');
        // 17:30Z = 8:30 مساءً بتوقيت الرياض.
        $this->assertSame(['سارة', 'LUM-b-1', 'الثلاثاء 1 ديسمبر'], array_column($body['parameters'], 'text'));
        $this->assertSame('sent', $run->fresh()->status);
        $this->assertNotNull($run->fresh()->chat_id);
    }

    public function test_a_booking_that_changed_before_sending_is_not_messaged(): void
    {
        $this->rule(['event' => 'cancelled', 'delay_minutes' => 30]);
        $this->bookings = [$this->booking('b-1', ['status' => 'cancelled'])];
        $this->deliver('booking.status_changed', ['data' => ['from' => 'confirmed', 'to' => 'cancelled']]);

        // أعيد تفعيله من لوحة لامورا قبل موعد الرسالة.
        $this->bookings = [$this->booking('b-1', ['status' => 'confirmed'])];
        $this->deliver('booking.status_changed', ['data' => ['from' => 'cancelled', 'to' => 'confirmed']]);

        $this->travel(31)->minutes();
        $this->runDue();

        $this->assertSame([], $this->templatesSent());
        $this->assertSame(['cancelled', 'booking_changed'], [LumoraAutomationRun::sole()->status, LumoraAutomationRun::sole()->reason]);
    }

    public function test_a_repeated_event_and_a_repeated_job_send_once(): void
    {
        $this->rule(['delay_minutes' => 0]);
        $event = $this->deliver();
        $this->deliver('booking.status_changed', ['event_id' => $event['event_id']]);
        $this->assertSame(1, LumoraAutomationRun::count());

        $run = LumoraAutomationRun::sole();
        (new SendLumoraAutomationRun($run->id))->handle();
        (new SendLumoraAutomationRun($run->id))->handle();
        $this->runDue();

        $this->assertCount(1, $this->templatesSent());
    }

    public function test_a_rule_does_not_answer_events_from_before_it_existed(): void
    {
        $this->rule(['created_at' => now()->addMinute()]);
        $this->deliver();

        $this->assertSame(0, LumoraAutomationRun::count());
    }

    public function test_an_inactive_rule_or_another_branch_makes_no_run(): void
    {
        $this->rule(['is_active' => false]);
        $this->rule(['branch_ids' => [self::BRANCH_2]]);
        $this->deliver();

        $this->assertSame(0, LumoraAutomationRun::count());
    }

    /** هدى بلا جهة اتصال: تُنشأ باسمها في لامورا ضمن حد الباقة. */
    public function test_a_customer_without_a_contact_gets_one_within_the_plan(): void
    {
        LumoraSyncedClient::create(['organization_id' => $this->organization->id, 'connection_id' => $this->connection->id, 'branch_id' => self::BRANCH, 'client_id' => 'c-huda', 'phone_e164' => self::HUDA, 'name' => 'هدى علي']);
        $this->bookings = [$this->booking('b-1', ['status' => 'completed', 'customer' => ['id' => 'c-huda', 'name' => 'هدى علي', 'phone' => self::HUDA]])];
        $this->rule(['delay_minutes' => 0]);
        $this->deliver();
        $this->runDue();

        $huda = Contact::where('phone', self::HUDA)->sole();
        $this->assertSame('هدى علي', $huda->first_name);
        $this->assertSame(self::HUDA, $this->templatesSent()[0]['to']);
    }

    public function test_no_contact_is_created_past_the_plan_limit(): void
    {
        $this->planAddons(['Lumora' => true, 'Flow builder' => true], ['contacts_limit' => 1]);
        $this->bookings = [$this->booking('b-1', ['status' => 'completed', 'customer' => ['id' => 'c-huda', 'name' => 'هدى', 'phone' => self::HUDA]])];
        $this->rule(['delay_minutes' => 0]);
        $this->deliver();
        $this->runDue();

        $this->assertSame(0, Contact::where('phone', self::HUDA)->count());
        $this->assertSame(['skipped', 'contacts_limit'], [LumoraAutomationRun::sole()->status, LumoraAutomationRun::sole()->reason]);
        $this->assertSame([], $this->templatesSent());
    }

    public function test_a_contact_the_staff_deleted_is_not_brought_back(): void
    {
        $this->contact->update(['deleted_at' => now()]);
        $this->rule(['delay_minutes' => 0]);
        $this->deliver();
        $this->runDue();

        $this->assertSame(['skipped', 'contact_deleted'], [LumoraAutomationRun::sole()->status, LumoraAutomationRun::sole()->reason]);
        $this->assertSame(1, Contact::withoutGlobalScopes()->where('phone', '+966500000001')->count());
    }

    public function test_an_opted_out_contact_gets_no_marketing_template(): void
    {
        $this->contact->update(['marketing_opted_out_at' => now()->subDay()]);
        $this->template->update(['category' => 'MARKETING']);
        $this->rule(['delay_minutes' => 0]);
        $this->deliver();
        $this->runDue();

        $this->assertSame(['skipped', 'opted_out'], [LumoraAutomationRun::sole()->status, LumoraAutomationRun::sole()->reason]);
        $this->assertSame([], $this->templatesSent());
    }

    /** @return array<string, array{0: callable, 1: string}> */
    public static function gates(): array
    {
        return [
            'addon off' => [fn (self $t) => $t->planAddons(['Lumora' => false, 'Flow builder' => true]), 'addon_off'],
            'message limit' => [fn (self $t) => \App\Models\Subscription::where('organization_id', $t->organization->id)->first()->plan->update(['metadata' => json_encode(['addons' => ['Lumora' => true, 'Flow builder' => true], 'message_limit' => 0])]), 'message_limit'],
            'channel closed in the plan' => [fn (self $t) => \App\Models\Subscription::where('organization_id', $t->organization->id)->first()->plan->update(['metadata' => json_encode(['addons' => ['Lumora' => true, 'Flow builder' => true], 'message_limit' => -1, 'channels' => ['whatsapp' => false]])]), 'channel_not_in_plan'],
            'whatsapp' => [fn (self $t) => $t->organization->forceFill(['metadata' => json_encode([])])->save(), 'whatsapp_not_connected'],
            'subscription ended' => [fn (self $t) => \App\Models\Subscription::where('organization_id', $t->organization->id)->update(['valid_until' => now()->subDay()]), 'subscription_ended'],
            'reconnect' => [fn (self $t) => $t->connection->update(['status' => 'reconnect_required']), 'not_connected'],
            'template gone' => [fn (self $t) => $t->template->delete(), 'template_unavailable'],
        ];
    }

    /** @dataProvider gates */
    public function test_send_gates_cancel_the_run(callable $close, string $reason): void
    {
        $this->rule(['delay_minutes' => 5]);
        $this->deliver();
        $close($this);
        \Illuminate\Support\Facades\Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
        \App\Support\RequestLookupCache::forget('addon:');

        $this->travel(6)->minutes();
        $this->runDue();

        $this->assertSame(['cancelled', $reason], [LumoraAutomationRun::sole()->status, LumoraAutomationRun::sole()->reason]);
        $this->assertSame([], $this->templatesSent());
    }

    public function test_a_removed_branch_cancels_its_waiting_runs(): void
    {
        $this->branchIds = [self::BRANCH, self::BRANCH_2];
        $this->connection->update([
            'available_branches' => [$this->branch(self::BRANCH), $this->branch(self::BRANCH_2)],
            'branches' => [$this->branch(self::BRANCH), $this->branch(self::BRANCH_2)],
        ]);
        $this->rule();
        $this->deliver();
        \Illuminate\Support\Facades\Queue::fake();

        $this->as($this->owner)->put('/settings/plugins/lumora/branches', ['branches' => [self::BRANCH_2]])->assertSessionHasNoErrors();

        $this->assertSame(['cancelled', 'branch_removed'], [LumoraAutomationRun::sole()->status, LumoraAutomationRun::sole()->reason]);
    }

    // ------------------------------------------------- زر القالب

    private function bookAgainFlow(): \Modules\FlowBuilder\Models\Flow
    {
        return $this->makeFlow(
            [$this->startNode('keywords', 'never-typed'), $this->textNode('2', 'اختاري الخدمة')],
            [['1', '2']]
        );
    }

    public function test_the_template_buttons_carry_the_reserved_payload(): void
    {
        $flow = $this->bookAgainFlow();
        $this->rule(['delay_minutes' => 0, 'buttons' => ['0' => $flow->id]]);
        $this->deliver();
        $this->runDue();

        $run = LumoraAutomationRun::sole();
        $buttons = collect($this->templatesSent()[0]['template']['components'])->where('type', 'button')->values();
        $this->assertCount(1, $buttons);
        $this->assertSame(0, $buttons[0]['index']);
        $this->assertSame("mnjz:lumora:{$run->uuid}:0", $buttons[0]['parameters'][0]['payload']);
    }

    /**
     * الضغطة تبدأ المسار المختار مباشرة: قبل الترحيب، وفوق جلسة مفتوحة،
     * وخارج ساعات العمل، والـ payload لا يُقرأ كلاماً.
     */
    public function test_a_tap_starts_the_chosen_flow_before_anything_else(): void
    {
        $flow = $this->bookAgainFlow();
        $this->makeFlow([$this->startNode('first_message', null), $this->textNode('2', 'أهلاً بك')], [['1', '2']]);
        $other = $this->makeFlow([$this->startNode('keywords', 'menu'), $this->textNode('2', 'القائمة')], [['1', '2']]);
        FlowUserData::create(['contact_id' => $this->contact->id, 'flow_id' => $other->id, 'current_step' => 2]);
        \App\Models\Addon::factory()->create(['name' => 'Working Hours', 'status' => 1, 'is_active' => 1]);
        $this->settings(['working_hours' => [['day' => (int) now()->addDays(2)->dayOfWeek, 'open' => '09:00', 'close' => '09:01']]]);

        $this->rule(['delay_minutes' => 0, 'buttons' => ['0' => $flow->id]]);
        $this->deliver();
        $this->runDue();
        $run = LumoraAutomationRun::sole();
        $before = count($this->sentMessages());

        $this->tap("mnjz:lumora:{$run->uuid}:0", 'احجز مرة ثانية');

        $this->assertSame(['اختاري الخدمة'], array_values(array_filter(array_slice($this->sentBodies(), $before))));
        $this->assertSame($flow->id, (int) FlowUserData::where('contact_id', $this->contact->id)->value('flow_id'));
    }

    /** هدى ضغطت الزر الساعة 11 ليلاً: ردودها التالية تكمل المسار، ولا يصلها «نحن مغلقون». */
    public function test_a_tapped_flow_goes_on_outside_working_hours(): void
    {
        $flow = $this->makeFlow([
            $this->startNode('keywords', 'never-typed'),
            $this->buttonsNode('2', 'اختاري الخدمة', ['صبغة', 'قص']),
            $this->textNode('3', 'تم اختيار الخدمة'),
        ], [['1', '2'], ['2', '3', 'a']]);
        \App\Models\Addon::factory()->create(['name' => 'Working Hours', 'status' => 1, 'is_active' => 1]);
        $this->planAddons(['Lumora' => true, 'Flow builder' => true, 'Working Hours' => true]);
        $this->settings(['working_hours' => [['day' => (int) now()->addDays(2)->dayOfWeek, 'open' => '09:00', 'close' => '09:01']], 'working_hours_outside_message' => 'نحن مغلقون الآن']);
        $this->assertTrue(\App\Services\WorkingHoursService::isOutsideConfiguredHours($this->organization->id));
        $this->rule(['delay_minutes' => 0, 'buttons' => ['0' => $flow->id]]);
        $this->deliver();
        $this->runDue();
        $run = LumoraAutomationRun::sole();
        $before = count($this->sentMessages());

        $this->tap("mnjz:lumora:{$run->uuid}:0", 'احجز مرة ثانية');
        ProcessIncomingMessageJob::dispatchSync([
            'from' => '966500000001', 'id' => 'wamid.TXT-' . Str::random(6), 'timestamp' => (string) now()->timestamp,
            'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'button1', 'title' => 'صبغة']],
        ], [['profile' => ['name' => 'سارة'], 'wa_id' => '966500000001']], $this->organization->id);

        $this->assertSame(['اختاري الخدمة', 'تم اختيار الخدمة'], array_values(array_filter(array_slice($this->sentBodies(), $before))));
    }

    public function test_a_tap_from_another_customer_or_an_unknown_run_starts_nothing(): void
    {
        $flow = $this->bookAgainFlow();
        $this->rule(['delay_minutes' => 0, 'buttons' => ['0' => $flow->id]]);
        $this->deliver();
        $this->runDue();
        $run = LumoraAutomationRun::sole();
        $before = count($this->sentMessages());

        $this->tap("mnjz:lumora:{$run->uuid}:0", 'احجز مرة ثانية', '966533334444');
        $this->tap('mnjz:lumora:' . Str::uuid() . ':0', 'احجز مرة ثانية');

        $this->assertCount($before, $this->sentMessages());
    }

    // ------------------------------------------------- صفحة القواعد

    private function validRule(array $merge = []): array
    {
        return array_merge([
            'name' => 'تقييم',
            'event' => 'completed',
            'template_id' => $this->template->id,
            'variables' => [['source' => 'contact', 'value' => 'first name'], ['source' => 'booking', 'value' => 'reference'], ['source' => 'text', 'value' => 'اليوم']],
            'buttons' => [],
            'delay_minutes' => 120,
            'branch_ids' => [],
            'is_active' => true,
        ], $merge);
    }

    public function test_the_owner_saves_a_rule_and_sees_the_last_runs(): void
    {
        $flow = $this->bookAgainFlow();
        $this->as($this->owner)->post('/settings/plugins/lumora/automations', $this->validRule(['buttons' => ['0' => $flow->id]]))->assertSessionHasNoErrors();

        $rule = LumoraAutomation::sole();
        $this->assertSame([0 => $flow->id], array_map('intval', $rule->buttons));
        $this->assertSame(120, $rule->delay_minutes);

        $this->as($this->owner)->get('/settings/plugins/lumora/automations')->assertInertia(fn (Assert $page) => $page
            ->component('User/Settings/LumoraAutomations')
            ->has('rules', 1)
            ->has('runs')
            ->has('templates', 1)
            ->where('templates.0.variables', 3)
        );
    }

    public function test_rules_refuse_templates_and_flows_that_cannot_work(): void
    {
        $media = $this->template(['name' => 'with_image'], [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'hi']]);
        $foreignFlow = \Modules\FlowBuilder\Models\Flow::create(['organization_id' => $this->makeOrganization(\App\Models\User::factory()->create(['role' => 'user']))->id, 'name' => 'x', 'status' => 'active', 'metadata' => '{}']);

        $this->as($this->owner)->post('/settings/plugins/lumora/automations', $this->validRule(['template_id' => $media->id, 'variables' => []]))->assertSessionHasErrors('template_id');
        $this->as($this->owner)->post('/settings/plugins/lumora/automations', $this->validRule(['variables' => [['source' => 'text', 'value' => 'x']]]))->assertSessionHasErrors('variables');
        $this->as($this->owner)->post('/settings/plugins/lumora/automations', $this->validRule(['buttons' => ['0' => $foreignFlow->id]]))->assertSessionHasErrors('buttons.0');
        $this->as($this->owner)->post('/settings/plugins/lumora/automations', $this->validRule(['delay_minutes' => 7 * 1440 + 1]))->assertSessionHasErrors('delay_minutes');
        $this->assertSame(0, LumoraAutomation::count());
    }

    public function test_agents_cannot_reach_the_rules(): void
    {
        $agent = $this->member('agent');
        $this->as($agent)->get('/settings/plugins/lumora/automations')->assertForbidden();
        $this->as($agent)->post('/settings/plugins/lumora/automations', $this->validRule())->assertForbidden();
    }

    public function test_another_organization_cannot_change_a_rule(): void
    {
        $rule = $this->rule();
        $stranger = \App\Models\User::factory()->create(['role' => 'user']);
        $other = $this->makeOrganization($stranger);
        \App\Models\Subscription::where('organization_id', $other->id)->first()->plan->update(['metadata' => json_encode(['addons' => ['Lumora' => true], 'message_limit' => -1])]);
        \Illuminate\Support\Facades\Cache::flush();

        $this->actingAs($stranger, 'user')->withSession(['current_organization' => $other->id])
            ->delete("/settings/plugins/lumora/automations/{$rule->uuid}")->assertNotFound();
        $this->assertNotNull($rule->fresh());
    }
}
