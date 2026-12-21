<?php

namespace Tests\Feature\Lumora;

use App\Models\Addon;
use App\Models\Contact;
use App\Models\LumoraConnection;
use App\Models\SubscriptionPlan;
use App\Models\Subscription;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\FlowBuilder\FlowBuilderTestCase;

/**
 * لامورا وهمية: تردّ بأشكال الـ collection الرسمية، وتحفظ كل طلب وصلها.
 *
 * $override يسبق الردّ العادي: دالة تُرجع ردّاً، أو null لتترك الردّ العادي.
 */
abstract class LumoraTestCase extends FlowBuilderTestCase
{
    protected const BRANCH = '018f3a10-0000-7000-8000-000000000003';
    protected const BRANCH_2 = '018f3a10-0000-7000-8000-000000000004';
    protected const BRANCH_3 = '018f3a10-0000-7000-8000-0000000000b3';
    protected const BRANCH_4 = '018f3a10-0000-7000-8000-0000000000b4';
    protected const CUSTOMER = '018f3a10-0000-7000-8000-000000000017';
    protected const SERVICE = '018f3a10-0000-7000-8000-000000000006';
    protected const SERVICE_2 = '018f3a10-0000-7000-8000-000000000007';
    protected const EMPLOYEE = '018f3a10-0000-7000-8000-000000000005';
    protected const EMPLOYEE_2 = '018f3a10-0000-7000-8000-000000000015';
    protected const SECRET = 'lumora-top-secret';

    protected const ALL_SCOPES = [
        'branches:read', 'clients:read', 'bookings:read', 'services:read', 'employees:read', 'availability:read',
        'custom_fields:read', 'bookings:create', 'client_tags:read', 'client_groups:read', 'client_health:read',
        'payments:confirm', 'clients:delete',
    ];

    /** تطبيق لامورا كامل الصلاحيات، كما يلزم للربط. */
    protected const FULL_APP_SCOPES = [...self::ALL_SCOPES, 'client_segments:read', 'bookings:update', 'bookings:cancel', 'cancellation_reasons:read', 'clients:create'];

    /** @var array<int, HttpRequest> */
    protected array $lumora = [];
    /** @var callable|null */
    protected $override = null;
    protected array $grantedScopes = self::FULL_APP_SCOPES;
    protected array $branchIds = [self::BRANCH];
    protected array $clients = [];
    protected array $bookings = [];
    protected array $services = [];
    protected array $employees = [];
    protected array $customFields = [];
    protected array $times = [];
    /** «إجبار العميل على اختيار المختص» مفتوح في لامورا: الحجز بلا employee_id يُرفض. */
    protected bool $requireEmployee = false;
    /** أسباب الإلغاء كما تعيدها cancellation-reasons. */
    protected array $reasons = [];
    /** ETag كل حجز: يزيد مع كل تغيير. */
    protected array $etags = [];
    /** مفاتيح Idempotency-Key المحفوظة: النص والرد الأول. */
    protected array $idempotency = [];
    private int $tokens = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01 09:00:00');
        Cache::flush();

        Addon::where('name', 'Lumora')->update(['is_active' => 1]);
        \App\Support\RequestLookupCache::forget('addon:');
        $this->planAddons(['Lumora' => true]);

        $this->clients = [$this->lumoraClient()];
        $this->services = [$this->service(self::SERVICE, 'قص شعر', 120), $this->service(self::SERVICE_2, 'صبغة', 290)];
        $this->employees = [
            ['id' => self::EMPLOYEE, 'name' => 'منى', 'title' => null, 'is_active' => true, 'service_ids' => [self::SERVICE, self::SERVICE_2]],
            ['id' => self::EMPLOYEE_2, 'name' => 'هند', 'title' => null, 'is_active' => true, 'service_ids' => [self::SERVICE]],
        ];
        $this->services[1]['employee_ids'] = [self::EMPLOYEE];
        $this->times = [['time' => '17:00', 'start_at' => '2026-12-03T17:00:00+03:00', 'employee_ids' => [self::EMPLOYEE_2, self::EMPLOYEE]]];

