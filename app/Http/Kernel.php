<?php

namespace App\Http;

use App\Http\Middleware\ExcludeFromDocsMiddleware;
use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array<int, class-string|string>
     */
    protected $middleware = [
        // \App\Http\Middleware\TrustHosts::class,
        \App\Http\Middleware\TrustProxies::class,
        \Illuminate\Http\Middleware\HandleCors::class,
        \App\Http\Middleware\PreventRequestsDuringMaintenance::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        \App\Http\Middleware\CheckAppStatus::class,
    ];

    /**
     * The application's route middleware groups.
     *
     * @var array<string, array<int, class-string|string>>
     */
    protected $middlewareGroups = [
        'web' => [
            // أوّلاً: يغطّي كل ما بعده، بما فيه shared props وبناء الصفحة.
            \App\Http\Middleware\CacheLookupsForRequest::class,
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\Localization::class,
            // EnsureCurrentOrganization must run BEFORE HandleInertiaRequests
            // and SetOrganizationFromSession so that the shared Inertia data
            // and the merged `organization` request param both see the
            // already-healed value.
            \App\Http\Middleware\EnsureCurrentOrganization::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            \App\Http\Middleware\SetOrganizationFromSession::class,
            \App\Http\Middleware\EnsureDeviceIsCurrent::class,
        ],

        'api' => [
            // \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
			 \App\Http\Middleware\SetApiLanguage::class,
            \Illuminate\Routing\Middleware\ThrottleRequests::class.':api',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\EnsureCurrentOrganization::class,
        ],

        // الواجهة العامّة للمحادثة المباشرة (routes/webchat.php): لا جلسة،
        // ولا منشأة حالية، ولا حدّ api العامّ — لكل مسار حدّه وحرّاسه.
        'webchat' => [
            \App\Http\Middleware\SetApiLanguage::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    /**
     * The application's middleware aliases.
     *
     * Aliases may be used instead of class names to conveniently assign middleware to routes and groups.
     *
     * @var array<string, class-string|string>
     */
    protected $middlewareAliases = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'webchat.widget' => \App\Http\Middleware\WebChat\ResolveWebChatWidget::class,
        'webchat.origin' => \App\Http\Middleware\WebChat\EnsureWebChatOrigin::class,
        'webchat.visitor' => \App\Http\Middleware\WebChat\AuthenticateWebChatVisitor::class,
        'webchat.inbound' => \App\Http\Middleware\WebChat\EnsureWebChatAcceptsInbound::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'auth.session' => \Illuminate\Session\Middleware\AuthenticateSession::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'precognitive' => \Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests::class,
        'signed' => \App\Http\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'check.subscription' => \App\Http\Middleware\CheckSubscriptionStatus::class,
        'check.organization' => \App\Http\Middleware\CheckOrganizationId::class,
        'check.email.verification' => \App\Http\Middleware\CheckEmailVerification::class,
        'check.active.organization' => \App\Http\Middleware\CheckActiveOrganization::class,
        'check.has.selected.organization' => \App\Http\Middleware\CheckApiUserHasOrganization::class,
        'check.client.role' => \App\Http\Middleware\CheckClientRole::class,
        'auth.bearer' => \App\Http\Middleware\AuthenticateBearerToken::class,
        'setOrganization' => \App\Http\Middleware\SetOrganizationFromSession::class,
        'redirectIfAuthenticated' => \App\Http\Middleware\RedirectIfAuthenticated::class,
		'ExcludeRouteFromDocs' => ExcludeFromDocsMiddleware::class,
		'has.mobile.app' => \App\Http\Middleware\CheckMobileApp::class,
        'admin.developer' => \App\Http\Middleware\EnsureAdminDeveloperAccess::class,
        'org.agent.restrict' => \App\Http\Middleware\RestrictOrganizationAgent::class,
        'ensure.organization' => \App\Http\Middleware\EnsureCurrentOrganization::class,
        // حدّ رسائل الشهر على مسارات الإرسال: message.limit:web|mobile|bearer
        'message.limit' => \App\Http\Middleware\EnsureMonthlyMessageLimit::class,
        // قناة الجهة في باقة المنشأة، على المسارات نفسها: channel.plan:web|mobile|bearer
        'channel.plan' => \App\Http\Middleware\EnsureChannelInPlan::class,

    ];
}
