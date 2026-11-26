<?php

namespace Tests\Feature\MobileApi;

use App\Models\Campaign;
use App\Models\ChannelTemplate;
use App\Models\Organization;
use App\Models\Subscription;
use App\Services\Email\EmailDesign;
use App\Services\Messaging\Channel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * القوالب المحفوظة لتيليجرام والبريد من تطبيق الجوال: نفس قواعد الويب
 * (StoreChannelTemplate) ونفس الحفظ، والمنشأة من التوكن.
 *
 * كل بحث بالمنشأة والقناة معاً: uuid قالب منشأة أخرى أو قناة أخرى = 404.
 */
class MobileChannelTemplateTest extends MobileChannelsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200)]);
    }

    private function saved(string $channel, array $attributes = [], ?int $organizationId = null): ChannelTemplate
    {
        return ChannelTemplate::create(array_merge([
            'organization_id' => $organizationId ?? $this->organization->id,
            'channel' => $channel,
            'name' => 'عرض العيد',
            'subject' => $channel === 'email' ? 'عرض خاص' : null,
            'body' => 'أهلاً {first_name}',
        ], $attributes));
    }

    private function designed(): array
    {
        return EmailDesign::normalize(['blocks' => [
            ['type' => 'heading', 'props' => ['text' => 'أهلاً {first_name}']],
            ['type' => 'image', 'props' => ['src' => 'https://cdn.alrayyan.example/banner.png', 'alt' => 'عرض']],
            ['type' => 'button', 'props' => ['label' => 'تسوّق', 'url' => 'https://alrayyan.example']],
        ]], 'ar');
    }

    // ───────────────────── القراءة ─────────────────────

    public function test_the_list_shows_this_organizations_templates_of_one_channel(): void
    {
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);
        $this->saved('telegram', ['name' => 'ب عرض']);
        $this->saved('telegram', ['name' => 'أ ترحيب', 'media' => ['url' => 'https://alrayyan.example/media/a.jpg', 'name' => 'a.jpg', 'type' => 'image', 'mime_type' => 'image/jpeg', 'size' => 10, 'location' => 'local']]);
        $this->saved('email', ['name' => 'بريد']);
        $this->saved('telegram', ['name' => 'منشأة أخرى'], $other->id);
        $this->saved('telegram', ['name' => 'محذوف'])->delete();

        $data = $this->getJson('/api/v1/channel-templates/telegram')->assertOk()->json('data');

        $this->assertSame('telegram', $data['channel']);
        $this->assertSame('message', $data['rules']['kind']);
        $this->assertSame(['أ ترحيب', 'ب عرض'], array_column($data['templates'], 'name'));

        $first = $data['templates'][0];
        $this->assertSame(['uuid', 'channel', 'name', 'subject', 'body', 'media', 'has_design', 'updated_at'], array_keys($first));
        $this->assertSame('image', $first['media']['type']);
        $this->assertArrayNotHasKey('location', $first['media']);
        $this->assertFalse($first['has_design']);
    }

    /** البريد بلا مرفقات: media_limits كائن فارغ لا مصفوفة، كي لا يتعثّر مفكّك JSON في التطبيق. */
    public function test_email_rules_send_media_limits_as_an_object(): void
    {
        $raw = $this->getJson('/api/v1/channel-templates/email')->assertOk()->getContent();

        $this->assertStringContainsString('"media_limits":{}', $raw);
    }

    public function test_only_telegram_and_email_have_saved_templates(): void
    {
        $this->getJson('/api/v1/channel-templates/whatsapp')->assertNotFound();
        $this->getJson('/api/v1/channel-templates/messenger')->assertNotFound();
    }

    public function test_the_detail_returns_the_design_for_editing(): void
    {
        $plain = $this->saved('email', ['body' => "سطر أول\nسطر ثانٍ"]);
        $designed = $this->saved('email', ['name' => 'مصمَّم', 'body' => EmailDesign::toPlainText($this->designed()), 'design' => $this->designed()]);
        $telegram = $this->saved('telegram');

        // قالب بريد قديم بلا تصميم يُفتح عنصر نصّ واحداً كما في الويب.
        $this->getJson('/api/v1/channel-templates/email/' . $plain->uuid)
            ->assertOk()
            ->assertJsonPath('data.has_design', false)
            ->assertJsonPath('data.design.blocks.0.type', 'text');

        $this->getJson('/api/v1/channel-templates/email/' . $designed->uuid)
            ->assertOk()
            ->assertJsonPath('data.has_design', true)
            ->assertJsonPath('data.design.blocks.1.type', 'image');

        $this->getJson('/api/v1/channel-templates/telegram/' . $telegram->uuid)
            ->assertOk()
            ->assertJsonPath('data.design', null);
    }

    public function test_a_template_of_another_organization_or_channel_is_not_found(): void
    {
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);
        $foreign = $this->saved('telegram', [], $other->id);
        $email = $this->saved('email');

        $this->getJson('/api/v1/channel-templates/telegram/' . $foreign->uuid)->assertNotFound();
        $this->getJson('/api/v1/channel-templates/telegram/' . $email->uuid)->assertNotFound();
        $this->postJson('/api/v1/channel-templates/telegram/' . $foreign->uuid, ['name' => 'سرقة', 'body' => 'x'])->assertNotFound();
        $this->deleteJson('/api/v1/channel-templates/telegram/' . $foreign->uuid)->assertNotFound();

        $this->assertSame('عرض العيد', $foreign->fresh()->name);
        $this->assertNull($foreign->fresh()->deleted_at);
    }

    // ───────────────────── الإنشاء ─────────────────────

    public function test_a_telegram_template_is_created(): void
    {
        $response = $this->postJson('/api/v1/channel-templates/telegram', [
            'name' => 'ترحيب',
            'body' => 'أهلاً {first_name}، نورتنا',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.channel', 'telegram')
            ->assertJsonPath('data.name', 'ترحيب')
            ->assertJsonPath('data.subject', null)
            ->assertJsonPath('data.media', null);

        $template = ChannelTemplate::where('uuid', $response->json('data.uuid'))->firstOrFail();
        $this->assertSame($this->organization->id, (int) $template->organization_id);
        $this->assertSame($this->owner->id, (int) $template->created_by);
    }

    public function test_a_telegram_template_with_media(): void
    {
        $response = $this->post('/api/v1/channel-templates/telegram', [
            'name' => 'صورة العرض',
            'body' => 'العرض في الصورة',
            'media' => UploadedFile::fake()->image('offer.png'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame('image', $response->json('data.media.type'));

        // مع مرفق: النصّ تعليق، حدّه 1024.
        $this->post('/api/v1/channel-templates/telegram', [
            'name' => 'تعليق طويل',
            'body' => str_repeat('أ', 1025),
            'media' => UploadedFile::fake()->image('offer.png'),
        ], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonStructure(['errors' => ['body']]);

        $this->post('/api/v1/channel-templates/telegram', [
            'name' => 'صفحة',
            'body' => 'x',
            'media' => UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>'),
        ], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonStructure(['errors' => ['media']]);
    }

    /**
     * حدّ حجم المرفق يُفحص عند الحفظ (CampaignService)، لا في قواعد الطلب:
     * رفضه يصل بشكل ردود التطبيق (400) كبقية الأخطاء، لا بشكل Laravel الافتراضي.
     */
    public function test_an_oversized_attachment_is_refused_in_the_app_envelope(): void
    {
        $this->post('/api/v1/channel-templates/telegram', [
            'name' => 'صورة كبيرة',
            'body' => 'x',
            'media' => UploadedFile::fake()->image('big.jpg')->size(6 * 1024),
        ], ['Accept' => 'application/json'])
            ->assertStatus(400)
            ->assertJsonPath('statusCode', 400)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['media']]);

        $this->assertSame(0, ChannelTemplate::count());

        // والتعديل كذلك.
        $template = $this->saved('telegram');
        $this->post('/api/v1/channel-templates/telegram/' . $template->uuid, [
            'name' => 'صورة كبيرة',
            'body' => 'x',
            'media' => UploadedFile::fake()->image('big.jpg')->size(6 * 1024),
        ], ['Accept' => 'application/json'])
            ->assertStatus(400)
            ->assertJsonPath('statusCode', 400)
            ->assertJsonStructure(['errors' => ['media']]);
        $this->assertSame('عرض العيد', $template->fresh()->name);
    }

    public function test_an_email_template_from_plain_text_and_from_a_design(): void
    {
        $plain = $this->postJson('/api/v1/channel-templates/email', [
            'name' => 'نصّي',
            'subject' => 'عرض لك',
            'body' => 'أهلاً {first_name}',
        ])->assertOk()->assertJsonPath('data.has_design', true);

        // النصّ يصير عنصر نصّ واحداً، كما في الويب.
        $this->assertSame(['text'], array_column(ChannelTemplate::where('uuid', $plain->json('data.uuid'))->first()->design['blocks'], 'type'));

        $designed = $this->postJson('/api/v1/channel-templates/email', [
            'name' => 'مصمَّم',
            'subject' => 'عرض لك',
            'design' => $this->designed(),
        ])->assertOk();

        $template = ChannelTemplate::where('uuid', $designed->json('data.uuid'))->firstOrFail();
        $this->assertSame(['heading', 'image', 'button'], array_column($template->design['blocks'], 'type'));
        $this->assertSame(EmailDesign::toPlainText($template->design), $template->body);
    }

    public function test_email_template_rules(): void
    {
        $this->postJson('/api/v1/channel-templates/email', ['name' => 'a', 'subject' => "سطر\nثانٍ", 'body' => 'x'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['subject']]);
        $this->postJson('/api/v1/channel-templates/email', ['name' => 'b', 'body' => 'x'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['subject']]);
        $this->postJson('/api/v1/channel-templates/email', ['name' => 'c', 'subject' => 's', 'design' => ['blocks' => [['type' => 'video']]]])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['design.blocks.0.type']]);
        $this->post('/api/v1/channel-templates/email', ['name' => 'd', 'subject' => 's', 'body' => 'x', 'media' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['media']]);

        $this->assertSame(0, ChannelTemplate::count());
    }

    public function test_a_name_is_unique_per_organization_and_channel(): void
    {
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);
        $this->saved('telegram', ['name' => 'ترحيب']);
        $this->saved('telegram', ['name' => 'من منشأة أخرى'], $other->id);

        $this->postJson('/api/v1/channel-templates/telegram', ['name' => 'ترحيب', 'body' => 'x'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['name']]);
        $this->postJson('/api/v1/channel-templates/telegram', ['name' => 'من منشأة أخرى', 'body' => 'x'])->assertOk();
        $this->postJson('/api/v1/channel-templates/email', ['name' => 'ترحيب', 'subject' => 's', 'body' => 'x'])->assertOk();
    }

    // ───────────────────── التعديل ─────────────────────

    public function test_a_telegram_template_is_updated_and_its_old_file_is_kept(): void
    {
        $created = $this->post('/api/v1/channel-templates/telegram', [
            'name' => 'صورة', 'body' => 'قديم', 'media' => UploadedFile::fake()->image('old.png'),
        ], ['Accept' => 'application/json'])->assertOk();
        $oldUrl = $created->json('data.media.url');
        $uuid = $created->json('data.uuid');

        $this->post('/api/v1/channel-templates/telegram/' . $uuid, [
            'name' => 'صورة جديدة', 'body' => 'جديد', 'media' => UploadedFile::fake()->image('new.png'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.name', 'صورة جديدة');

        // حملة مجدولة نسخت الرابط القديم: الملف لا يُحذف.
        Storage::disk('local')->assertExists(\Illuminate\Support\Str::after((string) parse_url($oldUrl, PHP_URL_PATH), '/media/'));

        // multipart: «false» نصّاً تُبقي المرفق.
        $this->post('/api/v1/channel-templates/telegram/' . $uuid, [
            'name' => 'صورة جديدة', 'body' => 'جديد', 'remove_media' => 'false',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.media.type', 'image');

        // و«true» نصّاً تحذفه، فيعود حدّ النصّ إلى 4096.
        $this->post('/api/v1/channel-templates/telegram/' . $uuid, [
            'name' => 'بلا صورة', 'body' => str_repeat('أ', 2000), 'remove_media' => 'true',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.media', null);
    }

    /** قالب بريد بعناصر لا يُستبدل تصميمه بنصّ: الصور والأزرار كانت ستضيع. */
    public function test_a_designed_email_template_needs_its_design_to_be_edited(): void
    {
        $designed = $this->saved('email', ['name' => 'مصمَّم', 'body' => EmailDesign::toPlainText($this->designed()), 'design' => $this->designed()]);

        $this->postJson('/api/v1/channel-templates/email/' . $designed->uuid, [
            'name' => 'مصمَّم', 'subject' => 'جديد', 'body' => 'نصّ فقط',
        ])->assertStatus(400)->assertJsonStructure(['errors' => ['design']]);

        $this->assertSame(['heading', 'image', 'button'], array_column($designed->fresh()->design['blocks'], 'type'));

        $this->postJson('/api/v1/channel-templates/email/' . $designed->uuid, [
            'name' => 'مصمَّم', 'subject' => 'جديد', 'design' => $this->designed(),
        ])->assertOk()->assertJsonPath('data.subject', 'جديد');
    }

    public function test_a_plain_email_template_is_edited_with_text(): void
    {
        $created = $this->postJson('/api/v1/channel-templates/email', [
            'name' => 'نصّي', 'subject' => 'عرض', 'body' => 'قديم',
        ])->assertOk();

        $this->postJson('/api/v1/channel-templates/email/' . $created->json('data.uuid'), [
            'name' => 'نصّي', 'subject' => 'عرض', 'body' => 'جديد',
        ])->assertOk()->assertJsonPath('data.body', 'جديد');

        // تصميم من عنصر نصّ واحد بألوانه: النصّ يتغيّر والألوان تبقى.
        $styled = $this->saved('email', [
            'name' => 'نصّي ملوّن',
            'design' => EmailDesign::normalize([
                'settings' => ['page_bg' => '#eeeeee'],
                'blocks' => [['type' => 'text', 'props' => ['text' => 'قديم']]],
            ], 'ar'),
        ]);
        $this->postJson('/api/v1/channel-templates/email/' . $styled->uuid, [
            'name' => 'نصّي ملوّن', 'subject' => 'عرض', 'body' => 'نصّ ملوّن جديد',
        ])->assertOk()->assertJsonPath('data.body', 'نصّ ملوّن جديد');
        $this->assertSame('#eeeeee', $styled->fresh()->design['settings']['page_bg']);
        $this->assertSame('نصّ ملوّن جديد', $styled->fresh()->design['blocks'][0]['props']['text']);

        // قالب قديم بلا تصميم أصلاً يُعدَّل بالنصّ كذلك.
        $legacy = $this->saved('email', ['name' => 'قديم بلا تصميم']);
        $this->postJson('/api/v1/channel-templates/email/' . $legacy->uuid, [
            'name' => 'قديم بلا تصميم', 'subject' => 'عرض', 'body' => 'نصّ جديد',
        ])->assertOk()->assertJsonPath('data.body', 'نصّ جديد');
    }

    // ───────────────────── الحذف ─────────────────────

    public function test_deleting_a_template_keeps_campaigns_made_from_it(): void
    {
        $this->telegramAccount();
        $this->channelContact(Channel::TELEGRAM);
        $template = $this->saved('telegram', ['body' => 'نصّ القالب']);

        $campaignUuid = $this->postJson('/api/v1/campaigns', [
            'name' => 'من قالب', 'channel' => 'telegram', 'channel_template' => (string) $template->uuid,
            'contacts' => 'all', 'skip_schedule' => true,
        ])->assertOk()->json('data.uuid');

        $this->deleteJson('/api/v1/channel-templates/telegram/' . $template->uuid)->assertOk();

        $this->assertSoftDeleted('channel_templates', ['id' => $template->id]);
        $this->assertSame('نصّ القالب', Campaign::where('uuid', $campaignUuid)->first()->messagePayload()['text']);
        $this->getJson('/api/v1/channel-templates/telegram')->assertOk()->assertJsonCount(0, 'data.templates');
    }

    // ───────────────────── الصلاحيات والاشتراك ─────────────────────

    public function test_an_agent_manages_templates_like_on_the_web(): void
    {
        $this->actAs($this->agent());

        $uuid = $this->postJson('/api/v1/channel-templates/telegram', ['name' => 'من الموظف', 'body' => 'x'])->assertOk()->json('data.uuid');
        $this->postJson('/api/v1/channel-templates/telegram/' . $uuid, ['name' => 'معدَّل', 'body' => 'y'])->assertOk();
        $this->deleteJson('/api/v1/channel-templates/telegram/' . $uuid)->assertOk();
    }

    public function test_an_expired_subscription_reads_but_cannot_write(): void
    {
        $template = $this->saved('telegram');
        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);

        $this->getJson('/api/v1/channel-templates/telegram')->assertOk();
        $this->getJson('/api/v1/channel-templates/telegram/' . $template->uuid)->assertOk();

        $this->postJson('/api/v1/channel-templates/telegram', ['name' => 'جديد', 'body' => 'x'])->assertForbidden();
        $this->postJson('/api/v1/channel-templates/telegram/' . $template->uuid, ['name' => 'معدَّل', 'body' => 'x'])->assertForbidden();
        $this->deleteJson('/api/v1/channel-templates/telegram/' . $template->uuid)->assertForbidden();
        $this->post('/api/v1/channel-templates/email/images', ['image' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])->assertForbidden();
        // كبقيّة الكتابة: الحقول أولاً (400)، ثم الاشتراك (403).
        $this->postJson('/api/v1/channel-templates/telegram', ['name' => 'جديد'])->assertStatus(400);
        $this->post('/api/v1/channel-templates/email/images', ['image' => UploadedFile::fake()->image('anim.gif')], ['Accept' => 'application/json'])
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['image']]);

        $this->assertSame('عرض العيد', $template->fresh()->name);
    }

    // ───────────────────── صور البريد ─────────────────────

    public function test_an_email_image_is_uploaded(): void
    {
        $this->post('/api/v1/channel-templates/email/images', [
            'image' => UploadedFile::fake()->image('banner.jpg'),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['uuid', 'name', 'path', 'media_type', 'size', 'created_at']]);

        $this->post('/api/v1/channel-templates/email/images', [
            'image' => UploadedFile::fake()->image('anim.gif'),
        ], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonStructure(['errors' => ['image']]);

        $this->post('/api/v1/channel-templates/email/images', [
            'image' => UploadedFile::fake()->image('huge.jpg')->size(6 * 1024),
        ], ['Accept' => 'application/json'])->assertStatus(400)->assertJsonStructure(['errors' => ['image']]);
    }
}
