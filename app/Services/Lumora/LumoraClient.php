<?php

namespace App\Services\Lumora;

use App\Models\LumoraConnection;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * طلبات لامورا لربط واحد.
 *
 * - الرمز يُحفظ مشفّراً حتى يقارب الانتهاء، ويطلبه واحد فقط في كل مرة.
 * - ستة طلبات معاً على الأكثر لكل ربط (حدّ لامورا عشرة لكل تطبيق).
 * - بعد انقطاع أو 5xx تتوقّف القراءة 30 ثانية، فلا يعلّق كل فتح محادثة عاملاً.
 * - لا يُسجَّل سرّ ولا رمز ولا بيانات عميل.
 */
class LumoraClient
{
    private const SLOTS = 6;
    private const READ_TIMEOUT = 6;
    private const READ_BUDGET = 8;
    private const BOOKING_TIMEOUT = 20;
    private const DOWN_SECONDS = 30;
    private const MAX_PAGES = 10;
    /** الأحداث والمزامنة: آخر خانتين من الست، فيبقى للمحادثات أربع. */
    private const BACKGROUND_SLOTS = 2;

    private float $deadline;
    private bool $background = false;

    public function __construct(private LumoraConnection $connection)
    {
        $this->deadline = microtime(true) + self::READ_BUDGET;
    }

    /**
     * للعمل في الخلفية (الأحداث، المزامنة): مهلة لكل طلب بلا ميزانية كلية،
     * فالمزامنة الطويلة لا تنتهي بـ «لامورا متوقفة» وتوقف ملف المحادثة.
     */
    public static function background(LumoraConnection $connection): self
    {
        $client = new self($connection);
        $client->background = true;

        return $client;
    }

    // ───────────────────── بلا ربط محفوظ (شاشة الربط) ─────────────────────

    /**
     * @param  array<int, string>|null  $scopes  null = كل صلاحيات التطبيق.
     * @return array{token: string, expires_in: int}
     */
    public static function requestToken(string $clientId, string $secret, ?array $scopes = null): array
    {
        $form = ['grant_type' => 'client_credentials', 'client_id' => $clientId, 'client_secret' => $secret];
        if ($scopes !== null) {
            $form['scope'] = implode(' ', $scopes);
        }

        $response = self::attempt(fn () => self::http(self::READ_TIMEOUT)->asForm()->post(self::url('/oauth/token'), $form));
        $token = $response->json('access_token');

        if ($response->successful() && is_string($token) && $token !== '') {
            return ['token' => $token, 'expires_in' => (int) $response->json('expires_in', 900)];
        }

        // الخطأ هنا بشكل OAuth (نصّ)، وأخطاء لامورا العامة بشكل {code}.
        $error = $response->json('error');
        throw self::failure($response, is_string($error) ? $error : null);
    }

    /** قراءة برمز معيّن، قبل أن يوجد ربط. */
    public static function readWith(string $token, string $path, array $query = []): array
    {
        $response = self::attempt(fn () => self::http(self::READ_TIMEOUT)->withToken($token)->get(self::url($path), $query));
        $json = $response->json();

        if (!$response->successful() || !is_array($json)) {
            throw self::failure($response);
        }

        return $json;
    }

    /** @return array{0: array, 1: bool} العناصر، وهل اكتملت القائمة. */
    public static function readAllPages(callable $read): array
    {
        $rows = [];
        $cursor = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $json = $read($cursor === null ? [] : ['cursor' => $cursor]);
            $rows = array_merge($rows, $json['data'] ?? []);
            $cursor = $json['meta']['next_cursor'] ?? null;

            if (!$cursor) {
                return [$rows, true];
            }
        }

