<?php

namespace App\Services\Salla;

use App\Helpers\CustomHelper;
use App\Models\Organization;
use App\Models\SallaAutomation;
use App\Models\SallaConnection;
use App\Models\SallaLinkCode;
use App\Models\User;
use App\Services\ActivityLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * يربط متجر سلة بمنشأة، ويفصله.
 *
 * سلة ترسل الرموز عند التثبيت، والكود حين يحفظ التاجر إعدادات التطبيق.
 * أيهما وصل أولاً يُنشئ صف المتجر، والثاني يكمله.
 */
class SallaConnector
{
    public const MODULE = 'Salla';

    private const CODE_MINUTES = 60;
    /** بلا حروف وأرقام تتشابه (O و0، I و1). */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function moduleEnabled(int $organizationId): bool
    {
        return CustomHelper::isModuleEnabled(self::MODULE, $organizationId);
    }

    public static function connectionOf(int $organizationId): ?SallaConnection
    {
        return SallaConnection::where('organization_id', $organizationId)->first();
    }

    // ------------------------------------------------- الكود

    public function issueCode(int $organizationId, int $userId): SallaLinkCode
    {
        $groups = [];
        for ($i = 0; $i < 3; $i++) {
            $group = '';
            for ($j = 0; $j < 4; $j++) {
                $group .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $groups[] = $group;
        }
        $code = 'MNJZ-' . implode('-', $groups);

        return SallaLinkCode::updateOrCreate(['organization_id' => $organizationId], [
            'code' => $code,
            'code_hash' => self::hash($code),
            'expires_at' => now()->addMinutes(self::CODE_MINUTES),
            'used_at' => null,
            'error' => null,
            'error_merchant_id' => null,
            'created_by' => $userId,
        ]);
    }

    /** سبب رفض آخر محاولة ربط، ما دام قائماً. */
    public static function linkError(SallaLinkCode $code): ?string
    {
        if ($code->error !== SallaLinkCode::ERROR_ELSEWHERE) {
            return null;
        }
        $store = SallaConnection::where('merchant_id', $code->error_merchant_id)->first();

        return $store !== null && self::belongsToAnother($store, $code->organization_id) ? $code->error : null;
    }

    private static function hash(string $code): string
    {
        return hash('sha256', preg_replace('/[^A-Z0-9]/', '', strtoupper($code)));
    }

    /** الكود الذي كتبه التاجر في سلة. الخطأ والمنتهي والمستخدم لا يغيّر شيئاً. */
    public function link(int $merchantId, string $typed): void
    {
        $linked = DB::transaction(function () use ($merchantId, $typed) {
            $code = SallaLinkCode::where('code_hash', self::hash($typed))->lockForUpdate()->first();
            if ($code === null || !$code->usable()) {
                return null;
            }

            $store = self::store($merchantId);
            if (self::belongsToAnother($store, $code->organization_id)) {
                $code->update(['error' => SallaLinkCode::ERROR_ELSEWHERE, 'error_merchant_id' => $merchantId]);

                return null;
            }
            $current = SallaConnection::where('organization_id', $code->organization_id)->lockForUpdate()->first();
            if ($current !== null && $current->id !== $store->id) {
                Log::info('Salla link refused: the organization has another store', ['organization_id' => $code->organization_id]);

                return null;
            }

            $code->update(['used_at' => now(), 'error' => null, 'error_merchant_id' => null]);
            if ($current !== null) {
                return null;
            }
            $store->update(['organization_id' => $code->organization_id, 'linked_at' => now(), 'linked_by' => $code->created_by]);

            return $store;
        });

        if ($linked !== null) {
            $this->fillStoreName($linked);
            $this->log(ActivityLogger::SALLA_CONNECTED, $linked, (int) $linked->organization_id, $linked->linked_by);
        }
    }

    /** منشأة حُذفت لا تحجز المتجر. */
    private static function belongsToAnother(SallaConnection $store, int $organizationId): bool
    {
        return $store->organization_id !== null
            && (int) $store->organization_id !== $organizationId
            && Organization::whereKey($store->organization_id)->exists();
    }

    /** صف المتجر مقفولاً، ويُنشأ إن لم يوجد. */
    private static function store(int $merchantId): SallaConnection
    {
        SallaConnection::insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'merchant_id' => $merchantId,
            'status' => SallaConnection::STATUS_WAITING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return SallaConnection::where('merchant_id', $merchantId)->lockForUpdate()->first();
    }

    // ------------------------------------------------- التثبيت

    public function install(int $merchantId, array $tokens, CarbonInterface $occurredAt): void
    {
        $store = $this->onInstallEvent($merchantId, $occurredAt, [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] ?? null,
            'token_expires_at' => SallaClient::expiry($tokens['expires'] ?? $tokens['expires_in'] ?? null),
            'status' => SallaConnection::STATUS_ACTIVE,
        ]);

        if ($store !== null) {
            $this->fillStoreName($store);
        }
    }

