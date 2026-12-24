<?php

namespace Tests\Feature\Salla;

use App\Jobs\ProcessIncomingMessageJob;
use App\Models\Addon;
use App\Models\Organization;
use App\Models\SallaAutomation;
use App\Models\SallaConnection;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Team;
use App\Models\Template;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * سلة وهمية بأشكال الردود الحقيقية (متجر تجريبي، 2026-12-23)، بلا بياناته.
 *
 * $override يسبق الرد العادي: دالة تُرجع رداً، أو null لتترك الرد العادي.
 */
abstract class SallaTestCase extends FlowBuilderTestCase
{
    protected const SECRET = 'salla-webhook-secret';
    protected const MERCHANT = 960596127;
    protected const ORDER = 206822307;
    protected const CART = 1097962121;
    protected const CUSTOMER = 946232015;

    /** @var array<int, HttpRequest> */
    protected array $salla = [];
    /** @var callable|null */
    protected $override = null;
    /** @var array<int, array> */
    protected array $orders = [];
    protected array $carts = [];
    protected array $customers = [];
    protected array $shipments = [];
    /** @var array<int, array> رقم الطلب ← سجل حالاته. */
    protected array $histories = [];
    protected int $refreshes = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-24 09:00:00'); // 12:00 ظهراً في الرياض.
        Cache::flush();
        config([
            'services.salla.app_id' => 'app-1',
            'services.salla.app_secret' => 'app-secret',
            'services.salla.webhook_secret' => self::SECRET,
        ]);

        Addon::where('name', 'Salla')->update(['is_active' => 1]);
        \App\Support\RequestLookupCache::forget('addon:');
        $this->planAddons(['Salla' => true]);

        $this->orders = [self::ORDER => $this->order()];
        $this->customers = [$this->customer()];

