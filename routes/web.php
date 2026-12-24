<?php

use App\Jobs\CreateCampaignLogsJob;
use App\Models\Language;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

//Installer routes
Route::get('/install/{step?}', [App\Http\Controllers\InstallerController::class, 'index'])->name('install');
Route::post('/install/configure-database', [App\Http\Controllers\InstallerController::class, 'configureDatabase']);
Route::post('/install/configure-company', [App\Http\Controllers\InstallerController::class, 'configureCompany']);
Route::post('/install/migrate', [App\Http\Controllers\InstallerController::class, 'runMigrations']);
Route::get('/update', [App\Http\Controllers\InstallerController::class, 'update'])->name('install.update');
Route::post('/update', [App\Http\Controllers\InstallerController::class, 'runUpdate']);

Route::get('/current-locale', function () {
    return response()->json(['locale' => app()->getLocale()]);
});

Route::get('/locales', function () {
    $locales = Language::query()->pluck('code');

    return response()->json($locales);
});

Route::get('/translations/{locale}', function ($locale) {
    $path = base_path("lang/{$locale}.json");
    if (File::exists($path)) {
        $translations = File::get($path);
        return response()->json(json_decode($translations, true));
    } else {
        return response()->json(['error' => 'Locale not found'], 404);
    }
});

/** طلب واحد للغة + القائمة + ترجمات اللغة الحالية (لتقليل الطلبات مع الكاش) */
Route::get('/bootstrap-locale', function () {
    $locale = app()->getLocale();
    $locales = Language::query()->pluck('code')->toArray();
    $path = base_path("lang/{$locale}.json");
    $translations = [];
    if (File::exists($path)) {
        $translations = json_decode(File::get($path), true) ?? [];
    }
    return response()->json([
        'locale' => $locale,
        'locales' => $locales,
        'translations' => $translations,
    ]);
});

//Frontend Routes
Route::match(['get', 'post'], '/', [App\Http\Controllers\FrontendController::class, 'index']);
Route::match(['get', 'post'], '/pages/{slug}', [App\Http\Controllers\FrontendController::class, 'pages']);
Route::match(['get', 'post'], '/privacy', [App\Http\Controllers\FrontendController::class, 'privacy']);
Route::match(['get', 'post'], '/terms-of-service', [App\Http\Controllers\FrontendController::class, 'termsOfService']);
Route::get('/language/{locale}', [App\Http\Controllers\FrontendController::class, 'changeLanguage']);

//File Route
Route::get('media/{filename}', [App\Http\Controllers\FileController::class, 'show'])->where('filename', '.*');

//Invite Routes
Route::get('/invite/{identifier}', [App\Http\Controllers\AuthController::class, 'viewInvite']);
Route::post('/invite/{identifier}', [App\Http\Controllers\AuthController::class, 'invite']);

// إلغاء الاشتراك في بريد حملات منشأة: رابط موقَّع بلا جلسة (يُنظر المتحكّم).
Route::get('/email/unsubscribe/{organization}', [App\Http\Controllers\EmailUnsubscribeController::class, 'show'])
    ->name('email.unsubscribe');
Route::post('/email/unsubscribe/{organization}', [App\Http\Controllers\EmailUnsubscribeController::class, 'store']);

// صفحة تقييم الخدمة — عامة بلا مصادقة؛ الرمز في الرابط هو التصريح الوحيد
Route::get('/rate/{token}', [App\Http\Controllers\RatingController::class, 'show']);
Route::post('/rate/{token}', [App\Http\Controllers\RatingController::class, 'store']);

Route::get('/logout', [App\Http\Controllers\AuthController::class, 'logout'])->name('logout');

//Webhook
Route::match(['get', 'post'], '/webhook/whatsapp/{identifier?}', [App\Http\Controllers\WebhookController::class, 'handle']);
Route::match(['get', 'post'], '/webhook/waba', [App\Http\Controllers\WebhookController::class, 'whatsappWebhook']);
// قنوات التواصل الأخرى. يسبق مسار الدفع أدناه لأن ذاك يلتقط مقطعاً واحداً
// ({processor}) ويرمي استثناءً على أي اسم لا يعرفه — ومقطعان هنا يمنعان
// التصادم أصلاً، لكن الترتيب يبقى الأوضح لمن يقرأ.
Route::post('/webhook/lumora/{uuid}', [App\Http\Controllers\LumoraWebhookController::class, 'receive'])
    ->middleware('throttle:lumora-webhook');
// أحداث كل متاجر سلة على عنوان واحد (المتجر في merchant).
Route::post('/webhook/salla', [App\Http\Controllers\SallaWebhookController::class, 'receive'])
    ->middleware('throttle:salla-webhook');
Route::match(['get', 'post'], '/webhook/channel/{channel}/{account?}', [App\Http\Controllers\ChannelWebhookController::class, 'handle'])
    ->name('channels.webhook');
Route::match(['get', 'post'], '/webhook/{processor}', [App\Http\Controllers\WebhookController::class, 'processWebhook']);
Route::match(['get', 'post'], '/payment/myfatoorah/success', [App\Http\Controllers\PaymentController::class, 'myfatoorahSuccess']);
Route::match(['get', 'post'], '/payment/myfatoorah/error', [App\Http\Controllers\PaymentController::class, 'myfatoorahError']);
Route::match(['get', 'post'], '/payment/{processor}', [App\Http\Controllers\PaymentController::class, 'processPayment']);

// حُذف Route::get('/migrate-upgrade', [FrontendController::class, 'migrate']).
//
// جاء مع النسخة الأصلية من السكربت ولم تُكتب دالّته قطّ، فكل طلب عليه يرمي
// BadMethodCallException — رُصد في الإنتاج. ولا شيء في النظام يشير إليه.
//
// وحذفه لا تنظيفٌ فحسب: المسار كان خارج أي مجموعة مصادقة — ومجموعة web ليس
// فيها auth — أي أنه مفتوح لكل زائر. ولو كُتبت له دالّة يوماً باسمها لصار
// تشغيل الترحيلات متاحاً لمن عرف العنوان.

