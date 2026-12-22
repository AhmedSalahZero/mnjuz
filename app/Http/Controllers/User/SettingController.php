<?php

namespace App\Http\Controllers\User;

use App\Helpers\CustomHelper;
use App\Http\Controllers\Controller as BaseController;
use App\Http\Requests\StoreWhatsappProfile;
use App\Http\Requests\StoreWhatsappSettings;
use App\Models\Addon;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\Team;
use App\Models\Template;
use App\Services\Chat\AgentsBusyNotice;
use App\Services\ContactFieldService;
use App\Services\Messaging\Channel;
use App\Services\Messaging\ChannelSettingsResult;
use App\Services\OrganizationContextService;
use App\Services\Subscription\PlanChannels;
use App\Services\UserAccountDeletionService;
use App\Services\WhatsappService;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Validator;
use App\Services\ActivityLogger;
use App\Services\CampaignSendPace;
use App\Services\ContactPlaceholderService;

class SettingController extends BaseController
{
	private ContactFieldService $contactFieldService;
    public function __construct(ContactFieldService $contactFieldService)
    {
        $this->contactFieldService = $contactFieldService;
    }

    public function index(Request $request, $display = null){
        if ($request->isMethod('get')) {
            $organizationId = $this->webCurrentOrganizationId();
            $data['title'] = __('Settings');
            $data['settings'] = Organization::where('id', $organizationId)->first();
            $data['timezones'] = config('formats.timezones');
			$messageTemplates = Template::where('organization_id', $organizationId)
            ->where('deleted_at', null)
            ->where('status', 'APPROVED')
            ->select(['uuid as value', 'name as label'])
            ->get()->toArray();
			$data['templates'] = $messageTemplates;
			// قالب التحقّق يستعمل نموذج الحملة: حقول جهة الاتصال في «ديناميكي».
			$data['contactFieldOptions'] = \App\Services\TemplateDynamicFields::customFields((int) $organizationId);
		
            $data['countries'] = config('formats.countries');
            $data['sounds'] = config('sounds');
            $data['modules'] = Addon::get();
            $contactModel = new Contact;
            $data['contactGroups'] = $contactModel->getAllContactGroups($organizationId);
            $data['campaignSendPace'] = $this->campaignSendPace($data['settings']);
            $data = array_merge($data, $this->leaveOrganizationInertiaProps($organizationId));
            return Inertia::render('User/Settings/General', $data);
        }
    }

    /** استهلاك الباقة: الرسائل والحملات في شهر الاشتراك الحالي، والباقي إجمالاً. */
    public function usage(Request $request)
    {
        return Inertia::render('User/Settings/Usage', [
            'title' => __('Plan usage'),
            'usage' => \App\Services\Subscription\PlanUsage::summary((int) $this->webCurrentOrganizationId()),
            'modules' => Addon::get(),
        ]);
    }

    public function mobileView(Request $request){
        $data['title'] = __('Settings');
        $data['settings'] = Organization::where('id', session()->get('current_organization'))->first();
        return Inertia::render('User/Settings/Main', $data);
    }

    public function viewGeneralSettings(Request $request){
        $contactModel = new Contact;
        $organizationId = $this->webCurrentOrganizationId();
        $data['title'] = __('Settings');
        $data['settings'] = Organization::where('id', $organizationId)->first();
        $data['modules'] = Addon::get();
        $data['contactGroups'] = $contactModel->getAllContactGroups($organizationId);
        $data['campaignSendPace'] = $this->campaignSendPace($data['settings']);
        $data = array_merge($data, $this->leaveOrganizationInertiaProps($organizationId));

        return Inertia::render('User/Settings/General', $data);
    }

    /**
     * «المدة بين كل 10 جهات اتصال» بقيمتها الافتراضية من الخادم، فلا تكرّرها الصفحة.
     *
     * @return array{minutes: int, group_size: int, max_minutes: int}
     */
    private function campaignSendPace(?Organization $organization): array
    {
        return CampaignSendPace::settings(json_decode((string) $organization?->metadata, true) ?: []);
    }

