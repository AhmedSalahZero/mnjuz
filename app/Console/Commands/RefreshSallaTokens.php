<?php

namespace App\Console\Commands;

use App\Models\SallaConnection;
use App\Services\Salla\SallaClient;
use App\Services\Salla\SallaConnector;
use App\Services\Salla\SallaException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * يجدد رموز سلة قبل نهايتها. الـ refresh token نفسه ينتهي بعد شهر، فمتجر بلا
 * حركة كان سيفقد ربطه بلا سبب. ويشمل المتاجر التي لم تُربط بمنشأة.
 */
class RefreshSallaTokens extends Command
{
    private const DAYS_LEFT = 3;

    protected $signature = 'salla:refresh-tokens';

    protected $description = 'Refresh the Salla tokens that are about to expire';

    public function handle(SallaConnector $connector): int
    {
        $stores = SallaConnection::where('status', SallaConnection::STATUS_ACTIVE)
            ->whereNotNull('refresh_token')
            ->where(fn ($q) => $q->whereNull('token_expires_at')->orWhere('token_expires_at', '<=', now()->addDays(self::DAYS_LEFT)))
            ->orderBy('id')->lazyById(200);

        foreach ($stores as $store) {
            try {
                (new SallaClient($store))->refresh((string) $store->access_token);
                $connector->fillStoreName($store);
            } catch (SallaException $e) {
                // المؤقت يُعاد غداً، والمرفوض ظهر للتاجر في صفحة سلة.
                Log::warning('Salla token was not refreshed', ['connection_id' => $store->id, 'state' => $e->state]);
            } catch (\Throwable $e) {
                // صف متجر تالف مثلاً: لا يوقف تجديد من بعده.
                Log::error('Salla token refresh broke', ['connection_id' => $store->id, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
            }
        }

        return self::SUCCESS;
    }
}