Route::middleware(['guest', 'redirectIfAuthenticated:user,admin'])->group(function () {
    Route::get('/login', [App\Http\Controllers\AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [App\Http\Controllers\AuthController::class, 'login'])->name('login');
    Route::get('/tfa', [App\Http\Controllers\AuthController::class, 'showTfaForm']);
    Route::post('/tfa', [App\Http\Controllers\AuthController::class, 'tfaVerify']);
    Route::get('/social-login/{type?}', [App\Http\Controllers\AuthController::class, 'socialLogin']);
    Route::get('/google/callback', [App\Http\Controllers\AuthController::class, 'googleCallback'])->name('google.callback');
    Route::get('/facebook/callback', [App\Http\Controllers\AuthController::class, 'handleFacebookCallback']);
    Route::get('/signup', [App\Http\Controllers\AuthController::class, 'showRegistrationForm']);
    // رابط «ادعُ صديقاً»: يحفظ رمز الإحالة ويوجّه إلى التسجيل.
    Route::get('/r/{code}', [App\Http\Controllers\ReferralController::class, 'visit'])
        ->where('code', '[A-Za-z0-9]{4,16}')
        ->middleware('throttle:30,1');
    Route::post('/signup', [App\Http\Controllers\AuthController::class, 'handleRegistration']);
    Route::get('/forgot-password', [App\Http\Controllers\AuthController::class, 'showForgotForm']);
    Route::post('/forgot-password', [App\Http\Controllers\AuthController::class, 'createPasswordResetToken']);
    Route::get('/reset-password', [App\Http\Controllers\AuthController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [App\Http\Controllers\AuthController::class, 'resetPassword']);
    Route::get('/reset-devices', [App\Http\Controllers\AuthController::class, 'showResetDevicesForm'])->name('reset-devices');
    Route::post('/reset-devices', [App\Http\Controllers\AuthController::class, 'sendResetDevicesLink'])
        ->middleware('throttle:5,1')
        ->name('reset-devices.send');

    Route::get('/verification-required', [App\Http\Controllers\VerificationController::class, 'showRequired'])->name('verification.required');
    Route::post('/verification/request', [App\Http\Controllers\VerificationController::class, 'requestCode'])->middleware('throttle:6,1');
    Route::post('/verification/confirm', [App\Http\Controllers\VerificationController::class, 'confirmCode'])->middleware('throttle:10,1');
});

/*
 * عودة التفويض من المنصّات.
 *
 * خارج مجموعة الإعدادات عمداً: تلك محروسة بحالة الاشتراك وصلاحيات
 * وتحقّق بريد، وأيّ منها يُحوّل المستخدم فيضيع الـ code ويظنّ الربط فشل.
 * المصادقة وحدها كافية هنا — والحالة الموقَّعة تحمل المنشأة والمستخدم
 * وتُقارَن بالجلسة داخل المتحكّم.
 */
Route::middleware(['auth:user'])->group(function () {
    Route::get('/channels/oauth/{channel}/callback', [App\Http\Controllers\User\ChannelOAuthController::class, 'callback'])
        ->name('channels.oauth.callback');
});

Route::get('/auth/reset-devices/{user}', [App\Http\Controllers\AuthController::class, 'processResetDevices'])
    ->middleware('signed')
    ->name('auth.reset-devices');

Route::middleware(['auth:user,admin'])->group(function () {
    Route::get('/profile/tfa-setup', [App\Http\Controllers\ProfileController::class, 'tfaSetup']);
    Route::put('/profile', [App\Http\Controllers\ProfileController::class, 'update']);
    Route::put('/profile/password', [App\Http\Controllers\ProfileController::class, 'updatePassword']);
    Route::put('/profile/tfa', [App\Http\Controllers\ProfileController::class, 'updateTfa']);
    Route::put('/profile/verification', [App\Http\Controllers\ProfileController::class, 'updateVerification']);
    Route::put('/profile/organization', [App\Http\Controllers\ProfileController::class, 'updateOrganization']);
});

Route::middleware(['auth:user'])->group(function () {
    Route::get('/email/verify', [App\Http\Controllers\AuthController::class, 'verifyEmail'])->middleware('auth')->name('verification.notice');
    
    Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
        $request->fulfill();
        return redirect('/dashboard');
    })->middleware(['auth', 'signed'])->name('verification.verify');

    Route::post('/email/verification-notification', [App\Http\Controllers\AuthController::class, 'sendEmailVerification'])->middleware(['auth', 'throttle:6,1'])->name('verification.send');

    Route::group(['middleware' => ['check.email.verification','check.active.organization']], function () {
        Route::get('/select-organization', [App\Http\Controllers\User\OrganizationController::class, 'index'])->name('user.organization.index');
        Route::post('/select-organization', [App\Http\Controllers\User\OrganizationController::class, 'selectOrganization'])->name('user.organization.selectOrganization');
        Route::post('/organization', [App\Http\Controllers\User\OrganizationController::class, 'store'])->name('user.organization.store');

        Route::group(['middleware' => ['check.organization', 'org.agent.restrict']], function () {
            //User Panel Routes
            Route::match(['get', 'post'], '/dashboard', [App\Http\Controllers\User\DashboardController::class, 'index'])->name('dashboard');
		
            Route::group(['middleware' => 'check.client.role'], function () {
                Route::delete('dismiss-notification/{type}', [App\Http\Controllers\User\DashboardController::class, 'dismissNotification'])->name('dashboard.team.notification.dismiss');
                Route::match(['get', 'post'], '/billing', [App\Http\Controllers\User\BillingController::class, 'index'])->name('user.billing.index');
                Route::post('/pay', [App\Http\Controllers\User\BillingController::class, 'pay'])->name('user.billing.pay');
                // معاينة كوبون «إضافة دفعة». محدودة: لا تُخمَّن الأكواد بها.
                Route::post('/billing/coupon/quote', [App\Http\Controllers\User\BillingController::class, 'quoteCoupon'])
                    ->middleware('throttle:20,1');
                Route::resource('subscription', App\Http\Controllers\User\SubscriptionController::class);
                Route::post('/subscription/coupon/apply/{id}', [App\Http\Controllers\User\SubscriptionController::class, 'applyCoupon']);
                Route::get('/subscription/coupon/remove/{id}', [App\Http\Controllers\User\SubscriptionController::class, 'removeCoupon']);
            });

            Route::group(['middleware' => 'check.subscription'], function () {
                Route::get('/chats/load-more', [App\Http\Controllers\User\ChatController::class, 'loadMoreContacts']);
                Route::get('/chats-load-more', [App\Http\Controllers\User\ChatController::class, 'loadMoreContacts']);
                Route::post('/chats/update-sort-direction', [App\Http\Controllers\User\ChatController::class, 'updateChatSortDirection']);
                Route::get('/chats/{contactId}/messages', [App\Http\Controllers\User\ChatController::class, 'loadMoreMessages']);
                Route::get('/chats/{uuid?}', [App\Http\Controllers\User\ChatController::class, 'index']);
                Route::post('/chats', [App\Http\Controllers\User\ChatController::class, 'sendMessage'])->middleware(['message.limit:web', 'channel.plan:web']);
                Route::post('/chats/open-by-phone', [App\Http\Controllers\User\ChatController::class, 'openByPhone']);
                Route::post('/chats/{uuid}/read', [App\Http\Controllers\User\ChatController::class, 'markAsRead']);
                // «منع ردّين في الوقت نفسه»: الصفحة تحجز المحادثة ما دام الموظف يكتب.
                // ملف العميل من لامورا والحجز له.
                Route::middleware('throttle:40,1,salla-orders')->group(function () {
                    Route::get('/chats/{uuid}/salla/orders', [App\Http\Controllers\User\SallaOrderController::class, 'index']);
                    Route::get('/chats/{uuid}/salla/orders/{order}', [App\Http\Controllers\User\SallaOrderController::class, 'show'])->whereNumber('order');
                });
                Route::middleware('throttle:40,1,lumora-file')->group(function () {
                    Route::get('/chats/{uuid}/lumora', [App\Http\Controllers\User\LumoraFileController::class, 'show']);
                    Route::get('/chats/{uuid}/lumora/bookings', [App\Http\Controllers\User\LumoraFileController::class, 'bookings']);
                    Route::get('/chats/{uuid}/lumora/health', [App\Http\Controllers\User\LumoraFileController::class, 'health']);
                });
                Route::middleware('throttle:60,1,lumora-availability')->group(function () {
                    Route::get('/chats/{uuid}/lumora/booking-options', [App\Http\Controllers\User\LumoraBookingController::class, 'options']);
                    Route::get('/chats/{uuid}/lumora/days', [App\Http\Controllers\User\LumoraBookingController::class, 'days']);
                    Route::get('/chats/{uuid}/lumora/times', [App\Http\Controllers\User\LumoraBookingController::class, 'times']);
                });
                Route::middleware('throttle:15,1,lumora-book')->group(function () {
                    Route::post('/chats/{uuid}/lumora/bookings', [App\Http\Controllers\User\LumoraBookingController::class, 'store']);
                    Route::post('/chats/{uuid}/lumora/bookings/{attempt}/retry', [App\Http\Controllers\User\LumoraBookingController::class, 'retry']);
                    Route::post('/chats/{uuid}/lumora/bookings/{attempt}/close', [App\Http\Controllers\User\LumoraBookingController::class, 'close']);
                });
                Route::get('/chats/{uuid}/lumora/cancellation-reasons', [App\Http\Controllers\User\LumoraChangeController::class, 'reasons'])->middleware('throttle:40,1,lumora-file');
                Route::middleware('throttle:15,1,lumora-change')->group(function () {
                    Route::post('/chats/{uuid}/lumora/bookings/{booking}/reschedule', [App\Http\Controllers\User\LumoraChangeController::class, 'reschedule']);
                    Route::post('/chats/{uuid}/lumora/bookings/{booking}/cancel', [App\Http\Controllers\User\LumoraChangeController::class, 'cancel']);
                    Route::post('/chats/{uuid}/lumora/clients', [App\Http\Controllers\User\LumoraChangeController::class, 'createClient']);
                });
                Route::post('/chats/{uuid}/reply-lock', [App\Http\Controllers\User\ReplyLockController::class, 'store'])->middleware('throttle:120,1,reply-lock');
                Route::delete('/chats/{uuid}/reply-lock', [App\Http\Controllers\User\ReplyLockController::class, 'destroy'])->middleware('throttle:120,1,reply-lock');

                // الرفع المجزّأ: كل قطعة طلب قصير، فلا يبلغ أي طلب مهلة
                // الوكيل الأمامي مهما كبر الملف أو بطؤت الشبكة.
                Route::post('/chats/upload/chunk', [App\Http\Controllers\User\ChunkedUploadController::class, 'store'])->middleware(['message.limit:web', 'channel.plan:web']);
                Route::delete('/chats/upload/chunk', [App\Http\Controllers\User\ChunkedUploadController::class, 'destroy']);
                Route::get('/shortcuts/available', [App\Http\Controllers\User\ShortcutController::class, 'available']);
                Route::get('/performance', [App\Http\Controllers\User\AgentPerformanceController::class, 'index']);
                Route::get('/performance/status', [App\Http\Controllers\User\AgentPerformanceController::class, 'status']);
                Route::get('/activity-log', [App\Http\Controllers\User\ActivityLogController::class, 'index']);
                Route::get('/activity-log/export', [App\Http\Controllers\User\ActivityLogController::class, 'export']);
                Route::get('/ratings', [App\Http\Controllers\User\RatingController::class, 'index']);
                Route::delete('/ratings/{uuid}', [App\Http\Controllers\User\RatingController::class, 'destroy']);
                Route::post('/performance/heartbeat', [App\Http\Controllers\User\AgentPerformanceController::class, 'heartbeat']);
                Route::post('/performance/offline', [App\Http\Controllers\User\AgentPerformanceController::class, 'offline']);
                Route::delete('/chats/{uuid}', [App\Http\Controllers\User\ChatController::class, 'deleteChats']);
                // لا GET يُرسل رسالة: طلب GET لا يمرّ على حماية CSRF، فرابطٌ أو صورة
                // في صفحة أخرى كانت ترسل باسم الموظف. الإرسال عبر POST /chats وحده.
                Route::post('/chat/{uuid}/send/template', [App\Http\Controllers\User\ChatController::class, 'sendTemplateMessage'])->middleware(['message.limit:web', 'channel.plan:web']);
				Route::post('/chat/{uuid}/send/auth-template', [App\Http\Controllers\User\ChatController::class, 'sendAuthTemplate'])->middleware(['message.limit:web', 'channel.plan:web']);
                Route::post('/chat/{uuid}/request-location', [App\Http\Controllers\User\ChatController::class, 'requestLocation'])->middleware(['message.limit:web', 'channel.plan:web']);
                Route::post('/chat/{uuid}/send-location', [App\Http\Controllers\User\ChatController::class, 'sendLocation'])->middleware(['message.limit:web', 'channel.plan:web']);
                Route::post('/chat/{uuid}/block', [App\Http\Controllers\User\ChatController::class, 'blockContact']);
                Route::post('/chat/{uuid}/unblock', [App\Http\Controllers\User\ChatController::class, 'unblockContact']);
                Route::get('/chat/test/{id}', [App\Http\Controllers\User\ChatController::class, 'sendAutoReply']);

                Route::get('/tickets/{status}', [App\Http\Controllers\User\ChatTicketController::class, 'index']);
                Route::put('/tickets/{uuid}/update', [App\Http\Controllers\User\ChatTicketController::class, 'update']);
                Route::put('/tickets/{uuid}/assign', [App\Http\Controllers\User\ChatTicketController::class, 'assign']);

                Route::get('/contacts/{uuid?}', [App\Http\Controllers\User\ContactController::class, 'index'])->name('contacts');
                Route::post('/contacts', [App\Http\Controllers\User\ContactController::class, 'store']);
                Route::post('/contacts/import', [App\Http\Controllers\User\ContactController::class, 'import']);
                Route::get('/contacts/import/status', [App\Http\Controllers\User\ContactController::class, 'importStatus']);
                Route::post('/contacts/{uuid}', [App\Http\Controllers\User\ContactController::class, 'update']);
                Route::put('/contacts/favorite/{uuid}', [App\Http\Controllers\User\ContactController::class, 'favorite']);
                Route::put('/contacts/{uuid}/marketing', [App\Http\Controllers\User\ContactController::class, 'marketing'])->name('contacts.marketing');
                Route::delete('/contacts', [App\Http\Controllers\User\ContactController::class, 'delete']);

                Route::get('/contact-groups/{uuid?}', [App\Http\Controllers\User\ContactGroupController::class, 'index']);
                Route::get('/contact-groups/{uuid}/contacts', [App\Http\Controllers\User\ContactGroupController::class, 'contacts']);
                Route::post('/contact-groups', [App\Http\Controllers\User\ContactGroupController::class, 'store']);
                Route::post('/contact-groups/import', [App\Http\Controllers\User\ContactGroupController::class, 'import']);
                Route::post('/contact-groups/{uuid}', [App\Http\Controllers\User\ContactGroupController::class, 'update']);
                Route::delete('/contact-groups', [App\Http\Controllers\User\ContactGroupController::class, 'delete']);

                Route::get('/contact-categories/{uuid?}', [App\Http\Controllers\User\ContactCategoryController::class, 'index']);
                Route::post('/contact-categories', [App\Http\Controllers\User\ContactCategoryController::class, 'store']);
                Route::post('/contact-categories/{uuid}', [App\Http\Controllers\User\ContactCategoryController::class, 'update']);
                Route::delete('/contact-categories', [App\Http\Controllers\User\ContactCategoryController::class, 'delete']);

                Route::get('/campaigns/media-history', [App\Http\Controllers\User\CampaignController::class, 'mediaHistory']);
                // منتقي «جهات اتصال محددة» — قبل /campaigns/{uuid?} وإلّا قُرئ «recipients» uuid حملة.
                Route::get('/campaigns/recipients', [App\Http\Controllers\User\CampaignController::class, 'recipients']);
                Route::get('/campaigns/lumora/options', [App\Http\Controllers\User\CampaignController::class, 'lumoraOptions'])->middleware('throttle:30,1,lumora-audience');
                Route::post('/campaigns/lumora/preview', [App\Http\Controllers\User\CampaignController::class, 'lumoraPreview'])->middleware('throttle:30,1,lumora-audience');
                Route::get('/campaigns/recipients/ids', [App\Http\Controllers\User\CampaignController::class, 'recipientIds']);
                Route::delete('/campaigns/media-history/{uuid}', [App\Http\Controllers\User\CampaignController::class, 'deleteMediaHistory']);
                Route::get('/campaigns/{uuid?}', [App\Http\Controllers\User\CampaignController::class, 'index'])->name('campaigns');
                Route::post('/campaigns', [App\Http\Controllers\User\CampaignController::class, 'store']);
                Route::get('/campaigns/export/{uuid?}', [App\Http\Controllers\User\CampaignController::class, 'export']);
                // إعادة الإرسال محصورة بحملة واحدة. المسار الشامل السابق
                // (/resend-all-failed-campaigns) أُزيل: كان زرّه داخل صفحة حملة
                // بعينها فيوهم أنه يخصّها، بينما يُعيد إرسال فشل كل الحملات.
                Route::post('/campaigns/{uuid}/resend-failed', [App\Http\Controllers\User\CampaignController::class, 'resendFailed'])->name('campaigns.resendFailed');
                Route::delete('/campaigns/{uuid?}', [App\Http\Controllers\User\CampaignController::class, 'delete']);

                // قوالب محفوظة لقنوات بلا موافقة (تيليجرام، البريد). قبل
                // /templates/{uuid?}، والقناة مقيّدة بما له قوالب.
                Route::get('/templates/channel/{channel}', [App\Http\Controllers\User\ChannelTemplateController::class, 'index'])
                    ->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
                Route::get('/templates/channel/{channel}/create', [App\Http\Controllers\User\ChannelTemplateController::class, 'create'])
                    ->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
                Route::post('/templates/channel/{channel}', [App\Http\Controllers\User\ChannelTemplateController::class, 'store'])
                    ->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
                // صور عناصر قالب البريد — قبل /{channel}/{uuid} وإلا التقطها التحديث.
                Route::post('/templates/channel/email/images', [App\Http\Controllers\User\ChannelTemplateController::class, 'uploadImage']);
                Route::get('/templates/channel/{channel}/{uuid}', [App\Http\Controllers\User\ChannelTemplateController::class, 'edit'])
                    ->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
                Route::post('/templates/channel/{channel}/{uuid}', [App\Http\Controllers\User\ChannelTemplateController::class, 'update'])
                    ->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
                Route::delete('/templates/channel/{channel}/{uuid}', [App\Http\Controllers\User\ChannelTemplateController::class, 'destroy'])
                    ->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);

                Route::match(['get', 'post'], '/templates/create', [App\Http\Controllers\User\TemplateController::class, 'create']);
                Route::get('/templates/{uuid?}', [App\Http\Controllers\User\TemplateController::class, 'index']);
                Route::post('/templates', [App\Http\Controllers\User\TemplateController::class, 'store']);
                Route::post('/templates/{uuid}', [App\Http\Controllers\User\TemplateController::class, 'update']);
                Route::delete('/templates/{uuid}', [App\Http\Controllers\User\TemplateController::class, 'delete']);

                Route::get('/automation/basic', [App\Http\Controllers\User\CannedReplyController::class, 'index'])->name('cannedReply');
                Route::get('/automation/basic/create', [App\Http\Controllers\User\CannedReplyController::class, 'create'])->name('cannedReply.create');
                Route::post('/automation/basic', [App\Http\Controllers\User\CannedReplyController::class, 'store'])->name('cannedReply.store');
                Route::get('/automation/basic/{uuid}/edit', [App\Http\Controllers\User\CannedReplyController::class, 'edit'])->name('cannedReply.edit');
                Route::put('/automation/basic/{uuid}', [App\Http\Controllers\User\CannedReplyController::class, 'update'])->name('cannedReply.update');
                Route::delete('/automation/basic/{uuid}', [App\Http\Controllers\User\CannedReplyController::class, 'delete'])->name('cannedReply.destroy');

                // حجز مواعيد الدعم أُزيل: من يريد موعداً يفتح تذكرة. الرابط القديم
                // يعود لصفحة الدعم، ويُعرَّف قبل /support/{uuid?} وإلا فُتحت تذكرة "meetings".
                Route::redirect('/support/meetings', '/support');

                Route::get('/support/{uuid?}', [App\Http\Controllers\User\TicketController::class, 'index'])->name('support');
                Route::post('/support', [App\Http\Controllers\User\TicketController::class, 'store']);
                Route::post('/support/{uuid}/comment', [App\Http\Controllers\User\TicketController::class, 'comment']);
                Route::post('/support/{uuid}/status', [App\Http\Controllers\User\TicketController::class, 'changeStatus']);
                Route::post('/support/{uuid}/priority', [App\Http\Controllers\User\TicketController::class, 'changePriority']);

                Route::match(['get', 'post'], '/messages', [App\Http\Controllers\User\MessageController::class, 'index']);
                Route::match(['get', 'post'], '/message-templates', [App\Http\Controllers\User\TemplateController::class, 'index']);
                Route::match(['get', 'post'], '/instances', [App\Http\Controllers\User\InstanceController::class, 'index']);

                Route::get('/team', [App\Http\Controllers\User\TeamController::class, 'index'])->name('team');
				// ['middleware' => 'check.client.role']
				// dd 'remove middleware check.client.role';
                Route::group([], function () {
                    Route::get('/settings', [App\Http\Controllers\User\SettingController::class, 'index']);
                    Route::post('/settings/leave-organization', [App\Http\Controllers\User\SettingController::class, 'leaveCurrentOrganization']);
                    Route::post('/settings/delete-account', [App\Http\Controllers\User\SettingController::class, 'deleteAccount']);
                    Route::get('/settings/m', [App\Http\Controllers\User\SettingController::class, 'mobileView']);
                    // استهلاك الباقة: الرسائل والحملات شهرياً، والباقي إجمالاً.
                    Route::get('/settings/usage', [App\Http\Controllers\User\SettingController::class, 'usage']);
                    Route::get('/settings/whatsapp', [App\Http\Controllers\User\SettingController::class, 'viewWhatsappSettings']);
                    Route::get('/settings/plugins', [App\Http\Controllers\User\PluginController::class, 'index']);
                    // لامورا: ربط الحساب واختيار الفروع.
                    Route::get('/settings/plugins/lumora', [App\Http\Controllers\User\LumoraSettingsController::class, 'show']);
                    Route::post('/settings/plugins/lumora', [App\Http\Controllers\User\LumoraSettingsController::class, 'save'])->middleware('throttle:10,1,lumora-connect');
                    Route::put('/settings/plugins/lumora/branches', [App\Http\Controllers\User\LumoraSettingsController::class, 'branches'])->middleware('throttle:10,1,lumora-connect');
                    Route::get('/settings/plugins/lumora/automations', [App\Http\Controllers\User\LumoraAutomationController::class, 'index']);
                    Route::middleware('throttle:30,1,lumora-rules')->group(function () {
                        Route::post('/settings/plugins/lumora/automations', [App\Http\Controllers\User\LumoraAutomationController::class, 'store']);
                        Route::put('/settings/plugins/lumora/automations/{uuid}', [App\Http\Controllers\User\LumoraAutomationController::class, 'update']);
                        Route::delete('/settings/plugins/lumora/automations/{uuid}', [App\Http\Controllers\User\LumoraAutomationController::class, 'destroy']);
                    });
                    Route::put('/settings/plugins/lumora/webhook', [App\Http\Controllers\User\LumoraSettingsController::class, 'webhook'])->middleware('throttle:10,1,lumora-connect');
                    Route::delete('/settings/plugins/lumora', [App\Http\Controllers\User\LumoraSettingsController::class, 'destroy']);
                    // سلة: ربط المتجر وقواعد الرسائل.
                    Route::get('/settings/plugins/salla', [App\Http\Controllers\User\SallaSettingsController::class, 'show']);
                    Route::post('/settings/plugins/salla/code', [App\Http\Controllers\User\SallaSettingsController::class, 'code'])->middleware('throttle:10,1,salla-connect');
                    Route::delete('/settings/plugins/salla', [App\Http\Controllers\User\SallaSettingsController::class, 'destroy']);
                    Route::get('/settings/plugins/salla/automations', [App\Http\Controllers\User\SallaAutomationController::class, 'index']);
                    Route::middleware('throttle:30,1,salla-rules')->group(function () {
                        Route::post('/settings/plugins/salla/automations', [App\Http\Controllers\User\SallaAutomationController::class, 'store']);
                        Route::put('/settings/plugins/salla/automations/{uuid}', [App\Http\Controllers\User\SallaAutomationController::class, 'update']);
                        Route::delete('/settings/plugins/salla/automations/{uuid}', [App\Http\Controllers\User\SallaAutomationController::class, 'destroy']);
                    });
                    // قنوات التواصل الأخرى. صفحة مستقلّة عن /settings/whatsapp
                    // عمداً: تلك لها EmbeddedSignup ومسارات Meta الخاصّة بها،
                    // ودمجهما يخلط مسارين مختلفين تماماً في متحكّم واحد.
                    Route::get('/settings/channels', [App\Http\Controllers\User\ChannelAccountController::class, 'index']);
                    Route::post('/settings/channels', [App\Http\Controllers\User\ChannelAccountController::class, 'store']);
                    // تدفّق التفويض. البدء والاختيار داخل المجموعة المحروسة،
                    // أمّا العودة فمسارها أدناه خارجها.
                    //
                    // الترتيب لازم: المسارات الثابتة قبل /{uuid}، وإلّا التقط
                    // ذاك كلمة "select" بوصفها معرّفاً وحذفَ حساباً لا وجود له.
                    Route::get('/settings/channels/connect/{channel}', [App\Http\Controllers\User\ChannelOAuthController::class, 'redirect'])
                        ->name('channels.oauth.redirect');
                    Route::post('/settings/channels/select', [App\Http\Controllers\User\ChannelOAuthController::class, 'select'])
                        ->name('channels.oauth.select');
                    Route::delete('/settings/channels/select', [App\Http\Controllers\User\ChannelOAuthController::class, 'cancelSelection']);
                    Route::delete('/settings/channels/{uuid}', [App\Http\Controllers\User\ChannelAccountController::class, 'destroy']);
                    // بريد التاجر (SMTP) لحملات البريد: صفحة مستقلّة قبل صفحة
                    // القناة العامّة. الحفظ والتجربة يتّصلان بخادم خارجي فيُحدّان.
                    Route::get('/settings/channels/email', [App\Http\Controllers\User\EmailChannelController::class, 'show']);
                    Route::post('/settings/channels/email', [App\Http\Controllers\User\EmailChannelController::class, 'save'])
                        ->middleware('throttle:10,1');
                    Route::post('/settings/channels/email/test', [App\Http\Controllers\User\EmailChannelController::class, 'sendTest'])
                        ->middleware('throttle:5,1');
                    // صفحة إدارة القناة: مقيّدة بالقنوات التي تُربط من هنا، فلا
                    // تلتقط مساراً ثابتاً (email أو غيره) يُعرَّف قبلها.
                    Route::get('/settings/channels/{channel}', [App\Http\Controllers\User\ChannelAccountController::class, 'show'])
                        ->whereIn('channel', \App\Services\Messaging\Channel::connectable());
                    Route::match(['get', 'post'], '/settings/working-hours', [App\Http\Controllers\User\SettingController::class, 'workingHours']);
                    // المحادثة المباشرة: الكود الذي يُلصق في الموقع وإعدادات الـ widget.
                    Route::get('/settings/webchat', [App\Http\Controllers\User\WebChatSettingsController::class, 'show']);
                    Route::post('/settings/webchat', [App\Http\Controllers\User\WebChatSettingsController::class, 'update']);
                    Route::post('/settings/webchat/stop', [App\Http\Controllers\User\WebChatSettingsController::class, 'stop']);
                    Route::post('/settings/webchat/logo', [App\Http\Controllers\User\WebChatSettingsController::class, 'uploadLogo']);
                    Route::delete('/settings/webchat/logo', [App\Http\Controllers\User\WebChatSettingsController::class, 'removeLogo']);
                    Route::post('/settings/webchat/rotate-key', [App\Http\Controllers\User\WebChatSettingsController::class, 'rotateKey']);
                    Route::get('/settings/webchat/preview', [App\Http\Controllers\User\WebChatSettingsController::class, 'preview']);
                    // الأسئلة الشائعة في صفحة الإعدادات (WebChatFaqController).
                    Route::post('/settings/webchat/faqs', [App\Http\Controllers\User\WebChatFaqController::class, 'store']);
                    Route::post('/settings/webchat/faqs/reorder', [App\Http\Controllers\User\WebChatFaqController::class, 'reorder']);
                    Route::post('/settings/webchat/faqs/{id}', [App\Http\Controllers\User\WebChatFaqController::class, 'update'])->whereNumber('id');
                    Route::delete('/settings/webchat/faqs/{id}', [App\Http\Controllers\User\WebChatFaqController::class, 'destroy'])->whereNumber('id');
                    Route::get('/settings/shortcuts', [App\Http\Controllers\User\ShortcutController::class, 'index']);
                    Route::post('/settings/shortcuts', [App\Http\Controllers\User\ShortcutController::class, 'sync']);
                    Route::get('/plugin/download/{name}', [App\Http\Controllers\User\PluginController::class, 'download'])->name('plugin.download');
                    Route::get('/settings/whatsapp/refresh', [App\Http\Controllers\User\SettingController::class, 'refreshWhatsappData']);
                    Route::post('/settings/whatsapp/token', [App\Http\Controllers\User\SettingController::class, 'updateToken']);
                    Route::post('/settings/whatsapp', [App\Http\Controllers\User\SettingController::class, 'storeWhatsappSettings']);
                    Route::post('/settings/whatsapp/business-profile', [App\Http\Controllers\User\SettingController::class, 'whatsappBusinessProfileUpdate']);
                    Route::delete('/settings/whatsapp/business-profile', [App\Http\Controllers\User\SettingController::class, 'deleteWhatsappIntegration']);
                    Route::match(['get', 'post'], '/settings/contacts', [App\Http\Controllers\User\SettingController::class, 'contacts']);
                    Route::match(['get', 'post'], '/settings/tickets', [App\Http\Controllers\User\SettingController::class, 'tickets']);
                    Route::get('/settings/conversations', [App\Http\Controllers\User\IceBreakerController::class, 'index']);
                    Route::post('/settings/conversations/ice-breakers/sync', [App\Http\Controllers\User\IceBreakerController::class, 'sync']);
                    Route::post('/settings/conversations/commands/sync', [App\Http\Controllers\User\IceBreakerController::class, 'syncCommands']);
                    Route::get('/settings/conversations/check-meta', [App\Http\Controllers\User\IceBreakerController::class, 'checkMeta']);
                    Route::match(['get', 'post'], '/settings/automation', [App\Http\Controllers\User\SettingController::class, 'automation']);
                    Route::get('/settings/devices', [App\Http\Controllers\User\SettingController::class, 'devices']);
                    Route::get('/settings/device', [App\Http\Controllers\UserDeviceController::class, 'show']);
                    Route::delete('/settings/device', [App\Http\Controllers\UserDeviceController::class, 'destroy']);

                    // استيراد سجلّ المحادثات من منصّة أخرى. خارج بادئات الموظّف في
                    // RestrictOrganizationAgent، فلا يبلغه إلا المالك والمدير.
                    Route::get('/settings/chat-imports', [App\Http\Controllers\User\ChatImportController::class, 'index']);
                    Route::get('/settings/chat-imports/template', [App\Http\Controllers\User\ChatImportController::class, 'template']);
                    Route::post('/settings/chat-imports/upload/chunk', [App\Http\Controllers\User\ChatImportController::class, 'uploadChunk']);
                    Route::delete('/settings/chat-imports/upload/chunk', [App\Http\Controllers\User\ChatImportController::class, 'discardUpload']);
                    Route::get('/settings/chat-imports/{uuid}/status', [App\Http\Controllers\User\ChatImportController::class, 'status']);
                    Route::get('/settings/chat-imports/{uuid}/errors', [App\Http\Controllers\User\ChatImportController::class, 'errors']);
                    Route::post('/settings/chat-imports/{uuid}/cancel', [App\Http\Controllers\User\ChatImportController::class, 'cancel']);
                    Route::post('/settings/chat-imports/{uuid}/resume', [App\Http\Controllers\User\ChatImportController::class, 'resume']);
                    Route::post('/settings/chat-imports/{uuid}/rollback', [App\Http\Controllers\User\ChatImportController::class, 'rollback']);

                    Route::resource('contact-fields', App\Http\Controllers\User\ContactFieldController::class);
                    Route::post('/contact-fields/update-positions', [App\Http\Controllers\User\ContactFieldController::class, 'updatePositions']);

                    Route::post('/team/invite', [App\Http\Controllers\User\TeamController::class, 'invite'])->name('team.store');
                    Route::put('/team/{uuid}', [App\Http\Controllers\User\TeamController::class, 'update'])->name('team.update');
                    Route::delete('/team/{uuid}', [App\Http\Controllers\User\TeamController::class, 'delete'])->name('team.destroy');
                    Route::post('/team/{uuid}/restore', [App\Http\Controllers\User\TeamController::class, 'restore'])->name('team.restore');

                    Route::get('/developer-tools/access-tokens', [App\Http\Controllers\User\DeveloperController::class, 'index']);
                    Route::post('/developer-tools/access-tokens', [App\Http\Controllers\User\DeveloperController::class, 'store']);
                    Route::delete('/developer-tools/access-tokens/{uuid}', [App\Http\Controllers\User\DeveloperController::class, 'delete']);
                });

                //Route::get('/whatsapp/message', [App\Http\Controllers\User\WhatsappController::class, 'sendMessage']);
                Route::resource('notes', App\Http\Controllers\User\ChatNoteController::class);
            });
        });
    });
});

