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
                return $file + [
                    'branches' => $branches,
                    'can_create_client' => $file['state'] === 'not_found' && $gate->connection->hasScopes(LumoraScopes::CREATE_CLIENT),
                ];
            }

            ActivityLogger::log(ActivityLogger::LUMORA_FILE_OPENED, $gate->label(), 'contact', $gate->contact->id, [], (int) $gate->contact->organization_id);

            return [
                'state' => 'ok',
                'branch' => $file['branch'],
                'branches' => $branches,
                'customer' => $gate->hidesNumbers() ? LumoraCustomerFile::maskNumbers($file['customer']) : $file['customer'],
                'bookings' => $this->withActions($file['bookings'], $gate),
                'can_book' => $gate->connection->hasScopes(LumoraScopes::BOOKING),
                'can_view_health' => $gate->canViewHealth() && $gate->connection->hasScopes([LumoraScopes::HEALTH]),
                'open_attempt' => (new LumoraBooking($gate->context()))->openAttempt($file['branch']['id'], $file['id']),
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

            return isset($opened['state']) ? $opened : ['state' => 'ok'] + $this->withActions($file->bookings($branch, $opened['id'], $request->input('cursor')), $gate);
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

    /** أزرار التغيير والإلغاء لكل حجز، حسب حالته وصلاحيات الربط. */
    private function withActions(array $bookings, LumoraContactGate $gate): array
    {
        $canMove = $gate->connection->hasScopes(LumoraChangeController::RESCHEDULE_SCOPES);
        $canCancel = $gate->connection->hasScopes(LumoraScopes::CANCEL);

        $bookings['items'] = array_map(fn (array $item) => $item + [
            'can_reschedule' => $canMove && $item['movable'],
            // الزر مخفي لحجز بأكثر من موظف، والسطر يقول أين يتغيّر.
            'reschedule_note' => $canMove && $item['changeable'] && !$item['movable'] ? 'multi_employee' : null,
            'can_cancel' => $canCancel && $item['changeable'],
        ], $bookings['items']);

        return $bookings;
    }

    private function branch(Request $request, LumoraContactGate $gate, bool $required = true): ?string
    {
        return $request->validate([
            'branch' => [$required ? 'required' : 'nullable', 'string', Rule::in(array_column($gate->connection->branches, 'id'))],
        ])['branch'] ?? null;
    }
}
