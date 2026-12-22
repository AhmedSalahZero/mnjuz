<?php

namespace Tests\Feature\Subscription;

use App\Models\Addon;
use App\Models\ChannelAccount;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use App\Services\Email\MerchantSmtpTransportFactory;
use App\Services\Messaging\Channel;
use App\Services\Messaging\OAuth\OAuthState;
use App\Services\Subscription\PlanChannels;
use App\Services\Subscription\PlanUsage;
use App\Services\WebChat\WebChatSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\ConversationCycle\ConversationCycleTestCase;
use Tests\Support\ClosesPlanChannels;
use Tests\Support\FakeSmtpTransportFactory;

/**
 * الربط والفصل مع قنوات الباقة: القناة المقفولة لا تُربط من أي مدخل، وفصل
 * المربوطة يعمل دائماً ويوقف وصول رسائلها وعدّها.
 */
class ClosedChannelConnectionTest extends ConversationCycleTestCase
{
    use ClosesPlanChannels;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta.app_id' => 'meta-app', 'services.meta.app_secret' => 'meta-secret',
            'services.tiktok.app_id' => 'tt-app', 'services.tiktok.app_secret' => 'tt-secret',
        ]);
        Addon::factory()->create(['name' => 'Web Chat', 'status' => 1, 'is_active' => 1]);
    }

    private function refused(string $channel): array
    {
        return ['type' => 'error', 'message' => PlanChannels::message($channel)];
    }

    private function usedThisMonth(): int
    {
        Cache::flush();

        return PlanUsage::used($this->organization->id, 'message_limit');
    }

    // ───────────────────── الربط ─────────────────────

    public function test_telegram_is_refused_before_calling_telegram(): void
    {
        $this->closeChannels(Channel::TELEGRAM);
        $before = count(Http::recorded());

        $this->asOwner()->post('/settings/channels', ['channel' => 'telegram', 'credentials' => ['bot_token' => '1:A']])
            ->assertSessionHas('status', $this->refused(Channel::TELEGRAM));

        $this->assertCount($before, Http::recorded());
        $this->assertSame(1, ChannelAccount::where('channel', 'telegram')->count());
    }

    /** @return array<string, array{0: string}> */
    public static function oauthChannels(): array
    {
        return ['messenger' => ['messenger'], 'instagram' => ['instagram'], 'tiktok' => ['tiktok']];
    }

    /** @dataProvider oauthChannels */
    public function test_the_authorization_does_not_start(string $channel): void
    {
        $this->closeChannels($channel);

        $this->asOwner()->get('/settings/channels/connect/' . $channel)
            ->assertRedirect('/settings/channels/' . $channel)->assertSessionHas('status', $this->refused($channel));

        $this->openChannels($channel);
        $this->assertStringStartsNotWith(url('/'), $this->asOwner()->get('/settings/channels/connect/' . $channel)->headers->get('Location'));
    }

    /**
     * بدأ التاجر الربط ثم أقفل السوبر أدمن القناة قبل أن يعود من المنصة.
     *
     * @dataProvider oauthChannels
     */
    public function test_the_return_from_the_platform_is_refused(string $channel): void
    {
        $state = OAuthState::issue($channel, $this->organization->id, $this->owner->id);
        $this->closeChannels($channel);
        // الحالة في الكاش نفسه: closeChannels يفرغه.
        $state = OAuthState::issue($channel, $this->organization->id, $this->owner->id);
        $before = count(Http::recorded());

        $this->asOwner()->get("/channels/oauth/{$channel}/callback?code=abc&state=" . urlencode($state))
            ->assertRedirect('/settings/channels/' . $channel)->assertSessionHas('status', $this->refused($channel));

        $this->assertCount($before, Http::recorded());
        $this->assertSame(0, ChannelAccount::where('channel', $channel)->count());
    }

    /** أُقفلت وهو يختار الصفحة: لا يُحفظ حساب، ولا تبقى توكنات الصفحات في الجلسة. */
    public function test_choosing_a_page_is_refused(): void
    {
        $this->closeChannels(Channel::MESSENGER);

        $this->asOwner()->withSession(['channel_oauth_pending' => [
            'channel' => 'messenger', 'organization_id' => $this->organization->id,
            'accounts' => [['external_id' => '11', 'name' => 'متجر', 'credentials' => ['access_token' => 'x']], ['external_id' => '12', 'name' => 'ثاني', 'credentials' => ['access_token' => 'y']]],
        ]])->post('/settings/channels/select', ['external_id' => '11'])
            ->assertSessionHas('status', $this->refused(Channel::MESSENGER))
            ->assertSessionMissing('channel_oauth_pending');

        $this->assertSame(0, ChannelAccount::where('channel', 'messenger')->count());
    }

    public function test_email_is_refused_for_saving_and_testing(): void
    {
        $smtp = new FakeSmtpTransportFactory();
        $this->app->instance(MerchantSmtpTransportFactory::class, $smtp);
        $form = [
            'host' => 'smtp.office365.com', 'port' => 587, 'encryption' => 'tls', 'username' => 'sales@shop.example', 'password' => 'pw',
            'from_address' => 'sales@shop.example', 'from_name' => 'متجر', 'reply_to' => null,
        ];
        $this->asOwner()->post('/settings/channels/email', $form)->assertSessionHas('status.type', 'success');
        $this->closeChannels(Channel::EMAIL);

        $this->asOwner()->post('/settings/channels/email', ['from_name' => 'اسم جديد'] + $form)->assertSessionHas('status', $this->refused(Channel::EMAIL));
        $this->asOwner()->post('/settings/channels/email/test')->assertSessionHas('status', $this->refused(Channel::EMAIL));

        $this->assertCount(1, $smtp->verified);
        $this->assertSame([], $smtp->sent());
        $this->assertSame('متجر', ChannelAccount::where('channel', 'email')->sole()->name);
    }

    public function test_whatsapp_is_refused_from_every_form(): void
    {
        $this->closeChannels(Channel::WHATSAPP);
        $before = Organization::find($this->organization->id)->metadata;
        $form = ['access_token' => 'new', 'app_id' => '9', 'phone_number_id' => '9', 'waba_id' => '9'];

        $this->asOwner()->post('/settings/whatsapp', $form)->assertSessionHas('status', $this->refused(Channel::WHATSAPP));
        $this->asOwner()->post('/settings/whatsapp/token', ['access_token' => 'new'])->assertSessionHas('status', $this->refused(Channel::WHATSAPP));
        // الربط المدمج (Embedded Signup) قبل أي نداء لـ Meta.
        Http::preventStrayRequests();
        $this->asOwner()->post('/whatsapp/exchange-code', ['token' => 'x'])->assertSessionHas('status', $this->refused(Channel::WHATSAPP));

        $this->assertSame($before, Organization::find($this->organization->id)->metadata);
        $this->assertSame([], $this->graphRequests);
    }

    // ───────────────────── الفصل ─────────────────────

    /**
     * «يدخل يلغي الربط خالص»: بعد الفصل لا تُحفظ رسالة ولا تُحسب.
     */
    public function test_disconnecting_telegram_stops_its_messages(): void
    {
        $this->closeChannels(Channel::TELEGRAM);
        $this->customerWrites(Channel::TELEGRAM, 'قبل الفصل');
        $used = $this->usedThisMonth();
        $this->assertSame(1, $used);

        $this->asOwner()->delete('/settings/channels/' . $this->bot->uuid)->assertSessionHas('status.type', 'success');
        // الحساب لم يعد موجوداً: 401 كأي بوت مجهول.
        $this->postJson('/webhook/channel/telegram/' . $this->bot->uuid, [
            'update_id' => 99,
            'message' => ['message_id' => 99, 'date' => now()->timestamp, 'chat' => ['id' => 555000111, 'type' => 'private'], 'from' => ['id' => 555000111, 'first_name' => 'أحمد'], 'text' => 'بعد الفصل'],
        ])->assertStatus(401);

        $this->assertSame($used, $this->usedThisMonth());
        $this->assertSame(0, Chat::where('metadata', 'like', '%بعد الفصل%')->count());
    }

    /**
     * واتساب: Meta تبقى ترسل للـ webhook بعد الفصل، فكانت الرسائل تُحفظ وتُحسب.
     */
    public function test_disconnecting_whatsapp_stops_its_messages(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'قبل الفصل');
        $this->closeChannels(Channel::WHATSAPP);
        $used = $this->usedThisMonth();

        $this->asOwner()->delete('/settings/whatsapp/business-profile');
        $this->customerWrites(Channel::WHATSAPP, 'بعد الفصل');
        $this->whatsappField('smb_message_echoes', ['message_echoes' => [['from' => '966500000009', 'to' => self::WHATSAPP_FROM, 'id' => 'wamid.ECHO', 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'صدى بعد الفصل']]]]);
        $this->whatsappField('smb_app_state_sync', ['state_sync' => [['type' => 'contact', 'action' => 'add', 'contact' => ['full_name' => 'جهة بعد الفصل', 'phone_number' => '966500007777']]]]);

        $this->assertSame($used, $this->usedThisMonth());
        $this->assertSame(0, Chat::where('metadata', 'like', '%بعد الفصل%')->count());
        $this->assertSame(0, Contact::where('phone', 'like', '%966500007777')->count());
    }

    /** تحديث جودة الرقم من Meta بعد الفصل يكتب داخل مفتاح whatsapp: لا يعيد الاستقبال. */
    public function test_a_quality_update_after_the_disconnect_does_not_reopen_whatsapp(): void
    {
        $this->asOwner()->delete('/settings/whatsapp/business-profile');
        $this->whatsappField('phone_number_quality_update', ['display_phone_number' => '966500000000', 'event' => 'FLAGGED', 'current_limit' => 'TIER_1K']);
        // ولو كُتب المفتاح من مهمة كانت في الطابور وقت الفصل.
        $metadata = json_decode(Organization::find($this->organization->id)->metadata, true) ?: [];
        $metadata['whatsapp'] = ['messaging_limit_tier' => 'TIER_1K'];
        Organization::where('id', $this->organization->id)->update(['metadata' => json_encode($metadata)]);

        $this->customerWrites(Channel::WHATSAPP, 'بعد الفصل');

        $this->assertSame(0, Chat::where('organization_id', $this->organization->id)->count());
    }

    /** بلا أي إعدادات أخرى: ترد Meta بـ 200 لا 403، وإلا عطّلت الاشتراك في الـ webhook. */
    public function test_an_organization_without_settings_is_acknowledged(): void
    {
        foreach ([null, '{}', '[]'] as $metadata) {
            Organization::where('id', $this->organization->id)->update(['metadata' => $metadata]);
            $this->customerWrites(Channel::WHATSAPP, 'بعد الفصل');
        }

        $this->assertSame(0, Chat::where('organization_id', $this->organization->id)->count());
    }

    /** حالة تسليم رسالة خرجت قبل الفصل تُسجل. */
    public function test_delivery_statuses_are_still_processed_after_the_disconnect(): void
    {
        $this->customerWrites(Channel::WHATSAPP, 'مرحبا');
        $this->agentReplies($this->customer(Channel::WHATSAPP), 'أهلاً');
        $sent = $this->lastOutbound($this->customer(Channel::WHATSAPP));
        $this->asOwner()->delete('/settings/whatsapp/business-profile');

        $this->whatsappStatus($sent->wam_id, 'read');

        $this->assertSame('read', $sent->fresh()->status);
    }

    /** ربطه من جديد: الوارد يعود. */
    public function test_connecting_whatsapp_again_brings_its_messages_back(): void
    {
        $before = Organization::find($this->organization->id)->metadata;
        $this->asOwner()->delete('/settings/whatsapp/business-profile');
        $this->customerWrites(Channel::WHATSAPP, 'وهو مفصول');
        Organization::where('id', $this->organization->id)->update(['metadata' => $before]);
        $this->customerWrites(Channel::WHATSAPP, 'بعد الربط');

        $this->assertSame(1, Chat::where('organization_id', $this->organization->id)->where('type', 'inbound')->count());
    }

    private function whatsappField(string $field, array $value): void
    {
        $this->postJson('/webhook/whatsapp/' . $this->identifier, [
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => '123456', 'changes' => [['field' => $field, 'value' => $value]]]],
        ])->assertOk();
    }

    // ───────────────────── نافذة المحادثة المباشرة ─────────────────────

    /** النافذة تبقى ظاهرة وتستقبل، ورد الموظف وحده مقفول. */
    public function test_the_window_stays_visible_and_receives(): void
    {
        $this->closeChannels(Channel::WEBCHAT);

        $this->getJson($this->widgetUrl('config'))->assertOk();
        $this->customerWrites(Channel::WEBCHAT, 'مرحبا');

        $contact = $this->customer(Channel::WEBCHAT);
        $this->assertSame(1, Chat::where('contact_id', $contact->id)->count());
        $this->asOwner()->postJson('/chats', ['uuid' => $contact->uuid, 'message' => 'أهلاً', 'type' => 'text'])->assertForbidden();
        // وصفحة إعداداتها مقفولة كما كانت.
        $this->asOwner()->get('/settings/webchat')->assertForbidden();
    }

    public function test_the_window_works_in_the_trial_and_not_after_it(): void
    {
        Subscription::where('organization_id', $this->organization->id)->update(['status' => 'trial', 'plan_id' => null, 'valid_until' => now()->addDay()]);
        Cache::flush();
        $this->getJson($this->widgetUrl('config'))->assertOk();

        Subscription::where('organization_id', $this->organization->id)->update(['valid_until' => now()->subDay()]);
        Cache::flush();
        $this->getJson($this->widgetUrl('config'))->assertNotFound();
    }

    public function test_the_window_disappears_when_the_addon_is_off_on_the_platform(): void
    {
        Addon::where('name', 'Web Chat')->update(['is_active' => 0]);
        Cache::flush();

        $this->getJson($this->widgetUrl('config'))->assertNotFound();
    }

    public function test_the_owner_stops_the_window_of_a_closed_channel(): void
    {
        $this->widget->forceFill(['settings' => ['enabled' => true, 'title' => 'متجرنا']])->save();
        $this->closeChannels(Channel::WEBCHAT);

        $this->asOwner()->post('/settings/webchat/stop')->assertSessionHas('status.type', 'success');

        Cache::flush();
        $this->getJson($this->widgetUrl('config'))->assertNotFound();
        $this->assertFalse(WebChatSettings::for($this->widget->fresh())['enabled']);
        $this->assertSame('متجرنا', $this->widget->fresh()->settings['title']);
    }

    public function test_stopping_does_not_create_a_window(): void
    {
        $this->widget->forceDelete();

        $this->asOwner()->post('/settings/webchat/stop')->assertSessionHas('status.type', 'error');

        $this->assertSame(0, ChannelAccount::withTrashed()->where('channel', 'webchat')->count());
    }

    public function test_an_employee_cannot_stop_the_window(): void
    {
        $agent = User::factory()->create(['role' => 'user']);
        Team::factory()->create(['user_id' => $agent->id, 'organization_id' => $this->organization->id, 'role' => 'agent', 'created_by' => $this->owner->id]);

        $response = $this->actingAs($agent)->withSession(['current_organization' => $this->organization->id])->post('/settings/webchat/stop');

        $this->assertContains($response->getStatusCode(), [302, 403]);
        $this->assertTrue(WebChatSettings::for($this->widget->fresh())['enabled']);
    }

    // ───────────────────── شاشات القنوات ─────────────────────

    public function test_the_channel_screens_know_what_is_closed(): void
    {
        $this->closeChannels(Channel::TELEGRAM, Channel::WHATSAPP, Channel::WEBCHAT);

        $this->asOwner()->get('/settings/channels')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('closedChannels', ['whatsapp', 'telegram', 'webchat'])
            ->where('webChatOnPlatform', true));
        $this->asOwner()->get('/settings/channels/telegram')->assertOk()->assertInertia(fn (Assert $page) => $page->where('available', false));
        $this->asOwner()->get('/settings/channels/messenger')->assertOk()->assertInertia(fn (Assert $page) => $page->where('available', true));
        $this->asOwner()->get('/settings/channels/email')->assertOk()->assertInertia(fn (Assert $page) => $page->where('available', true));
        $this->asOwner()->get('/settings/whatsapp')->assertOk()->assertInertia(fn (Assert $page) => $page->where('available', false));

        Addon::where('name', 'Web Chat')->update(['status' => 0]);
        $this->asOwner()->get('/settings/channels')->assertInertia(fn (Assert $page) => $page->where('webChatOnPlatform', false));
    }
}
