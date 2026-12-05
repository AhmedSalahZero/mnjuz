<?php

namespace App\Console\Commands;

use App\Models\LumoraConnection;
use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * نسخة لامورا المحلية: تعوّض ما فات الأحداث (اشتراك توقف ثم عاد، وجهة
 * لم تُضف بعد)، وتعيد الأحداث المعلقة، وتنظف القديمة.
 */
class SyncLumora extends Command
{
    protected $signature = 'lumora:sync {--organization= : منشأة واحدة}';

    protected $description = 'Copy changed Lumora clients and bookings, and resend stuck Lumora events';

    public function handle(LumoraSync $sync): int
    {
        $query = LumoraConnection::query()->where('status', '!=', LumoraConnection::STATUS_RECONNECT)->orderBy('id');
        if ($organizationId = $this->option('organization')) {
            $query->where('organization_id', (int) $organizationId);
        }

        foreach ($query->get() as $connection) {
            if (!LumoraContactGate::moduleEnabled((int) $connection->organization_id)) {
                continue;
            }

            // ربط يتعثّر لا يوقف الباقين. الحالة محفوظة والجولة التالية تكمل.
            try {
                $sync->run($connection);
            } catch (\Throwable $e) {
                Log::warning('Lumora sync stopped for a connection', ['connection_id' => $connection->id, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
            }
        }

        LumoraSync::resendStuckEvents();
        LumoraSync::clean();

        return self::SUCCESS;
    }
}