        return [$rows, false];
    }

    // ───────────────────── القراءة ─────────────────────

    public function get(string $path, array $query = [], string $kind = 'standard'): array
    {
        return $this->read($path, $query, $kind)->json();
    }

    /**
     * قراءة سجل واحد مع ETag: التغيير بعدها يُرسل به في If-Match.
     *
     * @return array{0: array, 1: ?string}
     */
    public function getWithEtag(string $path, array $query = []): array
    {
        $response = $this->read($path, $query, 'standard');

        return [$response->json(), $response->header('ETag') ?: null];
    }

    private function read(string $path, array $query, string $kind): Response
    {
        $this->assertReadable();

        $send = fn (string $token) => $this->inSlot(fn () => self::attempt(
            fn () => self::http($this->remaining())->withToken($token)->get(self::url($path), $query)
        ), self::READ_TIMEOUT);

        try {
            $response = $send($this->token($kind));

            if ($response->status() === 401) {
                $this->forgetToken($kind);
                $response = $send($this->token($kind));
            }

            if (!$response->successful() || !is_array($response->json())) {
                throw self::failure($response);
            }
        } catch (LumoraException $e) {
            throw $this->remember($e);
        }

        $this->markWorking();

        return $response;
    }

    /** @return array{0: array, 1: bool} */
    public function all(string $path, array $query = []): array
    {
        return self::readAllPages(fn (array $cursor) => $this->get($path, $query + ['per_page' => 100] + $cursor));
    }

    // ───────────────────── الحجز ─────────────────────

    /** رمز صالح قبل حفظ المحاولة: فشله يعني أن شيئاً لم يُرسَل. */
    public function ensureToken(): void
    {
        $this->assertConnected();

        try {
            $this->token('standard');
        } catch (LumoraException $e) {
            throw $this->remember($e);
        }
    }

    /**
     * يرسل الحجز. الرد يُرجَع كما هو، والحكم عليه لـ LumoraBooking.
     *
     * 401 رفضٌ قبل التنفيذ، فيُجدَّد الرمز ويُرسَل مرّة ثانية بالمفتاح نفسه.
     *
     * @throws LumoraException state = down: لا نعرف هل وصل. state = busy: لم يُرسَل.
     */
    public function postBooking(string $branchId, string $body, string $idempotencyKey): Response
    {
        $send = fn (string $token) => self::attempt(fn () => self::http(self::BOOKING_TIMEOUT)
            ->withToken($token)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->withBody($body, 'application/json')
            ->post(self::url('/bookings') . '?' . http_build_query(['branch_id' => $branchId])));

        $response = $this->inSlot(function () use ($send) {
            $response = $send($this->token('standard'));

            if ($response->status() === 401) {
                $this->forgetToken('standard');

                return $send($this->token('standard'));
            }

            return $response;
        }, self::BOOKING_TIMEOUT * 2);

        if ($response->status() === 429) {
            $this->remember(self::failure($response));
        }

        return $response;
    }

    /**
     * تغيير في لامورا (إلغاء، تغيير موعد، عميل جديد). الرد يُرجَع كما هو،
     * والحكم عليه للمستدعي، كما في postBooking.
     *
     * @param  array<string, string>  $headers  Idempotency-Key أو If-Match.
     * @throws LumoraException state = down: لا نعرف هل وصل. state = busy: لم يُرسَل.
     */
    public function write(string $method, string $path, array $query, array $body, array $headers): Response
    {
        $this->assertConnected();

        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $url = self::url($path) . ($query === [] ? '' : '?' . http_build_query($query));
        $send = fn (string $token) => self::attempt(fn () => self::http(self::BOOKING_TIMEOUT)
            ->withToken($token)
            ->withHeaders($headers)
            ->withBody($json, 'application/json')
            ->send($method, $url));

        try {
            $response = $this->inSlot(function () use ($send) {
                $response = $send($this->token('standard'));

                if ($response->status() === 401) {
                    $this->forgetToken('standard');

                    return $send($this->token('standard'));
                }

                return $response;
            }, self::BOOKING_TIMEOUT * 2);
        } catch (LumoraException $e) {
            // انقطاع هنا لا يعني أن لامورا متوقفة: المستدعي يقرأ السجل بعده
            // ليعرف هل وصل التغيير، فلا نوقف القراءة.
            throw $e->state === LumoraException::DOWN ? $e : $this->remember($e);
        }

        if ($response->status() === 429) {
            $this->remember(self::failure($response));
        }

        return $response;
    }

    // ───────────────────── الرمز ─────────────────────

    private function token(string $kind): string
    {
        $key = $this->key("token_{$this->connection->id}_{$this->connection->version}_{$kind}");

        if ($token = $this->cachedToken($key)) {
            return $token;
        }

        try {
            return Cache::lock("{$key}_lock", 15)->block(5, function () use ($key, $kind) {
                // من سبقنا إلى القفل ربما حفظ رمزاً.
                if ($token = $this->cachedToken($key)) {
                    return $token;
                }

                $fresh = $this->freshToken($kind);
                Cache::put($key, Crypt::encryptString($fresh['token']), max(1, $fresh['expires_in'] - 60));

                return $fresh['token'];
            });
        } catch (LockTimeoutException) {
            throw new LumoraException(LumoraException::BUSY);
        }
    }

    private function cachedToken(string $key): ?string
    {
        $stored = Cache::get($key);

        return is_string($stored) ? Crypt::decryptString($stored) : null;
    }

    private function freshToken(string $kind): array
    {
        $ask = fn () => self::requestToken($this->connection->client_id, $this->connection->client_secret, $this->scopesFor($kind));

        try {
            return $ask();
        } catch (LumoraException $e) {
            if ($e->apiCode !== 'invalid_scope') {
                throw $e;
            }

            // صلاحية أُزيلت من التطبيق: نعرف الباقي ونكمل به.
            $this->refreshScopes();

            return $ask();
        }
    }

    private function scopesFor(string $kind): array
    {
        $scopes = $this->connection->scopes ?? [];

        if ($kind === 'health') {
            return ['clients:read', LumoraScopes::HEALTH];
        }

        return array_values(array_diff($scopes, [LumoraScopes::HEALTH]));
    }

    /** يقرأ الصلاحيات الحالية. أساسية ناقصة = ربط جديد. */
    public function refreshScopes(): void
    {
        $token = self::requestToken($this->connection->client_id, $this->connection->client_secret)['token'];
        $scopes = LumoraScopes::usable(self::readWith($token, '/me')['data']['scopes'] ?? []);

        if (array_diff(LumoraScopes::BASIC, $scopes) !== []) {
            throw new LumoraException(LumoraException::RECONNECT, 'invalid_scope');
        }

        $this->update(['scopes' => json_encode($scopes)]);
        $this->connection->setAttribute('scopes', $scopes);
    }

    private function forgetToken(string $kind): void
    {
        Cache::forget($this->key("token_{$this->connection->id}_{$this->connection->version}_{$kind}"));
    }

    // ───────────────────── الحدود والحالة ─────────────────────

    private function assertConnected(): void
    {
        if ($this->connection->status === LumoraConnection::STATUS_RECONNECT) {
            throw new LumoraException(LumoraException::RECONNECT);
        }
        if (Cache::has($this->key("wait_{$this->connection->id}"))) {
            throw new LumoraException(LumoraException::BUSY);
        }
    }

    private function assertReadable(): void
    {
        $this->assertConnected();

        if (Cache::has($this->downKey())) {
            throw new LumoraException(LumoraException::DOWN);
        }
    }

    private function remaining(): int
    {
        if ($this->background) {
            return self::READ_TIMEOUT;
        }

        $left = $this->deadline - microtime(true);

        if ($left < 0.5) {
            throw new LumoraException(LumoraException::DOWN);
        }

        return (int) ceil(min(self::READ_TIMEOUT, $left));
    }

    private function inSlot(callable $work, int $seconds): Response
    {
        $slot = $this->takeSlot($seconds + 5);

        if ($slot === null) {
            throw new LumoraException(LumoraException::BUSY);
        }

        try {
            return $work();
        } finally {
            $slot->release();
        }
    }

    private function takeSlot(int $seconds): ?Lock
    {
        for ($n = $this->background ? self::SLOTS - self::BACKGROUND_SLOTS : 0; $n < self::SLOTS; $n++) {
            $lock = Cache::lock($this->key("slot_{$this->connection->id}_{$n}"), $seconds);
            if ($lock->get()) {
                return $lock;
            }
        }

        return null;
    }

    /** يحفظ أثر الفشل: توقّف قصير، أو حالة الربط. */
    private function remember(LumoraException $e): LumoraException
    {
        match ($e->state) {
            LumoraException::DOWN => Cache::put($this->downKey(), true, self::DOWN_SECONDS),
            LumoraException::BUSY => $e->status === 429
                ? Cache::put($this->key("wait_{$this->connection->id}"), true, max(1, (int) ($e->details['retry_after'] ?? 5)))
                : null,
            LumoraException::RECONNECT => $this->update(['status' => LumoraConnection::STATUS_RECONNECT, 'last_error_code' => $e->apiCode]),
            LumoraException::PLAN => $this->update(['status' => LumoraConnection::STATUS_UNAVAILABLE, 'last_error_code' => $e->apiCode]),
            default => null,
        };

        return $e;
    }

    private function markWorking(): void
    {
        if ($this->connection->status === LumoraConnection::STATUS_UNAVAILABLE) {
            $this->update(['status' => LumoraConnection::STATUS_ACTIVE, 'last_error_code' => null]);
            $this->connection->status = LumoraConnection::STATUS_ACTIVE;
        }
    }

    /** بشرط version: ردّ طلب قديم لا يغيّر ربطاً حُفظ بعده. */
    private function update(array $values): void
    {
        LumoraConnection::whereKey($this->connection->id)->where('version', $this->connection->version)->update($values);
    }

    private function downKey(): string
    {
        return $this->key("down_{$this->connection->id}_{$this->connection->version}");
    }

    private function key(string $suffix): string
    {
        return "lumora_{$suffix}";
    }

    // ───────────────────── HTTP ─────────────────────

    private static function http(int $timeout): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(3)->timeout($timeout)->withoutRedirecting();
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('services.lumora.base_url'), '/') . $path;
    }

    private static function attempt(callable $send): Response
    {
        try {
            return $send();
        } catch (ConnectionException) {
            // بلا $previous: رسالة cURL تحمل العنوان وفيه رقم العميل.
            throw new LumoraException(LumoraException::DOWN);
        }
    }

    public static function failure(Response $response, ?string $oauthError = null): LumoraException
    {
        $status = $response->status();
        $code = $oauthError ?? (is_array($response->json('error')) ? $response->json('error.code') : null);
        $details = (array) (is_array($response->json('error')) ? $response->json('error.details', []) : []);

        $state = match (true) {
            $status === 429 || $code === 'conflict_retry' => LumoraException::BUSY,
            $status >= 500 || $status < 400 => LumoraException::DOWN,
            $status === 401 || $code === 'invalid_client' => LumoraException::RECONNECT,
            $code === 'feature_unavailable' => LumoraException::PLAN,
            $code === 'insufficient_scope' || $code === 'invalid_scope' => LumoraException::SCOPE,
            $code === 'branch_not_found' => LumoraException::BRANCH,
            default => LumoraException::REFUSED,
        };

        if ($state === LumoraException::BUSY) {
            $details['retry_after'] = (int) $response->header('Retry-After');
        }

        return new LumoraException($state, is_string($code) ? mb_substr($code, 0, 64) : null, $status, $details);
    }
}
