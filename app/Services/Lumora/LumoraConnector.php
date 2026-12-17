<?php

namespace App\Services\Lumora;

use App\Models\LumoraConnection;
use App\Jobs\SyncLumoraConnection;
use App\Services\ActivityLogger;
use Illuminate\Validation\ValidationException;

/** ربط حساب لامورا وفصله. لا يُحفظ ربط قبل أن تقبله لامورا. */
class LumoraConnector
{
    public const MAX_BRANCHES = 3;

    public function find(int $organizationId): ?LumoraConnection
    {
        return LumoraConnection::where('organization_id', $organizationId)->first();
    }

    /**
     * السرّ الفارغ يُبقي المحفوظ، إلا إن تغيّر client_id.
     *
     * @throws ValidationException
     */
    public function save(int $organizationId, string $clientId, ?string $secret, int $userId): LumoraConnection
    {
        $existing = $this->find($organizationId);
        $secret = (string) $secret;

        if ($secret === '') {
            if (!$existing || $existing->client_id !== $clientId) {
                throw ValidationException::withMessages(['client_secret' => __('Enter the Client Secret.')]);
            }
            $secret = $existing->client_secret;
        }

        [$app, $branches] = $this->read($clientId, $secret);
        $missing = array_diff(LumoraScopes::REQUIRED, $app['scopes'] ?? []);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'client_id' => __('The Lumora app is missing these permissions: :scopes. Add them in Lumora, then press Connect again.', [
                    'scopes' => implode(str_starts_with(app()->getLocale(), 'ar') ? '، ' : ', ', array_map(LumoraScopes::label(...), $missing)),
                ]),
            ]);
        }
        if ($branches === []) {
            throw ValidationException::withMessages(['client_id' => __('The Lumora app has no branches.')]);
        }

        // تطبيق آخر (أو حساب آخر): ما نسخناه وما ينتظر الإرسال كان للقديم.
        $otherApp = $existing !== null && $existing->app_id !== (string) $app['app_id'];
        if ($otherApp) {
            LumoraMirror::forget($existing);
        }

        $kept = $otherApp ? [] : array_column($existing?->branches ?? [], 'id');
        $selected = array_values(array_filter($branches, fn ($branch) => in_array($branch['id'], $kept, true)));

        $connection = LumoraConnection::updateOrCreate(['organization_id' => $organizationId], [
            'client_id' => $clientId,
            'client_secret' => $secret,
            'app_id' => (string) $app['app_id'],
            'app_name' => $app['name'] ?? null,
            'scopes' => LumoraScopes::usable($app['scopes']),
            'available_branches' => $branches,
            'branches' => $selected ?: array_slice($branches, 0, self::MAX_BRANCHES),
            'status' => LumoraConnection::STATUS_ACTIVE,
            'last_error_code' => null,
            'version' => ($existing?->version ?? 0) + 1,
            'connected_by' => $userId,
        ] + ($otherApp || ($existing !== null && $existing->client_id !== $clientId) ? ['webhook_secret' => null] : []));

        // التطبيق نفسه لم يعد يعطي فرعاً كان مختاراً: يُعامل كفرع أزاله التاجر.
        $dropped = array_values(array_diff($kept, array_column($connection->branches, 'id')));
        if ($dropped !== []) {
            LumoraMirror::forget($connection, $dropped);
        }

        SyncLumoraConnection::dispatch($connection->id)->onQueue('default')->afterCommit();
        ActivityLogger::log(ActivityLogger::LUMORA_CONNECTED, $connection->app_name, 'lumora', $connection->id, [], $organizationId);

        return $connection;
    }

    /** @throws ValidationException */
    public function selectBranches(LumoraConnection $connection, array $ids): void
    {
        $selected = array_values(array_filter($connection->available_branches, fn ($branch) => in_array($branch['id'], $ids, true)));

        if (count($selected) !== count(array_unique($ids))) {
            throw ValidationException::withMessages(['branches' => __('Choose from the branches granted to the Lumora app.')]);
        }

        $removed = array_diff(array_column($connection->branches, 'id'), $ids);
        $connection->update(['branches' => $selected, 'version' => $connection->version + 1]);

        if ($removed !== []) {
            LumoraMirror::forget($connection, array_values($removed));
        }
        SyncLumoraConnection::dispatch($connection->id)->onQueue('default')->afterCommit();
    }

    public function disconnect(int $organizationId): void
    {
        $connection = $this->find($organizationId);

        if ($connection) {
            $connection->delete();
            ActivityLogger::log(ActivityLogger::LUMORA_DISCONNECTED, $connection->app_name, 'lumora', $connection->id, [], $organizationId);
        }
    }

    /** @return array{0: array, 1: array<int, array{id: string, name: string, timezone: string}>} */
    private function read(string $clientId, string $secret): array
    {
        try {
            // الرمز الكامل لقراءة الصلاحيات والفروع فقط، ولا يُحفظ.
            $token = LumoraClient::requestToken($clientId, $secret)['token'];
            $app = LumoraClient::readWith($token, '/me')['data'] ?? [];
            [$rows] = in_array('branches:read', $app['scopes'] ?? [], true)
                ? LumoraClient::readAllPages(fn (array $cursor) => LumoraClient::readWith($token, '/branches', ['per_page' => 100] + $cursor))
                : [[], true];
        } catch (LumoraException $e) {
            throw ValidationException::withMessages($e->state === LumoraException::RECONNECT
                ? ['client_secret' => __('Lumora refused the Client ID or the Client Secret.')]
                : ['client_id' => match ($e->state) {
                    LumoraException::PLAN => __('The Lumora plan does not include the API.'),
                    LumoraException::BUSY => __('Lumora is busy. Try again in a minute.'),
                    default => __('Lumora is not available now. Try again later.'),
                }]);
        }

        $granted = $app['branch_ids'] ?? [];

        return [$app, array_values(array_map(fn ($row) => [
            'id' => (string) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'timezone' => (string) ($row['timezone'] ?? 'Asia/Riyadh'),
        ], array_filter($rows, fn ($row) => in_array($row['id'] ?? null, $granted, true))))];
    }
}