Route::middleware(['auth:user'])->group(function () {
    Route::post('/admin-exit-organization-preview', [App\Http\Controllers\Admin\OrganizationController::class, 'exitManagerPreview'])
        ->name('admin.exit-organization-preview');
    // نافذة الرسالة الجماعية: خارج فحص الاشتراك، فالمنشأة المنتهية (تُحوَّل
    // إلى الفوترة وتراها هناك) تستطيع إغلاقها.
    Route::post('/platform-announcements/{uuid}/read', [App\Http\Controllers\User\PlatformAnnouncementController::class, 'markRead'])
        ->middleware('throttle:30,1');
});

//Admin Panel Routes
Route::prefix('admin')->middleware(['web', 'auth:admin', 'admin.developer'])->group(function () {
    Route::get('/dashboard', [App\Http\Controllers\Admin\DashboardController::class, 'index']);
    Route::get('/developer-tools', [App\Http\Controllers\Admin\DeveloperToolsController::class, 'index']);
    Route::resource('users', App\Http\Controllers\Admin\UserController::class);
    Route::resource('organizations', App\Http\Controllers\Admin\OrganizationController::class);
    Route::post('organizations/{uuid}/enter-as-manager', [App\Http\Controllers\Admin\OrganizationController::class, 'enterAsManager'])
        ->name('admin.organizations.enter-as-manager');
	Route::post('organizations/{uuid}/toggle',[App\Http\Controllers\Admin\OrganizationController::class,'toggleBanStatus'])->name('organizations.toggleBanStatus');
    // الرسائل الجماعية إلى ملّاك المنشآت. المسارات الثابتة قبل {uuid}.
    Route::get('announcements', [App\Http\Controllers\Admin\PlatformAnnouncementController::class, 'index']);
    Route::get('announcements/create', [App\Http\Controllers\Admin\PlatformAnnouncementController::class, 'create']);
    Route::get('announcements/organizations', [App\Http\Controllers\Admin\PlatformAnnouncementController::class, 'organizations'])->middleware('throttle:120,1');
    Route::post('announcements/preview', [App\Http\Controllers\Admin\PlatformAnnouncementController::class, 'preview'])->middleware('throttle:60,1');
    Route::post('announcements', [App\Http\Controllers\Admin\PlatformAnnouncementController::class, 'store']);
    Route::get('announcements/{uuid}', [App\Http\Controllers\Admin\PlatformAnnouncementController::class, 'show']);
    /*Route::resource('blog/posts', App\Http\Controllers\Admin\BlogController::class);
    Route::resource('blog/categories', App\Http\Controllers\Admin\BlogCategoryController::class);
    Route::resource('blog/authors', App\Http\Controllers\Admin\BlogAuthorController::class);
    Route::resource('blog/tags', App\Http\Controllers\Admin\BlogTagController::class);*/
    Route::resource('tax-rates', App\Http\Controllers\Admin\TaxController::class);
    Route::resource('coupons', App\Http\Controllers\Admin\CouponController::class);
    Route::resource('faqs', App\Http\Controllers\Admin\FaqController::class);
    Route::resource('testimonials', App\Http\Controllers\Admin\TestimonialController::class);
    Route::resource('plans', App\Http\Controllers\Admin\SubscriptionPlanController::class);
    Route::get('plans/{uuid}/check-subscribers', [App\Http\Controllers\Admin\SubscriptionPlanController::class, 'checkSubscribers']);
    Route::post('plans/{uuid}/destroy-with-transfer', [App\Http\Controllers\Admin\SubscriptionPlanController::class, 'destroyWithTransfer']);
    Route::resource('team/users', App\Http\Controllers\Admin\TeamController::class);
    Route::resource('team/roles', App\Http\Controllers\Admin\RoleController::class);
    Route::get('team/roles/{uuid}/check-users', [App\Http\Controllers\Admin\RoleController::class, 'checkUsers']);
    Route::post('team/roles/{uuid}/destroy-with-transfer', [App\Http\Controllers\Admin\RoleController::class, 'destroyWithTransfer']);
    Route::resource('billing', App\Http\Controllers\Admin\BillingController::class);
    Route::resource('addons', App\Http\Controllers\Admin\AddonController::class);
    Route::post('addons/install', [App\Http\Controllers\Admin\AddonController::class, 'install']);
    Route::post('addons/update', [App\Http\Controllers\Admin\AddonController::class, 'update']);
    Route::post('/addons/setup/google-recaptcha', [App\Http\Controllers\Admin\AddonController::class, 'store']);
    Route::post('/addons/setup/google-analytics', [App\Http\Controllers\Admin\AddonController::class, 'store']);
    Route::post('/addons/setup/google-maps', [App\Http\Controllers\Admin\AddonController::class, 'store']);
    Route::post('/addons/setup/google-authenticator', [App\Http\Controllers\Admin\AddonController::class, 'store']);
    Route::post('/addons/setup/lumora', [App\Http\Controllers\Admin\AddonController::class, 'store']);
    Route::post('/addons/setup/salla', [App\Http\Controllers\Admin\AddonController::class, 'store']);
    Route::post('/addons/setup/mobile-app', [App\Http\Controllers\Admin\AddonController::class, 'store']);
    Route::resource('payment-gateways', App\Http\Controllers\Admin\PaymentGatewayController::class)->only(['index', 'show', 'update']);
    Route::get('/languages/{language}/export', [App\Http\Controllers\Admin\LanguageController::class, 'export']);
    Route::post('/languages/{language}/import', [App\Http\Controllers\Admin\LanguageController::class, 'import']);
    Route::get('/languages/{language}/translations', [App\Http\Controllers\Admin\LanguageController::class, 'translations']);
    Route::get('/languages/{language}/default', [App\Http\Controllers\Admin\LanguageController::class, 'setDefault']);
    Route::resource('languages', App\Http\Controllers\Admin\LanguageController::class);
    Route::post('/translations/{languageCode}/{key}', [App\Http\Controllers\Admin\LanguageController::class, 'updateTranslation']);

    /*Route::get('/pages', [App\Http\Controllers\Admin\PageController::class, 'index']);
    Route::get('/users/{uuid}/organizations', [App\Http\Controllers\Admin\CustomerController::class, 'userOrganizations']);
    Route::get('/subscriptions', [App\Http\Controllers\Admin\SubscriptionController::class, 'index']);*/
    Route::get('/payment-logs', [App\Http\Controllers\Admin\PaymentController::class, 'index']);

    Route::get('/support/{uuid?}', [App\Http\Controllers\Admin\TicketController::class, 'index'])->name('tickets');
    Route::post('/support', [App\Http\Controllers\Admin\TicketController::class, 'store']);
    Route::post('/support/{uuid}/comment', [App\Http\Controllers\Admin\TicketController::class, 'comment']);
    Route::post('/support/{uuid}/status', [App\Http\Controllers\Admin\TicketController::class, 'changeStatus']);
    Route::post('/support/{uuid}/priority', [App\Http\Controllers\Admin\TicketController::class, 'changePriority']);
    Route::post('/support/{uuid}/assign', [App\Http\Controllers\Admin\TicketController::class, 'assign']);

    Route::get('/settings', [App\Http\Controllers\Admin\SettingController::class, 'index']);
    Route::match(['get', 'post'], '/settings/general', [App\Http\Controllers\Admin\SettingController::class, 'general']);
    Route::put('/settings', [App\Http\Controllers\Admin\SettingController::class, 'update']);
    Route::get('/settings/smtp', [App\Http\Controllers\Admin\SettingController::class, 'email']);
    Route::get('/settings/broadcast-drivers', [App\Http\Controllers\Admin\SettingController::class, 'broadcast_driver']);
    Route::match(['get', 'post'], '/settings/timezone', [App\Http\Controllers\Admin\SettingController::class, 'timezone']);
    Route::get('/settings/email-templates', [App\Http\Controllers\Admin\EmailTemplateController::class, 'index']);
    Route::get('/settings/email-template/{id}', [App\Http\Controllers\Admin\EmailTemplateController::class, 'show']);
    Route::put('/settings/email-template/{id}', [App\Http\Controllers\Admin\EmailTemplateController::class, 'update']);
    Route::get('/settings/pages', [App\Http\Controllers\Admin\PagesController::class, 'index']);
    Route::post('/settings/pages', [App\Http\Controllers\Admin\PagesController::class, 'store']);
    Route::get('/settings/page/{id}', [App\Http\Controllers\Admin\PagesController::class, 'show']);
    Route::put('/settings/page/{id}', [App\Http\Controllers\Admin\PagesController::class, 'update']);
    Route::delete('/settings/page/{id}', [App\Http\Controllers\Admin\PagesController::class, 'delete']);
    Route::match(['get', 'post'], '/settings/billing', [App\Http\Controllers\Admin\SettingController::class, 'billing']);
    Route::get('/settings/storage', [App\Http\Controllers\Admin\SettingController::class, 'storage']);
    Route::get('/settings/socials', [App\Http\Controllers\Admin\SettingController::class, 'socials']);
    Route::get('/settings/subscription', [App\Http\Controllers\Admin\SettingController::class, 'subscription']);

    Route::get('/updates', [App\Http\Controllers\Admin\UpdateController::class, 'index']);
    Route::get('/updates/check', [App\Http\Controllers\Admin\UpdateController::class, 'checkUpdate']);
    Route::post('/update', [App\Http\Controllers\Admin\UpdateController::class, 'update']);

    Route::get('/user-logs/notifications', [App\Http\Controllers\Admin\NotificationController::class, 'index']);
    Route::get('/user-logs/emails', [App\Http\Controllers\Admin\EmailLogController::class, 'index']);
});

Route::get('/docs/api', function () {

    return view('scalar-docs');
});
// Route::get('/test', function () {
// 	App\Models\User::withTrashed()->where('email', 'mahmoudsalah37@gmail.com')->first()->restore();
// 	return 'done';
// });
	