    public function leaveCurrentOrganization(Request $request, OrganizationContextService $organizationContext)
    {
        if ($demo = $this->abortIfDemo()) {
            return $demo;
        }

        $user = auth()->user();
        $organizationId = $this->webCurrentOrganizationId();

        $detach = $organizationContext->detachMembership($user, $organizationId);
        if (!$detach['ok']) {
            return back()->with('status', [
                'type' => 'error',
                'message' => $detach['message'],
            ]);
        }

        $user->refresh();
        $organizationContext->ensureValid($user, OrganizationContextService::PLATFORM_WEB);

        if ($user->fresh()->canNotAccessDashboard()) {
            Auth::guard('user')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('status', [
                'type' => 'success',
                'message' => __('You have left the organization and been signed out.'),
            ]);
        }

        return redirect()->route('user.organization.index')->with('status', [
            'type' => 'success',
            'message' => __('You have left this organization.'),
        ]);
    }

    public function deleteAccount(Request $request, UserAccountDeletionService $userAccountDeletionService)
    {
        if ($demo = $this->abortIfDemo()) {
            return $demo;
        }

        $user = auth()->user();
        if (!$user) {
            abort(403);
        }

        $result = $userAccountDeletionService->softDeleteDashboardUser($user);
        if (!$result['ok']) {
            return back()->with('status', [
                'type' => 'error',
                'message' => $result['message'],
            ]);
        }

        Auth::guard('user')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', [
            'type' => 'success',
            'message' => __('Your account has been deleted.'),
        ]);
    }

    public function viewWhatsappSettings(Request $request){
        $settings = Setting::whereIn('key', ['is_embedded_signup_active', 'whatsapp_client_id', 'whatsapp_config_id'])
            ->pluck('value', 'key');

        $data = [
            'embeddedSignupActive' => CustomHelper::isModuleEnabled('Embedded Signup'),
            'graphAPIVersion' => config('graph.api_version'),
            'appId' => $settings->get('whatsapp_client_id', null),
            'configId' => $settings->get('whatsapp_config_id', null),
            'settings' => Organization::where('id', session()->get('current_organization'))->first(),
            'modules' => Addon::get(),
            'title' => __('Settings'),
            // false: الباقة لا تشمل واتساب، فالصفحة تعرض الترقية والفصل بدل الربط.
            'available' => PlanChannels::allows((int) session()->get('current_organization'), Channel::WHATSAPP),
        ];

        return Inertia::render('User/Settings/Whatsapp', $data);
    }

    /** الباقة لا تشمل واتساب: لا ربط ولا توكن جديد. تحديث بيانات المربوط يبقى. */
    private function abortIfWhatsappNotInPlan()
    {
        $refusal = ChannelSettingsResult::planRefusal((int) session()->get('current_organization'), Channel::WHATSAPP);

        return $refusal ? back()->with('status', $refusal->toFlash()) : null;
    }

    public function storeWhatsappSettings(StoreWhatsappSettings $request) {
        if ($response = $this->abortIfWhatsappNotInPlan()) {
            return $response;
        }

        $embeddedSignupActive = Setting::where('key', 'is_embedded_signup_active')->value('value');
        $setWebhookUrl = $embeddedSignupActive == 1 ? true : false;

        // لا نُسجّل قيم الإعدادات نفسها: access_token سرّ لا يجوز أن يستقرّ
        // في سجلّ يُعرض ويُصدَّر. نُسجّل واقعة التعديل ومن قام بها فقط.
        ActivityLogger::log(ActivityLogger::SETTINGS_UPDATED, null, 'settings', null, ['section' => 'whatsapp']);

        return $this->saveWhatsappSettings(
            $request->access_token,
            $request->app_id,
            $request->phone_number_id,
            $request->waba_id,
            $setWebhookUrl
        );
    }

    public function updateToken(Request $request) {
        if ($response = $this->abortIfDemo()) {
            return $response;
        }

        if ($response = $this->abortIfWhatsappNotInPlan()) {
            return $response;
        }

        $organizationId = session()->get('current_organization');
        $config = Organization::findOrFail($organizationId)->metadata;
        $config = $config ? json_decode($config, true) : [];

        return $this->saveWhatsappSettings(
            $request->access_token,
            $config['whatsapp']['app_id'] ?? null,
            $config['whatsapp']['phone_number_id'] ?? null,
            $config['whatsapp']['waba_id'] ?? null
        );
    }
    
    public function refreshWhatsappData() {
        $organizationId = session()->get('current_organization');
        $config = Organization::findOrFail($organizationId)->metadata;
        $config = $config ? json_decode($config, true) : [];

        if($config['whatsapp']['is_embedded_signup'] && $config['whatsapp']['is_embedded_signup'] == 1){
            if (class_exists(\Modules\EmbeddedSignup\Services\MetaService::class)) {
                $embeddedSetup = new \Modules\EmbeddedSignup\Services\MetaService();
                $embeddedSetup->overrideWabaCallbackUrl($organizationId);
            }
        }
    
        return $this->saveWhatsappSettings(
            $config['whatsapp']['access_token'] ?? null,
            $config['whatsapp']['app_id'] ?? null,
            $config['whatsapp']['phone_number_id'] ?? null,
            $config['whatsapp']['waba_id'] ?? null
        );
    }

    public function contacts(Request $request){
        if ($request->isMethod('get')) {
            $contactFieldService = new ContactFieldService(session()->get('current_organization'));
            $settings = Organization::where('id', session()->get('current_organization'))->first();

            return Inertia::render('User/Settings/Contact', [
                'title' => __('Settings'),
                'filters' => $request->all(),
                'rows' => $contactFieldService->get($request),
                'settings' => $settings,
                'modules' => Addon::get(),
            ]);
        } else if($request->isMethod('post')) {
            $currentOrganizationId = session()->get('current_organization');
            $organizationConfig = Organization::where('id', $currentOrganizationId)->first();
    
            $metadataArray = $organizationConfig->metadata ? json_decode($organizationConfig->metadata, true) : [];

            $metadataArray['contacts']['location'] = $request->location;

            $updatedMetadataJson = json_encode($metadataArray);

            $organizationConfig->metadata = $updatedMetadataJson;
            $organizationConfig->save();

            return back()->with(
                'status', [
                    'type' => 'success', 
                    'message' => __('Settings updated successfully')
                ]
            );
        }
    }

    /**
     * كارت «كل الموظفين مشغولون» في Ticket.vue. الرسالة كما حُفظت (فارغة إن لم
     * يكتب التاجر شيئاً)، والنص الافتراضي وحده يُعرض placeholder: لو مُلئت به
     * الخانة لحُفظ نصّاً للتاجر مع أول حفظ للصفحة.
     *
     * @return array{active: bool, message: string, default_message: string, max_open: int, max_open_limit: int, window_minutes: int}
     */
    private function busyNoticeProps(?Organization $organization): array
    {
        $settings = AgentsBusyNotice::settings(json_decode((string) $organization?->metadata, true) ?: []);

        return [
            'active' => $settings['active'],
            'message' => $settings['message'],
            'default_message' => AgentsBusyNotice::DEFAULT_MESSAGE,
            'max_open' => $settings['max_open'],
            'max_open_limit' => AgentsBusyNotice::MAX_OPEN_LIMIT,
            'window_minutes' => AgentsBusyNotice::ACTIVE_WINDOW_MINUTES,
        ];
    }

    public function tickets(Request $request){
        if ($request->isMethod('get')) {
            $contactFieldService = new ContactFieldService(session()->get('current_organization'));
            $settings = Organization::where('id', session()->get('current_organization'))->first();

            return Inertia::render('User/Settings/Ticket', [
                'title' => __('Settings'),
                'filters' => $request->all(),
                'rows' => $contactFieldService->get($request),
                'settings' => $settings,
                'modules' => Addon::get(),
                'ratingSurvey' => \App\Services\ConversationRatingService::settings((int) session()->get('current_organization')),
                'ratingButtonLabelMax' => \App\Services\ConversationRatingService::BUTTON_LABEL_MAX,
                'ratingLinkValidDays' => \App\Models\ConversationRating::LINK_VALID_DAYS,
                'ratingMaxCooldownDays' => \App\Services\ConversationRatingService::MAX_COOLDOWN_DAYS,
                'markReadAfterAutoReply' => \App\Services\Chat\ChatReadService::autoReplyMarksRead(
                    json_decode((string) ($settings?->metadata ?? ''), true)
                ),
                'alwaysWideComposer' => (bool) $settings?->getAlwaysWideChatComposer(),
                'busyNotice' => $this->busyNoticeProps($settings),
                'claimOnReply' => (json_decode((string) ($settings?->metadata ?? ''), true)['tickets']['claim_on_reply'] ?? false) === true,
                'replyLock' => \App\Services\Chat\ReplyLock::enabledFor($settings),
                'replyLockSeconds' => \App\Services\Chat\ReplyLock::TTL_SECONDS,
            ]);
        } else if($request->isMethod('post')) {
            // حقول «كل الموظفين مشغولون» وحدها؛ صفحة قديمة لا ترسلها فلا تُفحص.
            $busyNotice = $request->validate([
                'busy_notice_active' => 'sometimes|boolean',
                'busy_notice_message' => 'sometimes|nullable|string|max:' . AgentsBusyNotice::MESSAGE_MAX_LENGTH,
                'busy_notice_max_open' => 'sometimes|integer|min:1|max:' . AgentsBusyNotice::MAX_OPEN_LIMIT,
                'claim_on_reply' => 'sometimes|boolean',
                'reply_lock' => 'sometimes|boolean',
            ]);
            unset($busyNotice['claim_on_reply'], $busyNotice['reply_lock']);

            $currentOrganizationId = session()->get('current_organization');
            $organizationConfig = Organization::where('id', $currentOrganizationId)->first();
    
            $metadataArray = $organizationConfig->metadata ? json_decode($organizationConfig->metadata, true) : [];

            $metadataArray['tickets']['active'] = $request->active;
            $metadataArray['tickets']['assignment_mode'] = in_array($request->assignment_mode, ['manual', 'auto', 'shared', 'round_robin'], true)
                ? $request->assignment_mode
                : ($request->auto_assignment ? 'auto' : 'manual');
            $metadataArray['tickets']['auto_assignment'] = in_array($metadataArray['tickets']['assignment_mode'], ['auto', 'round_robin'], true);
            $metadataArray['tickets']['reassign_reopened_chats'] = $request->reassign_reopened_chats;
            $metadataArray['tickets']['allow_agents_to_view_all_chats'] = $request->allow_agents_to_view_all_chats;
            $metadataArray['tickets']['encrypt_contacts_for_agents'] = $request->encrypt_contacts_for_agents;

            // استبيان رضا العميل بعد إغلاق المحادثة
            $metadataArray['ratings']['active'] = (bool) $request->input('rating_survey_active');
            $ratingMessage = trim((string) $request->input('rating_survey_message'));
            $metadataArray['ratings']['message'] = $ratingMessage !== ''
                ? $ratingMessage
                : \App\Services\ConversationRatingService::DEFAULT_MESSAGE;
            $metadataArray['ratings']['button_label'] = \App\Services\ConversationRatingService::normalizeButtonLabel(
                $request->input('rating_survey_button_label')
            );
            $metadataArray['ratings']['cooldown_days'] = \App\Services\ConversationRatingService::normalizeCooldown(
                $request->input('rating_survey_cooldown_days')
            );

            // هل يعلّم الردّ الآلي المحادثة مقروءة؟ صفحة فُتحت قبل إضافة الخيار لا
            // ترسله، فيبقى المحفوظ كما هو بدل أن يعود للافتراضي.
            if ($request->has('mark_read_after_auto_reply')) {
                $metadataArray['automation']['mark_read_after_auto_reply'] = $request->boolean('mark_read_after_auto_reply');
            }

            // صندوق الكتابة الكبير دائماً. بنفس الحذر: لا يُكتب إلا إن أُرسل.
            if ($request->has('always_wide_composer')) {
                $metadataArray['chat']['always_wide_composer'] = $request->boolean('always_wide_composer');
            }

            // «أول من يرد يستلم المحادثة»: طلبه تاجر واحد فيبقى مطفأً لمن لم
            // يفعّله. الصفحة ترسل الحقل مع كل حفظ، فلا يُكتب المفتاح حتى يُفعَّل
            // أوّل مرّة، وصفحة قديمة لا ترسله لا تمحو المحفوظ.
            if ($request->has('claim_on_reply')
                && (array_key_exists('claim_on_reply', $metadataArray['tickets'] ?? []) || $request->boolean('claim_on_reply'))) {
                $metadataArray['tickets']['claim_on_reply'] = $request->boolean('claim_on_reply');
            }

            // «منع ردّين في الوقت نفسه»: بالحذر نفسه، وفي chat لا tickets لأنه
            // يعمل في كل الأوضاع والتذاكر مطفأة أيضاً.
            if ($request->has('reply_lock')
                && (array_key_exists('reply_lock', $metadataArray['chat'] ?? []) || $request->boolean('reply_lock'))) {
                $metadataArray['chat']['reply_lock'] = $request->boolean('reply_lock');
            }

            // رسالة «كل الموظفين مشغولون»: يُكتب ما أُرسل وحده، كالخيارين أعلاه.
            // والصفحة ترسل حقولها مع كل مفتاح، فمنشأة لم تفعّلها قطّ لا يُكتب لها
            // شيء: وجود الإعداد يجعل تقرير الأداء يقرأ metadata الرسائل الآلية.
            $busyNoticeExists = is_array($metadataArray['tickets']['busy_notice'] ?? null);
            if ($busyNoticeExists || !empty($busyNotice['busy_notice_active'])) {
                $busyNoticeChanges = [];
                foreach ($busyNotice as $field => $value) {
                    $busyNoticeChanges[substr($field, strlen('busy_notice_'))] = $value;
                }
                $metadataArray = AgentsBusyNotice::applyChanges($metadataArray, $busyNoticeChanges);
            }

            $updatedMetadataJson = json_encode($metadataArray);

            $organizationConfig->metadata = $updatedMetadataJson;
            $organizationConfig->save();

            // إبطال كاش إعدادات المنظمة فورًا حتى تُطبَّق إعدادات التذاكر الجديدة
            // على التعيين التلقائي بدون انتظار انتهاء صلاحية الكاش (30 دقيقة).
            \Illuminate\Support\Facades\Cache::forget("org_settings_{$currentOrganizationId}");
            /*return back()->with(
                'status', [
                    'type' => 'success', 
                    'message' => __('Settings updated successfully')
                ]
            );*/
        }
    }

    public function automation(Request $request){
        if ($request->isMethod('get')) {
            $settings = Organization::where('id', session()->get('current_organization'))->first();

            return Inertia::render('User/Settings/Automation', [
                'title' => __('Settings'),
                'settings' => $settings,
                'modules' => Addon::get(),
            ]);
        } else if($request->isMethod('post')) {
            $currentOrganizationId = session()->get('current_organization');
            $organizationConfig = Organization::where('id', $currentOrganizationId)->first();
    
            $metadataArray = $organizationConfig->metadata ? json_decode($organizationConfig->metadata, true) : [];
            $metadataArray['automation']['response_sequence'] = $request->response_sequence;

            $updatedMetadataJson = json_encode($metadataArray);
            $organizationConfig->metadata = $updatedMetadataJson;
            $organizationConfig->save();

            /*return back()->with(
                'status', [
                    'type' => 'success', 
                    'message' => __('Settings updated successfully')
                ]
            );*/
        }
    }

    public function devices(Request $request)
    {
        return Inertia::render('User/Settings/Devices', [
            'title' => __('Settings'),
            'modules' => Addon::get(),
        ]);
    }

    public function whatsappBusinessProfileUpdate(StoreWhatsappProfile $request){
        if ($response = $this->abortIfDemo()) {
            return $response;
        }

        $organizationId = session()->get('current_organization');
        $config = Organization::where('id', $organizationId)->first()->metadata;
        $config = $config ? json_decode($config, true) : [];

        if(isset($config['whatsapp'])){
            $accessToken = $config['whatsapp']['access_token'] ?? null;
            $apiVersion = config('graph.api_version');
            $appId = $config['whatsapp']['app_id'] ?? null;
            $phoneNumberId = $config['whatsapp']['phone_number_id'] ?? null;
            $wabaId = $config['whatsapp']['waba_id'] ?? null;

            $whatsappService = new WhatsappService($accessToken, $apiVersion, $appId, $phoneNumberId, $wabaId, $organizationId);
            
            $response = $whatsappService->updateBusinessProfile($request);

            if($response->success === true){
                return back()->with(
                    'status', [
                        'type' => 'success', 
                        'message' => __('Your whatsapp business profile has been changed successfully!')
                    ]
                );
            } else {
                return back()->with(
                    'status', [
                        'type' => 'error', 
                        'message' => __('Something went wrong! Your business profile could not be updated!')
                    ]
                );
            }
        }

        return back()->with(
            'status', [
                'type' => 'error', 
                'message' => __('Setup your whatsapp integration first!')
            ]
        );
    }

    public function deleteWhatsappIntegration(Request $request){
        if ($response = $this->abortIfDemo()) {
            return $response;
        }

        // الفصل نفسه في ChannelAccountConnector — التطبيق يمرّ منه كذلك.
        $result = app(\App\Services\Messaging\ChannelAccountConnector::class)
            ->disconnectWhatsapp((int) session()->get('current_organization'));

        return back()->with('status', $result->toFlash());
    }

    private function saveWhatsappSettings($accessToken, $appId, $phoneNumberId, $wabaId, $subscribeToWebhook = false) {
        $organizationId = session()->get('current_organization');
        $apiVersion = config('graph.api_version');

        // The access token is no longer sent to the browser, so a blank submission
        // means "keep the currently stored token" instead of erasing it.
        if (blank($accessToken)) {
            $existingOrg = Organization::where('id', $organizationId)->first();
            $existingMeta = $existingOrg && $existingOrg->metadata ? json_decode($existingOrg->metadata, true) : [];
            $accessToken = $existingMeta['whatsapp']['access_token'] ?? $accessToken;
        }
    
        $whatsappService = new WhatsappService($accessToken, $apiVersion, $appId, $phoneNumberId, $wabaId, $organizationId);

        $phoneNumberResponse = $whatsappService->getPhoneNumberId($accessToken, $wabaId);
        
        if(!$phoneNumberResponse->success){
            return back()->with(
                'status', [
                    'type' => 'error', 
                    'message' => $phoneNumberResponse->data->error->message
                ]
            );
        }

        //Get Phone Number Status
        $phoneNumberStatusResponse = $whatsappService->getPhoneNumberStatus($accessToken, $phoneNumberResponse->data->id); 
        
        if(!$phoneNumberStatusResponse->success){
            return back()->with(
                'status', [
                    'type' => 'error', 
                    'message' => $phoneNumberStatusResponse->data->error->message
                ]
            );
        }

        //Get Account Review Status
        $accountReviewStatusResponse = $whatsappService->getAccountReviewStatus($accessToken, $wabaId);
        
        if(!$accountReviewStatusResponse->success){
            return back()->with(
                'status', [
                    'type' => 'error', 
                    'message' => $accountReviewStatusResponse->data->error->message
                ]
            );
        }

        //Get business profile
        $businessProfileResponse = $whatsappService->getBusinessProfile($accessToken, $phoneNumberResponse->data->id);  
        
        if(!$businessProfileResponse->success){
            return back()->with(
                'status', [
                    'type' => 'error', 
                    'message' => $businessProfileResponse->data->error->message
                ]
            );
        }

        $organizationConfig = Organization::where('id', $organizationId)->first();
        
        $metadataArray = $organizationConfig->metadata ? json_decode($organizationConfig->metadata, true) : [];
        $metadataArray['whatsapp']['is_embedded_signup'] = $metadataArray['whatsapp']['is_embedded_signup'] ?? 0;
        $metadataArray['whatsapp']['access_token'] = $accessToken;
        $metadataArray['whatsapp']['app_id'] = $appId;
        $metadataArray['whatsapp']['waba_id'] = $wabaId;
        $metadataArray['whatsapp']['phone_number_id'] = $phoneNumberResponse->data->id;
        $metadataArray['whatsapp']['display_phone_number'] = $phoneNumberResponse->data->display_phone_number;
        $metadataArray['whatsapp']['verified_name'] = $phoneNumberResponse->data->verified_name;
        $metadataArray['whatsapp']['quality_rating'] = isset($phoneNumberResponse->data->quality_rating) ? $phoneNumberResponse->data->quality_rating : NULL;
        $metadataArray['whatsapp']['name_status'] = $phoneNumberResponse->data->name_status;
        $metadataArray['whatsapp']['messaging_limit_tier'] = $phoneNumberResponse->data->messaging_limit_tier ?? NULL;
        $metadataArray['whatsapp']['max_daily_conversation_per_phone'] = NULL;
        $metadataArray['whatsapp']['max_phone_numbers_per_business'] = NULL;
        $metadataArray['whatsapp']['number_status'] = $phoneNumberStatusResponse->data->status;
        $metadataArray['whatsapp']['code_verification_status'] = $phoneNumberStatusResponse->data->code_verification_status;
        $metadataArray['whatsapp']['business_verification'] = '';
        $metadataArray['whatsapp']['account_review_status'] = $accountReviewStatusResponse->data->account_review_status;
        $metadataArray['whatsapp']['business_profile']['about'] = $businessProfileResponse->data->about ?? NULL;
        $metadataArray['whatsapp']['business_profile']['address'] = $businessProfileResponse->data->address ?? NULL;
        $metadataArray['whatsapp']['business_profile']['description'] = $businessProfileResponse->data->description ?? NULL;
        $metadataArray['whatsapp']['business_profile']['industry'] = $businessProfileResponse->data->vertical ?? NULL;
        $metadataArray['whatsapp']['business_profile']['email'] = $businessProfileResponse->data->email ?? NULL;

        $updatedMetadataJson = json_encode($metadataArray);
        $organizationConfig->metadata = $updatedMetadataJson;

        if($organizationConfig->save()){
            $whatsappService->syncTemplates($accessToken, $wabaId);

            return back()->with(
                'status', [
                    'type' => 'success', 
                    'message' => __('Whatsapp settings updated successfully')
                ]
            );
        } else {
            return back()->with(
                'status', [
                    'type' => 'error', 
                    'message' => __('Something went wrong. Refresh the page and try again')
                ]
            );
        }
    }

    public function workingHours(Request $request)
    {
        $organizationId = (int) session()->get('current_organization');
        if (!CustomHelper::isModuleEnabled('Working Hours', $organizationId)) {
            abort(403);
        }

        if ($request->isMethod('get')) {
            $settings = Organization::where('id', $organizationId)->firstOrFail();
            $metadata = $settings->metadata ? json_decode($settings->metadata, true) : [];
            $slots = $metadata['working_hours'] ?? [];
            if (!is_array($slots)) {
                $slots = [];
            }

            $outsideMessage = $metadata['working_hours_outside_message'] ?? '';
            if (!is_string($outsideMessage)) {
                $outsideMessage = '';
            }

            return Inertia::render('User/Settings/WorkingHours', [
                'title' => __('Settings'),
                'modules' => Addon::get(),
                'working_hours' => array_values($slots),
                'working_hours_outside_message' => $outsideMessage,
                'placeholders' => $this->replyMessagePlaceholdersForOrganization($organizationId),
            ]);
        }

        if ($response = $this->abortIfDemo()) {
            return $response;
        }

        $validated = $request->validate([
            'slots' => 'nullable|array|max:64',
            'slots.*.day' => 'required|integer|between:0,6',
            'slots.*.open' => 'required|regex:/^\d{2}:\d{2}$/',
            'slots.*.close' => 'required|regex:/^\d{2}:\d{2}$/',
            'working_hours_outside_message' => 'nullable|string|max:4096',
        ]);

        foreach ($validated['slots'] ?? [] as $slot) {
            if (strcmp($slot['open'], $slot['close']) >= 0) {
                return back()->with('status', [
                    'type' => 'error',
                    'message' => __('Each working hours row must have an end time after the start time.'),
                ]);
            }
        }

        $normalizedSlots = array_map(function (array $slot) {
            return [
                'day' => (int) $slot['day'],
                'open' => substr($slot['open'], 0, 5),
                'close' => substr($slot['close'], 0, 5),
            ];
        }, $validated['slots'] ?? []);

        $organizationConfig = Organization::where('id', $organizationId)->firstOrFail();
        $metadataArray = $organizationConfig->metadata ? json_decode($organizationConfig->metadata, true) : [];
        $metadataArray['working_hours'] = $normalizedSlots;
        $metadataArray['working_hours_outside_message'] = $validated['working_hours_outside_message'] ?? '';

        $organizationConfig->metadata = json_encode($metadataArray);
        $organizationConfig->save();

        return back()->with('status', [
            'type' => 'success',
            'message' => __('Settings updated successfully'),
        ]);
    }

    protected function abortIfDemo(){
        $organizationId = session()->get('current_organization');

        if (app()->environment('demo') && $organizationId == 1) {
            return back()->with(
                'status', [
                    'type' => 'error', 
                    'message' => __('You cannot perform this action using the demo account. To test this feature, please create your own account.')
                ]
            );
        }

        return null;
    }

    /**
     * Placeholder options for working-hours outbound text: built-ins + org contact fields.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function replyMessagePlaceholdersForOrganization(int $organizationId): array
    {
        return ContactPlaceholderService::optionsForOrganization($organizationId);
    }

    /**
     * Prefer session (legacy) then DB column so settings stay consistent if the
     * session key is missing while current_web_organization_id is valid.
     */
    private function webCurrentOrganizationId(): int
    {
        $fromSession = (int) session()->get('current_organization', 0);
        if ($fromSession > 0) {
            return $fromSession;
        }

        $user = auth()->user();
        if ($user && ($user->role ?? null) === 'user') {
            return (int) ($user->current_web_organization_id ?? 0);
        }

        return 0;
    }

    /**
     * @return array{leaveOrganizationSectionVisible: bool, canDetachFromCurrentOrganization: bool}
     */
    private function leaveOrganizationInertiaProps(int $organizationId): array
    {
        if ($organizationId <= 0 || ! auth()->check()) {
            return [
                'leaveOrganizationSectionVisible' => false,
                'canDetachFromCurrentOrganization' => false,
            ];
        }

        $team = Team::query()
            ->where('user_id', auth()->id())
            ->where('organization_id', $organizationId)
            ->first();

        $user = auth()->user();
        $ownsAnyOrganization = $user
            ? Team::query()
                ->where('user_id', $user->id)
                ->where('role', 'owner')
                ->exists()
            : false;

        return [
            'leaveOrganizationSectionVisible' => $team !== null,
            'canDetachFromCurrentOrganization' => $team !== null && $team->role !== 'owner',
            'canDeleteAccount' => $user && ($user->role ?? null) === 'user' && !$ownsAnyOrganization,
        ];
    }
}
