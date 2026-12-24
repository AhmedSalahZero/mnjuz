<?php

namespace App\Services\Salla;

use App\Models\SallaConnection;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * طلبات سلة لمتجر واحد، وتجديد رموزه.
 *
 * سلة تقبل الـ refresh token مرة واحدة، واستخدامه مرتين يلغي الربط. فكل من
 * يكتب الرموز (التجديد والتثبيت والإلغاء) يأخذ القفل نفسه ويقرأ الصف بعده.
 */
class SallaClient
{
    private const API = 'https://api.salla.dev/admin/v2';
    private const TOKEN_URL = 'https://accounts.salla.sa/oauth2/token';
    private const TIMEOUT = 15;
    /** أطول من مهلة طلب التجديد. */
    private const LOCK_SECONDS = 40;
    private const LOCK_WAIT = 20;
    /** رفض لتثبيت هذا المتجر. وغيره خطأ عندنا أو عند سلة: «invalid_request» ترد بها على مفتاح تطبيق فارغ. */
    private const STORE_ERRORS = ['invalid_grant', 'token_inactive', 'scope_not_granted'];

    public function __construct(private readonly SallaConnection $connection)
    {
    }

    public function order(int $id): array
    {
        return $this->request('GET', "/orders/{$id}");
    }

    /** @return list<array> */
    public function orderItems(int $orderId): array
    {
        return array_values($this->request('GET', '/orders/items', ['order_id' => $orderId]));
    }

    /** @return list<array> */
    public function shipments(int $orderId): array
    {
        return array_values($this->request('GET', '/shipments', ['order_id' => $orderId]));
    }

    /** @return list<array> سجل حالات الطلب، الأحدث أولاً. */
    public function orderHistory(int $orderId): array
    {
        return array_values($this->request('GET', "/orders/{$orderId}/histories"));
    }

    public function cart(int $id): array
    {
        return $this->request('GET', "/carts/abandoned/{$id}");
    }

    /** @return list<array> سلة تبحث بجزء من الرقم، فالمطابقة على المستدعي. */
    public function searchCustomers(string $keyword): array
    {
        return array_values($this->request('GET', '/customers', ['keyword' => $keyword]));
    }

    /** @return list<array> الأحدث أولاً. */
    public function customerOrders(int $customerId, int $limit): array
    {
        return array_values($this->request('GET', '/orders', ['customer_id' => $customerId, 'sort_by' => 'created_at-desc', 'per_page' => $limit]));
    }

    public function storeName(): ?string
    {
        return $this->request('GET', '/store/info')['name'] ?? null;
    }

    public function setOrderStatus(int $id, string $slug, string $note): void
    {
        // send_status_sms: نحن من يرد على العميل.
        $this->request('POST', "/orders/{$id}/status", ['slug' => $slug, 'note' => $note, 'send_status_sms' => false]);
    }

    private function request(string $method, string $path, array $data = []): array
    {
        $token = $this->token();
        $response = $this->send($method, $path, $data, $token);

        if ($response->status() === 401 && !self::missingScope($response)) {
            // الرمز أُلغي قبل موعده: تجديد واحد، ثم المحاولة الأخيرة. التجديد هو ما
            // يثبت أن التثبيت انتهى، لا 401 بعده.
            $response = $this->send($method, $path, $data, $this->refresh($token));
        }
        if (!$response->successful()) {
            throw self::failure($response);
        }

        $data = $response->json('data');
        if (!is_array($data)) {
            // قراءة بلا بيانات (صفحة وسيط مثلاً) ليست «لا طلبات». أما الكتابة فنجحت.
            return $method === 'GET' ? throw new SallaException(SallaException::DOWN, $response->status()) : [];
        }

        return $data;
    }

    /** «The access token should have access to one of those scopes: …» تأتي بـ 401 كذلك. */
    private static function missingScope(Response $response): bool
    {
        return str_contains(strtolower((string) $response->json('error.message')), 'one of those scopes');
    }

    private function send(string $method, string $path, array $data, string $token): Response
    {
        try {
            $http = Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(5);

            return $method === 'GET' ? $http->get(self::API . $path, $data) : $http->post(self::API . $path, $data);
        } catch (ConnectionException) {
            throw new SallaException(SallaException::DOWN);
        }
    }

