<?php

namespace Tests\Feature\Campaigns;

use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\User;
use App\Services\CampaignAudienceService;
use App\Services\Email\MerchantSmtpTransportFactory;
use App\Services\Messaging\Channel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeSmtpTransportFactory;

/**
 * «إرسال إلى جهات اتصال محددة»: الحملة تصل من اختارهم التاجر وحدهم.
 *
 * الخطر الذي تحرسه هذه الاختبارات: contact_group_id = 0 (أو فارغ) يعني
 * «كل المنشأة» في أكثر من موضع. حملةٌ لعشر جهات تُحفظ بصفر تصل الآلاف.
 * فالحملة المحددة تحمل audience = contacts وقائمتها في campaign_contacts،
 * وcontact_group_id = -1 لا يطابق أحداً عند من يقرؤه بالطريقة القديمة.
 */
class CampaignSelectedContactsTest extends CampaignTestCase
{
    /** @param array<int, Contact|string> $contacts */
    private function selectedForm(array $contacts, array $overrides = []): array
    {
        $form = $this->webForm($this->template(), 'ignored');
        unset($form['contacts']);

        return array_merge($form, [
            'audience' => 'contacts',
            'contact_uuids' => json_encode(array_map(
                fn ($contact) => $contact instanceof Contact ? (string) $contact->uuid : $contact,
                $contacts
            )),
        ], $overrides);
    }

    private function latestCampaign(): Campaign
    {
        return Campaign::where('organization_id', $this->organization->id)->latest('id')->firstOrFail();
    }

