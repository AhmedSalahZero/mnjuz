<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\OpensSalla;
use App\Models\Addon;
use App\Models\SallaConnection;
use App\Models\SallaLinkCode;
use App\Services\Salla\SallaConnector;
use Inertia\Inertia;

/** ربط متجر سلة من صفحة الإضافات. */
class SallaSettingsController extends Controller
{
    use OpensSalla;

    public function show()
    {
        $organizationId = $this->sallaOrganizationId();
        $connection = SallaConnector::connectionOf($organizationId);
        // كود استُخدم ثم فُصل المتجر: كأن لم يصدر كود.
        $code = SallaLinkCode::where('organization_id', $organizationId)->whereNull('used_at')->first();

        return Inertia::render('User/Settings/Salla', [
            'title' => __('Salla'),
            'connection' => $connection ? $this->view($connection) : null,
            'link' => $connection === null && $code !== null ? [
                'waiting' => $code->usable(),
                'code' => $code->usable() ? $code->code : null,
                'expires_at' => $code->expires_at?->toIso8601String(),
                'error' => SallaConnector::linkError($code),
            ] : null,
            'installUrl' => config('services.salla.install_url') ?: null,
            'modules' => Addon::get(),
        ]);
    }

    public function code(SallaConnector $connector)
    {
        $organizationId = $this->sallaOrganizationId();
        // رُبط المتجر قبل لحظة: الصفحة تعرضه، ولا حاجة لكود.
        if (SallaConnector::connectionOf($organizationId) !== null) {
            return back();
        }
        $connector->issueCode($organizationId, (int) auth()->id());

        return back();
    }

    public function destroy(SallaConnector $connector)
    {
        $connector->disconnect($this->sallaOrganizationId(), (int) auth()->id());

        return back()->with('status', ['type' => 'success', 'message' => __('The Salla store was disconnected.')]);
    }

    /** ما تراه الصفحة بالحرف: الرموز لا تخرج. */
    private function view(SallaConnection $connection): array
    {
        return [
            'store_name' => $connection->store_name,
            'status' => $connection->status,
            'linked_at' => $connection->linked_at?->toIso8601String(),
        ];
    }
}
