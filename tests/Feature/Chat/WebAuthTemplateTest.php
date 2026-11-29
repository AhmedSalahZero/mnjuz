<?php

namespace Tests\Feature\Chat;

use App\Models\ChatTicket;
use App\Models\Contact;
use App\Models\Team;
use App\Models\Template;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * زرّ «قالب التوثيق» في المحادثة (POST /chat/{uuid}/send/auth-template).
 *
 * يرسل لجهة المحادثة نفسها فقط: جهة من المنشأة المفتوحة الآن، ويستطيع
 * المرسل فتح محادثتها. كان يبحث عن الجهة بمعرّفها في كل المنشآت، فيرسل قالب
 * المنشأة المفتوحة إلى عميل منشأة أخرى وينسخ رقمه إليها (تبويب قديم لمنشأة
 * أخرى عند صاحب أكثر من منشأة)، ويرسل الموظف المقيّد لمحادثة زميل.
 */
class WebAuthTemplateTest extends FlowBuilderTestCase
{
    private User $sara;
    private User $khalil;

    protected function setUp(): void
    {
        parent::setUp();

        $template = Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '321',
            'name' => 'otp_code',
            'category' => 'AUTHENTICATION',
            'language' => 'ar',
            'metadata' => json_encode(['components' => [['type' => 'BODY', 'text' => 'رمز الدخول']]]),
            'status' => 'APPROVED',
            'created_by' => $this->owner->id,
        ]);

        $metadata = json_decode((string) $this->organization->metadata, true) ?: [];
        $metadata['auth_template'] = (string) $template->uuid;
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();

        $this->sara = $this->member('Sara');
        $this->khalil = $this->member('Khalil');
    }

    private function member(string $name): User
    {
        $user = User::factory()->create(['role' => 'user', 'first_name' => $name]);
        Team::factory()->create(['user_id' => $user->id, 'organization_id' => $this->organization->id, 'role' => 'agent', 'created_by' => $this->owner->id]);

        return $user;
    }

    /** التذاكر مفعّلة، والموظف لا يرى إلا محادثاته ما لم يُسمح له برؤية الكل. */
    private function tickets(bool $agentsSeeAll, ?User $assignee): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = ['active' => true, 'assignment_mode' => 'manual', 'auto_assignment' => false, 'allow_agents_to_view_all_chats' => $agentsSeeAll];
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();
        Cache::forget("org_settings_{$this->organization->id}");

        ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => $assignee?->id, 'status' => 'open', 'is_latest' => true]);
    }

    private function sendAuth(User $user, string $uuid): TestResponse
    {
        return $this->actingAs($user, 'user')
            ->withSession(['current_organization' => $this->organization->id])
            ->postJson('/chat/' . $uuid . '/send/auth-template');
    }

    /** @return array<int, string> أرقام من خرج إليهم قالب. */
    private function sentTo(): array
    {
        return array_column($this->sentMessages(), 'to');
    }

    public function test_it_sends_the_auth_template_to_the_open_conversation(): void
    {
        $this->sendAuth($this->owner, (string) $this->contact->uuid)
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame([$this->contact->phone], $this->sentTo());
        $this->assertSame('otp_code', $this->sentMessages()[0]['template']['name']);
    }

    /** صاحب منشأتين: تبويب قديم لمحادثة في «ب» والجلسة الآن على «أ». */
    public function test_a_contact_of_another_organization_gets_nothing_and_is_not_copied(): void
    {
        $other = $this->makeOrganization($this->owner);
        $this->owner->forceFill(['current_web_organization_id' => $this->organization->id])->save();
        $foreign = Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $other->id,
            'first_name' => 'Noura',
            'phone' => '+966511112222',
            'created_by' => $this->owner->id,
        ]);
        $contactsBefore = Contact::where('organization_id', $this->organization->id)->count();

        $this->sendAuth($this->owner, (string) $foreign->uuid)
            ->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', __('Contact not found'));

        $this->assertSame([], $this->sentTo());
        $this->assertSame($contactsBefore, Contact::where('organization_id', $this->organization->id)->count());
        $this->assertFalse(Contact::where('organization_id', $this->organization->id)->where('phone', '+966511112222')->exists());
    }

    public function test_an_unknown_or_deleted_contact_is_not_found(): void
    {
        $this->sendAuth($this->owner, (string) Str::uuid())->assertNotFound()->assertJsonPath('success', false);

        $this->contact->delete();
        $this->sendAuth($this->owner, (string) $this->contact->uuid)->assertNotFound();

        $this->assertSame([], $this->sentTo());
    }

    public function test_an_agent_cannot_send_it_to_a_colleagues_conversation(): void
    {
        $this->tickets(agentsSeeAll: false, assignee: $this->khalil);

        $this->sendAuth($this->sara, (string) $this->contact->uuid)
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', __('You are not allowed to access this conversation.'));

        $this->assertSame([], $this->sentTo());
    }

    public function test_an_agent_sends_it_to_their_own_conversation(): void
    {
        $this->tickets(agentsSeeAll: false, assignee: $this->sara);

        $this->sendAuth($this->sara, (string) $this->contact->uuid)->assertOk()->assertJsonPath('success', true);

        $this->assertSame([$this->contact->phone], $this->sentTo());
    }

    public function test_an_agent_who_sees_every_conversation_sends_it(): void
    {
        $this->tickets(agentsSeeAll: true, assignee: $this->khalil);

        $this->sendAuth($this->sara, (string) $this->contact->uuid)->assertOk();

        $this->assertSame([$this->contact->phone], $this->sentTo());
    }

    public function test_the_owner_sends_it_to_any_conversation(): void
    {
        $this->tickets(agentsSeeAll: false, assignee: $this->khalil);

        $this->sendAuth($this->owner, (string) $this->contact->uuid)->assertOk();

        $this->assertSame([$this->contact->phone], $this->sentTo());
    }

    /** بلا قالب توثيق في الإعدادات: الرسالة نفسها كما كانت، قبل البحث عن الجهة. */
    public function test_without_an_auth_template_it_still_asks_to_pick_one(): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true);
        unset($metadata['auth_template']);
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();

        $this->sendAuth($this->owner, (string) Str::uuid())
            ->assertStatus(400)
            ->assertJsonPath('success', false);

        $this->assertSame([], $this->sentTo());
    }
}