    /** @return list<int> */
    private function selectionOf(Campaign $campaign): array
    {
        return DB::table('campaign_contacts')->where('campaign_id', $campaign->id)->orderBy('contact_id')->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> */
    private function loggedContactIds(Campaign $campaign): array
    {
        return CampaignLog::where('campaign_id', $campaign->id)->orderBy('contact_id')->pluck('contact_id')->map(fn ($id) => (int) $id)->all();
    }

    private function sortedIds(Contact ...$contacts): array
    {
        $ids = array_map(fn (Contact $contact) => (int) $contact->id, $contacts);
        sort($ids);

        return $ids;
    }

    // ───────────────────── الحفظ ─────────────────────

    public function test_a_campaign_to_selected_contacts_stores_exactly_the_selection(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $noura = $this->customer('+966511000002', 'نورة');
        $this->customer('+966511000003', 'خالد');

        $this->createFromWeb($this->selectedForm([$sara, $noura]))->assertRedirect('/campaigns');

        $campaign = $this->latestCampaign();
        $this->assertSame('contacts', $campaign->audience);
        $this->assertSame(Campaign::NO_CONTACT_GROUP, (int) $campaign->getRawOriginal('contact_group_id'));
        $this->assertSame(-1, Campaign::NO_CONTACT_GROUP);
        $this->assertSame($this->sortedIds($sara, $noura), $this->selectionOf($campaign));
    }

    public function test_only_the_selected_contacts_receive_the_campaign(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $this->customer('+966511000002', 'نورة');
        $khaled = $this->customer('+966511000003', 'خالد');

        $this->createFromWeb($this->selectedForm([$sara, $khaled]))->assertRedirect();
        $this->schedulerMinute();
        $this->dispatcherTick();

        $campaign = $this->latestCampaign();
        $this->assertSame($this->sortedIds($sara, $khaled), $this->loggedContactIds($campaign));

        $recipients = array_column($this->templatesSent(), 'to');
        sort($recipients);
        $this->assertSame(['966511000001', '966511000003'], array_map(fn ($to) => ltrim((string) $to, '+'), $recipients));
    }

    public function test_the_selection_also_arrives_as_a_json_array(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');

        $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->postJson('/campaigns', $this->selectedForm([], ['contact_uuids' => [(string) $sara->uuid, (string) $sara->uuid]]))
            ->assertRedirect();

        $this->assertSame([(int) $sara->id], $this->selectionOf($this->latestCampaign()));
    }

    /** multipart بملف ترويسة: القائمة نصّ JSON واحد، فلا يقطعها max_input_vars. */
    public function test_a_selection_with_an_uploaded_header_image(): void
    {
        Storage::fake('local');
        $sara = $this->customer('+966511000001', 'سارة');

        $form = $this->selectedForm([$sara]);
        $form['header']['parameters'][0] = [
            'type' => 'IMAGE',
            'selection' => 'upload',
            'value' => UploadedFile::fake()->image('eid.jpg', 200, 200),
        ];

        $this->createFromWeb($form)->assertRedirect('/campaigns');

        $campaign = $this->latestCampaign();
        $this->assertSame([(int) $sara->id], $this->selectionOf($campaign));
        $this->assertSame('upload', json_decode($campaign->getRawOriginal('metadata'), true)['header']['parameters'][0]['selection']);
    }

    // ───────────────────── وقت الإرسال ─────────────────────

    public function test_a_selected_contact_who_opts_out_before_sending_is_skipped(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $noura = $this->customer('+966511000002', 'نورة');

        $this->createFromWeb($this->selectedForm([$sara, $noura]))->assertRedirect();
        $noura->forceFill(['marketing_opted_out_at' => now()])->save();
        $this->schedulerMinute();

        $this->assertSame([(int) $sara->id], $this->loggedContactIds($this->latestCampaign()));
    }

    public function test_a_selected_contact_on_another_channel_is_skipped(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $telegram = $this->customer('', 'سالم', ['channel' => 'telegram', 'channel_identifier' => '5551', 'phone' => null]);

        $this->createFromWeb($this->selectedForm([$sara, $telegram]))->assertRedirect();
        $this->schedulerMinute();

        $this->assertSame([(int) $sara->id], $this->loggedContactIds($this->latestCampaign()));
    }

    /** القائمة الفارغة لا تعني «الكل» أبداً — حتى لو وصلت حملة بلا صفوف. */
    public function test_a_contacts_campaign_with_an_empty_list_reaches_nobody(): void
    {
        $this->customer('+966511000001', 'سارة');

        $campaign = Campaign::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'name' => 'بلا قائمة',
            'template_id' => $this->template()->id,
            'audience' => Campaign::AUDIENCE_CONTACTS,
            'contact_group_id' => Campaign::NO_CONTACT_GROUP,
            'metadata' => json_encode(['header' => ['format' => null, 'parameters' => []], 'body' => ['parameters' => []], 'footer' => ['text' => null], 'buttons' => [], 'media' => null]),
            'status' => 'scheduled',
            'scheduled_at' => now()->subMinute(),
            'created_by' => $this->owner->id,
        ]);

        $this->schedulerMinute();

