<?php

use App\Http\Middleware\AuthenticateBearerToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::get('/translations/{locale}', function ($locale) {
    if (Str::startsWith($locale, 'php_')) {
        return response()->json(['error' => 'Invalid locale'], 400);
    }

    $path = base_path("lang/{$locale}.json");
    
    if (!File::exists($path)) {
        return response()->json(['error' => 'Translation file not found'], 404);
    }

    return response()->json(json_decode(File::get($path), true));
});


Route::middleware([AuthenticateBearerToken::class])->group(function () {
    Route::get('/contacts', [App\Http\Controllers\ApiController::class, 'listContacts']);
    Route::post('/contacts', [App\Http\Controllers\ApiController::class, 'storeContact']);
    Route::put('/contacts/{uuid}', [App\Http\Controllers\ApiController::class, 'updateContact']);
    Route::delete('/contacts/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyContact']);
	
	Route::middleware(['ExcludeRouteFromDocs'])->group(function () {
		Route::post('/send', [App\Http\Controllers\ApiController::class, 'sendMessage'])->middleware(['message.limit:bearer', 'channel.plan:bearer']);
    Route::post('/send/template', [App\Http\Controllers\ApiController::class, 'sendTemplateMessage'])->middleware(['message.limit:bearer', 'channel.plan:bearer']);
    Route::post('/send/media', [App\Http\Controllers\ApiController::class, 'sendMediaMessage'])->middleware(['message.limit:bearer', 'channel.plan:bearer']);
    Route::post('/campaigns', [App\Http\Controllers\ApiController::class, 'storeCampaign']);
    

    Route::get('/contact-groups', [App\Http\Controllers\ApiController::class, 'listContactGroups']);
    Route::post('/contact-groups', [App\Http\Controllers\ApiController::class, 'storeContactGroup']);
    Route::put('/contact-groups/{uuid}', [App\Http\Controllers\ApiController::class, 'storeContactGroup']);
    Route::delete('/contact-groups/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyContactGroup']);

    Route::get('/contact-categories', [App\Http\Controllers\ApiController::class, 'listContactCategories']);
    Route::post('/contact-categories', [App\Http\Controllers\ApiController::class, 'storeContactCategory']);
    Route::put('/contact-categories/{uuid}', [App\Http\Controllers\ApiController::class, 'storeContactCategory']);
    Route::delete('/contact-categories/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyContactCategory']);

    Route::get('/canned-replies', [App\Http\Controllers\ApiController::class, 'listCannedReplies']);
    Route::post('/canned-replies', [App\Http\Controllers\ApiController::class, 'storeCannedReply']);
    Route::put('/canned-replies/{uuid}', [App\Http\Controllers\ApiController::class, 'storeCannedReply']);
    Route::delete('/canned-replies/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyCannedReply']);

    Route::get('/templates', [App\Http\Controllers\ApiController::class, 'listTemplates']);
    Route::get('/verify', [App\Http\Controllers\ApiController::class, 'verifyApiKey']);
	
	});
    
});

