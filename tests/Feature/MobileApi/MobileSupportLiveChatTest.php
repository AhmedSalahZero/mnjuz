<?php

namespace Tests\Feature\MobileApi;

use App\Events\NewChatEvent;
use App\Events\WebChatVisitorEvent;
use App\Jobs\ProcessAutoReplyJob;
use App\Models\Addon;
use App\Models\ChannelAccount;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\User;
use App\Models\WebChatVisitor;
use App\Services\WebChat\WebChatWidgetService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * المحادثة المباشرة مع فريق الدعم من شاشة «المساعدة والدعم» في التطبيق.
 *
 * التطبيق يطلب رابطاً موقّعاً ويفتحه في WebView. الصفحة تفتح widget
 * منشأة الدعم (واز) باسم التاجر، فيصل كلامه إلى صندوق محادثاتها.
 */
class MobileSupportLiveChatTest extends MobileApiTestCase
{
    private Organization $support;
    private ChannelAccount $widget;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Event::fake([NewChatEvent::class, WebChatVisitorEvent::class]);
        Bus::fake([ProcessAutoReplyJob::class]);

        Addon::factory()->create(['name' => 'Web Chat', 'status' => 1, 'is_active' => 1]);

        $this->organization->update(['name' => 'محل العطور']);
        $this->owner->forceFill(['first_name' => 'محمد', 'last_name' => 'علي', 'phone' => '+966501234567', 'language' => 'ar'])->save();