        Http::preventStrayRequests();
        Http::fake(fn (HttpRequest $request) => $this->answer($request));
    }

    // ------------------------------------------------- لامورا

    private function answer(HttpRequest $request)
    {
        $this->lumora[] = $request;

        if ($this->override && ($response = ($this->override)($request)) !== null) {
            return $response;
        }

        $path = $this->path($request);
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        // لامورا الحقيقية ترفض is_active=true، وتقبل 1 (جُرّب 2026-12-01).
        if (isset($query['is_active']) && !in_array($query['is_active'], ['0', '1'], true)) {
            return $this->error(422, 'validation_failed', ['fields' => ['is_active' => ['The is active field must be true or false.']]]);
        }
        if ($path === '/oauth/token') {
            return $this->tokenAnswer($request);
        }
        if ($path === '/me') {
            return $this->data(['app_id' => 'app-1', 'name' => 'Mnjz', 'scopes' => $this->grantedScopes, 'branch_ids' => $this->branchIds]);
        }
        if ($path === '/branches') {
            return $this->page(array_map(fn ($id) => $this->branch($id), $this->branchIds));
        }
        if ($path === '/clients' && $request->method() === 'POST') {
            return $this->keyed($request, fn () => $this->createClient($request));
        }
        if ($path === '/clients' && !isset($query['phone'])) {
            $rows = array_values(array_filter($this->clients, fn ($c) => in_array($query['branch_id'] ?? null, $c['_branches'] ?? [self::BRANCH], true)));

            return $this->paged(array_map(fn ($c) => array_diff_key($c, ['_search' => 1, '_branches' => 1]), $rows), $query);
        }
        if ($path === '/clients') {
            $phone = preg_replace('/\D/', '', $query['phone'] ?? '');

            return $this->page(array_values(array_filter($this->clients, fn ($c) => ($c['_search'] ?? '966500000001') === $phone
                && in_array($query['branch_id'], $c['_branches'] ?? [self::BRANCH], true))));
        }
        if (preg_match('#^/clients/(.+)$#', $path, $m)) {
            $client = collect($this->clients)->firstWhere('id', $m[1]);

            return $client ? $this->data(array_diff_key($client, ['_search' => 1, '_branches' => 1])) : $this->error(404, 'not_found');
        }
        if ($path === '/bookings' && $request->method() === 'POST') {
            if ($refused = $this->refusedBooking($request->data())) {
                return $this->error(422, 'validation_failed', ['fields' => $refused]);
            }

            return $this->data($this->booking('new-booking', ['reference' => 'LUM-2026-000001', 'total' => 138]), 201);
        }
        if ($path === '/bookings' && !isset($query['customer_id'])) {
            return $this->paged($this->bookings, $query);
        }
        if ($path === '/bookings') {
            // كلامورا: الأبعد أولاً بـ sort=-start_at، وصفحات بحجم per_page.
            $rows = $this->bookings;
            if (($query['sort'] ?? null) === '-start_at') {
                usort($rows, fn ($a, $b) => strcmp((string) $b['start_at'], (string) $a['start_at']));
            }

            return $this->paged($rows, $query);
        }
        if (preg_match('#^/bookings/([^/]+)/reschedule$#', $path, $m) && $request->method() === 'POST') {
            return $this->rescheduleAnswer($request, $m[1]);
        }
        if (preg_match('#^/bookings/([^/]+)/cancel$#', $path, $m) && $request->method() === 'POST') {
            return $this->keyed($request, fn () => $this->cancelAnswer($request, $m[1]));
        }
        if (preg_match('#^/bookings/([^/]+)$#', $path, $m) && $request->method() === 'GET') {
            $index = $this->bookingIndex($m[1]);

            return $index === null ? $this->error(404, 'not_found') : $this->data($this->bookings[$index], 200, ['ETag' => $this->etag($m[1])]);
        }
        if ($path === '/cancellation-reasons') {
            if (($query['place'] ?? null) !== 'booking_staff') {
                return $this->error(422, 'validation_failed', ['fields' => ['place' => ['Use booking_staff.']]]);
            }

            return $this->page(array_values(array_filter($this->reasons, fn ($r) => !isset($query['is_active']) || (bool) $r['is_active'] === ($query['is_active'] === '1'))));
        }
        if ($path === '/services') {
            return $this->paged($this->services, $query);
        }
        if ($path === '/employees') {
            return $this->paged($this->employees, $query);
        }
        if ($path === '/custom-fields') {
            return $this->paged($this->customFields, $query);
        }
        if ($path === '/client-tags') {
            return $this->page([['id' => 'tag-1', 'name' => 'VIP', 'color' => '#7c3aed']]);
        }
        if ($path === '/client-groups') {
            return $this->page([['id' => 'group-1', 'name' => 'عملاء دائمون', 'color' => '#6B7280']]);
        }
        if ($path === '/availability/days') {
            return $this->data(['timezone' => 'Asia/Riyadh', 'from' => $query['from'], 'to' => $query['to'], 'duration_min' => 30,
                'days' => [['date' => $query['from'], 'status' => 'available', 'disabled' => false, 'available_count' => 3]]]);
        }
        if ($path === '/availability/times') {
            return $this->data(['date' => $query['date'], 'timezone' => 'Asia/Riyadh', 'duration_min' => 30, 'disabled' => false, 'times' => $this->times]);
        }

        return $this->error(404, 'not_found');
    }

    // ------------------------------------------------- الكتابة

    /**
     * كلامورا (جُرّب 2026-12-16): الحقل الإلزامي الناقص يُرفض باسمه (key)،
     * والقيمة تُقبل بالـ id. والموظف الناقص يُرفض والـ switch مفتوح.
     */
    private function refusedBooking(array $body): array
    {
        $refused = [];
        if ($this->requireEmployee && empty($body['employee_id'])) {
            $refused['services.0.employee_id'] = ['Choose an employee for this service.'];
        }
        foreach ($this->customFields as $field) {
            if (!($field['is_required'] ?? false) || !($field['is_active'] ?? true) || ($field['is_archived'] ?? false)) {
                continue;
            }
            $key = $field['key'] ?? $field['id'];
            // جُرّب بالـ id وحده.
            $value = $body['custom_fields'][$field['id']] ?? null;
            if ($value === null || $value === '' || $value === false) {
                $refused["custom_fields.{$key}"] = ['The request could not be completed.'];
            }
        }

        return $refused;
    }

    /** POST بمفتاح: نفس المفتاح بنص آخر يُرفض، وبالنص نفسه يعيد الرد الأول. */
    private function keyed(HttpRequest $request, callable $work)
    {
        $key = $request->header('Idempotency-Key')[0] ?? null;
        if (!$key) {
            return $this->error(422, 'idempotency_key_required');
        }
        $stored = $this->idempotency[$key] ?? null;
        if ($stored !== null) {
            return $stored['body'] === $request->body()
                ? Http::response($stored['json'], $stored['status'])
                : $this->error(422, 'idempotency_key_reused');
        }

        $response = $work();
        $psr = $response->wait();
        $this->idempotency[$key] = ['body' => $request->body(), 'json' => json_decode((string) $psr->getBody(), true), 'status' => $psr->getStatusCode()];

        return Http::response($this->idempotency[$key]['json'], $this->idempotency[$key]['status']);
    }

    private function createClient(HttpRequest $request)
    {
        $data = $request->data();
        if (trim((string) ($data['name'] ?? '')) === '') {
            return $this->error(422, 'validation_failed', ['fields' => ['name' => ['The name field is required.']]]);
        }
        $client = $this->lumoraClient([
            'id' => 'created-' . (count($this->clients) + 1),
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'phone_country_code' => null,
            'gender' => $data['gender'] ?? null,
            'preferred_language' => $data['preferred_language'] ?? null,
            'tag_ids' => [], 'group_ids' => [], 'total_bookings' => 0,
            '_search' => preg_replace('/\D/', '', (string) ($data['phone'] ?? '')),
        ]);
        $this->clients[] = $client;

        return $this->data(array_diff_key($client, ['_search' => 1, '_branches' => 1]), 201);
    }

    private function rescheduleAnswer(HttpRequest $request, string $id)
    {
        $index = $this->bookingIndex($id);
        if ($index === null) {
            return $this->error(404, 'not_found');
        }
        $ifMatch = $request->header('If-Match')[0] ?? null;
        if (!$ifMatch) {
            return $this->error(428, 'precondition_required');
        }
        if ($ifMatch !== $this->etag($id)) {
            return $this->error(412, 'precondition_failed');
        }
        $data = $request->data();
        $start = \Carbon\CarbonImmutable::parse($data['start_at']);
        $length = \Carbon\CarbonImmutable::parse($this->bookings[$index]['start_at'])->diffInMinutes(\Carbon\CarbonImmutable::parse($this->bookings[$index]['end_at']));
        $this->bookings[$index]['start_at'] = $start->utc()->format('Y-m-d\TH:i:s\Z');
        $this->bookings[$index]['end_at'] = $start->addMinutes($length)->utc()->format('Y-m-d\TH:i:s\Z');
        if (isset($data['employee_id'])) {
            $this->bookings[$index]['services'] = array_map(fn ($s) => ['employee_id' => $data['employee_id']] + $s, $this->bookings[$index]['services']);
        }
        $this->etags[$id] = ($this->etags[$id] ?? 1) + 1;

        return $this->data($this->bookings[$index], 200, ['ETag' => $this->etag($id)]);
    }

    private function cancelAnswer(HttpRequest $request, string $id)
    {
        $index = $this->bookingIndex($id);
        if ($index === null) {
            return $this->error(404, 'not_found');
        }
        $data = $request->data();
        if (!in_array($data['cancellation_reason_id'] ?? null, array_column($this->reasons, 'id'), true)) {
            return $this->error(422, 'validation_failed', ['fields' => ['cancellation_reason_id' => ['The selected cancellation reason id is invalid.']]]);
        }
        if (!in_array($this->bookings[$index]['status'], ['pending', 'confirmed'], true)) {
            return $this->error(409, 'invalid_status_transition');
        }
        $this->bookings[$index]['status'] = 'cancelled';
        $this->bookings[$index]['cancellation_reason_id'] = $data['cancellation_reason_id'];
        $this->bookings[$index]['cancellation_note'] = $data['cancellation_note'] ?? null;
        $this->etags[$id] = ($this->etags[$id] ?? 1) + 1;

        return $this->data($this->bookings[$index]);
    }

    protected function bookingIndex(string $id): ?int
    {
        foreach ($this->bookings as $index => $booking) {
            if ($booking['id'] === $id) {
                return $index;
            }
        }

        return null;
    }

    protected function etag(string $id): string
    {
        return '"' . $id . '-v' . ($this->etags[$id] ?? 1) . '"';
    }

    protected function reason(string $id, string $label, bool $active = true): array
    {
        return ['id' => $id, 'label' => $label, 'is_active' => $active, 'sort_order' => 0, 'places' => ['booking_staff']];
    }

    private function tokenAnswer(HttpRequest $request)
    {
        $data = $request->data();
        if (($data['client_secret'] ?? null) !== self::SECRET) {
            return Http::response(['error' => 'invalid_client', 'error_description' => 'Client authentication failed.'], 401);
        }
        $wanted = array_filter(explode(' ', $data['scope'] ?? ''));
        if (array_diff($wanted, $this->grantedScopes)) {
            return Http::response(['error' => 'invalid_scope', 'error_description' => 'A requested scope is not granted to this client.'], 400);
        }
        $this->tokens++;

        return Http::response(['token_type' => 'Bearer', 'expires_in' => 900, 'access_token' => "token-{$this->tokens}"]);
    }

    protected function path(HttpRequest $request): string
    {
        return substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/api/v1'));
    }

    /** @return array<int, HttpRequest> */
    protected function calls(string $method, string $path): array
    {
        return array_values(array_filter($this->lumora, fn ($r) => $r->method() === $method && $this->path($r) === $path));
    }

    protected function data(array $data, int $status = 200, array $headers = [])
    {
        return Http::response(['data' => $data, 'request_id' => 'req_test'], $status, $headers);
    }

    protected function page(array $rows, ?string $cursor = null)
    {
        return Http::response(['data' => $rows, 'meta' => ['per_page' => 100, 'next_cursor' => $cursor, 'prev_cursor' => null, 'has_more' => $cursor !== null], 'request_id' => 'req_test']);
    }

    /** صفحات حقيقية بحجم per_page. */
    protected function paged(array $rows, array $query)
    {
        $size = (int) ($query['per_page'] ?? 25);
        $offset = (int) ($query['cursor'] ?? 0);
        $next = $offset + $size < count($rows) ? (string) ($offset + $size) : null;

        return $this->page(array_slice($rows, $offset, $size), $next);
    }

    protected function error(int $status, string $code, array $details = [], array $headers = [])
    {
        return Http::response(['error' => ['code' => $code, 'message' => 'English message.', 'details' => $details], 'request_id' => 'req_test'], $status, $headers);
    }

    protected function timeout(): never
    {
        throw new ConnectionException('cURL error 28: Operation timed out');
    }

    /** يردّ $response على طلب واحد بعينه، وما عداه كالعادة. */
    protected function when(string $method, string $path, callable $response): void
    {
        $this->override = fn (HttpRequest $r) => $r->method() === $method && $this->path($r) === $path ? $response($r) : null;
    }

    protected function branch(string $id): array
    {
        return ['id' => $id, 'name' => 'فرع ' . substr($id, -2), 'timezone' => 'Asia/Riyadh', 'is_default' => $id === self::BRANCH, 'is_active' => true];
    }

    protected function lumoraClient(array $merge = []): array
    {
        return array_merge([
            'id' => self::CUSTOMER, 'name' => 'سارة أحمد', 'phone' => '0500000001', 'phone_country_code' => '+966',
            'email' => 'sara@example.com', 'gender' => 'female', 'date_of_birth' => '1995-03-14', 'preferred_language' => 'ar',
            'notes' => 'تفضّل المساء', 'avatar_url' => null, 'tag_ids' => ['tag-1'], 'group_ids' => ['group-1'], 'segment_ids' => [],
            'last_visit_at' => '2026-10-30T10:00:00Z', 'total_bookings' => 5, 'total_orders' => 2, 'total_spent' => 3840,
            'favorite_branch' => ['id' => self::BRANCH, 'name' => 'الفرع الرئيسي', 'visits' => 4], 'referral_code' => 'DF344POP',
            'addresses' => [['id' => 'a1', 'type' => 'home', 'label' => 'المنزل', 'district' => 'العليا', 'city' => 'الرياض', 'country' => 'SA', 'is_default' => true]],
            'emergency_contacts' => [['id' => 'e1', 'name' => 'هدى', 'phone' => '0551112222', 'phone_country_code' => '+966', 'relation' => 'sister']],
            'custom_fields' => [['name' => 'سرّي', 'value' => 'لا يظهر']],
            'health_profile' => ['allergies' => ['Nuts'], 'is_pregnant' => true, 'pregnancy_month' => 4, 'surgery_notes' => 'Knee'],
        ], $merge);
    }

    protected function booking(string $id, array $merge = []): array
    {
        return array_merge([
            'id' => $id, 'reference' => 'LUM-' . $id, 'branch_id' => self::BRANCH, 'status' => 'pending',
            'start_at' => '2026-12-20T17:30:00Z', 'end_at' => '2026-12-20T18:00:00Z', 'is_stay' => false, 'total' => 290,
            // لامورا ترجع رقم العميل في الحجز محلياً بلا كود الدولة (جُرّب 2026-12-03).
            'customer' => ['id' => self::CUSTOMER, 'name' => 'سارة أحمد', 'phone' => '0500000001', 'email' => null],
            'services' => [['service_id' => self::SERVICE_2, 'service_name' => 'صبغة', 'employee_id' => self::EMPLOYEE, 'employee_name' => 'منى', 'quantity' => 1, 'price' => 290]],
        ], $merge);
    }

    protected function service(string $id, string $name, float $price): array
    {
        return ['id' => $id, 'name' => $name, 'price' => $price, 'duration_min' => 30, 'duration_unit' => 'minute', 'is_active' => true,
            'employee_ids' => [self::EMPLOYEE, self::EMPLOYEE_2], 'booking_unit' => null, 'addons' => []];
    }

    // ------------------------------------------------- المنشأة

    protected function planAddons(array $addons, array $extra = []): void
    {
        $plan = Subscription::where('organization_id', $this->organization->id)->first()->plan;
        $plan->update(['metadata' => json_encode(['addons' => $addons, 'message_limit' => -1] + $extra)]);
        Cache::flush();
        \App\Support\RequestLookupCache::forget('subscription:');
    }

    protected function member(string $role): User
    {
        $user = User::factory()->create(['role' => 'user']);
        Team::factory()->create(['user_id' => $user->id, 'organization_id' => $this->organization->id, 'role' => $role, 'created_by' => $this->owner->id]);

        return $user;
    }

    protected function settings(array $merge): void
    {
        $metadata = json_decode((string) $this->organization->fresh()->metadata, true) ?: [];
        $this->organization->forceFill(['metadata' => json_encode(array_replace_recursive($metadata, $merge))])->save();
        Cache::flush();
    }

    protected function as(User $user): static
    {
        return $this->actingAs($user, 'user')->withSession(['current_organization' => $this->organization->id]);
    }

    protected function connect(array $attributes = []): LumoraConnection
    {
        return LumoraConnection::create(array_merge([
            'organization_id' => $this->organization->id,
            'client_id' => 'client-1',
            'client_secret' => self::SECRET,
            'app_id' => 'app-1',
            'app_name' => 'Mnjz',
            'scopes' => array_values(array_diff(self::ALL_SCOPES, ['payments:confirm', 'clients:delete'])),
            'available_branches' => [['id' => self::BRANCH, 'name' => 'الفرع الرئيسي', 'timezone' => 'Asia/Riyadh']],
            'branches' => [['id' => self::BRANCH, 'name' => 'الفرع الرئيسي', 'timezone' => 'Asia/Riyadh']],
            'status' => 'active',
            'version' => 1,
            'connected_by' => $this->owner->id,
        ], $attributes));
    }

    /** سارة كتبت للمنشأة على واتساب. */
    protected function saraWrote(): Contact
    {
        $this->inbound('السلام عليكم');

        return $this->contact;
    }

    protected function file(?User $user = null, array $query = [], ?Contact $contact = null): TestResponse
    {
        return $this->as($user ?? $this->owner)->getJson('/chats/' . ($contact ?? $this->contact)->uuid . '/lumora?' . http_build_query($query));
    }
}