        // البث يخرج إلى Pusher فعلاً، وHttp::fake لا يمنعه.
        \Illuminate\Support\Facades\Event::fake([\App\Events\NewChatEvent::class]);
        Http::preventStrayRequests();
        Http::fake(fn (HttpRequest $request) => $this->answer($request));
    }

    // ------------------------------------------------- سلة

    private function answer(HttpRequest $request)
    {
        $this->salla[] = $request;

        if ($this->override && ($response = ($this->override)($request)) !== null) {
            return $response;
        }

        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if ($path === '/oauth2/token') {
            $this->refreshes++;

            return Http::response([
                'access_token' => 'access-' . $this->refreshes,
                'refresh_token' => 'refresh-' . $this->refreshes,
                'expires_in' => 1209600,
                'scope' => 'orders.read_write offline_access',
                'token_type' => 'bearer',
            ]);
        }

        $path = Str::after($path, '/admin/v2');
        if ($path === '/store/info') {
            return $this->data(['id' => self::MERCHANT, 'name' => 'متجر نورة', 'domain' => 'https://noura.example']);
        }
        if ($path === '/customers') {
            return $this->data($this->customers);
        }
        if ($path === '/shipments') {
            return $this->data(array_values(array_filter($this->shipments, fn ($s) => (string) $s['order_id'] === (string) $query['order_id'])));
        }
        if ($path === '/orders/items') {
            return $this->data($this->orders[(int) $query['order_id']]['items'] ?? []);
        }
        if ($path === '/orders') {
            return $this->data(array_values(array_filter($this->orders, fn ($o) => (string) $o['customer']['id'] === (string) $query['customer_id'])));
        }
        if (preg_match('#^/orders/(\d+)/status$#', $path, $m)) {
            $this->orders[(int) $m[1]]['status'] = $this->orderStatus($request->data()['slug']);

            return $this->data(['message' => 'تم'], 201);
        }
        if (preg_match('#^/orders/(\d+)/histories$#', $path, $m)) {
            return $this->data($this->histories[(int) $m[1]] ?? []);
        }
        if (preg_match('#^/orders/(\d+)$#', $path, $m)) {
            // GET /orders/{id} الحقيقي بلا items.
            return isset($this->orders[(int) $m[1]]) ? $this->data(array_diff_key($this->orders[(int) $m[1]], ['items' => 1])) : $this->notFound();
        }
        if (preg_match('#^/carts/abandoned/(\d+)$#', $path, $m)) {
            return isset($this->carts[(int) $m[1]]) ? $this->data($this->carts[(int) $m[1]]) : $this->notFound();
        }

        return $this->notFound();
    }

    protected function data(array $data, int $status = 200)
    {
        return Http::response(['status' => $status, 'success' => true, 'data' => $data], $status);
    }

    protected function notFound()
    {
        return Http::response(['status' => 404, 'success' => false, 'error' => ['code' => 'error', 'message' => 'المحتوى الذي تحاول الوصول اليه غير متوفر']], 404);
    }

    protected function orderStatus(string $slug): array
    {
        $names = ['payment_pending' => 'بإنتظار الدفع', 'under_review' => 'بإنتظار المراجعة', 'in_progress' => 'قيد التنفيذ', 'shipped' => 'تم الشحن',
            'delivered' => 'تم التوصيل', 'completed' => 'تم التنفيذ', 'canceled' => 'ملغي', 'delivering' => 'جاري التوصيل'];

        return ['id' => 1473353380, 'name' => $names[$slug] ?? $slug, 'slug' => $slug];
    }

    protected function customer(array $merge = []): array
    {
        return array_merge([
            'id' => self::CUSTOMER, 'full_name' => 'سارة أحمد', 'first_name' => 'سارة', 'last_name' => 'أحمد',
            'mobile' => 500000001, 'mobile_code' => '+966', 'email' => '', 'country_code' => 'SA',
        ], $merge);
    }

    protected function order(string $slug = 'under_review', array $merge = []): array
    {
        $shipped = in_array($slug, ['shipped', 'delivered', 'completed'], true);

        return array_replace([
            'id' => self::ORDER,
            'reference_id' => 308126728,
            'urls' => [
                'customer' => 'https://noura.example/orders/AeyWWYO',
                'admin' => 'https://s.salla.sa/orders/order/kDXv9',
                'rating' => $shipped ? 'https://noura.example/rating/206822307?expires=1' : null,
            ],
            'date' => ['date' => now()->setTimezone('Asia/Riyadh')->subMinute()->format('Y-m-d H:i:s.u'), 'timezone_type' => 3, 'timezone' => 'Asia/Riyadh'],
            'status' => $this->orderStatus($slug),
            'payment_method' => 'cod',
            'is_pending_payment' => $slug === 'payment_pending',
            'currency' => 'SAR',
            'amounts' => ['total' => ['amount' => 350, 'currency' => 'SAR']],
            'shipping' => ['shipment' => ['tracking_link' => '0']],
            'shipments' => $shipped ? [['id' => 777, 'tracking_link' => null]] : null,
            'customer' => $this->customer(),
            'items' => [['name' => 'عباية سوداء', 'quantity' => 1], ['name' => 'طرحة', 'quantity' => 2]],
        ], $merge);
    }

    protected function cart(array $merge = []): array
    {
        return array_replace([
            'id' => self::CART,
            'total' => ['amount' => 350, 'currency' => 'SAR'],
            'checkout_url' => 'https://noura.example/checkout/1097962121',
            'status' => 'active',
            'age_in_minutes' => 60,
            'customer' => ['id' => self::CUSTOMER, 'name' => 'سارة أحمد', 'mobile' => '+966500000001'],
            'items' => [['id' => 1, 'product_id' => 2, 'quantity' => 1]],
        ], $merge);
    }

    /** يحفظ الطلب في سلة الوهمية ويرسل حدثه كما تفعل سلة. */
    protected function deliverOrder(string $slug, array $merge = [], ?string $event = null): TestResponse
    {
        $order = $this->order($slug, $merge);
        $this->orders[$order['id']] = $order;
        $event ??= in_array($slug, ['under_review', 'payment_pending'], true) ? 'order.created' : 'order.status.updated';
        if ($event === 'order.created') {
            return $this->deliver($event, $order);
        }

        // في حدث الحالة: رقم العميل نص دولي بلا mobile_code، والحالة نص.
        $order['customer'] = array_merge($order['customer'], ['mobile' => ($order['customer']['mobile_code'] ?? '') . $order['customer']['mobile']]);
        unset($order['customer']['mobile_code']);

        return $this->deliver($event, ['id' => 1, 'status' => $order['status']['name'], 'customized' => null, 'note' => '', 'type' => 'activity', 'order' => $order]);
    }

    protected function deliver(string $event, array $data, array $merge = [], ?string $secret = self::SECRET): TestResponse
    {
        $body = array_merge([
            'event' => $event,
            'merchant' => self::MERCHANT,
            // أحداث التطبيق بتوقيت الرياض بلا منطقة، وأحداث المتجر بصيغة JavaScript.
            'created_at' => str_starts_with($event, 'app.')
                ? now()->setTimezone('Asia/Riyadh')->format('Y-m-d H:i:s')
                : now()->setTimezone('Asia/Riyadh')->format('D M d Y H:i:s') . ' GMT+0300',
            'data' => $data,
        ], $merge);

        return $this->call('POST', '/webhook/salla', [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $secret,
            'HTTP_X_SALLA_SECURITY_STRATEGY' => 'Token',
        ], fn ($v) => $v !== null), json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    protected function authorizeStore(array $data = [], array $merge = []): TestResponse
    {
        return $this->deliver('app.store.authorize', array_merge([
            'access_token' => 'access-0', 'refresh_token' => 'refresh-0', 'expires' => now()->addDays(14)->timestamp,
            'scope' => 'orders.read_write offline_access', 'token_type' => 'bearer', 'app_type' => 'app',
        ], $data), $merge);
    }

    /** @return array<int, HttpRequest> */
    protected function sallaCalls(string $method, string $pathPart): array
    {
        return array_values(array_filter($this->salla, fn (HttpRequest $r) => $r->method() === $method && str_contains($r->url(), $pathPart)));
    }

    // ------------------------------------------------- منجز

    protected function connect(array $merge = []): SallaConnection
    {
        return SallaConnection::create(array_merge([
            'merchant_id' => self::MERCHANT,
            'organization_id' => $this->organization->id,
            'store_name' => 'متجر نورة',
            'access_token' => 'access-0',
            'refresh_token' => 'refresh-0',
            'token_expires_at' => now()->addDays(14),
            'status' => SallaConnection::STATUS_ACTIVE,
            'linked_at' => now()->subDay(),
        ], $merge));
    }

    protected function planAddons(array $addons, ?Organization $organization = null): void
    {
        $plan = SubscriptionPlan::find(Subscription::where('organization_id', ($organization ?? $this->organization)->id)->value('plan_id'));
        $metadata = json_decode($plan->metadata, true);
        $metadata['addons'] = $addons;
        $plan->update(['metadata' => json_encode($metadata)]);
        Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
    }

    protected function as(User $user, ?Organization $organization = null): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'user')->withSession(['current_organization' => ($organization ?? $this->organization)->id]);
    }

    protected function member(string $role): User
    {
        $user = User::factory()->create(['role' => 'user']);
        Team::factory()->create(['user_id' => $user->id, 'organization_id' => $this->organization->id, 'role' => $role, 'created_by' => $this->owner->id]);

        return $user;
    }

    protected function otherOrganization(): Organization
    {
        $organization = $this->makeOrganization(User::factory()->create(['role' => 'user']));
        $this->planAddons(['Salla' => true], $organization);

        return $organization;
    }

    protected function setMetadata(array $merge, ?Organization $organization = null): void
    {
        $organization ??= $this->organization;
        $organization->refresh();
        $organization->update(['metadata' => json_encode(array_replace_recursive(json_decode((string) $organization->metadata, true) ?: [], $merge))]);
        Cache::flush();
    }

    protected function template(array $merge = [], ?array $components = null): Template
    {
        return Template::create(array_merge([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->organization->id,
            'meta_id' => (string) random_int(1000, 9999999),
            'name' => 'salla_message',
            'language' => 'ar',
            'category' => 'UTILITY',
            'status' => 'APPROVED',
            'metadata' => json_encode(['components' => $components ?? [
                ['type' => 'BODY', 'text' => 'أهلا {{1}}، بخصوص {{2}}'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'تأكيد'], ['type' => 'QUICK_REPLY', 'text' => 'إلغاء']]],
            ]], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->owner->id,
        ], $merge));
    }

    protected function rule(string $event, array $merge = []): SallaAutomation
    {
        $field = $event === 'cart_abandoned' ? 'cart_url' : 'reference';

        return SallaAutomation::create(array_merge([
            'organization_id' => $this->organization->id,
            'name' => 'قاعدة ' . $event,
            'event' => $event,
            'template_id' => ($merge['template_id'] ?? null) ?: $this->template()->id,
            'variables' => [['source' => 'salla', 'value' => 'customer'], ['source' => 'salla', 'value' => $field]],
            'buttons' => $event === 'cod_confirm' ? ['تأكيد' => 'confirm', 'إلغاء' => 'cancel'] : [],
            'delay_minutes' => 0,
            'notify_phone' => $event === 'new_order' ? '+966555555555' : null,
            'is_active' => true,
            'created_by' => $this->owner->id,
            'created_at' => now()->subDay(),
            'active_since' => now()->subDay(),
        ], $merge));
    }

    protected function runDue(): void
    {
        $this->artisan('salla:automations')->assertSuccessful();
    }

    protected function templatesSent(): array
    {
        return array_values(array_filter($this->sentMessages(), fn ($m) => $m['type'] === 'template'));
    }

    /** @return list<string> قيم متغيرات القالب المرسل رقم $i. */
    protected function values(int $i = 0): array
    {
        return array_column(collect($this->templatesSent()[$i]['template']['components'])->firstWhere('type', 'body')['parameters'], 'text');
    }

    protected function tap(string $payload, string $text, string $from = '966500000001'): void
    {
        ProcessIncomingMessageJob::dispatchSync([
            'from' => $from,
            'id' => 'wamid.TAP-' . Str::random(8),
            'timestamp' => (string) now()->timestamp,
            'type' => 'button',
            'button' => ['payload' => $payload, 'text' => $text],
            'context' => ['from' => '966500000000', 'id' => 'wamid.TEMPLATE'],
        ], [['profile' => ['name' => 'سارة'], 'wa_id' => $from]], $this->organization->id);
    }
}
