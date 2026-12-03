<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\AnswersLumora;
use App\Models\LumoraHealthView;
use App\Services\ActivityLogger;
use App\Services\Lumora\LumoraBooking;
use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraCustomerFile;
use App\Services\Lumora\LumoraException;
use App\Services\Lumora\LumoraScopes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** ملف العميل من لامورا داخل المحادثة. */
class LumoraFileController extends Controller
{
    use AnswersLumora;

    public function show(Request $request, string $uuid)
    {
        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request) {
            $branch = $this->branch($request, $gate, false);
            $file = (new LumoraCustomerFile($gate->connection, $gate->phone))->open($branch, $request->boolean('refresh'));
            $branches = array_map(fn ($b) => ['id' => $b['id'], 'name' => $b['name']], $gate->connection->branches);

            if (isset($file['state'])) {
                return $file + ['branches' => $branches];
            }

            ActivityLogger::log(ActivityLogger::LUMORA_FILE_OPENED, $gate->label(), 'contact', $gate->contact->id, [], (int) $gate->contact->organization_id);

            return [
                'state' => 'ok',
                'branch' => $file['branch'],
                'branches' => $branches,
                'customer' => $gate->hidesNumbers() ? LumoraCustomerFile::maskNumbers($file['customer']) : $file['customer'],
                'bookings' => $file['bookings'],
                'can_book' => $gate->connection->hasScopes(LumoraScopes::BOOKING),
                'can_view_health' => $gate->canViewHealth() && $gate->connection->hasScopes([LumoraScopes::HEALTH]),
                'open_attempt' => (new LumoraBooking($gate))->openAttempt($file['branch']['id'], $file['id']),
            ];
        });
    }

    public function bookings(Request $request, string $uuid)
    {
        $request->validate(['cursor' => ['required', 'string', 'max:1000']]);

        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request) {
            $branch = $this->branch($request, $gate);
            $file = new LumoraCustomerFile($gate->connection, $gate->phone);
            $opened = $file->open($branch, false);

            return isset($opened['state']) ? $opened : ['state' => 'ok'] + $file->bookings($branch, $opened['id'], $request->input('cursor'));
        });
    }

    /** للمالك والمدير. الفتح يُسجَّل قبل القراءة، وبلا تسجيل لا قراءة. */
    public function health(Request $request, string $uuid)
    {
        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request) {
            abort_unless($gate->canViewHealth(), 403);

            if (!$gate->connection->hasScopes([LumoraScopes::HEALTH])) {
                return ['state' => LumoraException::SCOPE];
            }

            $branch = $this->branch($request, $gate);
            $file = new LumoraCustomerFile($gate->connection, $gate->phone);
            $customerId = $file->customerId($branch);
            if ($customerId === null || $customerId === '') {
                return ['state' => $customerId === '' ? 'ambiguous' : 'not_found'];
            }

            LumoraHealthView::create([
                'organization_id' => $gate->contact->organization_id,
                'contact_id' => $gate->contact->id,
                'user_id' => $gate->user->id,
            ]);

            return ['state' => 'ok', 'health' => $file->health($branch, $customerId)];
        });
    }

    private function branch(Request $request, LumoraContactGate $gate, bool $required = true): ?string
    {
        return $request->validate([
            'branch' => [$required ? 'required' : 'nullable', 'string', Rule::in(array_column($gate->connection->branches, 'id'))],
        ])['branch'] ?? null;
    }
}
