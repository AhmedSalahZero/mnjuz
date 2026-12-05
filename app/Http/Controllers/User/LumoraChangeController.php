<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\AnswersLumora;
use App\Services\Lumora\LumoraBookingChange;
use App\Services\Lumora\LumoraClientCreator;
use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraException;
use App\Services\Lumora\LumoraScopes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** تغيير موعد حجز أو إلغاؤه، وإضافة العميل إلى لامورا، من المحادثة. */
class LumoraChangeController extends Controller
{
    use AnswersLumora;

    /** ما يحتاجه اختيار موعد جديد، مع صلاحية التغيير. */
    public const RESCHEDULE_SCOPES = LumoraScopes::MOVE;

    public function reasons(Request $request, string $uuid)
    {
        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request) {
            if (!$gate->connection->hasScopes(LumoraScopes::CANCEL)) {
                return ['state' => LumoraException::SCOPE];
            }

            return ['state' => 'ok', 'reasons' => (new LumoraBookingChange($gate->context()))->reasons($this->branch($request, $gate))];
        });
    }

    public function reschedule(Request $request, string $uuid, string $booking)
    {
        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request, $booking) {
            if (!$gate->connection->hasScopes(self::RESCHEDULE_SCOPES)) {
                return ['state' => LumoraException::SCOPE];
            }

            $branch = $this->branch($request, $gate);
            $input = $request->validate([
                // بفرق توقيت صريح: بدونه تفهمه لامورا بتوقيت الفرع.
                'start_at' => ['required', 'date_format:Y-m-d\TH:i:sP', 'after:now'],
                'employee' => ['nullable', 'string', 'max:64'],
            ]);

            return (new LumoraBookingChange($gate->context()))->reschedule($this->bookingId($booking), $branch, $input['start_at'], $input['employee'] ?? null);
        });
    }

    public function cancel(Request $request, string $uuid, string $booking)
    {
        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request, $booking) {
            if (!$gate->connection->hasScopes(LumoraScopes::CANCEL)) {
                return ['state' => LumoraException::SCOPE];
            }

            $branch = $this->branch($request, $gate);
            $input = $request->validate([
                'form_key' => ['required', 'uuid'],
                'reason' => ['required', 'string', 'max:64'],
                'note' => ['nullable', 'string', 'max:500'],
            ]);

            return (new LumoraBookingChange($gate->context()))->cancel($this->bookingId($booking), $branch, $input['reason'], $input['note'] ?? null, $input['form_key']);
        });
    }

    public function createClient(Request $request, string $uuid)
    {
        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request) {
            if (!$gate->connection->hasScopes(LumoraScopes::CREATE_CLIENT)) {
                return ['state' => LumoraException::SCOPE];
            }

            $branch = $this->branch($request, $gate);
            // الرقم لا يُقبل من الطلب: يُؤخذ من جهة الاتصال.
            $input = $request->validate([
                'name' => ['required', 'string', 'max:150'],
                'gender' => ['nullable', Rule::in(['male', 'female'])],
                'language' => ['nullable', Rule::in(['ar', 'en'])],
            ]);

            return (new LumoraClientCreator($gate->context()))->create($branch, trim($input['name']), $input['gender'] ?? null, $input['language'] ?? null);
        });
    }

    private function branch(Request $request, LumoraContactGate $gate): string
    {
        return $request->validate([
            'branch' => ['required', 'string', Rule::in(array_column($gate->connection->branches, 'id'))],
        ])['branch'];
    }

    private function bookingId(string $booking): string
    {
        abort_unless(preg_match('/^[A-Za-z0-9-]{1,64}$/', $booking) === 1, 404);

        return $booking;
    }
}
