<?php

namespace App\Http\Controllers\User\Concerns;

use App\Models\Team;
use App\Services\Salla\SallaConnector;
use App\Support\OrganizationRole;

/** صفحات سلة في الإعدادات: للمالك والمدير، والإضافة مفتوحة للمنشأة. */
trait OpensSalla
{
    protected function sallaOrganizationId(): int
    {
        $organizationId = (int) session('current_organization');
        abort_unless($organizationId && SallaConnector::moduleEnabled($organizationId), 404);

        $role = Team::where('organization_id', $organizationId)->where('user_id', auth()->id())->value('role');
        abort_unless(OrganizationRole::isPrivileged($role), 403);

        return $organizationId;
    }
}
