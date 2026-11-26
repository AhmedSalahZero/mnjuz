<?php

namespace Tests\Feature\MobileApi;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\ChannelAccount;
use App\Models\ChannelTemplate;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Organization;
use App\Models\Template;
use App\Services\Email\EmailDesign;
use App\Services\Email\MerchantSmtpTransportFactory;
use App\Services\Email\SmtpFailure;
use App\Services\Messaging\Channel;
use App\Services\Messaging\ChannelOutboundSender;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeSmtpTransportFactory;

/**
 * حملات تيليجرام والبريد من تطبيق الجوال — كالويب حرفاً بحرف.
 *
 * الطلب بلا channel يبقى حملة واتساب بقالب كما كان (النسخ المنشورة). وكل
 * ما يخصّ القناة (القالب المحفوظ، المرفق، الموضوع، الجمهور) يمرّ بالتحقّق
 * والخدمة نفسيهما في الويب.
 */
class MobileChannelCampaignTest extends MobileChannelsTestCase
{
    private ChannelAccount $bot;

    protected function planMetadata(): array
    {
        return parent::planMetadata() + ['campaign_limit' => 5];
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200)]);
        $this->app->instance(MerchantSmtpTransportFactory::class, new FakeSmtpTransportFactory());

        $this->bot = $this->telegramAccount();
    }

    private function mailbox(): ChannelAccount
    {
        return ChannelAccount::create([
            'organization_id' => $this->organization->id,
            'channel' => Channel::EMAIL,
            'external_id' => 'org:' . $this->organization->id,
            'name' => 'متجر الريان',
            'username' => 'sales@alrayyan.example',
            'credentials' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'sales@alrayyan.example', 'password' => 'pw'],
            'status' => ChannelAccount::STATUS_ACTIVE,
            'created_by' => $this->owner->id,
        ]);
    }

    private function telegramCustomer(string $name = 'سالم', ?Organization $organization = null): Contact
    {
        return Contact::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => ($organization ?? $this->organization)->id,
            'channel' => Channel::TELEGRAM,
            'channel_identifier' => (string) random_int(1000000, 9999999),
            'channel_account_id' => $this->bot->id,
            'first_name' => $name,
            'created_by' => 0,
        ]);
    }

    private function telegramPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'عرض تيليجرام',
            'channel' => 'telegram',
            'message_text' => 'عرض اليوم يا {first_name}',
            'contacts' => 'all',
            'skip_schedule' => true,
        ], $overrides);
    }

    private function emailPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'نشرة العيد',
            'channel' => 'email',
            'subject' => 'عرض العيد يا {first_name}',
            'message_text' => 'أهلاً {first_name}، خصم 20% اليوم.',
            'contacts' => 'all',
            'skip_schedule' => true,
        ], $overrides);
    }

    private function savedTemplate(string $channel, array $attributes = []): ChannelTemplate
    {
        return ChannelTemplate::create(array_merge([
            'organization_id' => $this->organization->id,
            'channel' => $channel,
            'name' => 'عرض محفوظ',
            'subject' => $channel === 'email' ? 'عرض خاص' : null,
            'body' => 'نصّ القالب يا {first_name}',
        ], $attributes));
    }

    private function group(string $name, array $contacts): ContactGroup
    {
        $group = ContactGroup::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => $name,
            'created_by' => $this->owner->id,
        ]);

        foreach ($contacts as $contact) {
            DB::table('contact_contact_group')->insert([
                'contact_id' => $contact->id,
                'contact_group_id' => $group->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $group;
    }

    // ───────────────────── الإنشاء ─────────────────────

    /** النسخ المنشورة لا ترسل channel: حملة واتساب، والقالب مطلوب كما كان. */
    public function test_without_a_channel_a_template_is_still_required(): void
    {
        $this->whatsappContact();

        $this->postJson('/api/v1/campaigns', ['name' => 'بلا قالب', 'contacts' => 'all', 'skip_schedule' => true])
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['template']]);

        $this->postJson('/api/v1/campaigns', ['name' => 'بلا قالب', 'channel' => 'whatsapp', 'contacts' => 'all', 'skip_schedule' => true])
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['template']]);

        $this->assertSame(0, Campaign::count());
    }

    public function test_a_telegram_campaign_is_created_from_the_app(): void
    {
        $this->telegramCustomer();

        $response = $this->postJson('/api/v1/campaigns', $this->telegramPayload())
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.channel', 'telegram')
            ->assertJsonPath('data.template', null)
            ->assertJsonPath('data.status', 'scheduled');

        $campaign = Campaign::where('uuid', $response->json('data.uuid'))->firstOrFail();
        $this->assertSame('telegram', $campaign->channel);
        $this->assertNull($campaign->getRawOriginal('template_id'));
        $this->assertSame($this->bot->id, (int) $campaign->channel_account_id);
        $this->assertSame('عرض اليوم يا {first_name}', $campaign->messagePayload()['text']);
        $this->assertNull($campaign->messagePayload()['media']);
    }

    public function test_an_email_campaign_is_created_from_the_app(): void
    {
        $this->mailbox();
        $this->whatsappContact(['email' => 'nada@example.com']);

        $response = $this->withHeader('Accept-Language', 'ar')
            ->postJson('/api/v1/campaigns', $this->emailPayload())
            ->assertOk()
            ->assertJsonPath('data.channel', 'email')
            ->assertJsonPath('data.template', null);

        $campaign = Campaign::where('uuid', $response->json('data.uuid'))->firstOrFail();
        $this->assertSame('email', $campaign->channel);
        $this->assertSame('عرض العيد يا {first_name}', $campaign->payloadValue('subject'));
        $this->assertSame('أهلاً {first_name}، خصم 20% اليوم.', $campaign->messagePayload()['text']);
        $this->assertSame('ar', $campaign->payloadValue('locale'));
    }

    /** ماسنجر وإنستغرام وتيك توك تُرفض حملاتها الجديدة، وSMS قريباً، والمحادثة المباشرة لا حملات لها. */
    public function test_channels_that_cannot_run_new_campaigns_are_refused(): void
    {
        foreach (['messenger', 'instagram', 'tiktok', 'sms', 'webchat', 'carrier-pigeon'] as $channel) {
            $this->postJson('/api/v1/campaigns', $this->telegramPayload(['channel' => $channel]))
                ->assertStatus(400)
                ->assertJsonStructure(['errors' => ['channel']]);
        }

        $this->assertSame(0, Campaign::count());
    }

    public function test_a_channel_that_is_not_connected_is_refused(): void
    {
        $this->bot->delete();
        $this->telegramCustomer();

        $this->postJson('/api/v1/campaigns', $this->telegramPayload())
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['channel']]);

        // البريد بلا SMTP مربوط.
        $this->whatsappContact(['email' => 'nada@example.com']);
        $this->postJson('/api/v1/campaigns', $this->emailPayload())
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['channel']]);

        $this->assertSame(0, Campaign::count());
    }

    public function test_telegram_text_and_caption_limits(): void
    {
        $this->telegramCustomer();

        $this->post('/api/v1/campaigns', $this->telegramPayload(['message_text' => str_repeat('أ', 4096)]), ['Accept' => 'application/json'])->assertOk();
        $this->post('/api/v1/campaigns', $this->telegramPayload(['message_text' => str_repeat('أ', 4097)]), ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['message_text']]);

        // مع مرفق: النصّ تعليق، حدّه 1024.
        $this->post('/api/v1/campaigns', $this->telegramPayload([
            'message_text' => str_repeat('أ', 1024),
            'message_media' => UploadedFile::fake()->image('offer.jpg'),
        ]), ['Accept' => 'application/json'])->assertOk();

        $this->post('/api/v1/campaigns', $this->telegramPayload([
            'message_text' => str_repeat('أ', 1025),
            'message_media' => UploadedFile::fake()->image('offer.jpg'),
        ]), ['Accept' => 'application/json'])->assertStatus(400)->assertJsonStructure(['errors' => ['message_text']]);

        $this->assertSame(2, Campaign::count());
    }

    public function test_a_telegram_attachment_is_stored_with_the_campaign(): void
    {
        $this->telegramCustomer();

        // multipart: القيم نصوص، وskip_schedule «1».
        $response = $this->post('/api/v1/campaigns', $this->telegramPayload([
            'skip_schedule' => '1',
            'message_text' => 'صورة العرض',
            'message_media' => UploadedFile::fake()->image('offer.png'),
        ]), ['Accept' => 'application/json'])->assertOk();

        $media = Campaign::where('uuid', $response->json('data.uuid'))->firstOrFail()->messagePayload()['media'];
        $this->assertSame('image', $media['type']);
        $this->assertStringContainsString('/media/public/', $media['url']);
    }

    public function test_a_blocked_attachment_is_refused(): void
    {
        $this->telegramCustomer();

        $this->post('/api/v1/campaigns', $this->telegramPayload([
            'message_media' => UploadedFile::fake()->createWithContent('page.html', '<script>alert(1)</script>'),
        ]), ['Accept' => 'application/json'])->assertStatus(400)->assertJsonStructure(['errors' => ['message_media']]);

        $this->assertSame(0, Campaign::count());
    }

    public function test_email_rules(): void
    {
        $this->mailbox();
        $this->whatsappContact(['email' => 'nada@example.com']);

        $this->postJson('/api/v1/campaigns', $this->emailPayload(['subject' => '']))
            ->assertStatus(400)->assertJsonStructure(['errors' => ['subject']]);
        $this->postJson('/api/v1/campaigns', $this->emailPayload(['subject' => "سطر\nثاني"]))
            ->assertStatus(400)->assertJsonStructure(['errors' => ['subject']]);
        $this->postJson('/api/v1/campaigns', $this->emailPayload(['subject' => str_repeat('م', 201)]))
            ->assertStatus(400)->assertJsonStructure(['errors' => ['subject']]);
        $this->postJson('/api/v1/campaigns', $this->emailPayload(['message_text' => str_repeat('م', 10001)]))
            ->assertStatus(400)->assertJsonStructure(['errors' => ['message_text']]);
        $this->post('/api/v1/campaigns', $this->emailPayload(['message_media' => UploadedFile::fake()->image('a.jpg')]), ['Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['message_media']]);

        $this->assertSame(0, Campaign::count());
    }

    // ───────────────────── القالب المحفوظ ─────────────────────

    public function test_a_campaign_from_a_saved_template_takes_its_content(): void
    {
        $this->telegramCustomer();
        $template = $this->savedTemplate('telegram');

        $response = $this->postJson('/api/v1/campaigns', $this->telegramPayload([
            'channel_template' => (string) $template->uuid,
            'message_text' => 'نصّ مكتوب يُتجاهل',
        ]))->assertOk();

        $campaign = Campaign::where('uuid', $response->json('data.uuid'))->firstOrFail();
        $this->assertSame('نصّ القالب يا {first_name}', $campaign->messagePayload()['text']);
        $this->assertSame(['uuid' => (string) $template->uuid, 'name' => 'عرض محفوظ'], $campaign->payloadValue('template'));
    }

    public function test_an_email_campaign_copies_the_saved_design(): void
    {
        $this->mailbox();
        $this->whatsappContact(['email' => 'nada@example.com']);
        $design = EmailDesign::normalize(['blocks' => [
            ['type' => 'heading', 'props' => ['text' => 'أهلاً {first_name}']],
            ['type' => 'button', 'props' => ['label' => 'تسوّق', 'url' => 'https://alrayyan.example']],
        ]], 'ar');
        $template = $this->savedTemplate('email', ['body' => EmailDesign::toPlainText($design), 'design' => $design]);

        $response = $this->postJson('/api/v1/campaigns', $this->emailPayload([
            'subject' => null,
            'message_text' => null,
            'channel_template' => (string) $template->uuid,
        ]))->assertOk();

        $campaign = Campaign::where('uuid', $response->json('data.uuid'))->firstOrFail();
        $this->assertSame('عرض خاص', $campaign->payloadValue('subject'));
        $this->assertSame(['heading', 'button'], array_column($campaign->payloadValue('design')['blocks'], 'type'));
    }

    /** uuid قالب منشأة أخرى (أو قناة أخرى، أو محذوف) لا يفتح شيئاً. */
    public function test_a_saved_template_outside_this_organization_and_channel_is_refused(): void
    {
        $this->telegramCustomer();
        $other = Organization::factory()->create(['created_by' => $this->owner->id]);

        $foreign = $this->savedTemplate('telegram', ['organization_id' => $other->id, 'body' => 'سرّ منشأة أخرى']);
        $emailOne = $this->savedTemplate('email');
        $deleted = $this->savedTemplate('telegram', ['name' => 'محذوف']);
        $deleted->delete();

        foreach ([$foreign, $emailOne, $deleted] as $template) {
            $this->postJson('/api/v1/campaigns', $this->telegramPayload(['channel_template' => (string) $template->uuid]))
                ->assertStatus(400)
                ->assertJsonStructure(['errors' => ['channel_template']])
                ->assertJsonMissingPath('errors.template');
        }

        $this->assertSame(0, Campaign::count());
    }

    // ───────────────────── الجمهور ─────────────────────

    public function test_an_empty_audience_is_refused_per_channel(): void
    {
        $this->whatsappContact();

        // كل جهات المنشأة على واتساب: لا أحد على تيليجرام.
        $this->postJson('/api/v1/campaigns', $this->telegramPayload())
            ->assertStatus(400)->assertJsonStructure(['errors' => ['contacts']]);

        // ولا عنوان بريد عند أحد.
        $this->mailbox();
        $this->postJson('/api/v1/campaigns', $this->emailPayload())
            ->assertStatus(400)
            ->assertJsonPath('errors.contacts.0', __('None of these contacts has an email address.'));

        // مجموعة واتساب وحدها على تيليجرام.
        $group = $this->group('واتساب فقط', [$this->whatsappContact()]);
        $this->postJson('/api/v1/campaigns', $this->telegramPayload(['contacts' => (string) $group->uuid]))
            ->assertStatus(400)->assertJsonStructure(['errors' => ['contacts']]);

        $this->assertSame(0, Campaign::count());
    }

    public function test_selected_contacts_on_telegram(): void
    {
        $salem = $this->telegramCustomer('سالم');
        $nada = $this->whatsappContact();
        $foreign = $this->telegramCustomer('غريب', Organization::factory()->create(['created_by' => $this->owner->id]));

        $response = $this->postJson('/api/v1/campaigns', $this->telegramPayload([
            'contacts' => null,
            'audience' => 'contacts',
            'contact_uuids' => [(string) $salem->uuid],
        ]))->assertOk()->assertJsonPath('data.audience.type', 'contacts');

        $campaignId = Campaign::where('uuid', $response->json('data.uuid'))->value('id');
        $this->assertSame([$salem->id], DB::table('campaign_contacts')->where('campaign_id', $campaignId)->pluck('contact_id')->map(fn ($id) => (int) $id)->all());

        // جهة واتساب لا تصلها حملة تيليجرام، وجهة منشأة أخرى لا تُعرف.
        foreach ([$nada, $foreign] as $contact) {
            $this->postJson('/api/v1/campaigns', $this->telegramPayload([
                'contacts' => null,
                'audience' => 'contacts',
                'contact_uuids' => [(string) $contact->uuid],
            ]))->assertStatus(400)->assertJsonStructure(['errors' => ['contact_uuids']]);
        }

        $this->assertSame(1, Campaign::count());
    }

    public function test_an_agent_creates_a_telegram_campaign(): void
    {
        $this->telegramCustomer();
        $this->actAs($this->agent());

        $this->postJson('/api/v1/campaigns', $this->telegramPayload())->assertOk();
    }

    public function test_a_scheduled_telegram_campaign_uses_the_organization_timezone(): void
    {
        $this->telegramCustomer();

        // multipart: «false» نصّاً تبقى جدولة لا إرسالاً فورياً.
        $response = $this->post('/api/v1/campaigns', $this->telegramPayload([
            'skip_schedule' => 'false',
            'time' => '2026-12-01 10:30',
        ]), ['Accept' => 'application/json'])->assertOk();

        $campaign = Campaign::where('uuid', $response->json('data.uuid'))->firstOrFail();
        $this->assertSame('2026-12-01 07:30:00', $campaign->getRawOriginal('scheduled_at'));
        $this->assertSame('2026-12-01T10:30:00+03:00', $response->json('data.scheduled_at'));
    }

    public function test_the_campaign_limit_counts_channel_campaigns(): void
    {
        $this->telegramCustomer();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/campaigns', $this->telegramPayload(['name' => 'حملة ' . $i]))->assertOk();
        }

        $this->postJson('/api/v1/campaigns', $this->telegramPayload(['name' => 'السادسة']))
            ->assertStatus(400)->assertJsonStructure(['errors' => ['name']]);
    }

    /** uuid قالب واتساب دوّار عالق من شاشة سابقة لا يمنع حملة تيليجرام. */
    public function test_a_leftover_carousel_template_does_not_block_a_telegram_campaign(): void
    {
        $this->telegramCustomer();
        $card = ['components' => [
            ['type' => 'header', 'format' => 'image', 'example' => ['header_handle' => ['https://scontent.test/x.jpg']]],
            ['type' => 'buttons', 'buttons' => [['type' => 'url', 'text' => 'Shop', 'url' => 'https://shop.test']]],
        ]];
        $carousel = Template::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => '5005',
            'name' => 'carousel_promo',
            'category' => 'MARKETING',
            'language' => 'ar',
            'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'carousel_promo', 'components' => [
                ['type' => 'body', 'text' => 'New arrivals'],
                ['type' => 'carousel', 'cards' => [$card, $card]],
            ]]),
            'created_by' => $this->owner->id,
        ]);

        $this->postJson('/api/v1/campaigns', $this->telegramPayload(['template' => (string) $carousel->uuid]))
            ->assertOk()
            ->assertJsonPath('data.channel', 'telegram');
    }

    // ───────────────────── options ─────────────────────

    public function test_options_list_the_campaign_channels(): void
    {
        $this->mailbox();

        $data = $this->getJson('/api/v1/campaigns/options')->assertOk()->json('data');

        $this->assertSame('whatsapp', $data['audience_channel']);
        $this->assertSame(['whatsapp', 'telegram', 'email', 'sms'], array_column($data['campaign_channels'], 'channel'));

        $byChannel = collect($data['campaign_channels'])->keyBy('channel');
        $this->assertTrue($byChannel['telegram']['connected']);
        $this->assertTrue($byChannel['email']['connected']);
        $this->assertFalse($byChannel['sms']['connected']);
        $this->assertTrue($byChannel['sms']['coming_soon']);
        $this->assertSame(url('/settings/channels/telegram'), $byChannel['telegram']['connect_url']);
        $this->assertNull($byChannel['sms']['connect_url']);
        $this->assertSame('message', $byChannel['telegram']['rules']['kind']);
        $this->assertSame(1024, $byChannel['telegram']['rules']['caption_max']);
        $this->assertSame('email', $byChannel['email']['rules']['kind']);

        // البريد بلا مرفقات: كائن فارغ لا مصفوفة، كي لا يتعثّر مفكّك JSON في التطبيق.
        $raw = $this->getJson('/api/v1/campaigns/options')->getContent();
        $this->assertStringContainsString('"media_limits":{}', $raw);
    }

    public function test_an_agent_gets_no_connect_links(): void
    {
        $this->actAs($this->agent());

        $channels = $this->getJson('/api/v1/campaigns/options')->assertOk()->json('data.campaign_channels');

        $this->assertSame([null, null, null, null], array_column($channels, 'connect_url'));
    }

    public function test_options_count_the_requested_channel(): void
    {
        $this->mailbox();
        $nada = $this->whatsappContact(['email' => 'nada@example.com']);
        $reem = $this->whatsappContact(['first_name' => 'ريم']);
        $salem = $this->telegramCustomer('سالم');
        $group = $this->group('الكل', [$nada, $reem, $salem]);

        $counts = fn (?string $channel) => collect(
            $this->getJson('/api/v1/campaigns/options' . ($channel ? '?channel=' . $channel : ''))->assertOk()->json('data')
        );

        $whatsapp = $counts(null);
        $this->assertSame('whatsapp', $whatsapp['audience_channel']);
        $this->assertSame(2, collect($whatsapp['contact_groups'])->firstWhere('uuid', (string) $group->uuid)['contacts_count']);
        $this->assertSame(2, $whatsapp['all_contacts_count']);

        $telegram = $counts('telegram');
        $this->assertSame('telegram', $telegram['audience_channel']);
        $this->assertSame(1, collect($telegram['contact_groups'])->firstWhere('uuid', (string) $group->uuid)['contacts_count']);
        $this->assertSame(1, $telegram['all_contacts_count']);

        $email = $counts('email');
        $this->assertSame(1, collect($email['contact_groups'])->firstWhere('uuid', (string) $group->uuid)['contacts_count']);
        $this->assertSame(1, $email['all_contacts_count']);

        $this->getJson('/api/v1/campaigns/options?channel=messenger')
            ->assertStatus(400)->assertJsonStructure(['errors' => ['channel']]);
    }

    // ───────────────────── التفاصيل ─────────────────────

    public function test_show_returns_the_channel_message(): void
    {
        $this->telegramCustomer();
        $uuid = $this->post('/api/v1/campaigns', $this->telegramPayload([
            'message_text' => 'صورة العرض',
            'message_media' => UploadedFile::fake()->image('offer.png'),
        ]), ['Accept' => 'application/json'])->assertOk()->json('data.uuid');

        $message = $this->getJson('/api/v1/campaigns/' . $uuid)->assertOk()->json('data.message');

        $this->assertSame('صورة العرض', $message['text']);
        $this->assertNull($message['subject']);
        $this->assertNull($message['template']);
        $this->assertFalse($message['has_design']);
        $this->assertSame('image', $message['media']['type']);
        $this->assertArrayNotHasKey('location', $message['media']);
    }

    public function test_show_returns_the_email_subject_and_design_flag(): void
    {
        $this->mailbox();
        $this->whatsappContact(['email' => 'nada@example.com']);
        $design = EmailDesign::normalize(['blocks' => [['type' => 'heading', 'props' => ['text' => 'أهلاً']]]], 'ar');
        $template = $this->savedTemplate('email', ['body' => EmailDesign::toPlainText($design), 'design' => $design]);

        $uuid = $this->postJson('/api/v1/campaigns', $this->emailPayload([
            'subject' => null, 'message_text' => null, 'channel_template' => (string) $template->uuid,
        ]))->assertOk()->json('data.uuid');

        $message = $this->getJson('/api/v1/campaigns/' . $uuid)->assertOk()->json('data.message');

        $this->assertSame('عرض خاص', $message['subject']);
        $this->assertTrue($message['has_design']);
        $this->assertSame(['uuid' => (string) $template->uuid, 'name' => 'عرض محفوظ'], $message['template']);
        $this->assertNull($message['media']);
    }

    public function test_show_has_no_message_for_a_whatsapp_campaign(): void
    {
        $template = Template::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'meta_id' => '77',
            'name' => 'welcome', 'category' => 'MARKETING', 'language' => 'ar', 'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'welcome', 'components' => [['type' => 'BODY', 'text' => 'مرحباً']]]),
            'created_by' => $this->owner->id,
        ]);
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'واتساب',
            'template_id' => $template->id, 'contact_group_id' => 0,
            'metadata' => json_encode(['header' => ['format' => null, 'parameters' => []], 'body' => ['parameters' => []], 'buttons' => []]),
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);

        $this->getJson('/api/v1/campaigns/' . $campaign->uuid)
            ->assertOk()
            ->assertJsonPath('data.message', null)
            ->assertJsonPath('data.channel', 'whatsapp');
    }

    // ───────────────────── المستلمون ─────────────────────

    private function emailCampaignWithLogs(): Campaign
    {
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'نشرة',
            'channel' => 'email', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'message_payload' => json_encode(['text' => 'نص', 'media' => null, 'subject' => 'موضوع']),
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);

        $sent = $this->whatsappContact(['first_name' => 'ندى', 'email' => 'nada@example.com']);
        $failed = $this->whatsappContact(['first_name' => 'ريم', 'email' => 'reem@example.com']);
        CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $sent->id, 'status' => 'success', 'metadata' => json_encode(['data' => ['email' => 'nada@example.com']])]);
        CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $failed->id, 'status' => 'failed', 'metadata' => json_encode(['success' => false, 'message' => 'rejected', 'data' => ['error' => ['message' => 'rejected', 'code' => 'email_rejected']]])]);

        return $campaign;
    }

    public function test_the_sent_filter_finds_email_logs(): void
    {
        $campaign = $this->emailCampaignWithLogs();

        $items = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?status=sent')->assertOk()->json('data.items');

        $this->assertCount(1, $items);
        $this->assertSame('sent', $items[0]['status']);
        $this->assertSame('nada@example.com', $items[0]['contact']['email']);

        $this->assertCount(0, $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?status=delivered')->json('data.items'));
        $this->assertCount(1, $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?status=failed')->json('data.items'));
    }

    /** واتساب كما كان: «مُرسلة» = مقبولة أو مُرسلة، لا مُسلَّمة. */
    public function test_the_sent_filter_keeps_whatsapp_semantics(): void
    {
        $template = Template::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'meta_id' => '78',
            'name' => 'welcome', 'category' => 'MARKETING', 'language' => 'ar', 'status' => 'APPROVED',
            'metadata' => json_encode(['name' => 'welcome', 'components' => [['type' => 'BODY', 'text' => 'مرحباً']]]),
            'created_by' => $this->owner->id,
        ]);
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'واتساب',
            'template_id' => $template->id, 'contact_group_id' => 0, 'metadata' => '[]',
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);

        $uuids = [];
        foreach (['accepted', 'delivered'] as $status) {
            $contact = $this->whatsappContact();
            $chat = $this->message($contact, ['type' => 'outbound', 'status' => $status]);
            CampaignLog::create(['campaign_id' => $campaign->id, 'contact_id' => $contact->id, 'chat_id' => $chat->id, 'status' => 'success']);
            $uuids[$status] = (string) $contact->uuid;
        }

        $sent = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?status=sent')->assertOk()->json('data.items');
        $this->assertSame([$uuids['accepted']], array_column(array_column($sent, 'contact'), 'uuid'));

        $delivered = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?status=delivered')->json('data.items');
        $this->assertSame([$uuids['delivered']], array_column(array_column($delivered, 'contact'), 'uuid'));
    }

    public function test_logs_search_by_email_only_on_email_campaigns(): void
    {
        $campaign = $this->emailCampaignWithLogs();

        $items = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?search=reem@')->assertOk()->json('data.items');
        $this->assertSame(['reem@example.com'], array_column(array_column($items, 'contact'), 'email'));

        // حملة واتساب: البحث بالاسم والرقم كما كان، لا بالبريد.
        $whatsapp = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'واتساب',
            'template_id' => 0, 'contact_group_id' => 0, 'metadata' => '[]',
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);
        $withEmail = $this->whatsappContact(['email' => 'reem2@example.com']);
        CampaignLog::create(['campaign_id' => $whatsapp->id, 'contact_id' => $withEmail->id, 'status' => 'failed']);

        $this->assertSame([], $this->getJson('/api/v1/campaigns/' . $whatsapp->uuid . '/logs?search=reem2@')->assertOk()->json('data.items'));
        $this->assertCount(1, $this->getJson('/api/v1/campaigns/' . $whatsapp->uuid . '/logs?search=' . urlencode($withEmail->first_name))->json('data.items'));
    }

    public function test_the_log_email_is_hidden_from_an_agent_when_numbers_are_masked(): void
    {
        $campaign = $this->emailCampaignWithLogs();

        config(['chat.mobile_agent_restrictions' => true]);
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = ['active' => true, 'encrypt_contacts_for_agents' => true];
        $this->organization->update(['metadata' => json_encode($metadata)]);
        $this->actAs($this->agent());

        $items = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs')->assertOk()->json('data.items');
        $this->assertSame([null, null], array_column(array_column($items, 'contact'), 'email'));
        // ولا يُبحث بعنوان مخفيّ: البحث حرفاً حرفاً كان يكشفه.
        $this->assertSame([], $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?search=reem@')->assertOk()->json('data.items'));

        // المالك يراه ويبحث به.
        $this->actAs($this->owner);
        $items = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs')->assertOk()->json('data.items');
        $this->assertContains('nada@example.com', array_column(array_column($items, 'contact'), 'email'));
        $this->assertCount(1, $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs?search=reem@')->assertOk()->json('data.items'));
    }

    /**
     * خادم البريد يذكر العنوان المرفوض في ردّه (Postfix مثلاً)، والنصّ يُحفظ
     * سبباً للفشل: يُخفى العنوان منه كما يُخفى من contact.email.
     */
    public function test_a_hidden_email_does_not_leak_through_the_failure_reason(): void
    {
        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(), 'organization_id' => $this->organization->id, 'name' => 'نشرة',
            'channel' => 'email', 'template_id' => null, 'contact_group_id' => 0, 'metadata' => '[]',
            'message_payload' => json_encode(['text' => 'نص', 'media' => null, 'subject' => 'موضوع']),
            'status' => 'completed', 'scheduled_at' => now(), 'created_by' => $this->owner->id,
        ]);
        // عناوين يقبلها FILTER_VALIDATE_EMAIL (فحص الإرسال)، والجزء الذي لا يجوز أن يبقى منها.
        $addresses = [
            'reem.ali@example.com' => 'reem',
            "o'brien@example.com" => 'brien',
            'user@[192.168.1.10]' => '192.168',
            'user@xn--mgbh0fb.xn--mgberp4a5d4ar' => 'mgberp4a5d4ar',
        ];
        foreach (array_keys($addresses) as $address) {
            $contact = $this->whatsappContact(['first_name' => 'ريم', 'email' => $address]);
            // نفس ما يحفظه ProcessSingleCampaignLogJob من EmailCampaignSender.
            $failure = SmtpFailure::classify(new UnexpectedResponseException(
                'Expected response code "250/251/252" but got code "550", with message "550 5.1.1 <' . $address . '>: Recipient address rejected: User unknown in virtual mailbox table".',
                550
            ));
            CampaignLog::create([
                'campaign_id' => $campaign->id,
                'contact_id' => $contact->id,
                'status' => 'failed',
                'metadata' => json_encode(ChannelOutboundSender::failure($failure['message'], $failure['code'])),
            ]);
        }

        config(['chat.mobile_agent_restrictions' => true]);
        $metadata = json_decode($this->organization->fresh()->metadata, true) ?: [];
        $metadata['tickets'] = ['active' => true, 'encrypt_contacts_for_agents' => true];
        $this->organization->update(['metadata' => json_encode($metadata)]);
        $this->actAs($this->agent());

        $items = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs')->assertOk()->json('data.items');
        $this->assertCount(4, $items);
        foreach (array_values($addresses) as $i => $part) {
            $error = $items[$i]['error'];
            foreach (['reason', 'raw'] as $field) {
                $this->assertStringContainsString('<•••>', $error[$field], "{$part} {$field}");
                $this->assertStringNotContainsStringIgnoringCase($part, $error[$field], "{$part} {$field}");
            }
            // سبب الرفض نفسه يبقى مفهوماً.
            $this->assertStringContainsString('User unknown', $error['reason']);
        }

        // المالك يرى النصّ كاملاً.
        $this->actAs($this->owner);
        $error = $this->getJson('/api/v1/campaigns/' . $campaign->uuid . '/logs')->assertOk()->json('data.items.0.error');
        $this->assertStringContainsString('reem.ali@example.com', $error['raw']);
    }
}
