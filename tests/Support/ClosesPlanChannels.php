<?php

namespace Tests\Support;

use App\Models\Subscription;
use App\Services\Messaging\Channel;
use Illuminate\Support\Facades\Cache;

/** يقفل قنوات في باقة منشأة الاختبار ويفتحها، كما يحفظها نموذج الباقة. */
trait ClosesPlanChannels
{
    protected function closeChannels(string ...$channels): void
    {
        $this->setPlanChannels(array_fill_keys($channels, false));
    }

    protected function openChannels(string ...$channels): void
    {
        $this->setPlanChannels(array_fill_keys($channels, true));
    }

    /** @param array<string, bool> $values */
    private function setPlanChannels(array $values): void
    {
        $plan = Subscription::where('organization_id', $this->organization->id)->firstOrFail()->plan;
        $metadata = json_decode($plan->metadata, true) ?: [];

        foreach ($values as $channel => $open) {
            if ($channel === Channel::WEBCHAT) {
                $metadata['addons']['Web Chat'] = $open;
            } else {
                $metadata['channels'][$channel] = $open;
            }
        }

        $plan->update(['metadata' => json_encode($metadata)]);
        Cache::flush();
    }
}
