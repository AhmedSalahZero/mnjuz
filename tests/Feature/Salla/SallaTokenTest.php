<?php

namespace Tests\Feature\Salla;

use App\Models\SallaConnection;
use App\Services\Salla\SallaClient;
use App\Services\Salla\SallaException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** سلة تقبل الـ refresh token مرة واحدة: استخدامه مرتين يلغي الربط. */
class SallaTokenTest extends SallaTestCase
{
    public function test_an_expired_token_is_refreshed_and_saved_before_the_call(): void
    {
        $connection = $this->connect(['token_expires_at' => now()->subMinute()]);

        (new SallaClient($connection))->order(self::ORDER);

        $this->assertSame(['Bearer access-1'], $this->sallaCalls('GET', '/orders/')[0]->header('Authorization'));
        $saved = SallaConnection::sole();
        $this->assertSame(['access-1', 'refresh-1'], [$saved->access_token, $saved->refresh_token]);
        // expires_in عدد ثوان (14 يوماً).
        $this->assertSame(now()->addDays(14)->toDateTimeString(), $saved->token_expires_at->toDateTimeString());
    }

    /** طلبان قرآ الصف قبل التجديد: الثاني يجد الجديد ولا يجدد. */
    public function test_two_requests_refresh_once(): void
    {
        $this->connect(['token_expires_at' => now()->subMinute()]);
        $first = SallaConnection::sole();
        $second = SallaConnection::sole();

        (new SallaClient($first))->order(self::ORDER);
        (new SallaClient($second))->order(self::ORDER);

        $this->assertSame(1, $this->refreshes);
        $this->assertSame('access-1', $second->access_token);
    }

    public function test_both_forms_of_expiry_are_read(): void
    {
        $this->authorizeStore(['expires' => now()->addDays(14)->timestamp]);
        $this->assertSame(now()->addDays(14)->toDateTimeString(), SallaConnection::sole()->token_expires_at->toDateTimeString());

        $this->travel(1)->minutes();
        $this->authorizeStore(['expires' => 1209600]);
        $this->assertSame(now()->addDays(14)->toDateTimeString(), SallaConnection::sole()->token_expires_at->toDateTimeString());
    }

    public function test_a_refused_refresh_asks_for_a_new_install(): void
    {
        $connection = $this->connect(['token_expires_at' => now()->subMinute()]);
        $this->override = fn ($r) => str_contains($r->url(), '/oauth2/token') ? Http::response(['error' => 'invalid_grant'], 400) : null;

        try {
            (new SallaClient($connection))->order(self::ORDER);
            $this->fail('لم يُرفض');
        } catch (SallaException $e) {
            $this->assertSame(SallaException::RECONNECT, $e->state);
        }
        $this->assertSame('reconnect_required', SallaConnection::sole()->status);
    }

    public function test_salla_being_down_does_not_break_the_link(): void
    {
        $connection = $this->connect(['token_expires_at' => now()->subMinute()]);
        foreach ([fn () => Http::response('', 503), fn () => throw new ConnectionException('timeout')] as $answer) {
            $this->override = $answer;
            try {
                (new SallaClient($connection))->order(self::ORDER);
                $this->fail('لم يتوقف');
            } catch (SallaException $e) {
                $this->assertSame(SallaException::DOWN, $e->state);
            }
            $this->assertSame('active', SallaConnection::sole()->status);
        }
    }

    /** token أُلغي قبل موعده: تجديد واحد ثم المحاولة، لا دائرة. */
    public function test_a_revoked_token_is_refreshed_once(): void
    {
        $connection = $this->connect();
        $this->override = fn ($r) => $r->hasHeader('Authorization', 'Bearer access-0') ? Http::response(['success' => false], 401) : null;
        $this->assertSame(self::ORDER, (new SallaClient($connection))->order(self::ORDER)['id']);
        $this->assertSame(1, $this->refreshes);

        $this->override = fn ($r) => str_contains($r->url(), '/orders/') ? Http::response(['success' => false], 401) : null;
        try {
            (new SallaClient($connection))->order(self::ORDER);
            $this->fail('لم يُرفض');
        } catch (SallaException $e) {
            $this->assertSame(SallaException::REFUSED, $e->state);
        }
        $this->assertSame(2, $this->refreshes);
        // سلة قبلت التجديد قبل لحظة: التثبيت سليم، والرفض لهذا الطلب وحده.
        $this->assertSame('active', SallaConnection::sole()->status);
    }