        $supportOwner = User::factory()->create(['role' => 'user']);
        $this->support = Organization::factory()->create(['created_by' => $supportOwner->id, 'name' => 'واز']);
        $plan = SubscriptionPlan::create([
            'name' => 'Support',
            'price' => 0,
            'period' => 'monthly',
            'metadata' => json_encode(['message_limit' => -1, 'addons' => ['Web Chat' => true]]),
        ]);
        Subscription::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->support->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'valid_until' => now()->addYear(),
        ]);

        $this->widget = app(WebChatWidgetService::class)->ensureForOrganization($this->support->id, 'دعم واز');
        $this->widget->forceFill(['settings' => ['enabled' => true]])->save();

        config(['waz.support_chat.organization_id' => $this->support->id]);
    }

    private function link(): string
    {
        return (string) $this->getJson('/api/v1/support-tickets/live-chat')
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->json('data.url');
    }

    /** يفتح الصفحة ويُرجع ما كتبته في localStorage للـ widget. */
    private function openPage(?string $url = null): array
    {
        $html = $this->get($url ?? $this->link())->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/var preset = (\{.*?\});/s', $html);
        preg_match('/var preset = (\{.*?\});/s', $html, $match);

        return json_decode($match[1], true);
    }

    private function visitorSession(string $token): TestResponse
    {
        return $this->getJson('/api/webchat/v1/w/' . $this->widget->external_id . '/session', [
            'X-Webchat-Token' => $token,
            'Referer' => url('/support-chat'),
        ]);
    }

    // ------------------------------------------------- الإتاحة

    public function test_link_is_returned_when_support_chat_is_ready(): void
    {
        $url = $this->link();

        $this->assertStringContainsString('/support-chat?', $url);
        $this->assertStringContainsString('signature=', $url);
    }

    public function test_support_organization_defaults_to_waz(): void
    {
        $this->assertNull(env('WAZ_SUPPORT_CHAT_ORGANIZATION_ID'));

        $config = require config_path('waz.php');

        $this->assertSame(40, (int) $config['support_chat']['organization_id']);
    }

    public function test_unavailable_without_configured_organization(): void
    {
        config(['waz.support_chat.organization_id' => null]);

        $this->getJson('/api/v1/support-tickets/live-chat')
            ->assertOk()
            ->assertJsonPath('data.available', false)
            ->assertJsonPath('data.url', null);
    }

    public function test_unavailable_when_widget_is_turned_off(): void
    {
        $this->widget->forceFill(['settings' => ['enabled' => false]])->save();

        $this->getJson('/api/v1/support-tickets/live-chat')->assertJsonPath('data.available', false);
    }

    public function test_unavailable_when_support_organization_cannot_receive_messages(): void
    {
        Subscription::where('organization_id', $this->support->id)->update(['valid_until' => now()->subDay()]);

        $this->getJson('/api/v1/support-tickets/live-chat')->assertJsonPath('data.available', false);
    }

    public function test_link_needs_a_signed_in_user(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/support-tickets/live-chat')->assertUnauthorized();
    }

    // ------------------------------------------------- الصفحة

    public function test_page_rejects_a_link_without_signature(): void
    {
        $this->get('/support-chat?user=' . $this->owner->id . '&organization=' . $this->organization->id)->assertForbidden();
    }

    public function test_page_rejects_an_expired_link(): void
    {
        $url = $this->link();

        $this->travel(3)->minutes();

        $this->get($url)->assertForbidden();
    }

    /** ضغطتان في الثانية نفسها: رابطان مختلفان، يُفتح كلٌّ منهما. */
    public function test_two_links_in_the_same_second_both_open(): void
    {
        $this->freezeTime();

        $first = $this->link();
        $second = $this->link();

        $this->assertNotSame($first, $second);
        $this->get($first)->assertOk();
        $this->get($second)->assertOk();
    }

    public function test_link_opens_only_once(): void
    {
        $url = $this->link();

        $this->get($url)->assertOk();
        $this->get($url)->assertForbidden();
    }

    public function test_page_rejects_a_user_removed_from_the_organization(): void
    {
        $url = $this->link();
        Team::where('user_id', $this->owner->id)->where('organization_id', $this->organization->id)->delete();

        $this->get($url)->assertForbidden();
    }

    public function test_first_open_creates_a_named_visitor_in_the_support_organization(): void
    {
        $preset = $this->openPage();

        $visitor = WebChatVisitor::where('uuid', $preset['visitorId'])->firstOrFail();
        $this->assertSame($this->support->id, (int) $visitor->organization_id);
        $this->assertSame($this->widget->id, (int) $visitor->channel_account_id);
        $this->assertSame('محمد علي - محل العطور', $visitor->name);
        $this->assertSame('+966501234567', $visitor->phone);
        $this->assertSame(url('/support-chat'), $visitor->first_page_url);
        $this->assertSame('محمد علي - محل العطور', $preset['name']);
        $this->assertNotEmpty($preset['token']);

        // جهة الاتصال في منشأة الدعم، لا في منشأة التاجر.
        $contact = Contact::findOrFail($visitor->fresh()->contact_id);
        $this->assertSame($this->support->id, (int) $contact->organization_id);
    }

    public function test_page_never_leaks_the_signature_to_the_widget(): void
    {
        $url = $this->link();
        $response = $this->get($url)->assertOk();

        $response->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('history.replaceState', $response->getContent());
        $this->assertStringNotContainsString(parse_url($url, PHP_URL_QUERY), $response->getContent());
    }

    public function test_second_open_keeps_the_same_visitor_and_token(): void
    {
        $first = $this->openPage();
        $second = $this->openPage();

        $this->assertSame($first['visitorId'], $second['visitorId']);
        $this->assertSame($first['token'], $second['token']);
        $this->visitorSession($first['token'])->assertOk();
        $this->assertSame(1, WebChatVisitor::where('channel_account_id', $this->widget->id)->count());
    }

    public function test_deleted_contact_starts_a_new_visitor(): void
    {
        $first = $this->openPage();
        Contact::find(WebChatVisitor::where('uuid', $first['visitorId'])->value('contact_id'))->delete();

        $second = $this->openPage();

        $this->assertNotSame($first['visitorId'], $second['visitorId']);
        $this->visitorSession($second['token'])->assertOk();
    }

    public function test_deleted_visitor_starts_a_new_visitor(): void
    {
        $first = $this->openPage();
        WebChatVisitor::where('uuid', $first['visitorId'])->forceDelete();

        $second = $this->openPage();

        $this->assertNotSame($first['visitorId'], $second['visitorId']);
        $this->visitorSession($second['token'])->assertOk();
    }

    public function test_same_merchant_in_two_organizations_gets_two_visitors(): void
    {
        $first = $this->openPage();

        $other = Organization::factory()->create(['created_by' => $this->owner->id, 'name' => 'فرع جدة']);
        Team::factory()->create(['user_id' => $this->owner->id, 'organization_id' => $other->id, 'role' => 'owner', 'created_by' => $this->owner->id]);
        Subscription::create(['uuid' => (string) Str::uuid(), 'organization_id' => $other->id, 'plan_id' => $this->plan->id, 'status' => 'active', 'valid_until' => now()->addYear()]);
        $this->owner->forceFill(['current_mobile_organization_id' => $other->id])->save();

        $second = $this->openPage();

        $this->assertNotSame($first['visitorId'], $second['visitorId']);
        $this->assertSame('محمد علي - فرع جدة', $second['name']);
    }

    public function test_a_site_visitor_with_the_merchant_email_is_not_reused(): void
    {
        $stranger = WebChatVisitor::create([
            'organization_id' => $this->support->id,
            'channel_account_id' => $this->widget->id,
            'token_hash' => WebChatVisitor::hashToken(WebChatVisitor::newToken()),
            'name' => 'زائر',
            'email' => $this->owner->email,
            'last_seen_at' => now(),
        ]);

        $preset = $this->openPage();

        $this->assertNotSame($stranger->uuid, $preset['visitorId']);
    }

    public function test_page_works_when_the_support_widget_limits_domains(): void
    {
        $this->widget->forceFill(['settings' => ['enabled' => true, 'allowed_domains' => ['waz.com.sa']]])->save();

        $preset = $this->openPage();

        $this->visitorSession($preset['token'])->assertOk();
    }

    public function test_preset_carries_the_realtime_channel_when_broadcasting_is_on(): void
    {
        config(['broadcasting.default' => 'pusher', 'broadcasting.connections.pusher.driver' => 'pusher']);

        $preset = $this->openPage();

        $this->assertStringContainsString($preset['visitorId'], (string) $preset['channel']);
    }

    public function test_page_shows_a_fallback_when_support_chat_is_off(): void
    {
        $url = $this->link();
        $this->widget->forceFill(['settings' => ['enabled' => false]])->save();
        Cache::flush();

        $this->get($url)->assertStatus(503)->assertSee('المحادثة المباشرة غير متاحة', false);
    }

    // ------------------------------------------------- إعادة التحميل

    /**
     * النظام أغلق التطبيق في الخلفية فأعاد الـ WebView تحميل الصفحة: العنوان
     * بلا توقيع (مُسح عند الفتح). الصفحة تعود بالـ widget من التوكن المحفوظ
     * في المتصفّح، بلا زائر جديد ولا صفحة خطأ.
     */
    public function test_reload_after_the_signature_was_removed_brings_the_chat_back(): void
    {
        $html = $this->get($this->link())->assertOk()->getContent();
        $this->assertStringContainsString('history.replaceState(null, "", location.pathname + "?lang=ar")', $html);
        $visitors = WebChatVisitor::count();

        $reload = $this->get('/support-chat?lang=ar')->assertOk();

        // الـ loader يُضاف من الصفحة حين يوجد توكن محفوظ (تجربة المتصفّح تثبت السلوك).
        $reload->assertSee('loader.setAttribute("data-mnjz-embedded", "1")', false)
            ->assertSee('loader.setAttribute("data-mnjz-key", "' . $this->widget->external_id . '")', false)
            ->assertSee('افتح المحادثة المباشرة من التطبيق مرة أخرى', false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('var preset', $reload->getContent());
        $this->assertSame($visitors, WebChatVisitor::count());
    }

    public function test_reload_shows_the_fallback_when_support_chat_is_off(): void
    {
        $this->widget->forceFill(['settings' => ['enabled' => false]])->save();
        Cache::flush();

        $this->get('/support-chat?lang=ar')->assertStatus(503)->assertSee('المحادثة المباشرة غير متاحة', false);
    }

    public function test_expired_link_explains_in_the_merchant_language(): void
    {
        $url = $this->link();
        $this->travel(3)->minutes();

        $this->get($url)->assertForbidden()->assertSee('انتهت صلاحية هذا الرابط', false);
    }

    public function test_tampered_link_is_refused(): void
    {
        $url = str_replace('user=' . $this->owner->id, 'user=' . ($this->owner->id + 1), $this->link());

        $this->get($url)->assertForbidden()->assertSee('انتهت صلاحية هذا الرابط', false);
        $this->assertSame(0, WebChatVisitor::count());
    }

    // ------------------------------------------------- اللغة

    public function test_upper_case_language_is_read_as_english(): void
    {
        $this->owner->forceFill(['language' => 'EN'])->save();

        $url = $this->link();
        $this->assertStringContainsString('lang=en', $url);

        $html = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en" dir="ltr">', $html);
        $this->assertSame('en', WebChatVisitor::first()->locale);
    }

    /** إعداد لغة الـ widget عند واز (ar افتراضياً) يغلب لغة الصفحة، فالصفحة تكتب اختيار الزائر. */
    public function test_page_sets_the_chat_language_to_the_merchant_language(): void
    {
        $html = $this->get($this->link())->assertOk()->getContent();
        $this->assertStringContainsString('localStorage.setItem("mnjz:' . $this->widget->external_id . ':lang", "ar")', $html);

        $this->owner->forceFill(['language' => 'en'])->save();
        $html = $this->get($this->link())->assertOk()->getContent();
        $this->assertStringContainsString('localStorage.setItem("mnjz:' . $this->widget->external_id . ':lang", "en")', $html);

        // إعادة التحميل لا تغيّر ما اختاره التاجر من رأس النافذة.
        $this->assertStringNotContainsString(':lang"', $this->get('/support-chat?lang=en')->getContent());
    }

    // ------------------------------------------------- متفرّقات

    public function test_page_loads_a_versioned_loader(): void
    {
        $this->assertMatchesRegularExpression('#widget/v1/loader\.js\?v=[0-9a-f]{12}"#', $this->get($this->link())->getContent());
    }

    /** فتحة أخرى للمستخدم نفسه تمسك القفل: رسالة واضحة لا صفحة 500. */
    public function test_busy_open_shows_a_message_instead_of_an_error(): void
    {
        $url = $this->link();
        $lock = Cache::lock('support_chat_open:' . $this->owner->id, 10);
        $lock->get();

        try {
            $this->get($url)->assertStatus(503)->assertSee('تعذر فتح المحادثة الآن', false);
        } finally {
            $lock->release();
        }
    }

    public function test_saved_chat_token_is_never_serialized_with_the_user(): void
    {
        $this->openPage();

        $this->assertStringContainsString('support_chat', (string) User::whereKey($this->owner->id)->value('meta'));
        $this->assertArrayNotHasKey('meta', $this->owner->fresh()->toArray());
    }
}
