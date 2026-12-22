<?php

namespace App\Http\Middleware;

use App\Models\Contact;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanChannels;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Symfony\Component\HttpFoundation\Response;

/**
 * يمنع الإرسال على قناة أقفلتها باقة المنشأة (PlanChannels).
 *
 * على مسارات message.limit نفسها، وبنفس مصدر المنشأة وشكل الرد
 * (EnsureMonthlyMessageLimit). جهة لا توجد في المنشأة تمر إلى الـ controller:
 * هو من يقول «غير موجودة».
 */
class EnsureChannelInPlan
{
    public function handle(Request $request, Closure $next, string $mode = 'web'): Response
    {
        $organizationId = EnsureMonthlyMessageLimit::organizationId($request, $mode);

        if ($organizationId <= 0) {
            return $next($request);
        }

        $channel = $this->channel($request, $mode, $organizationId);

        if ($channel === null || PlanChannels::allows($organizationId, $channel)) {
            return $next($request);
        }

        if ($mode !== 'web') {
            return response()->json([
                'statusCode' => 403, 'success' => false, 'message' => PlanChannels::message($channel), 'code' => PlanChannels::CODE,
            ], 403);
        }

        // صفحة Inertia (إرسال القالب) تنتظر رسالة flash لا JSON.
        if ($request->header('X-Inertia') || !$request->expectsJson()) {
            return Redirect::back()->with('status', ['type' => 'error', 'message' => PlanChannels::message($channel), 'res' => null]);
        }

        return PlanChannels::refusal($channel);
    }

    /**
     * قناة الرسالة، بترتيب الـ controllers نفسه. null = جهة غير معروفة.
     *
     * - الـ API العام: واتساب دائماً.
     * - التطبيق: phone يعني واتساب ولو أُرسل معه contact_uuid.
     */
    private function channel(Request $request, string $mode, int $organizationId): ?string
    {
        if ($mode === 'bearer' || ($mode === 'mobile' && $request->filled('phone'))) {
            return Channel::WHATSAPP;
        }

        $uuid = $mode === 'mobile'
            ? ($request->input('contact_uuid') ?: $request->input('uuid'))
            : ($request->route('uuid') ?: $request->input('uuid') ?: $request->input('contact_uuid'));

        if (!is_scalar($uuid) || (string) $uuid === '') {
            return null;
        }

        $contact = Contact::where('organization_id', $organizationId)->where('uuid', (string) $uuid)->first(['id', 'channel']);

        return $contact ? ($contact->channel ?: Channel::DEFAULT) : null;
    }
}