        $this->assertSame([], $this->loggedContactIds($campaign));
        $this->assertSame('failed', $campaign->fresh()->status);
    }

    /** من يقرأ contact_group_id بالطريقة القديمة (عامل لم يُعَد تشغيله بعد النشر) لا يجد أحداً. */
    public function test_the_no_group_marker_never_means_all_contacts(): void
    {
        $this->customer('+966511000001', 'سارة');

        $this->assertSame(0, CampaignAudienceService::count($this->organization->id, -1));
        $this->assertSame(0, CampaignAudienceService::count($this->organization->id, null, Channel::WHATSAPP, []));
    }

    // ───────────────────── التحقّق ─────────────────────

    public function test_contacts_of_another_organization_are_ignored(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $otherOwner = User::factory()->create(['role' => 'user']);
        $foreign = $this->customer('+966599000001', 'غريب', [], $this->makeOrganization($otherOwner));

        $this->createFromWeb($this->selectedForm([$sara, $foreign]))->assertRedirect();
        $this->assertSame([(int) $sara->id], $this->selectionOf($this->latestCampaign()));

        $this->createFromWeb($this->selectedForm([$foreign], ['name' => 'غريبة']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contact_uuids']);
        $this->assertSame(1, Campaign::where('organization_id', $this->organization->id)->count());
    }

    public function test_a_deleted_contact_counts_as_no_longer_available(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $sara->forceFill(['deleted_at' => now()])->save();

        $response = $this->createFromWeb($this->selectedForm([$sara]))->assertStatus(422);

        $this->assertSame(__('The selected contacts are no longer available.'), $response->json('errors.contact_uuids.0'));
    }

    public function test_an_empty_or_missing_selection_is_refused(): void
    {
        $this->createFromWeb($this->selectedForm([]))->assertStatus(422)->assertJsonValidationErrors(['contact_uuids']);

        $form = $this->selectedForm([]);
        unset($form['contact_uuids']);
        $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['contact_uuids']);

        $this->createFromWeb($this->selectedForm([], ['contact_uuids' => 'not json']))->assertStatus(422)->assertJsonValidationErrors(['contact_uuids']);

        $this->assertSame(0, Campaign::count());
    }

    /** عنصر غير نصّي في القائمة: خطأ واحد على الحقل نفسه، لا على كل عنصر. */
    public function test_a_list_with_a_non_text_item_is_refused_on_the_field(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');

        $this->createFromWeb($this->selectedForm([], ['contact_uuids' => json_encode([(string) $sara->uuid, ['nested']])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contact_uuids']);
        $this->createFromWeb($this->selectedForm([], ['contact_uuids' => json_encode([str_repeat('a', 65)])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contact_uuids']);

        $this->assertSame(0, Campaign::count());
    }

    public function test_a_selection_over_the_limit_is_refused(): void
    {
        config(['campaigns.max_selected_contacts' => 2]);
        $contacts = [
            $this->customer('+966511000001', 'سارة'),
            $this->customer('+966511000002', 'نورة'),
            $this->customer('+966511000003', 'خالد'),
        ];

        $this->createFromWeb($this->selectedForm($contacts))->assertStatus(422)->assertJsonValidationErrors(['contact_uuids']);
        $this->createFromWeb($this->selectedForm(array_slice($contacts, 0, 2)))->assertRedirect();
    }

    public function test_the_default_limit_is_five_thousand(): void
    {
        $this->assertSame(5000, (int) config('campaigns.max_selected_contacts'));
    }

    public function test_a_selection_nobody_can_receive_explains_why(): void
    {
        $optedOut = $this->customer('+966511000001', 'منسحبة', ['marketing_opted_out_at' => now()]);
        $telegram = $this->customer('', 'سالم', ['channel' => 'telegram', 'channel_identifier' => '5551', 'phone' => null]);

        $message = $this->createFromWeb($this->selectedForm([$optedOut, $telegram]))
            ->assertStatus(422)
            ->json('errors.contact_uuids.0');

        $this->assertStringContainsString(__('Opted out of marketing: :count', ['count' => 1]), $message);
        $this->assertStringContainsString(__('On another channel: :count', ['count' => 1]), $message);
    }

    /** وضع المحددة لا يقرأ حقل المجموعة: قيمة «all» قديمة فيه لا توسّع الجمهور. */
    public function test_a_leftover_all_value_does_not_widen_a_selection(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $this->customer('+966511000002', 'نورة');

        $this->createFromWeb($this->selectedForm([$sara], ['contacts' => 'all']))->assertRedirect();
        $this->schedulerMinute();

        $this->assertSame([(int) $sara->id], $this->loggedContactIds($this->latestCampaign()));
    }

    public function test_an_unknown_audience_is_refused(): void
    {
        $this->createFromWeb($this->selectedForm([], ['audience' => 'everyone']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['audience']);
    }

    /** الحملة وقائمتها معاً أو لا شيء: المُجدول (كل دقيقة) لا يلتقط حملة بلا قائمة. */
    public function test_the_campaign_is_not_kept_when_its_selection_cannot_be_saved(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');

        DB::connection()->beforeExecuting(function (string $query) {
            if (str_starts_with(strtolower($query), 'insert into `campaign_contacts`')) {
                throw new \RuntimeException('campaign_contacts insert failed');
            }
        });

        $this->createFromWeb($this->selectedForm([$sara]))->assertStatus(500);

        $this->assertSame(0, Campaign::count());
    }

    /** مسار القنوات الأخرى (تيليجرام والبريد) كان يحفظ الحملة بلا معاملة. */
    public function test_a_telegram_campaign_is_not_kept_when_its_selection_cannot_be_saved(): void
    {
        $bot = $this->telegramBot();
        $chosen = $this->customer('', 'سالم', ['channel' => 'telegram', 'channel_identifier' => '7771', 'channel_account_id' => $bot->id, 'phone' => null]);

        DB::connection()->beforeExecuting(function (string $query) {
            if (str_starts_with(strtolower($query), 'insert into `campaign_contacts`')) {
                throw new \RuntimeException('campaign_contacts insert failed');
            }
        });

        $this->createFromWeb([
            'name' => 'عرض تيليجرام',
            'channel' => 'telegram',
            'message_text' => 'عرض اليوم',
            'audience' => 'contacts',
            'contact_uuids' => json_encode([(string) $chosen->uuid]),
            'skip_schedule' => true,
        ])->assertStatus(500);

        $this->assertSame(0, Campaign::count());
    }

    // ───────────────────── قنوات أخرى ─────────────────────

    private function telegramBot(): ChannelAccount
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 901]], 200)]);

        return ChannelAccount::create([
            'organization_id' => $this->organization->id, 'channel' => 'telegram', 'external_id' => 'bot-1',
            'credentials' => ['bot_token' => 'tok', 'webhook_updates' => 'callback_query'],
            'status' => ChannelAccount::STATUS_ACTIVE, 'created_by' => 0,
        ]);
    }

    public function test_a_telegram_campaign_reaches_only_the_selected_chats(): void
    {
        $bot = $this->telegramBot();
        $chosen = $this->customer('', 'سالم', ['channel' => 'telegram', 'channel_identifier' => '7771', 'channel_account_id' => $bot->id, 'phone' => null]);
        $this->customer('', 'ماجد', ['channel' => 'telegram', 'channel_identifier' => '7772', 'channel_account_id' => $bot->id, 'phone' => null]);

        $this->createFromWeb([
            'name' => 'عرض تيليجرام',
            'channel' => 'telegram',
            'message_text' => 'عرض اليوم يا {first_name}',
            'audience' => 'contacts',
            'contact_uuids' => json_encode([(string) $chosen->uuid]),
            'skip_schedule' => true,
        ])->assertRedirect();

        $this->schedulerMinute();
        $this->dispatcherTick();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/sendMessage') && (string) $request['chat_id'] === '7771');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/sendMessage') && (string) $request['chat_id'] === '7772');
    }

    public function test_an_email_campaign_sends_one_message_per_selected_address(): void
    {
        $smtp = new FakeSmtpTransportFactory();
        $this->app->instance(MerchantSmtpTransportFactory::class, $smtp);
        ChannelAccount::create([
            'organization_id' => $this->organization->id,
            'channel' => Channel::EMAIL,
            'external_id' => 'org:' . $this->organization->id,
            'name' => 'متجر المثال',
            'username' => 'sales@shop.example',
            'credentials' => ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'sales@shop.example', 'password' => 'pw'],
            'settings' => ['reply_to' => 'support@shop.example'],
            'status' => ChannelAccount::STATUS_ACTIVE,
            'created_by' => $this->owner->id,
        ]);

        // العنوان نفسه على صفّين (واتساب وتيليجرام): رسالة واحدة.
        $whatsappRow = $this->customer('+966511000001', 'سارة', ['email' => 'sara@example.com']);
        $telegramRow = $this->customer('', 'سارة', ['email' => 'sara@example.com', 'channel' => 'telegram', 'channel_identifier' => '5551', 'phone' => null]);
        $this->customer('+966511000002', 'نورة', ['email' => 'noura@example.com']);

        $this->createFromWeb([
            'name' => 'نشرة',
            'channel' => 'email',
            'subject' => 'عرض',
            'message_text' => 'أهلاً {first_name}',
            'audience' => 'contacts',
            'contact_uuids' => json_encode([(string) $whatsappRow->uuid, (string) $telegramRow->uuid]),
            'skip_schedule' => true,
        ])->assertRedirect();

        $this->schedulerMinute();
        for ($i = 0; $i < 3; $i++) {
            $this->dispatcherTick();
        }

        $this->assertSame(['sara@example.com'], array_map(fn ($email) => $email->getTo()[0]->getAddress(), $smtp->sent()));
    }

    // ───────────────────── ما لم يتغيّر ─────────────────────

    public function test_a_group_campaign_without_an_audience_field_still_goes_to_the_group(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $this->customer('+966511000002', 'نورة');
        $group = $this->group([$sara]);

        $this->createFromWeb($this->webForm($this->template(), (string) $group->uuid))->assertRedirect();
        $this->schedulerMinute();

        $campaign = $this->latestCampaign();
        $this->assertSame('group', $campaign->audience);
        $this->assertSame((int) $group->id, (int) $campaign->getRawOriginal('contact_group_id'));
        $this->assertSame([(int) $sara->id], $this->loggedContactIds($campaign));
        $this->assertSame([], $this->selectionOf($campaign));
    }

    /** الصفحات المفتوحة قبل النشر وتطبيق الجوال القديم ما زالا يرسلان «all». */
    public function test_all_contacts_is_still_accepted_from_old_clients(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');

        $this->createFromWeb($this->webForm($this->template(), 'all', ['audience' => 'group']))->assertRedirect();
        $this->schedulerMinute();

        $campaign = $this->latestCampaign();
        $this->assertSame(0, (int) $campaign->getRawOriginal('contact_group_id'));
        $this->assertSame($this->sortedIds($this->contact, $sara), $this->loggedContactIds($campaign));
    }

    public function test_group_mode_still_requires_a_group(): void
    {
        $form = $this->webForm($this->template(), 'x', ['audience' => 'group']);
        unset($form['contacts']);

        $this->createFromWeb($form)->assertStatus(422)->assertJsonValidationErrors(['contacts']);
    }

    // ───────────────────── العرض ─────────────────────

    public function test_the_campaign_page_and_list_show_the_selected_count(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $noura = $this->customer('+966511000002', 'نورة');
        $this->createFromWeb($this->selectedForm([$sara, $noura]))->assertRedirect();
        $campaign = $this->latestCampaign();

        $page = $this->inertiaProps('/campaigns/' . $campaign->uuid);
        $this->assertSame('contacts', $page['campaign']['audience']);
        $this->assertSame(2, $page['campaign']['selected_contacts_count']);

        $list = $this->inertiaProps('/campaigns');
        $this->assertSame(2, $list['rows']['data'][0]['contact_group_count']);
    }

    public function test_the_list_keeps_its_counts_for_all_and_group_campaigns(): void
    {
        $sara = $this->customer('+966511000001', 'سارة');
        $group = $this->group([$sara]);
        $this->createFromWeb($this->webForm($this->template(), 'all', ['name' => 'للكل']))->assertRedirect();
        $this->createFromWeb($this->webForm($this->template(), (string) $group->uuid, ['name' => 'للمجموعة']))->assertRedirect();

        $rows = collect($this->inertiaProps('/campaigns')['rows']['data'])->keyBy('name');

        // «الكل» = كل جهات المنشأة (Maitha وسارة)، والمجموعة = أعضاؤها.
        $this->assertSame(2, $rows['للكل']['contact_group_count']);
        $this->assertSame(1, $rows['للمجموعة']['contact_group_count']);
    }

    /** @return array<string, mixed> */
    private function inertiaProps(string $url): array
    {
        $response = $this->actingAs($this->owner)
            ->withSession(['current_organization' => $this->organization->id])
            ->get($url);
        $response->assertOk();

        preg_match('/data-page="([^"]+)"/', $response->getContent(), $matches);
        $this->assertNotEmpty($matches, 'no Inertia payload on ' . $url);

        return json_decode(html_entity_decode($matches[1], ENT_QUOTES), true)['props'];
    }
}
