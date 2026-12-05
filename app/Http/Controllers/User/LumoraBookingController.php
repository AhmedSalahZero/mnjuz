<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Controllers\User\Concerns\AnswersLumora;
use App\Http\Requests\StoreLumoraBooking;
use App\Models\LumoraBookingAttempt;
use App\Services\Lumora\LumoraBooking;
use App\Services\Lumora\LumoraContactGate;
use App\Services\Lumora\LumoraException;
use App\Services\Lumora\LumoraScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** حجز موعد في لامورا من المحادثة. */
class LumoraBookingController extends Controller
{
    use AnswersLumora;

    public function options(Request $request, string $uuid)
    {
        return $this->booking($request, $uuid, fn (LumoraBooking $booking) => ['state' => 'ok'] + $booking->options($request->input('branch')), [], true);
    }

    public function days(Request $request, string $uuid)
    {
        return $this->booking($request, $uuid, fn (LumoraBooking $booking) => ['state' => 'ok', 'days' => $booking->days(
            $request->input('branch'), $request->input('services'), $request->input('employee'), $request->input('from')
        )], ['from' => ['nullable', 'date_format:Y-m-d']] + $this->selection(), true);
    }

    public function times(Request $request, string $uuid)
    {
        return $this->booking($request, $uuid, fn (LumoraBooking $booking) => ['state' => 'ok', 'times' => $booking->times(
            $request->input('branch'), $request->input('services'), $request->input('employee'), $request->input('date')
        )], ['date' => ['required', 'date_format:Y-m-d']] + $this->selection(), true);
    }

    public function store(StoreLumoraBooking $request, string $uuid)
    {
        return $this->booking($request, $uuid, fn (LumoraBooking $booking) => $booking->book($request->validated()));
    }

    public function retry(string $uuid, string $attempt)
    {
        return $this->answer($uuid, fn (LumoraContactGate $gate) => (new LumoraBooking($gate->context()))->retry($this->attempt($gate, $attempt)));
    }

    public function close(string $uuid, string $attempt)
    {
        return $this->answer($uuid, fn (LumoraContactGate $gate) => (new LumoraBooking($gate->context()))->close($this->attempt($gate, $attempt)));
    }

    /** @param bool $read الأيام والأوقات: تكفيها صلاحيات تغيير الموعد أيضاً. */
    private function booking(Request $request, string $uuid, callable $work, array $rules = [], bool $read = false): JsonResponse
    {
        return $this->answer($uuid, function (LumoraContactGate $gate) use ($request, $work, $rules, $read) {
            if (!$gate->connection->hasScopes(LumoraScopes::BOOKING)
                && !($read && $gate->connection->hasScopes(LumoraChangeController::RESCHEDULE_SCOPES))) {
                return ['state' => LumoraException::SCOPE];
            }

            $request->validate(['branch' => ['required', 'string', Rule::in(array_column($gate->connection->branches, 'id'))]] + $rules);

            return $work(new LumoraBooking($gate->context()));
        });
    }

    private function selection(): array
    {
        return [
            'services' => ['required', 'array', 'min:1', 'max:20'],
            'services.*' => ['required', 'string', 'max:64', 'distinct'],
            'employee' => ['nullable', 'string', 'max:64'],
        ];
    }

    private function attempt(LumoraContactGate $gate, string $uuid): LumoraBookingAttempt
    {
        return LumoraBookingAttempt::where('uuid', $uuid)
            ->where('organization_id', $gate->contact->organization_id)
            ->where('contact_id', $gate->contact->id)
            ->firstOrFail();
    }
}