    public function uninstall(int $merchantId, CarbonInterface $occurredAt): void
    {
        $store = $this->onInstallEvent($merchantId, $occurredAt, [
            'access_token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
            'status' => SallaConnection::STATUS_UNINSTALLED,
        ]);

        if ($store !== null) {
            SallaAutomations::cancelPending($store->id, 'not_connected');
        }
    }

    /** @return SallaConnection|null null = حدث أقدم مما نفّذناه. */
    private function onInstallEvent(int $merchantId, CarbonInterface $occurredAt, array $values): ?SallaConnection
    {
        return SallaClient::locked($merchantId, fn () => DB::transaction(function () use ($merchantId, $occurredAt, $values) {
            $store = self::store($merchantId);
            if ($store->install_event_at !== null && $occurredAt->lt($store->install_event_at)) {
                return null;
            }
            $store->update($values + ['install_event_at' => $occurredAt]);

            return $store;
        }));
    }

    /** للعرض فقط: تعذّره لا يوقف الربط، ويُعاد مع التجديد اليومي. */
    public function fillStoreName(SallaConnection $store): void
    {
        if (filled($store->store_name) || $store->status !== SallaConnection::STATUS_ACTIVE) {
            return;
        }

        try {
            $name = (new SallaClient($store))->storeName();
            if (filled($name)) {
                $store->update(['store_name' => mb_substr($name, 0, 191)]);
            }
        } catch (\Throwable $e) {
            Log::info('Salla store name could not be read', ['connection_id' => $store->id, 'error' => class_basename($e) . ': ' . ($e instanceof SallaException ? $e->state : $e->getMessage())]);
        }
    }

    // ------------------------------------------------- الفصل

    /**
     * يشيل المنشأة فقط. الرموز تبقى وتتجدد: سلة ترسلها عند التثبيت وحده، ومسحها
     * يجبر التاجر على حذف التطبيق وتثبيته ليربط من جديد.
     */
    public function disconnect(int $organizationId, int $userId): void
    {
        $store = self::connectionOf($organizationId);
        if ($store === null) {
            return;
        }

        DB::transaction(function () use ($store, $organizationId) {
            $store->update(['organization_id' => null, 'linked_at' => null, 'linked_by' => null]);
            SallaAutomation::where('organization_id', $organizationId)->update(['is_active' => false, 'updated_at' => now()]);
            SallaAutomations::cancelPending($store->id, 'not_connected');
        });
        $this->log(ActivityLogger::SALLA_DISCONNECTED, $store, $organizationId, $userId);
    }

    private function log(string $event, SallaConnection $store, int $organizationId, ?int $userId): void
    {
        // الربط يتم في مهمة بلا مستخدم داخل: الاسم ممن أصدر الكود.
        $user = $userId ? User::find($userId) : null;
        $name = $user ? (trim($user->first_name . ' ' . $user->last_name) ?: $user->email) : null;
        ActivityLogger::log($event, $store->store_name, 'salla', $store->id, [], $organizationId, $userId, $name);
    }
}
