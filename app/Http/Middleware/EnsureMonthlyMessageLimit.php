<?php

namespace App\Http\Middleware;

use App\Services\Subscription\PlanUsage;
use App\Services\SubscriptionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Symfony\Component\HttpFoundation\Response;

/**
 * يمنع الإرسال حين تبلغ المنشأة حدّ رسائل شهرها (message_limit).
 *
 * على مسارات الإرسال وحدها: الوارد يبقى يصل ويُسجَّل، والردود الآلية
 * تتوقّف عند الحدّ من قبل (ProcessAutoReplyJob وأخواتها). والمنشأة بلا
 * اشتراك فعّال تمرّ إلى فحوصها الموجودة، فرسالة الاشتراك تبقى كما هي.
 *
 * المنشأة لا تُقرأ من مدخلات الطلب أبداً — وإلا أرسل التطبيق منشأةً لم
 * تبلغ حدّها:
 * - web: من الجلسة.
 * - mobile: من عمود المستخدم (current_mobile_organization_id).
 * - bearer: ما دمجه AuthenticateBearerToken من المفتاح فوق أي قيمة مُرسَلة.
 *
 * كود التحقّق (OTP) يستدعي ApiController مباشرةً لا عبر المسار، فلا يمرّ هنا.
 */
class EnsureMonthlyMessageLimit
{
    public function handle(Request $request, Closure $next, string $mode = 'web'): Response
    {
        $organizationId = self::organizationId($request, $mode);

        if ($organizationId <= 0
            || !SubscriptionService::isSubscriptionActive((string) $organizationId)
            || !SubscriptionService::isSubscriptionFeatureLimitReached($organizationId, 'message_limit')) {
            return $next($request);
        }

        $message = self::message($organizationId);

        // code يميّز هذا الرفض عن رفض الاشتراك المنتهي (403 كذلك).
        if ($mode !== 'web') {
            return response()->json(['statusCode' => 403, 'success' => false, 'message' => $message, 'code' => self::CODE], 403);
        }

        // صفحة Inertia (إرسال القالب) تنتظر رسالة flash لا JSON.
        if ($request->header('X-Inertia') || !$request->expectsJson()) {
            return Redirect::back()->with('status', ['type' => 'error', 'message' => $message, 'res' => null]);
        }

        return response()->json(['success' => false, 'message' => $message, 'code' => self::CODE], 403);
    }

    public const CODE = 'message_limit_reached';

    /**
     * نصّ الرفض بموعد عودة الإرسال بتوقيت المنشأة — ما لم ينتهِ الاشتراك قبله
     * (PlanUsage::resetsAt يعيد null حينها): لا يعود الإرسال بلا تجديد.
     */
    public static function message(int $organizationId): string
    {
        // في الويب الاشتراك محفوظ للطلب (RequestLookupCache) منذ فحص الحدّ.
        $resetsAt = PlanUsage::resetsAt($organizationId, SubscriptionService::subscriptionWithPlan($organizationId));

        return $resetsAt
            ? __("You have reached this month's message limit. Sending resumes on :date, or upgrade your plan.", ['date' => $resetsAt->format('Y-m-d H:i')])
            : __("You have reached this month's message limit. Upgrade your plan to keep sending.");
    }

    public static function organizationId(Request $request, string $mode): int
    {
        return match ($mode) {
            'mobile' => (int) ($request->user()?->current_mobile_organization_id ?? 0),
            'bearer' => (int) $request->input('organization'),
            default => (int) session()->get('current_organization'),
        };
    }
}
