<?php

namespace App\Jobs;

use App\Models\Chat;
use App\Models\LumoraAutomationRun;
use App\Services\Lumora\LumoraTemplateButton;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\FlowBuilder\Services\FlowExecutionService;

/**
 * العميل ضغط زراً في قالب قاعدة لامورا: يبدأ المسار الذي اختارته القاعدة
 * للزر. الزر يخص من أُرسل له القالب وحده.
 */
class StartLumoraButtonFlow implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 60;

    public function __construct(public int $chatId, public string $runUuid, public int $buttonIndex)
    {
    }

    public function handle(): void
    {
        $chat = Chat::find($this->chatId);
        if ($chat === null) {
            return;
        }

        $run = LumoraAutomationRun::with('automation')
            ->where('uuid', $this->runUuid)
            ->where('organization_id', $chat->organization_id)
            ->where('contact_id', $chat->contact_id)
            ->where('status', LumoraAutomationRun::SENT)
            ->first();
        $flowId = (int) (((array) ($run?->automation?->buttons ?? []))[(string) $this->buttonIndex] ?? 0);
        if ($flowId <= 0) {
            return;
        }

        $label = trim((string) (json_decode((string) $chat->metadata, true)['button']['text'] ?? ''));

        if ((new FlowExecutionService((int) $chat->organization_id))->startFlowFromButton($chat, $flowId, $label)) {
            LumoraTemplateButton::rememberSession((int) $chat->contact_id);
        }
    }
}