    /** سلة ترد 401 أيضاً على صلاحية لم يخترها صاحب التطبيق: الرمز سليم. */
    public function test_a_missing_permission_does_not_break_the_link(): void
    {
        $connection = $this->connect();
        $this->override = fn () => Http::response(['status' => 401, 'success' => false, 'error' => ['code' => 'Unauthorized', 'message' => 'The access token should have access to one of those scopes: orders.read']], 401);

        try {
            (new SallaClient($connection))->order(self::ORDER);
            $this->fail('لم يُرفض');
        } catch (SallaException $e) {
            $this->assertSame(SallaException::SCOPE, $e->state);
        }
        $this->assertSame([], $this->sallaCalls('POST', '/oauth2/token'));
        $this->assertSame('active', SallaConnection::sole()->status);
    }

    /** رفض سببه عندنا (مفتاح التطبيق) أو في الطريق: المتاجر كلها تبقى مربوطة. */
    public function test_a_refresh_refused_for_another_reason_keeps_the_store(): void
    {
        $connection = $this->connect(['token_expires_at' => now()->subMinute()]);
        foreach ([Http::response(['error' => 'invalid_client'], 401), Http::response(['error' => 'unauthorized_client'], 400), Http::response('<html>Forbidden</html>', 403), Http::response('', 200)] as $answer) {
            $this->override = fn ($r) => str_contains($r->url(), '/oauth2/token') ? $answer : null;
            try {
                (new SallaClient($connection))->order(self::ORDER);
                $this->fail('لم يتوقف');
            } catch (SallaException $e) {
                $this->assertSame(SallaException::DOWN, $e->state);
            }
            $this->assertSame('active', SallaConnection::sole()->status);
        }
    }

    /** رد ناجح ليس JSON (صفحة وسيط): ليس «لا طلبات». */
    public function test_a_success_without_data_is_not_an_empty_answer(): void
    {
        $connection = $this->connect();
        $this->override = fn () => Http::response('<html>ok</html>', 200);
        try {
            (new SallaClient($connection))->customerOrders(1, 10);
            $this->fail('لم يتوقف');
        } catch (SallaException $e) {
            $this->assertSame(SallaException::DOWN, $e->state);
        }

        $this->override = fn ($r) => $r->method() === 'POST' ? Http::response('', 200) : $this->data([]);
        $this->assertSame([], (new SallaClient($connection))->customerOrders(1, 10));
        (new SallaClient($connection))->setOrderStatus(self::ORDER, 'in_progress', 'x');
    }

    public function test_the_daily_command_refreshes_what_is_about_to_end(): void
    {
        $this->connect(['token_expires_at' => now()->addDays(2)]);
        // متجر فُصل من منجز: رموزه تتجدد أيضاً، فسلة لا ترسلها إلا عند التثبيت.
        $this->connect(['merchant_id' => 2, 'organization_id' => null, 'token_expires_at' => now()->addDay()]);
        $far = $this->connect(['merchant_id' => 3, 'organization_id' => null, 'token_expires_at' => now()->addDays(5)]);
        $gone = $this->connect(['merchant_id' => 4, 'organization_id' => null, 'token_expires_at' => now()->subDay(), 'status' => 'uninstalled', 'refresh_token' => null]);

        $this->artisan('salla:refresh-tokens')->assertSuccessful();

        $this->assertSame(2, $this->refreshes);
        $this->assertSame('access-0', $far->fresh()->access_token);
        $this->assertSame('uninstalled', $gone->fresh()->status);
    }
}
