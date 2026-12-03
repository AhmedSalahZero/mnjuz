<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLumoraConnection;
use App\Models\Addon;
use App\Models\LumoraConnection;
use App\Models\Team;
use App\Services\Lumora\LumoraConnector;
use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraScopes;
use App\Support\OrganizationRole;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** ربط لامورا من صفحة الإضافات: للمالك والمدير. */
class LumoraSettingsController extends Controller
{
    public function __construct(private readonly LumoraConnector $connector)
    {
    }

    public function show()
    {
        $connection = $this->connector->find($this->organizationId());

        return Inertia::render('User/Settings/Lumora', [
            'title' => __('Lumora'),
            'connection' => $connection ? $this->view($connection) : null,
            'maxBranches' => LumoraConnector::MAX_BRANCHES,
            'scopes' => [
                'basic' => LumoraScopes::BASIC,
                'booking' => LumoraScopes::BOOKING,
                'optional' => [...LumoraScopes::OPTIONAL, LumoraScopes::HEALTH],
            ],
            'modules' => Addon::get(),
        ]);
    }

    public function save(StoreLumoraConnection $request)
    {
        $this->connector->save($this->organizationId(), $request->validated('client_id'), $request->validated('client_secret'), (int) auth()->id());

        return back()->with('status', ['type' => 'success', 'message' => __('Lumora is connected.')]);
    }

    public function branches(Request $request)
    {
        $validated = $request->validate([
            'branches' => ['required', 'array', 'min:1', 'max:' . LumoraConnector::MAX_BRANCHES],
            'branches.*' => ['required', 'string', 'max:64', 'distinct'],
        ]);
        $connection = $this->connector->find($this->organizationId());
        abort_unless($connection !== null, 404);
        $this->connector->selectBranches($connection, $validated['branches']);

        return back()->with('status', ['type' => 'success', 'message' => __('Branches were saved.')]);
    }

    public function destroy()
    {
        $this->connector->disconnect($this->organizationId());

        return back()->with('status', ['type' => 'success', 'message' => __('Lumora was disconnected.')]);
    }

    private function organizationId(): int
    {
        $organizationId = (int) session('current_organization');
        abort_unless($organizationId && LumoraContactGate::moduleEnabled($organizationId), 404);

        $role = Team::where('organization_id', $organizationId)->where('user_id', auth()->id())->value('role');
        abort_unless(OrganizationRole::isPrivileged($role), 403);

        return $organizationId;
    }

    /** ما تراه الصفحة بالحرف: السرّ لا يخرج. */
    private function view(LumoraConnection $connection): array
    {
        return [
            'client_id' => $connection->client_id,
            'has_secret' => filled($connection->client_secret),
            'app_name' => $connection->app_name,
            'status' => $connection->status,
            'available_branches' => $connection->available_branches,
            'branches' => array_column($connection->branches, 'id'),
            'can_book' => $connection->hasScopes(LumoraScopes::BOOKING),
            'missing_booking_scopes' => array_values(array_diff(LumoraScopes::BOOKING, $connection->scopes)),
            'missing_optional_scopes' => array_values(array_diff([...LumoraScopes::OPTIONAL, LumoraScopes::HEALTH], $connection->scopes)),
        ];
    }
}
