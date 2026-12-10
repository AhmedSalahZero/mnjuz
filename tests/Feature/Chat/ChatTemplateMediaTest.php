<?php

namespace Tests\Feature\Chat;

use App\Events\ConversationAssigneeChanged;
use App\Events\NewChatEvent;
use App\Models\Chat;
use App\Models\ChatMedia;
use App\Models\ChatTicket;
use App\Models\Organization;
use App\Models\Team;
use App\Models\Template;
use App\Models\User;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;
use Tests\Support\FakesTemplateMedia;

/** ملف ترويسة القالب في إرسال القالب من المحادثة (كالحملة). */
class ChatTemplateMediaTest extends FlowBuilderTestCase
{
    use FakesTemplateMedia;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake([NewChatEvent::class, ConversationAssigneeChanged::class]);
        Storage::fake('local');
        $this->fakeTemplateCdn();
        $this->cdn['sale.jpg'] = [200, $this->jpg()];
    }

    private function imageTemplate(?string $handle = null, ?Organization $organization = null): Template
    {
        return $this->mediaHeaderTemplate(($organization ?? $this->organization)->id, $this->owner->id, 'IMAGE', $handle ?? $this->cdnUrl('sale.jpg'));
    }

    private function send(Template $template, array $parameter = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->from('/chats/' . $this->contact->uuid)
            ->post('/chat/' . $this->contact->uuid . '/send/template', [
                'template' => (string) $template->uuid,
                'header' => ['format' => 'IMAGE', 'parameters' => [array_replace([
                    'type' => 'IMAGE', 'selection' => 'template', 'value' => null, 'url' => null,
                ], $parameter)]],
                'body' => ['text' => 'عرض الجمعة', 'parameters' => []],
                'footer' => ['text' => null],
                'buttons' => [],
            ]);
    }

    /** خيار «أول من يرد يستلم» يعمل، والمحادثة مع $holder أو بلا أحد. */
    private function claimOnReply(?User $holder): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true);
        $metadata['tickets'] = ['active' => true, 'auto_assignment' => false, 'allow_agents_to_view_all_chats' => true, 'assignment_mode' => 'shared', 'claim_on_reply' => true];
        $this->organization->forceFill(['metadata' => json_encode($metadata)])->save();
        Cache::forget("org_settings_{$this->organization->id}");
        ChatTicket::create(['contact_id' => $this->contact->id, 'assigned_to' => $holder?->id, 'status' => 'open', 'is_latest' => true]);
    }

    private function agent(): User
    {
        $user = User::factory()->create(['role' => 'user', 'first_name' => 'سارة', 'last_name' => 'أحمد']);
        Team::factory()->create(['user_id' => $user->id, 'organization_id' => $this->organization->id, 'role' => 'agent', 'created_by' => $this->owner->id]);

        return $user;
    }

    private function assertNothingSent(): void
    {
        $this->assertSame([], $this->sentMessages());
        $this->assertSame(0, Chat::where('type', 'outbound')->count());
        $this->assertSame(0, ChatMedia::count());
        $this->assertSame([], $this->temporaryDownloads());
    }

    public function test_the_template_file_is_sent_from_the_chat(): void
    {
        $this->send($this->imageTemplate())->assertRedirect()->assertSessionHas('status.type', 'success');

        $media = ChatMedia::sole();
        $sent = $this->sentMessages();
        $this->assertCount(1, $sent);
        $this->assertSame(
            [['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['link' => $media->path]]]]],
            $sent[0]['template']['components']
        );
        $this->assertStringContainsString('/media/public/', $media->path);
        $this->assertSame($media->id, (int) Chat::where('type', 'outbound')->sole()->media_id);
    }

    public function test_sending_it_again_downloads_nothing(): void
    {
        $template = $this->imageTemplate();

        $this->send($template)->assertSessionHas('status.type', 'success');
        $this->fakeGraphSequence([]);
        $this->send($template)->assertSessionHas('status.type', 'success');

        $this->assertCount(1, $this->downloads);
        $this->assertSame(1, ChatMedia::count());
        $this->assertSame(2, Chat::where('type', 'outbound')->count());
    }

    public function test_a_file_that_cannot_be_copied_sends_nothing_and_says_why(): void
    {
        $this->cdn['sale.jpg'] = [403, ''];

        $this->send($this->imageTemplate())->assertRedirect()->assertSessionHasErrors('header.parameters.0.value');

        $this->assertNothingSent();
    }

    public function test_a_large_template_image_says_its_size(): void
    {
        $this->cdn['sale.jpg'] = [200, $this->jpg(), ['Content-Length' => (string) (6 * 1024 * 1024)]];

        $this->send($this->imageTemplate())->assertRedirect()->assertSessionHasErrors([
            'header.parameters.0.value' => 'The template image is 6 MB. WhatsApp sends images up to 5 MB. Upload a smaller image or choose a previously used one.',
        ]);

        $this->assertNothingSent();
    }

    public function test_a_failed_copy_gives_the_conversation_back(): void
    {
        $this->claimOnReply(null);
        $this->cdn['sale.jpg'] = [403, ''];

        $this->send($this->imageTemplate(), [], $this->agent())->assertSessionHasErrors('header.parameters.0.value');

        $this->assertNull(ChatTicket::where('contact_id', $this->contact->id)->value('assigned_to'));
        $this->assertNothingSent();
    }

    public function test_a_colleagues_conversation_is_refused_before_any_download(): void
    {
        $this->claimOnReply($this->agent());

        $this->send($this->imageTemplate())->assertSessionHas('status.type', 'error');

        $this->assertSame([], $this->downloads);
        $this->assertNothingSent();
    }

    public function test_another_organizations_template_file_is_refused(): void
    {
        $foreign = $this->imageTemplate(null, Organization::factory()->create(['created_by' => $this->owner->id]));

        $this->send($foreign)->assertSessionHas('status.type', 'error');

        $this->assertSame([], $this->downloads);
        $this->assertNothingSent();
    }

    public function test_an_upload_works_as_before(): void
    {
        $template = $this->imageTemplate();
        // الرفع من المحادثة يقرأ نوع الملف وحجمه من رابطه: رابطٌ يُقرأ بلا شبكة.
        config(['app.url' => 'data:text/plain,x']);
        Http::swap(new HttpFactory());
        Http::fake(['*' => Http::response('', 200, ['Content-Type' => 'image/jpeg'])]);

        $this->send($template, ['selection' => 'upload', 'value' => UploadedFile::fake()->image('mine.jpg')])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status.type', 'success');

        $this->assertSame('mine.jpg', ChatMedia::sole()->name);
    }

    public function test_another_organizations_template_is_refused_with_a_link_header(): void
    {
        $foreign = $this->imageTemplate(null, Organization::factory()->create(['created_by' => $this->owner->id]));

        $this->send($foreign, ['selection' => 'url', 'value' => 'https://example.com/sale.jpg'])
            ->assertSessionHas('status.type', 'error');

        $this->assertNothingSent();
    }

    public function test_an_upload_saves_its_size_when_the_server_cannot_read_its_own_link(): void
    {
        $template = $this->imageTemplate();
        // عنوان لا يرد: الحجم لا يأتي من الرابط.
        config(['app.url' => 'http://127.0.0.1:9']);
        $file = UploadedFile::fake()->image('mine.jpg');

        $this->send($template, ['selection' => 'upload', 'value' => $file])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status.type', 'success');

        $media = ChatMedia::sole();
        $this->assertSame('mine.jpg', $media->name);
        $this->assertSame((string) $file->getSize(), (string) $media->size);
        $this->assertSame('image/jpeg', $media->type);
    }
}