    private static function failure(Response $response): SallaException
    {
        $status = $response->status();

        return new SallaException(match (true) {
            $status === 429 => SallaException::BUSY,
            $status >= 500 || $status === 408 => SallaException::DOWN,
            $status === 403 || self::missingScope($response) => SallaException::SCOPE,
            $status === 404 => SallaException::NOT_FOUND,
            default => SallaException::REFUSED,
        }, $status);
    }

    // ------------------------------------------------- الرموز

    private function token(): string
    {
        $connection = $this->connection;
        if ($connection->status !== SallaConnection::STATUS_ACTIVE || !filled($connection->access_token)) {
            throw new SallaException(SallaException::RECONNECT);
        }

        return $connection->token_expires_at !== null && $connection->token_expires_at->copy()->subMinute()->isPast()
            ? $this->refresh($connection->access_token)
            : $connection->access_token;
    }

    /** يجدد الرمز، إلا إن غيّره طلب آخر عن $old وهو ينتظر القفل. */
    public function refresh(string $old): string
    {
        return self::locked($this->connection->merchant_id, function () use ($old) {
            $connection = $this->connection->refresh();
            if (filled($connection->access_token) && $connection->access_token !== $old) {
                return $connection->access_token;
            }
            if (!filled($connection->refresh_token)) {
                throw new SallaException(SallaException::RECONNECT);
            }

            if (!filled(config('services.salla.app_id')) || !filled(config('services.salla.app_secret'))) {
                Log::error('Salla app keys are missing');

                throw new SallaException(SallaException::DOWN);
            }

            try {
                $response = Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->connectTimeout(5)->post(self::TOKEN_URL, [
                    'grant_type' => 'refresh_token',
                    'client_id' => config('services.salla.app_id'),
                    'client_secret' => config('services.salla.app_secret'),
                    'refresh_token' => $connection->refresh_token,
                ]);
            } catch (ConnectionException) {
                throw new SallaException(SallaException::DOWN);
            }

            if ($response->status() === 429 || $response->serverError()) {
                throw self::failure($response);
            }
            $error = $response->json('error');
            if (!filled($response->json('access_token')) && !in_array($error, self::STORE_ERRORS, true)) {
                // يصيب كل المتاجر معاً: لو فصلناها لاحتاج كل تاجر أن يثبّت من جديد.
                Log::error('Salla token refresh is not working', ['connection_id' => $connection->id, 'status' => $response->status(), 'error' => $error]);

                throw new SallaException(SallaException::DOWN, $response->status());
            }
            if (!$response->successful() || !filled($response->json('access_token'))) {
                Log::warning('Salla refused to refresh a token', ['connection_id' => $connection->id, 'status' => $response->status(), 'error' => $error]);
                $this->markReconnect();

                throw new SallaException(SallaException::RECONNECT, $response->status());
            }

            $connection->update([
                'access_token' => $response->json('access_token'),
                'refresh_token' => $response->json('refresh_token') ?: $connection->refresh_token,
                'token_expires_at' => self::expiry($response->json('expires_in') ?? $response->json('expires')),
            ]);

            return $connection->access_token;
        });
    }

    private function markReconnect(): void
    {
        $this->connection->update(['status' => SallaConnection::STATUS_RECONNECT]);
    }

    /** كل كتابة للرموز أو لحال التثبيت تمر من هنا. */
    public static function locked(int $merchantId, Closure $work): mixed
    {
        try {
            return Cache::lock("salla_token_{$merchantId}", self::LOCK_SECONDS)->block(self::LOCK_WAIT, $work);
        } catch (LockTimeoutException) {
            throw new SallaException(SallaException::BUSY);
        }
    }

    /** سلة ترسلها وقتاً (timestamp) مع التثبيت، وعدد ثوان مع التجديد. */
    public static function expiry(mixed $value): CarbonImmutable
    {
        $value = is_numeric($value) ? (int) $value : 0;

        return match (true) {
            $value > 1_000_000_000 => CarbonImmutable::createFromTimestamp($value),
            $value > 0 => CarbonImmutable::now()->addSeconds($value),
            // بلا مدة: يوم واحد، فيتجدد مبكراً ولا ينتهي ونحن لا ندري.
            default => CarbonImmutable::now()->addDay(),
        };
    }
}