Route::prefix('v1')->group(function () {
	
	Route::post('/verification/send', [App\Http\Controllers\VerificationController::class, 'requestCode'])->middleware('throttle:6,1');
	Route::post('/verification/confirm', [App\Http\Controllers\VerificationController::class, 'confirmCode'])->middleware('throttle:10,1');


// Public routes (no authentication required)
Route::prefix('auth')->group(function () {
    Route::post('login', [App\Http\Controllers\AuthController::class, 'login']);
    Route::post('tfa/verify', [App\Http\Controllers\AuthController::class, 'tfaVerify']);
});

// Protected routes (require authentication via Sanctum)

Route::middleware(['auth:sanctum'])->prefix('auth')->group(function () {
    Route::post('logout', [App\Http\Controllers\AuthController::class, 'logout']);
    Route::post('set-current-organization', [App\Http\Controllers\AuthController::class, 'setCurrentOrganization']);
    Route::post('leave-current-organization', [App\Http\Controllers\AuthController::class, 'leaveCurrentOrganization']);
    Route::post('delete-account', [App\Http\Controllers\AuthController::class, 'deleteAccount']);
});

Route::middleware(['auth:sanctum','has.mobile.app','check.active.organization','check.has.selected.organization'])->group(function () {
	Route::get('/contacts', [App\Http\Controllers\ApiController::class, 'listContacts']);
    Route::post('/contacts', [App\Http\Controllers\ApiController::class, 'storeContact']);
    Route::put('/contacts/{uuid}', [App\Http\Controllers\ApiController::class, 'updateContact']);
	Route::get('/contacts/{id}', [App\Http\Controllers\ApiController::class, 'getContactDetail']);
    Route::delete('/contacts/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyContact']);
    // الاشتراك في العروض: MOBILE_CONTACT_MARKETING.md
    Route::put('/contacts/{contact}/marketing', [App\Http\Controllers\Api\MobileContactMarketingController::class, 'update']);
	
	
	Route::get('/contact-groups', [App\Http\Controllers\ApiController::class, 'listContactGroups']);
    Route::post('/contact-groups', [App\Http\Controllers\ApiController::class, 'storeContactGroup']);
    Route::put('/contact-groups/{uuid}', [App\Http\Controllers\ApiController::class, 'storeContactGroup']);
    Route::delete('/contact-groups/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyContactGroup']);

	Route::get('/contact-categories', [App\Http\Controllers\ApiController::class, 'listContactCategories']);
	Route::post('/contact-categories', [App\Http\Controllers\ApiController::class, 'storeContactCategory']);
	Route::put('/contact-categories/{uuid}', [App\Http\Controllers\ApiController::class, 'storeContactCategory']);
	Route::delete('/contact-categories/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyContactCategory']);
	
	// Route::get('contacts/{uuid}/add-to-group', [App\Http\Controllers\ApiController::class, 'addToGroup']);
	// Route::get('contacts/{uuid}/remove-from-group', [App\Http\Controllers\ApiController::class, 'removeFromGroup']);

	
	Route::post('/send-msg', [App\Http\Controllers\ApiController::class, 'sendMsg'])->middleware(['message.limit:mobile', 'channel.plan:mobile']);
    // نقطة الملفات المستقلّة معطّلة عمداً: /send-msg يقبل الملف والملفات
    // والنصّ معاً، ونقطتان لغرض واحد تتفرّقان عند أول تعديل. المعالج نفسه
    // باقٍ ويُستدعى من sendMsg.
    // Route::post('/send-media', [App\Http\Controllers\ApiController::class, 'sendFileMessage']);
    // الملف الكبير على قطع: الوكيل الأمامي يقطع أي طلب تجاوز ١٢٥ ثانية، فطلبٌ
    // واحد بملفٍ كبير على شبكة جوال يموت دائماً بلا رسالة. نظيرة مسار الويب
    // /chats/upload/chunk، والمنشأة من التوكن لا من الجلسة.
    Route::post('/chats/upload/chunk', [App\Http\Controllers\Api\ChunkedUploadController::class, 'store'])->middleware(['message.limit:mobile', 'channel.plan:mobile']);
    Route::delete('/chats/upload/chunk', [App\Http\Controllers\Api\ChunkedUploadController::class, 'destroy']);
    // «منع ردّين في الوقت نفسه»: التطبيق يحجز المحادثة ما دام الموظف يكتب.
    // انظر MOBILE_CONVERSATION_OWNERSHIP.md.
    Route::post('/chats/{contact}/reply-lock', [App\Http\Controllers\Api\MobileReplyLockController::class, 'store'])->middleware('throttle:120,1,reply-lock');
    Route::delete('/chats/{contact}/reply-lock', [App\Http\Controllers\Api\MobileReplyLockController::class, 'destroy'])->middleware('throttle:120,1,reply-lock');
    Route::get('/list-templates', [App\Http\Controllers\ApiController::class, 'listTemplates']);
    Route::post('/send-template', [App\Http\Controllers\ApiController::class, 'sendTemplateMessageByUUID'])->middleware(['message.limit:mobile', 'channel.plan:mobile']);
	Route::post('/send-auth-template', [App\Http\Controllers\ApiController::class, 'sendAuthTemplate'])->middleware(['message.limit:mobile', 'channel.plan:mobile']);
	// Route::get('/list-chat-contacts', [App\Http\Controllers\ApiController::class, 'listChatContacts']); // removed because it is not used in the mobile app
	// Route::get('/list-messages-for-contact/{uuid}', [App\Http\Controllers\ApiController::class, 'listChatContactsForContact']);
	Route::get('/list-messages-from-uuid-to-end', [App\Http\Controllers\ApiController::class, 'listChatMessagesFromUuidToEnd']);
	// نفس البيانات بلا تكرار جهة الاتصال في كل رسالة. v1 باقٍ حتى ينتقل التطبيق.
	Route::get('/list-messages-from-uuid-to-end-v2', [App\Http\Controllers\ApiController::class, 'listChatMessagesFromUuidToEndV2']);
	Route::delete('/delete-chat-for-contact/{uuid}', [App\Http\Controllers\ApiController::class, 'deleteChatForContact']);
	// Route::get('/media/signed-url', [App\Http\Controllers\ApiController::class, 'getSignedMediaUrl']);
	Route::post('/toggle-ticket-status/{id}', [App\Http\Controllers\ApiController::class, 'toggleTicketStatus']);
	Route::post('assign-ticket',[App\Http\Controllers\ApiController::class, 'assignContactToUserThroughTicket']);
	Route::post('mark-as-read',[App\Http\Controllers\ApiController::class, 'markAsRead']);
	
	Route::post('/request-location', [App\Http\Controllers\ApiController::class, 'requestLocation'])->middleware(['message.limit:mobile', 'channel.plan:mobile']);
	Route::post('/send-location', [App\Http\Controllers\ApiController::class, 'sendLocation'])->middleware(['message.limit:mobile', 'channel.plan:mobile']);
	Route::get('/organization-location', [App\Http\Controllers\ApiController::class, 'organizationLocation']);
	Route::post('/performance/heartbeat', [App\Http\Controllers\ApiController::class, 'performanceHeartbeat']);
	Route::post('/performance/offline', [App\Http\Controllers\ApiController::class, 'performanceOffline']);
	Route::get('/performance/status', [App\Http\Controllers\Api\MobileReportController::class, 'agentPresence']);
	Route::get('/list-teams', [App\Http\Controllers\ApiController::class, 'listTeamMembers']);

	/*
	|--------------------------------------------------------------------------
	| نقاط التطبيق: التقارير والتذاكر والملف الشخصي والإعدادات والأتمتة
	|--------------------------------------------------------------------------
	| ما كان يفعله المستخدم في الويب وحده. المنشأة تأتي من التوكن لا من
	| الجلسة، ومسارات الـ API بلا جلسة أصلاً.
	*/

	// التقارير — للمالك والمدير
	Route::get('/reports/agent-performance', [App\Http\Controllers\Api\MobileReportController::class, 'agentPerformance']);
	Route::get('/reports/ratings', [App\Http\Controllers\Api\MobileReportController::class, 'ratings']);
	Route::delete('/reports/ratings/{uuid}', [App\Http\Controllers\Api\MobileReportController::class, 'deleteRating']);
	Route::get('/reports/activity-log', [App\Http\Controllers\Api\MobileReportController::class, 'activityLog']);

	// تذاكر الدعم — التغيير والإسناد لهما نقطتاهما أدناه منذ إصدار سابق
	Route::get('/tickets', [App\Http\Controllers\Api\MobileTicketController::class, 'index']);
	Route::get('/tickets/summary', [App\Http\Controllers\Api\MobileTicketController::class, 'summary']);

	// الملف الشخصي
	Route::get('/profile', [App\Http\Controllers\Api\MobileProfileController::class, 'show']);
	Route::put('/profile', [App\Http\Controllers\Api\MobileProfileController::class, 'update']);
	Route::put('/profile/password', [App\Http\Controllers\Api\MobileProfileController::class, 'updatePassword']);

	// الإعدادات العامّة وأوقات العمل
	Route::get('/settings/general', [App\Http\Controllers\Api\MobileSettingController::class, 'general']);
	Route::post('/settings/general', [App\Http\Controllers\Api\MobileSettingController::class, 'updateGeneral']);
	Route::get('/settings/working-hours', [App\Http\Controllers\Api\MobileSettingController::class, 'workingHours']);
	Route::post('/settings/working-hours', [App\Http\Controllers\Api\MobileSettingController::class, 'updateWorkingHours']);
	// رسالة «كل الموظفين مشغولون» — تقابل كارتها في إعدادات التذاكر على الويب
	Route::get('/settings/busy-notice', [App\Http\Controllers\Api\MobileSettingController::class, 'busyNotice']);
	Route::post('/settings/busy-notice', [App\Http\Controllers\Api\MobileSettingController::class, 'updateBusyNotice']);

	// متغيّرات الرسائل — تقابل «اختر متغيّر» في الويب
	Route::get('/settings/placeholders', [App\Http\Controllers\Api\MobileSettingController::class, 'placeholders']);
	// استهلاك الباقة — للمالك والمدير كالويب.
	Route::get('/settings/usage', [App\Http\Controllers\Api\MobileSettingController::class, 'usage']);

	// تذاكر الدعم — طلبٌ يفتحه صاحب الحساب لفريق الدعم عندنا.
	// غير /tickets أعلاه: تلك حالة محادثات العملاء.
	Route::get('/support-tickets', [App\Http\Controllers\Api\MobileSupportTicketController::class, 'index']);
	Route::post('/support-tickets', [App\Http\Controllers\Api\MobileSupportTicketController::class, 'store']);
	// المحادثة المباشرة مع الدعم: رابط موقّع يفتحه التطبيق في WebView. قبل {uuid}.
	Route::get('/support-tickets/live-chat', [App\Http\Controllers\Api\MobileSupportTicketController::class, 'liveChat']);
	Route::get('/support-tickets/{uuid}', [App\Http\Controllers\Api\MobileSupportTicketController::class, 'show']);
	Route::post('/support-tickets/{uuid}/comment', [App\Http\Controllers\Api\MobileSupportTicketController::class, 'comment']);
	Route::post('/support-tickets/{uuid}/status', [App\Http\Controllers\Api\MobileSupportTicketController::class, 'changeStatus']);
	Route::post('/support-tickets/{uuid}/priority', [App\Http\Controllers\Api\MobileSupportTicketController::class, 'changePriority']);

	// الأتمتة الأساسية (الردود الجاهزة)
	Route::get('/automation/basic', [App\Http\Controllers\Api\MobileAutomationController::class, 'index']);
	Route::post('/automation/basic', [App\Http\Controllers\Api\MobileAutomationController::class, 'store']);
	Route::get('/automation/basic/{uuid}', [App\Http\Controllers\Api\MobileAutomationController::class, 'show']);
	Route::put('/automation/basic/{uuid}', [App\Http\Controllers\Api\MobileAutomationController::class, 'update']);
	Route::delete('/automation/basic/{uuid}', [App\Http\Controllers\Api\MobileAutomationController::class, 'destroy']);

	// الحملات — كالويب: لكل أعضاء المنشأة. المسارات الثابتة قبل {uuid}.
	Route::get('/campaigns', [App\Http\Controllers\Api\MobileCampaignController::class, 'index']);
	Route::get('/campaigns/options', [App\Http\Controllers\Api\MobileCampaignController::class, 'options']);
	Route::get('/campaigns/templates/{uuid}', [App\Http\Controllers\Api\MobileCampaignController::class, 'template']);
	Route::get('/campaigns/media-history', [App\Http\Controllers\Api\MobileCampaignController::class, 'mediaHistory']);
	Route::get('/campaigns/recipients', [App\Http\Controllers\Api\MobileCampaignController::class, 'recipients']);
	Route::get('/campaigns/recipients/ids', [App\Http\Controllers\Api\MobileCampaignController::class, 'recipientIds']);
	Route::delete('/campaigns/media-history/{uuid}', [App\Http\Controllers\Api\MobileCampaignController::class, 'destroyMediaHistory']);
	Route::post('/campaigns', [App\Http\Controllers\Api\MobileCampaignController::class, 'store']);
	Route::get('/campaigns/{uuid}', [App\Http\Controllers\Api\MobileCampaignController::class, 'show']);
	Route::get('/campaigns/{uuid}/logs', [App\Http\Controllers\Api\MobileCampaignController::class, 'logs']);
	Route::post('/campaigns/{uuid}/resend-failed', [App\Http\Controllers\Api\MobileCampaignController::class, 'resendFailed']);
	Route::delete('/campaigns/{uuid}', [App\Http\Controllers\Api\MobileCampaignController::class, 'destroy']);

	// قوالب تيليجرام والبريد المحفوظة — كالويب: لكل أعضاء المنشأة. صور البريد
	// قبل {channel}/{uuid} وإلا التقطها التعديل.
	Route::get('/channel-templates/{channel}', [App\Http\Controllers\Api\MobileChannelTemplateController::class, 'index'])
		->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
	Route::post('/channel-templates/email/images', [App\Http\Controllers\Api\MobileChannelTemplateController::class, 'uploadImage']);
	Route::post('/channel-templates/{channel}', [App\Http\Controllers\Api\MobileChannelTemplateController::class, 'store'])
		->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
	Route::get('/channel-templates/{channel}/{uuid}', [App\Http\Controllers\Api\MobileChannelTemplateController::class, 'show'])
		->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
	Route::post('/channel-templates/{channel}/{uuid}', [App\Http\Controllers\Api\MobileChannelTemplateController::class, 'update'])
		->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);
	Route::delete('/channel-templates/{channel}/{uuid}', [App\Http\Controllers\Api\MobileChannelTemplateController::class, 'destroy'])
		->whereIn('channel', \App\Models\ChannelTemplate::CHANNELS);

	// الفريق — للمالك والمدير. قبول الدعوة يبقى من رابط البريد في المتصفّح.
	Route::get('/team', [App\Http\Controllers\Api\MobileTeamController::class, 'index']);
	Route::post('/team/invite', [App\Http\Controllers\Api\MobileTeamController::class, 'invite']);
	Route::post('/team/invites/{id}/resend', [App\Http\Controllers\Api\MobileTeamController::class, 'resendInvite'])->whereNumber('id');
	Route::delete('/team/invites/{id}', [App\Http\Controllers\Api\MobileTeamController::class, 'cancelInvite'])->whereNumber('id');
	Route::put('/team/{uuid}', [App\Http\Controllers\Api\MobileTeamController::class, 'update']);
	Route::delete('/team/{uuid}', [App\Http\Controllers\Api\MobileTeamController::class, 'destroy']);
	Route::post('/team/{uuid}/restore', [App\Http\Controllers\Api\MobileTeamController::class, 'restore']);

	// ادعُ صديقاً — رابط الإحالة ومن سجّل به. لكل الأدوار.
	Route::get('/referral', [App\Http\Controllers\Api\MobileReferralController::class, 'show']);
	Route::get('/referral/referrals', [App\Http\Controllers\Api\MobileReferralController::class, 'referrals']);

	// القنوات — قنوات المحادثة المربوطة وقدراتها لكل الأدوار (فلتر المحادثات).
	Route::get('/channels', [App\Http\Controllers\Api\MobileChannelController::class, 'catalog']);

	// إعدادات القنوات — للمالك والمدير. المسارات الثابتة قبل {uuid}.
	// انظر MOBILE_CHANNELS_IMPLEMENTATION.md.
	Route::get('/settings/channels', [App\Http\Controllers\Api\MobileChannelController::class, 'index']);
	Route::post('/settings/channels', [App\Http\Controllers\Api\MobileChannelController::class, 'connect'])->middleware('throttle:10,1');
	Route::get('/settings/channels/email', [App\Http\Controllers\Api\MobileEmailChannelController::class, 'show']);
	Route::post('/settings/channels/email', [App\Http\Controllers\Api\MobileEmailChannelController::class, 'save'])->middleware('throttle:10,1');
	Route::post('/settings/channels/email/test', [App\Http\Controllers\Api\MobileEmailChannelController::class, 'test'])->middleware('throttle:5,1');
	Route::delete('/settings/channels/whatsapp', [App\Http\Controllers\Api\MobileChannelController::class, 'disconnectWhatsapp']);
	Route::delete('/settings/channels/{uuid}', [App\Http\Controllers\Api\MobileChannelController::class, 'disconnect']);

	// المحادثة المباشرة — الإضافة في الباقة، والمالك والمدير.
	Route::get('/settings/webchat', [App\Http\Controllers\Api\MobileWebChatController::class, 'show']);
	Route::post('/settings/webchat', [App\Http\Controllers\Api\MobileWebChatController::class, 'update']);
	Route::post('/settings/webchat/stop', [App\Http\Controllers\Api\MobileWebChatController::class, 'stop']);
	Route::post('/settings/webchat/logo', [App\Http\Controllers\Api\MobileWebChatController::class, 'uploadLogo']);
	Route::delete('/settings/webchat/logo', [App\Http\Controllers\Api\MobileWebChatController::class, 'removeLogo']);
	Route::post('/settings/webchat/rotate-key', [App\Http\Controllers\Api\MobileWebChatController::class, 'rotateKey']);
	Route::post('/settings/webchat/faqs', [App\Http\Controllers\Api\MobileWebChatController::class, 'faqStore']);
	Route::post('/settings/webchat/faqs/reorder', [App\Http\Controllers\Api\MobileWebChatController::class, 'faqReorder']);
	Route::post('/settings/webchat/faqs/{id}', [App\Http\Controllers\Api\MobileWebChatController::class, 'faqUpdate'])->whereNumber('id');
	Route::delete('/settings/webchat/faqs/{id}', [App\Http\Controllers\Api\MobileWebChatController::class, 'faqDestroy'])->whereNumber('id');

	// إعداد البثّ: يسأله التطبيق عند كل فتح فيتبع تبديل المزوّد بلا إصدار جديد.
	Route::get('/broadcast-config', [App\Http\Controllers\Api\BroadcastConfigController::class, 'show']);

	Route::get('/shortcuts/available', [App\Http\Controllers\ApiController::class, 'listShortcutsAvailable']);
	Route::get('/shortcuts', [App\Http\Controllers\ApiController::class, 'listShortcuts']);
	Route::post('/shortcuts', [App\Http\Controllers\ApiController::class, 'storeShortcut']);
	Route::put('/shortcuts/{uuid}', [App\Http\Controllers\ApiController::class, 'updateShortcut']);
	Route::delete('/shortcuts/{uuid}', [App\Http\Controllers\ApiController::class, 'destroyShortcut']);

	
});

});

Route::middleware(['auth:sanctum'])->group(function () {
    Route::get('/user/device', [App\Http\Controllers\UserDeviceController::class, 'show']);
    Route::delete('/user/device', [App\Http\Controllers\UserDeviceController::class, 'destroy']);
});

Route::middleware(['auth:sanctum', 'check.active.organization', 'check.has.selected.organization'])->prefix('payments/myfatoorah')->group(function () {
    Route::post('/init', [App\Http\Controllers\Api\MyFatoorahPaymentController::class, 'initialize']);
    Route::get('/status/{paymentId}', [App\Http\Controllers\Api\MyFatoorahPaymentController::class, 'status']);
});

// يوقّع بسرّ مزوّد المنشأة صاحبة القناة (Pusher أو Reverb).
Route::post('/broadcasting/auth', App\Http\Controllers\BroadcastAuthController::class)
    ->middleware('auth:sanctum')->name('api.broadcasting.auth');
