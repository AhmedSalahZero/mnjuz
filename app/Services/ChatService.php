<?php

namespace App\Services;

use App\Events\ContactChatDeletedEvent;
use App\Helpers\CustomHelper;
use App\Helpers\DateTimeHelper;
use App\Helpers\MessagingWindowHelper;
use App\Http\Resources\ContactListResource;
use App\Jobs\SendMediaJob;
use App\Models\Chat;
use App\Models\ChatLog;
use App\Models\ChatMedia;
use App\Models\ChatNote;
use App\Models\ChatTicket;
use App\Models\ChatTicketLog;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\ContactGroup;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\Broadcasting\BroadcastProvider;
use App\Services\Carousel\CarouselDefinition;
use App\Services\Carousel\CarouselSendMetadata;
use App\Services\Carousel\CarouselSendRules;
use App\Models\Team;
use App\Models\Template;
use App\Models\User;
use App\Services\Chat\ChatReadService;
use App\Services\Chat\ConversationOwnership;
use App\Services\Chat\ReplyGuard;
use App\Services\Chat\ReplyLock;
use App\Services\Chat\ReplyRefusal;
use App\Services\ImageCompressionService;
use App\Services\Messaging\Channel;
use App\Services\Messaging\ChannelManager;
use App\Services\Messaging\OutboundMedia;
use App\Services\Messaging\OutboundMessageRecorder;
use App\Services\Subscription\PlanChannels;
use App\Services\SubscriptionService;
use App\Services\TemplateHeaderMedia;
use App\Services\WhatsappService;
use App\Support\OrganizationRole;
use App\Traits\TemplateTrait;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use App\Services\ActivityLogger;

class ChatService
{
    use TemplateTrait;

    private WhatsappService $whatsappService;
    private $organizationId;

    public function __construct($organizationId)
    {
        $this->organizationId = $organizationId;
       
    }

    private function initializeWhatsappService()
    {
    
        $config = Organization::where('id', $this->organizationId)->first()->metadata;
        $config = $config ? json_decode($config, true) : [];

        $accessToken = $config['whatsapp']['access_token'] ?? null;
        $apiVersion = config('graph.api_version');
        $appId = $config['whatsapp']['app_id'] ?? null;
        $phoneNumberId = $config['whatsapp']['phone_number_id'] ?? null;
        $wabaId = $config['whatsapp']['waba_id'] ?? null;

        $this->whatsappService = new WhatsappService($accessToken, $apiVersion, $appId, $phoneNumberId, $wabaId, $this->organizationId);
    }

    /* ───────────────────────── طبقة القنوات ───────────────────────── */

    private function channels(): ChannelManager
    {
        return app(ChannelManager::class);
    }

    private function replyGuard(): ReplyGuard
    {
        return app(ReplyGuard::class);
    }

    private function isWhatsappContact(Contact $contact): bool
    {
        return ($contact->channel ?? Channel::DEFAULT) === Channel::WHATSAPP;
    }

    /**
     * اسم جهة الاتصال في السجلّات.
     *
     * كان الارتداد إلى الرقم وحده، وجهات الاتصال على القنوات الأخرى بلا
     * رقم — فيظهر سطر السجلّ فارغاً. المعرّف الخارجي آخر ما نرتدّ إليه.
     */
    private function contactLabel(Contact $contact): string
    {
        $name = trim(($contact->first_name ?? '') . ' ' . ($contact->last_name ?? ''));

        return $name !== ''
            ? $name
            : ($contact->phone ?: (string) $contact->channel_identifier);
    }

    /**
     * التحقّق من أن القناة تدعم ميزةً قبل استعمالها.
     *
     * نمنع الطلب من أصله بدل أن نُرسل وننتظر رفض المنصّة: خطؤها يصل بعد
     * رحلة شبكة وبرسالة غامضة، وهذا يصل فوراً بنصّ يفهمه الموظّف.
     *
     * @return \Illuminate\Http\JsonResponse|null  ردّ الرفض، أو null إن كانت مدعومة
     */
    private function guardCapability(Contact $contact, string $feature, string $label)
    {
        $capabilities = $this->channels()->capabilities($contact->channel ?? Channel::DEFAULT);

        if ($capabilities->{$feature}) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => __(':feature is not available on :channel.', [
                'feature' => $label,
                'channel' => Channel::label($contact->channel ?? Channel::DEFAULT),
            ]),
        ], 422);
    }

    /**
     * إرسال رسالة على قناة غير واتساب.
     *
     * الفرق الجوهري عن مسار واتساب: لا تهيئة خاصّة بـ Meta. الملف يُخزَّن
     * ليصير له رابط عام، والمنصّة تُنزّله بنفسها — وهو ما تفعله تيليجرام
     * وميتا. تيك توك وحدها ترفع الملف، ويتكفّل سائقها بذلك.
     */
    private function sendOnChannel(object $request, Contact $contact)
    {
        if (!PlanChannels::allowsContact($contact)) {
            return PlanChannels::refusal($contact->channel);
        }

        BroadcastProvider::apply();

        $channel = $contact->channel;
        $driver = $this->channels()->driver($channel);
        $account = $this->channels()->accountForContact($contact);

        if (!$account) {
            return response()->json([
                'success' => false,
                'message' => $this->channels()->connectionError((int) $this->organizationId, $channel),
            ], 422);
        }

        if (!$driver->canAddress($contact)) {
            return response()->json([
                'success' => false,
                'message' => __('This contact has no :channel identifier.', [
                    'channel' => Channel::label($channel),
                ]),
            ], 422);
        }

        $userId = auth()->id();
        $messageUuid = $request->messageUUID ?? null;
        $tempMessageId = Request()->get('tempMessageId');

        // مرفقات متعدّدة: الواجهة ترسل files[] دائماً (الاختيار واللصق والسحب)،
        // والجوال كذلك. كانت هذه الدالّة تقرأ file وحده فيضيع الملف صامتاً.
        if (method_exists($request, 'hasFile') && $request->hasFile('files')) {
            return $this->sendMediaBatchOnChannel($request, $contact, $userId);
        }

        $file = $request->file('file');

        if ($file) {
            $type = (string) $request->type;

            return $this->sendMediaOnChannel($contact, $file, $type, $this->resolveMediaCaption($request, $type), [
                'user_id' => $userId,
                'message_uuid' => $messageUuid,
                'temp_message_id' => $tempMessageId,
            ]);
        }

        $body = trim((string) ($request->message ?? ''));

        if ($body === '') {
            return response()->json([
                'success' => false,
                'message' => __('Message cannot be empty.'),
            ], 422);
        }

        $result = $driver->sendText($account, $contact, $body);

        if (!$result->success) {
            return response()->json([
                'success' => false,
                'message' => $result->errorMessage,
            ], 422);
        }

        app(OutboundMessageRecorder::class)->recordText(
            $contact,
            $result->providerMessageId,
            ['type' => 'text', 'text' => ['body' => $body]],
            [
                'user_id' => $userId,
                'message_uuid' => $messageUuid,
                'temp_message_id' => $tempMessageId,
                'status' => $result->status,
                'channel' => $channel,
            ]
        );

        app(OutboundMessageRecorder::class)
            ->fireSentWebhook((int) $this->organizationId, $result->toLegacyObject());

        return $result->toLegacyObject();
    }

    /**
     * عدّة ملفات بترتيب اختيارها. التعليق للأول وحده كما في واتساب، وفشل
     * ملفٍ لا يُسقط البقية.
     */
    private function sendMediaBatchOnChannel(object $request, Contact $contact, ?int $userId)
    {
        $files = $request->file('files');
        $files = is_array($files) ? array_values($files) : [$files];
        $types = array_values((array) $request->input('types', []));
        $tempMessageIds = array_values((array) $request->input('tempMessageIds', []));
        $messageUuids = array_values((array) ($request->input('msg_uuid') ?? []));

        if (count($tempMessageIds) !== count($files)) {
            return response()->json([
                'success' => false,
                'message' => __('Something went wrong. Refresh the page and try again'),
            ], 422);
        }

        $sent = 0;
        $failed = [];

        foreach ($files as $index => $file) {
            $type = (string) ($types[$index] ?? 'document');
            $caption = $index === 0 ? $this->resolveMediaCaption($request, $type) : null;

            $response = $this->sendMediaOnChannel($contact, $file, $type, $caption, [
                'user_id' => $userId,
                'message_uuid' => $messageUuids[$index] ?? null,
                'temp_message_id' => $tempMessageIds[$index] ?? null,
            ]);

            if ($response instanceof \Illuminate\Http\JsonResponse) {
                $failed[] = [
                    'tempMessageId' => $tempMessageIds[$index] ?? null,
                    'message' => $response->getData(true)['message'] ?? __('Message could not be sent.'),
                ];

                continue;
            }

            $sent++;
        }

        if ($sent === 0) {
            return response()->json([
                'success' => false,
                'message' => $failed[0]['message'] ?? __('Message could not be sent.'),
                'failed' => $failed,
            ], 422);
        }

        return response()->json(['success' => true, 'queued' => $sent, 'failed' => $failed]);
    }

    /**
     * ملف اكتمل رفعه على قطع، لجهة على قناة غير واتساب: يُرسل الآن بنفس
     * مسار الرفع العادي، لا بـ SendMediaJob (ذاك لواتساب وحده).
     */
    public function sendStoredFileOnChannel(Contact $contact, string $absolutePath, string $fileName, string $type, ?string $caption, array $options)
    {
        $this->assertConversationAccess($contact);

        // رفعٌ طويل اكتمل بعد أن أُقفلت القناة.
        if (!PlanChannels::allowsContact($contact)) {
            return PlanChannels::refusal($contact->channel);
        }

        BroadcastProvider::apply();

        // الحارسان نفساهما في sendOnChannel: بلا حساب كان sendMediaOnChannel
        // يُمرّر null إلى السائق فينهار بدل رسالة يفهمها الموظّف.
        if (!$this->channels()->accountForContact($contact)) {
            return response()->json([
                'success' => false,
                'message' => $this->channels()->connectionError((int) $this->organizationId, (string) $contact->channel)
                    ?? __('Message could not be sent.'),
            ], 422);
        }

        if (!$this->channels()->driver((string) $contact->channel)->canAddress($contact)) {
            return response()->json([
                'success' => false,
                'message' => __('This contact has no :channel identifier.', [
                    'channel' => Channel::label((string) $contact->channel),
                ]),
            ], 422);
        }

        $file = new \Illuminate\Http\UploadedFile($absolutePath, $fileName, null, null, true);
        $caption = $this->resolveMediaCaption((object) ['caption' => $caption], $type);

        return $this->sendMediaOnChannel($contact, $file, $type, $caption, $options);
    }

    /** رفع ملف وإرساله على قناة غير واتساب. */
    private function sendMediaOnChannel(Contact $contact, $file, string $type, ?string $caption, array $options)
    {
        $channel = $contact->channel;
        $driver = $this->channels()->driver($channel);
        $account = $this->channels()->accountForContact($contact);
        $capabilities = $driver->capabilities();

        if (!$capabilities->supportsMedia($type)) {
            return response()->json([
                'success' => false,
                'message' => __(':feature is not available on :channel.', [
                    'feature' => __(':type attachments', ['type' => $type]),
                    'channel' => Channel::label($channel),
                ]),
            ], 422);
        }

        $limit = $capabilities->mediaLimit($type);

        if ($limit !== null && $file->getSize() > $limit) {
            return response()->json([
                'success' => false,
                'message' => __('This file is larger than :channel allows (:limit MB).', [
                    'channel' => Channel::label($channel),
                    'limit' => round($limit / 1024 / 1024, 1),
                ]),
            ], 422);
        }

        $fileName = $file->getClientOriginalName();
        $stored = $this->storeOutboundFile($file, $fileName);

        if (!$stored) {
            return response()->json([
                'success' => false,
                'message' => __('The file could not be stored.'),
            ], 500);
        }

        $media = new OutboundMedia(
            type: $type,
            url: $stored['url'],
            path: $file->getRealPath(),
            fileName: $fileName,
            mimeType: $file->getMimeType(),
            size: (int) $file->getSize(),
            // القناة التي لا تقبل تعليقاً مع المرفق يُرسله سائقها رسالةً
            // تالية — لا نُسقطه هنا.
            caption: $caption,
        );

        $result = $driver->sendMedia($account, $contact, $media);

        if (!$result->success) {
            return response()->json([
                'success' => false,
                'message' => $result->errorMessage,
            ], 422);
        }

        app(OutboundMessageRecorder::class)->recordMedia(
            $contact,
            $result->providerMessageId,
            [
                'type' => $type,
                $type => array_filter(
                    ['caption' => $capabilities->mediaCaption ? $caption : null, 'filename' => $type === 'document' ? $fileName : null],
                    static fn ($v) => $v !== null && $v !== ''
                ),
            ],
            [
                'name' => $fileName,
                'path' => $stored['url'],
                'location' => $stored['location'],
                'type' => $file->getMimeType(),
                'size' => (int) $file->getSize(),
            ],
            $options + ['status' => $result->status, 'channel' => $channel]
        );

        app(OutboundMessageRecorder::class)
            ->fireSentWebhook((int) $this->organizationId, $result->toLegacyObject());

        return $result->toLegacyObject();
    }

    /**
     * تخزين ملف صادر ليصير له رابط عام تصل إليه المنصّة.
     *
     * نفس إعداد storage_system ونفس المجلّدات التي يستعملها مسار واتساب،
     * فالنسخ الاحتياطي وسياسات الحذف تنطبق على الاثنين بلا استثناء.
     *
     * @return array{url: string, location: string}|null
     */
    private function storeOutboundFile($file, string $fileName): ?array
    {
        $contents = file_get_contents($file->getRealPath());
        $storage = Setting::where('key', 'storage_system')->first()?->value;
        $safeName = uniqid() . '_' . sanitize_filename_for_storage($fileName);

        if ($storage === 'local') {
            // put بمحتوى نصّي يُرجع true لا المسار — كان الرابط يصير /media/1.
            $path = 'public/' . $safeName;

            if (!Storage::disk('local')->put($path, $contents)) {
                return null;
            }

            return [
                'url' => rtrim(config('app.url'), '/') . '/media/' . ltrim($path, '/'),
                'location' => 'local',
            ];
        }

        if ($storage === 'aws') {
            $s3Path = 'uploads/media/sent/' . $this->organizationId . '/' . $safeName;
            Storage::disk('s3')->put($s3Path, $contents, [
                'ContentType' => $file->getMimeType() ?: 'application/octet-stream',
            ]);

            return [
                'url' => Storage::disk('s3')->url($s3Path),
                'location' => 'amazon',
            ];
        }

        return null;
    }

    /**
     * هل يرى المستخدم هذه المحادثة؟ الموظف (agent) حين تمنعه المنشأة من رؤية
     * كل المحادثات لا يرى إلا ما أُسند إليه. يقرؤه أيضاً حجز الكتابة
     * (ReplyLockController و MobileReplyLockController).
     */
    public function canAccessConversation(User $user, Contact $contact): bool
    {
        if ((int) $contact->organization_id !== (int) $this->organizationId) {
            return false;
        }

        $role = $user->getRoleNameForOrganization($this->organizationId);
        if ($role === '') {
            $role = OrganizationRole::OWNER;
        }

        if ($role !== 'agent') {
            return true;
        }

        $organization = Organization::find($this->organizationId);
        if (!$organization || !$organization->getTicketingActive()) {
            return true;
        }

        if ($organization->getAllowAgentsToViewAllChats()) {
            return true;
        }

        $ticket = ChatTicket::where('contact_id', $contact->id)
            ->where('is_latest', true)
            ->first();

        return $ticket && (int) $ticket->assigned_to === (int) $user->id;
    }

    private function assertConversationAccess(Contact $contact): void
    {
        $user = auth()->user();
        if (!$user || !$this->canAccessConversation($user, $contact)) {
            abort(403, __('You are not allowed to access this conversation.'));
        }
    }

    private function findContactByUuidInOrganization(string $uuid): ?Contact
    {
        return Contact::where('uuid', $uuid)
            ->where('organization_id', $this->organizationId)
            ->first();
    }

    private function contactNotFoundResponse()
    {
        if (request()->expectsJson()) {
            return response()->json(['message' => __('Contact not found')], 404);
        }

        return redirect('/chats')->with('status', [
            'type' => 'error',
            'message' => __('Contact not found'),
        ]);
    }

    private function markInboundChatsAsRead(int $contactId): void
    {
        ChatReadService::markInboundAsRead($contactId, (int) $this->organizationId);
    }

    /**
     * Mark a contact's inbound messages as read from its uuid, enforcing the
     * same access rules as opening the conversation. Used by the lightweight
     * POST /chats/{uuid}/read endpoint so an open thread reliably clears its
     * unread state even when new messages arrive over websockets.
     */
    public function markContactAsReadByUuid(string $uuid): bool
    {
        $contact = $this->findContactByUuidInOrganization($uuid);
        if ($contact === null) {
            return false;
        }

        $this->assertConversationAccess($contact);
        $this->markInboundChatsAsRead($contact->id);
        $this->markTicketAssignmentSeen($contact->id);

        return true;
    }

    /**
     * Clear the "new assignment" indicator for a contact's latest ticket once
     * the current agent has opened the conversation.
     */
    private function markTicketAssignmentSeen(int $contactId): void
    {
        ChatTicket::where('contact_id', $contactId)
            ->where('is_latest', true)
            ->where('assigned_seen', 0)
            ->update(['assigned_seen' => 1]);
    }

    public function getChatList($request, $uuid = null, $searchTerm = null)
    {
		$partialHeader = request()->header('X-Inertia-Partial-Data', '');
		$requestedProps = $partialHeader !== '' ? array_map('trim', explode(',', $partialHeader)) : [];
		// تخطي استعلام rows فقط عندما الطلب جزئي ولا يطلب العميل 'rows' (مثلاً عودة من محادثة إلى القائمة)
		$skipRowsQuery = $partialHeader !== '' && !in_array('rows', $requestedProps);

        //	$uuid = 'b27a5a63-05d4-4e2f-911c-4da76044328c';
        // $role = auth()->user()->teams[0]->role;
		$currentUser = auth()->user();
		/**
		 * @var User $currentUser
		 */
		$role = $currentUser->getRoleNameForOrganization($this->organizationId);
		if ($role === '') {
			$role = OrganizationRole::OWNER;
		}

        $config = Organization::find($this->organizationId);
        $ticketState = $request->status == null ? 'all' : $request->status;
		$sortDirection = 'desc';
		if($request->is('api/v1/*')){
			$sortDirection = $request->sort_direction ?? 'desc';
		}else{
			$sortDirection = $request->session()->get('chat_sort_direction') ?? 'desc';
		}
 
        $ticketingActive = false;
	
        $aimodule = fn () => CustomHelper::isModuleEnabled('AI Assistant', $this->organizationId);
        //Check if tickets module has been enabled
		$allowAgentsToViewAllChats =true;
		if($config->getTicketingActive()){
			$ticketingActive = true;
			// يُكمل تذاكر من راسلناهم ولم يراسلونا (حملة مثلاً) ليظهروا في «الكل».
			// يخصّ القائمة وحدها: فتح محادثة (طلب جزئي بلا rows) لا يحتاجه، وكان
			// يمسح كل جهات اتصال المنشأة مع كل نقرة.
			if (!$skipRowsQuery && !in_array($ticketState, ['open', 'closed', 'unassigned'], true)) {
				$this->ensureChatTicketsExistThrottled();
			}
			$allowAgentsToViewAllChats = $config->getAllowAgentsToViewAllChats();
		}

        $contactQuery = new Contact;
		$rowCount = -1;
		$pusherSettings = [];
		$contacts = [];
		$hasMoreContacts = false;
		$nextContactsPage = null;
	
		// قيمة مجهولة تُردّ إلى null لا إلى الافتراضي: الفلتر المشوّه يجب أن
		// يُظهر الكلّ لا أن يُخفي كل شيء صامتاً.
		//
		// ويُسنَد هنا لا داخل الشرط أدناه: كل المخرجات تُصدّره، والطلب الجزئي
		// الذي لا يطلب 'rows' (كالعودة من محادثة إلى القائمة) يتخطّى ذاك
		// الشرط — فكان يبقى غير معرَّف ويرمي undefined variable.
		$channelFilter = Channel::normalize($request->query('channel'));

		if(!$skipRowsQuery){
			$contactCategoriesEnabled = SubscriptionService::isSubscriptionFeatureEnabled((string) $this->organizationId, 'contact_categories_enabled');
			$categoryUuid = $request->query('category');

			$contactPage = $request->input('contact_page', 1);
			$contactsPaginated = $contactQuery->contactsWithChatsOptimized(
				$this->organizationId,
				$searchTerm,
				$ticketingActive,
				$ticketState,
				$sortDirection,
				$role,
				$allowAgentsToViewAllChats,
				$contactCategoriesEnabled,
				50,
				$contactPage,
				$categoryUuid,
				$channelFilter,
			);

			$contacts = $contactsPaginated;
			$rowCount = $contactsPaginated->total();
			$hasMoreContacts = $contactsPaginated->hasMorePages();
			$nextContactsPage = $hasMoreContacts ? (int)$contactPage + 1 : null;
        // إعداد البثّ كما يحتاجه العميل: المفتاح والعنوان لا السرّ. يأتي من
        // BroadcastProvider فيتبع مفتاح التبديل تلقائياً — تغيير المزوّد يظهر
        // في المتصفّح عند تحميل الصفحة التالي بلا نشر ولا إعادة بناء. ومزوّد
        // المنشأة نفسها: الأدمن يختار لكل منشأة Pusher أو Reverb.
			$pusherSettings = fn () => BroadcastProvider::clientConfig((int) $this->organizationId ?: null);
			
		}

		$rowsForResponse = is_array($contacts) ? $contacts : ContactListResource::collection($contacts);
        // $rowCount = $contacts->total();

        // تجنّب N+1: ربط الـ organization مرة واحدة لاستخدامه في ContactResource
     //   $contacts->getCollection()->each(fn ($c) => $c->setRelation('organization', $config));


        //   $perPage = 10; // Number of items per page
        //    $totalContacts = count($contacts); // Total number of contacts
        // ما لا يخصّ المحادثة المفتوحة يُحسب عند طلبه فقط: فتح محادثة طلبٌ
        // جزئي (only: contact, chatThread, …) وInertia لا تستدعي closure لم
        // يُطلب. التحميل الكامل يحسبها كلها كما كان.
        $messageTemplates = fn () => Template::where('organization_id', $this->organizationId)
            ->where('deleted_at', null)
            ->where('status', 'APPROVED')
            ->select(['uuid', 'name', 'language'])
            ->get();
   
        if ($uuid !== null) {
			// $start = microtime(true);
			// أعمدة الـ contact المستخدمة فعلياً: contactPayloadForChatView + encryptPhoneNumber + id للـ ticket و getChatMessages
            $contactCategoriesEnabled = SubscriptionService::isSubscriptionFeatureEnabled((string) $this->organizationId, 'contact_categories_enabled');
            $contactWith = ['contactGroups:id,name', 'organization:id,metadata'];
            if ($contactCategoriesEnabled) {
                $contactWith[] = 'contactCategories:id,name,uuid,background_color,text_color';
            }
            $contact = Contact::query()
                ->select([
                    'id',
                    'uuid',
                    'first_name',
                    'last_name',
                    'phone',
                    // الرقم المعروض: لزائر المحادثة المباشرة هو الرقم الوحيد
                    // (phone هويّة واتساب وتبقى فارغة له). بدونه كان الرأس
                    // والشريط يعرضانه فارغاً والبريد ظاهراً.
                    'formatted_phone',
                    'email',
                    'organization_id',
                    'is_blocked',
                    'is_favorite',
                    'metadata',
                    'address',
                    // آخر موقع شاركه العميل: صفّ «آخر موقع مُشارَك» في البطاقة.
                    'location',
                    'avatar',
                    'ai_assistance_enabled',
                    'last_inbound_chat_created_at',
                    'deleted_at',
                    // بلا هذه الأعمدة يرتدّ النموذج إلى قيمته الافتراضية
                    // 'whatsapp'، فتظهر محادثة تيليجرام وكأنها واتساب وتُوجَّه
                    // رسالة الردّ إلى سائق خاطئ. الانتقاء الصريح يُخفي العطب.
                    'channel',
                    'channel_identifier',
                    'channel_account_id',
                ])
                ->with($contactWith)
                ->where('uuid', $uuid)
                ->where('organization_id', $this->organizationId)
                ->first();

			if ($contact === null) {
				return $this->contactNotFoundResponse();
			}

			try {
				$this->assertConversationAccess($contact);
			} catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
				if ($e->getStatusCode() === 403) {
					if (request()->expectsJson()) {
						return response()->json(['message' => $e->getMessage()], 403);
					}

					return redirect('/chats')->with('status', [
						'type' => 'error',
						'message' => $e->getMessage(),
					]);
				}

				throw $e;
			}

			$this->markInboundChatsAsRead($contact->id);
			$this->markTicketAssignmentSeen($contact->id);

				/**
				 * @var Contact $contact
				 */
				// $end = microtime(true);
		    	// $time = $end - $start;
	
		
				$contact->encryptPhoneNumber(Contact::contactPhoneNumberShouldEncrypted());
            // الأحدث لا «أي صفّ»: بلا ترتيب يرجع الأقدم حين يكون للعميل أكثر من تذكرة،
            // فيعرض الرأس موظفاً وحالةً قديمين بينما يعدّل «Mark as closed» الأحدث
            // (Contact::toggleTicketStatus يقصر نفسه على is_latest) فلا يتغيّر الزرّ.
            // ORDER BY is_latest DESC, id DESC يسير على الفهرس (contact_id, is_latest)
            // بمسح عكسي بلا filesort.
            $ticket = ChatTicket::with('user')
                ->where('contact_id', $contact->id)
                ->orderByDesc('is_latest')
                ->orderByDesc('id')
                ->first();
            $initialMessages = $this->getChatMessages($contact->id);
            // Mark messages as read
         
            if (request()->expectsJson()) {
                $result = is_array($rowsForResponse) ? $rowsForResponse : $rowsForResponse->resolve();
                return response()->json([
                    'result' => $result,
                ], 200);
            } else {
                $settings = json_decode($config->metadata);
                //To ensure the unread message counter is updated
                // $unreadMessages = DB::table('chats')->where('organization_id', $this->organizationId)
                //     ->where('type', 'inbound')
                //     ->where('deleted_at', null)
                //     ->where('is_read', 0)
                //     ->count();
                return Inertia::render('User/Chat/Index', [
                    'title' => 'Chats',
                    'rows' => $rowsForResponse,
                    'simpleForm' => fn () => CustomHelper::isModuleEnabled('AI Assistant') && optional(optional($settings)->ai)->ai_chat_form_active ? false : true,
                    'alwaysWideComposer' => fn () => $config->getAlwaysWideChatComposer(),
                    'lumora' => fn () => \App\Services\Lumora\LumoraContactGate::chatProp((int) $this->organizationId),
                    'salla' => fn () => \App\Services\Salla\SallaContactGate::chatProp((int) $this->organizationId),
                    'rowCount' => $rowCount,
                    'filters' => request()->all(),
                    'pusherSettings' => $pusherSettings,
                    'organizationId' => $this->organizationId,
                    'settings' => $config,
                   'templates' => $messageTemplates,
                    'status' => $request->status ?? 'all',
                    'nextPage' => $initialMessages['nextPage'],
                    'contact' => $uuid
                        ? self::contactPayloadForChatView($contact) + ['reply_state' => $this->replyState($config, $role, $ticket, (int) $contact->id)]
                        : null,
                    'chatThread' => $uuid ? $initialMessages['messages'] : [],
                    'fields' => fn () => ContactField::where('organization_id', $this->organizationId)->where('deleted_at', null)->get(),
                    // «ديناميكي» في إرسال قالب من المحادثة: حقول جهة الاتصال المخصّصة.
                    'contactFieldOptions' => fn () => \App\Services\TemplateDynamicFields::customFields((int) $this->organizationId),
                    'locationSettings' => fn () => $this->getLocationSettings(),
                    'ticket' => $ticket,
                    'addon' => $aimodule,
                    'chat_sort_direction' => $sortDirection,
                    'hasMoreMessages' => $initialMessages['hasMoreMessages'],
					'user' => auth()->user()->only(['id', 'first_name', 'last_name']),
					'timezone' => fn () => DateTimeHelper::getCurrentTimeZone($this->organizationId),
                    'isChatLimitReached' => fn () => SubscriptionService::isSubscriptionFeatureLimitReached($this->organizationId, 'message_limit'),
                    'closedChannels' => fn () => PlanChannels::closedFor((int) $this->organizationId),
                    'contactCategoriesEnabled' => fn () => SubscriptionService::isSubscriptionFeatureEnabled((string) $this->organizationId, 'contact_categories_enabled'),
                    'hasMoreContacts' => $hasMoreContacts,
                    'nextContactsPage' => $nextContactsPage,
                    'connectedChannels' => fn () => $this->channels()->connectedChannels((int) $this->organizationId),
                    'channelFilter' => $channelFilter,
                    'chatTeam' => fn () => $this->chatTeam($role, $config),
                ]);
            }
        }
        
        if (request()->expectsJson()) {
            $result = is_array($rowsForResponse) ? $rowsForResponse : $rowsForResponse->resolve();
            return response()->json([
                'result' => $result,
            ], 200);
        } else {
            $settings = json_decode($config->metadata);
            
            return Inertia::render('User/Chat/Index', [
                'title' => 'Chats',
                'rows' => $rowsForResponse,
                'simpleForm' => fn () => !CustomHelper::isModuleEnabled('AI Assistant') || empty($settings->ai->ai_chat_form_active),
                'alwaysWideComposer' => fn () => $config->getAlwaysWideChatComposer(),
                'lumora' => fn () => \App\Services\Lumora\LumoraContactGate::chatProp((int) $this->organizationId),
                'salla' => fn () => \App\Services\Salla\SallaContactGate::chatProp((int) $this->organizationId),
                'rowCount' => $rowCount,
                'filters' => request()->all(),
                'pusherSettings' => $pusherSettings,
                'organizationId' => $this->organizationId,
            //    'state' => app()->environment(),
                'settings' => $config,
               'templates' => $messageTemplates,
                // فتح محادثة من القائمة طلبٌ جزئيّ يُبقي ما وصل هنا: القائمة
                // تصل مع التحميل الأول كالقوالب.
                'contactFieldOptions' => fn () => \App\Services\TemplateDynamicFields::customFields((int) $this->organizationId),
                'status' => $request->status ?? 'all',
             //   'agents' => $agents,
                'addon' => $aimodule,
                'ticket' => array(),
                'chat_sort_direction' => $sortDirection,
				'user' => auth()->user()->only(['id', 'first_name', 'last_name']),
				'timezone' => fn () => DateTimeHelper::getCurrentTimeZone($this->organizationId),
                'isChatLimitReached' => fn () => SubscriptionService::isSubscriptionFeatureLimitReached($this->organizationId, 'message_limit'),
                'closedChannels' => fn () => PlanChannels::closedFor((int) $this->organizationId),
                // لإرجاع عرض القائمة عند الطلب الجزئي (مثلاً الرجوع من محادثة) دون إعادة تحميل rows
                'contact' => null,
                'chatThread' => [],
                'hasMoreMessages' => false,
                'nextPage' => 1,
                'contactCategoriesEnabled' => fn () => SubscriptionService::isSubscriptionFeatureEnabled((string) $this->organizationId, 'contact_categories_enabled'),
                'hasMoreContacts' => $hasMoreContacts,
                'nextContactsPage' => $nextContactsPage,
                'connectedChannels' => fn () => $this->channels()->connectedChannels((int) $this->organizationId),
                'channelFilter' => $channelFilter,
                'chatTeam' => fn () => $this->chatTeam($role, $config),
            ]);
        }
    }

    public function getContactsPage($request)
    {
        $currentUser = auth()->user();
        $role = $currentUser->getRoleNameForOrganization($this->organizationId);
        if ($role === '') {
            $role = OrganizationRole::OWNER;
        }
        $config = Organization::find($this->organizationId);
        $ticketingActive = $config->getTicketingActive();
        $allowAgentsToViewAllChats = $ticketingActive ? $config->getAllowAgentsToViewAllChats() : true;
        $sortDirection = $request->session()->get('chat_sort_direction') ?? 'desc';
        $searchTerm = $request->query('search');
        $ticketState = $request->status == null ? 'all' : $request->status;
        $categoryUuid = $request->query('category');
        $contactPage = $request->input('contact_page', 1);
        $contactCategoriesEnabled = SubscriptionService::isSubscriptionFeatureEnabled((string) $this->organizationId, 'contact_categories_enabled');
        $channelFilter = Channel::normalize($request->query('channel'));

        $contactsPaginated = (new Contact)->contactsWithChatsOptimized(
            $this->organizationId,
            $searchTerm,
            $ticketingActive,
            $ticketState,
            $sortDirection,
            $role,
            $allowAgentsToViewAllChats,
            $contactCategoriesEnabled,
            50,
            $contactPage,
            $categoryUuid,
            $channelFilter,
        );

        return response()->json([
            'data' => ContactListResource::collection($contactsPaginated->items())->resolve(),
            'hasMoreContacts' => $contactsPaginated->hasMorePages(),
            'nextContactsPage' => $contactsPaginated->hasMorePages() ? (int)$contactPage + 1 : null,
            'rowCount' => $contactsPaginated->total(),
        ]);
    }

    public function handleTicketAssignment($contactId)
    {
        //	$start = microtime(true);
        $organizationId = $this->organizationId;
        $settings = Organization::where('id', $this->organizationId)->first();
        $settings = json_decode($settings->metadata);

        // Check if ticket functionality is active
        if (isset($settings->tickets) && $settings->tickets->active === true) {
            $autoassignment = $settings->tickets->auto_assignment;
            $reassignOnReopen = $settings->tickets->reassign_reopened_chats;

            // Check if a ticket already exists for the contact
            $ticket = ChatTicket::where('contact_id', $contactId)->first();

            DB::transaction(function () use ($reassignOnReopen, $autoassignment, $ticket, $contactId, $organizationId) {
                if (!$ticket) {
                    $now = now();
                    // Create a new ticket if it doesn't exist
                    $ticket = new ChatTicket;
                    $ticket->contact_id = $contactId;
                    $ticket->status = 'open';
                    $ticket->created_at =  $now;
                    $ticket->updated_at =  $now;

                    // Perform auto-assignment if enabled
                    if ($autoassignment) {
                        // Find an agent with the least number of assigned tickets
                        $agent = Team::where('organization_id', $organizationId)
                            ->withCount('tickets')
                            ->whereNull('deleted_at')
                            ->orderBy('tickets_count')->first();

                        // Assign the ticket to the agent with the least number of assigned tickets
                        $ticket->assigned_to = $agent->user_id;
                    } else {
                        $ticket->assigned_to = null;
                    }

                    $ticket->save();

                    $ticketId = ChatTicketLog::insertGetId([
                        'contact_id' => $contactId,
                        'description' => 'Conversation was opened',
                        'created_at' => $now
                    ]);

                    ChatLog::insert([
                        'contact_id' => $contactId,
                        'entity_type' => 'ticket',
                        'entity_id' => $ticketId,
                        'created_at' => $now
                    ]);
                } else {
                    // Reopen the ticket if it's closed and reassignment on reopen is enabled
                    if ($ticket->status === 'closed') {
                        if ($reassignOnReopen) {
                            if ($autoassignment) {
                                $agent = Team::where('organization_id', $organizationId)
                                    ->withCount('tickets')
                                    ->whereNull('deleted_at')
                                    ->orderBy('tickets_count')
                                    ->first();

                                $ticket->assigned_to = $agent->user_id;
                            } else {
                                $ticket->assigned_to = null;
                            }
                        }

                        $ticket->status = 'open';
                        $ticket->save();

                        $ticketId = ChatTicketLog::insertGetId([
                            'contact_id' => $contactId,
                            'description' => 'Conversation was moved from closed to open',
                            'created_at' =>  now()
                        ]);
    
                        ChatLog::insert([
                            'contact_id' => $contactId,
                            'entity_type' => 'ticket',
                            'entity_id' => $ticketId,
                            'created_at' => now()
                        ]);
                    }
                }
            });
        }
        
        
    }

    /**
     * إرسال «طلب موقع» إلى العميل — رسالة تفاعلية تُظهر زرّ «إرسال الموقع».
     *
     * ليست قالباً: قوالب Meta لا تحوي هذا النوع، فهي تخضع لنافذة الأربع
     * وعشرين ساعة كأي رسالة عادية، ولذلك تمرّ بنفس حراسات sendMessage.
     */
    public function requestLocation(string $contactUuid, string $bodyText, $userId = null)
    {
        $contact = $this->findContactByUuidInOrganization($contactUuid);
        if (!$contact) {
            return response()->json([
                'success' => false,
                'message' => __('Contact not found'),
            ], 404);
        }

        $this->assertConversationAccess($contact);

        // طلب الموقع رسالة تفاعلية خاصّة بواتساب. المنصّات الأخرى لا مقابل
        // لها فيها، فنرفض بوضوح بدل أن نُرسل نصّاً لا يفعل شيئاً.
        if ($rejection = $this->guardCapability($contact, 'locationRequest', __('Location requests'))) {
            return $rejection;
        }

        $this->initializeWhatsappService();

        if (!MessagingWindowHelper::isMessagingWindowOpen($contact)) {
            return MessagingWindowHelper::closedWindowJsonResponse($contact);
        }

        if (trim($bodyText) === '') {
            return response()->json([
                'success' => false,
                'message' => __('Message cannot be empty.'),
            ], 422);
        }

        $outcome = $this->replyGuard()->send($contact, auth()->user(), function () use ($contact, $bodyText, $userId) {
            ActivityLogger::log(
                ActivityLogger::MESSAGE_SENT,
                trim(($contact->first_name ?? '') . ' ' . ($contact->last_name ?? '')) ?: $contact->phone,
                'contact',
                $contact->id,
                ['kind' => 'location_request'],
                (int) $this->organizationId
            );

            return $this->whatsappService->sendMessage(
                $contact->uuid,
                $bodyText,
                $userId,
                WhatsappService::TYPE_LOCATION_REQUEST
            );
        });

        return $outcome instanceof ReplyRefusal ? $outcome->webResponse() : $outcome;
    }

    /**
     * إرسال موقع النشاط التجاري إلى العميل — عكس requestLocation.
     *
     * @param  array{latitude: mixed, longitude: mixed, name?: ?string, address?: ?string}  $location
     */
    public function sendLocation(string $contactUuid, array $location, $userId = null)
    {
        $contact = $this->findContactByUuidInOrganization($contactUuid);
        if (!$contact) {
            return response()->json([
                'success' => false,
                'message' => __('Contact not found'),
            ], 404);
        }

        $this->assertConversationAccess($contact);

        if ($rejection = $this->guardCapability($contact, 'location', __('Sending a location'))) {
            return $rejection;
        }

        if (!MessagingWindowHelper::isMessagingWindowOpen($contact)) {
            return MessagingWindowHelper::closedWindowJsonResponse($contact);
        }

        if (!WhatsappService::isUsableLocation($location)) {
            return response()->json([
                'success' => false,
                'message' => __('A valid location is required.'),
            ], 422);
        }

        $outcome = $this->replyGuard()->send($contact, auth()->user(), function () use ($contact, $location, $userId) {
            ActivityLogger::log(
                ActivityLogger::MESSAGE_SENT,
                $this->contactLabel($contact),
                'contact',
                $contact->id,
                ['kind' => 'location'],
                (int) $this->organizationId
            );

            if ($this->isWhatsappContact($contact)) {
                $this->initializeWhatsappService();

                return $this->whatsappService->sendLocation($contact->uuid, $location, $userId);
            }

            return $this->sendLocationOnChannel($contact, $location, $userId);
        });

        return $outcome instanceof ReplyRefusal ? $outcome->webResponse() : $outcome;
    }

    /** إرسال موقع على قناة غير واتساب — تيليجرام وحدها تدعمه اليوم. */
    private function sendLocationOnChannel(Contact $contact, array $location, $userId)
    {
        if (!PlanChannels::allowsContact($contact)) {
            return PlanChannels::refusal($contact->channel);
        }

        BroadcastProvider::apply();

        $account = $this->channels()->accountForContact($contact);

        if (!$account) {
            return response()->json([
                'success' => false,
                'message' => $this->channels()->connectionError((int) $this->organizationId, $contact->channel),
            ], 422);
        }

        $result = $this->channels()->driver($contact->channel)
            ->sendLocation($account, $contact, $location, ['user_id' => $userId]);

        if (!$result->success) {
            return response()->json([
                'success' => false,
                'message' => $result->errorMessage,
            ], 422);
        }

        // نفس شكل الموقع الوارد بالضبط، فتعرضه الفقاعة وتطبيق الجوال بلا
        // كود عرض جديد — كما يفعل مسار واتساب حرفياً.
        app(OutboundMessageRecorder::class)->recordText(
            $contact,
            $result->providerMessageId,
            [
                'type' => 'location',
                'location' => array_filter([
                    'latitude' => $location['latitude'] ?? null,
                    'longitude' => $location['longitude'] ?? null,
                    'name' => $location['name'] ?? null,
                    'address' => $location['address'] ?? null,
                ], static fn ($v) => $v !== null && $v !== ''),
            ],
            ['user_id' => $userId, 'status' => $result->status, 'channel' => $contact->channel]
        );

        return $result->toLegacyObject();
    }

    /**
     * موقع النشاط التجاري المحفوظ في إعدادات المنشأة، أو null إن لم يُضبط بعد.
     *
     * العنوان مخزّن JSON في عمود address، والإحداثيات حقلان داخله أُضيفا مع
     * هذه الميزة — فالمنشآت القديمة تُرجع null حتى يحدّد صاحبها موقعه.
     *
     * @return array{latitude: float, longitude: float, name: string, address: string}|null
     */
    public function getOrganizationLocation(): ?array
    {
        $organization = Organization::find($this->organizationId);
        if (!$organization) {
            return null;
        }

        return self::resolveOrganizationLocation($organization);
    }

    /**
     * @return array{latitude: float, longitude: float, name: string, address: string}|null
     */
    public static function resolveOrganizationLocation(Organization $organization): ?array
    {
        $address = json_decode((string) $organization->address, true);
        if (!is_array($address)) {
            return null;
        }

        $location = [
            'latitude' => $address['latitude'] ?? null,
            'longitude' => $address['longitude'] ?? null,
        ];

        if (!WhatsappService::isUsableLocation($location)) {
            return null;
        }

        // العنوان النصّي يُبنى من الحقول المضبوطة فقط: المنشآت لا تملأ كلها
        // كل حقل، والفواصل المتتالية حول الفراغات تظهر للعميل في البطاقة.
        $parts = array_filter([
            $address['street'] ?? null,
            $address['city'] ?? null,
            $address['state'] ?? null,
            $address['zip'] ?? null,
            $address['country'] ?? null,
        ], fn ($part) => trim((string) $part) !== '');

        return [
            'latitude' => (float) $location['latitude'],
            'longitude' => (float) $location['longitude'],
            'name' => (string) $organization->name,
            'address' => implode('، ', array_map(fn ($part) => trim((string) $part), $parts)),
        ];
    }

    public function sendMessage(object $request)
    {
        $contact = $this->findContactByUuidInOrganization((string) $request->uuid);
        if (!$contact) {
            return response()->json([
                'success' => false,
                'message' => __('Contact not found'),
            ], 404);
        }

        $this->assertConversationAccess($contact);

        // الربط يُفحص قبل النافذة عمداً.
        //
        // القناة غير المربوطة نافذتها مغلقة حتماً (لا رسالة واردة قطّ)،
        // فالترتيب المعكوس يُخبر الموظّف أن «النافذة انتهت» وهو يظنّ
        // المشكلة في العميل — بينما الحساب غير مربوط أصلاً.
        if (!$this->isWhatsappContact($contact)) {
            $error = $this->channels()->connectionError((int) $this->organizationId, $contact->channel);

            if ($error !== null) {
                return response()->json(['success' => false, 'message' => $error], 422);
            }
        }

        if (!MessagingWindowHelper::isMessagingWindowOpen($contact)) {
            return MessagingWindowHelper::closedWindowJsonResponse($contact);
        }

        // «أول من يرد يستلم المحادثة»: محادثة زميل تُرفض، والتي بلا أحد تُستلم.
        $outcome = $this->replyGuard()->send($contact, auth()->user(), fn () => $this->dispatchMessage($request, $contact));

        return $outcome instanceof ReplyRefusal ? $outcome->webResponse() : $outcome;
    }

    /** الإرسال نفسه بعد كل الفحوص: نصّ، أو ملف، أو ملفات، على قناة المحادثة. */
    private function dispatchMessage(object $request, Contact $contact)
    {
        ActivityLogger::log(
            $request->file('file') ? ActivityLogger::MEDIA_SENT : ActivityLogger::MESSAGE_SENT,
            $this->contactLabel($contact),
            'contact',
            $contact->id,
            [],
            (int) $this->organizationId
        );

        // القنوات الأخرى لها مسار مستقلّ تماماً.
        //
        // الفصل مقصود: ما تحت هذا السطر مليء بتهيئة خاصّة بواتساب — ضغط
        // الصور لحدود Meta، وتحويل الفيديو إلى MP4 بـ faststart، وأسماء
        // ملفات بصيغة whatsapp_media_content_type. إقحام شروط القناة في كل
        // سطر منها يجعل المسار الذي يعمل على الإنتاج منذ سنة عرضةً للكسر
        // مع كل منصّة نضيفها.
        if (!$this->isWhatsappContact($contact)) {
            return $this->sendOnChannel($request, $contact);
        }

		$this->initializeWhatsappService();

        // مرفقات متعدّدة في طلب واحد (اللصق والسحب والإفلات). كل ملف كان
        // يستهلك رحلة HTTP كاملة، فثلاثة ملفات ثلاث رحلات متعاقبة. الرحلة
        // الواحدة تضمن ترتيب الإرسال أيضاً: الوظائف تُلقى في الطابور بالترتيب.
        if ($request->hasFile('files')) {
            return $this->queueMediaBatch($request, $contact);
        }

        if ($request->file('file')) {
			$fileType = $request->type;
			$caption = $this->resolveMediaCaption($request, $fileType);
			$organizationId = $this->organizationId;
			$uuid = $contact->uuid;
			$file = $request->file('file');
			$messageUUID = $request->messageUUID;
			$tempMessageId = Request()->get('tempMessageId');
			$fileName = $file->getClientOriginalName();

			// الصور تُهيَّأ لواتساب قبل الرفع: الكبيرة تُضغط، وغير المقبولة
			// تُطبَّع. الحجم وحده لم يكن كافياً — صورة صغيرة بمساحة CMYK أو
			// بعمق 16 بت ترفضها Meta بالخطأ 131053 وهي تحت الحدّ بكثير.
			$uploadBytes = file_get_contents($file->getRealPath());
			if ($fileType === 'image') {
				$prepared = ImageCompressionService::prepareForWhatsapp(
					$file->getRealPath(),
					$file->getMimeType(),
					(int) $file->getSize()
				);

				if ($prepared === false) {
					return response()->json([
						'success' => false,
						'message' => ImageCompressionService::rejectionMessage($file->getRealPath(), $file->getMimeType()),
					], 422);
				}

				if ($prepared !== null) {
					$uploadBytes = $prepared['contents'];
					$fileName = pathinfo($fileName, PATHINFO_FILENAME) . '.' . $prepared['extension'];
				}
			}

			if ($tempMessageId) {
				$ext = pathinfo($fileName, PATHINFO_EXTENSION);
				$tempFilePath = 'temp/send-media/' . uniqid() . '_' . Str::slug(pathinfo($fileName, PATHINFO_FILENAME)) . '.' . $ext;
				Storage::disk('local')->put($tempFilePath, $uploadBytes);
				SendMediaJob::dispatch(
					$organizationId,
					$uuid,
					$fileType,
					$fileName,
					$tempFilePath,
					auth()->id(),
					$tempMessageId,
					$messageUUID,
					$caption
				)->onQueue('high');

				return null;
			}

			// Proactively normalize video to a standard WhatsApp-compatible MP4 (remux + faststart)
			// so Meta accepts it on the first send and never returns error 131053 to the customer.
			$transcodedPath = null;
			if ($fileType === 'video') {
				$transcoder = new VideoTranscodeService();
				if ($transcoder->isAvailable()) {
					$normalized = $transcoder->transcodeForWhatsapp($file->getRealPath());
					if ($normalized !== null) {
						$uploadBytes = file_get_contents($normalized);
						$fileName = pathinfo($fileName, PATHINFO_FILENAME) . '.mp4';
						$transcodedPath = $normalized;
					}
				}
			}

			$storage = Setting::where('key', 'storage_system')->first()->value;
			if ($storage === 'local') {
				$location = 'local';
				$mediaFilePath = Storage::disk('local')->put('public/' . uniqid() . '_' . sanitize_filename_for_storage($fileName), $uploadBytes);
				$mediaUrl = rtrim(config('app.url'), '/') . '/media/' . ltrim($mediaFilePath, '/');
			} elseif ($storage === 'aws') {
				$location = 'amazon';
				$s3Path = 'uploads/media/sent/' . $organizationId . '/' . uniqid() . '_' . sanitize_filename_for_storage($fileName);
				$contentType = $fileType === 'video' && $transcodedPath !== null
					? 'video/mp4'
					: whatsapp_media_content_type($fileType, $fileName);
				Storage::disk('s3')->put($s3Path, $uploadBytes, ['ContentType' => $contentType]);
				$mediaFilePath = Storage::disk('s3')->url($s3Path);
				$mediaUrl = $mediaFilePath;
			}

			$response = $this->whatsappService->sendMedia($uuid, $fileType, $fileName, $mediaFilePath, $mediaUrl, $location, $caption, null, auth()->id(), $tempMessageId, $messageUUID);

			if ($transcodedPath !== null && is_file($transcodedPath)) {
				@unlink($transcodedPath);
			}

			return $response;
        }

        $message = trim((string) ($request->message ?? ''));
        if ($message === '') {
            return response()->json([
                'success' => false,
                'message' => __('Message cannot be empty.'),
            ], 422);
        }

        return $this->whatsappService->sendMessage($contact->uuid, $message, auth()->user()->id);
    }

    /**
     * إلقاء مرفقات طلب واحد في الطابور بالترتيب.
     *
     * مسار مستقلّ عن الملف المفرد عمداً: ذاك يخدم زرّ الاختيار وواجهة الـAPI
     * ويحتمل الإرسال المتزامن (بلا tempMessageId)، ولمسه كان يعرّض مسارات
     * قائمة للانكسار. هنا نقتصر على الحالة الوحيدة التي تُرسل دفعةً — من
     * الملحن، ومعها دائماً معرّف مؤقّت لكل ملف.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    private function queueMediaBatch(object $request, Contact $contact)
    {
        $files = $request->file('files');
        $files = is_array($files) ? $files : [$files];
        $types = (array) $request->input('types', []);
        $tempMessageIds = (array) $request->input('tempMessageIds', []);

        // معرّف رسالة لكل ملف حين يُرسلها التطبيق: عمود uuid فريد، فمعرّف واحد
        // لعدّة ملفات يُنجح الأول ويُفشل البقية. الويب لا يُرسل شيئاً هنا،
        // فيعود إلى messageUUID المفرد كما كان.
        $messageUUIDs = array_values((array) ($request->input('msg_uuid') ?? []));

        if (count($tempMessageIds) !== count($files)) {
            return response()->json([
                'success' => false,
                'message' => __('Something went wrong. Refresh the page and try again'),
            ], 422);
        }

        // سلسلة لا وظائف متوازية: الملفات تُرسَل بترتيب اختيار العميل.
        //
        // كانت كل وظيفة تُلقى في الطابور وحدها، وصفّ المحادثة يُكتب لحظةَ
        // انتهاء الإرسال لا لحظةَ الاختيار — فملفٌ بطيء (مستند كبير أو فيديو
        // يُعاد ترميزه) يهبط بين الصور فيقطع ضمّها في الألبوم، ويظهر الترتيب
        // مخالفاً لما رآه المرسِل.
        $chain = [];

        foreach ($files as $index => $file) {
            $fileType = $types[$index] ?? 'document';
            $fileName = $file->getClientOriginalName();

            // التعليق للأول وحده: تكراره على كل ملف يُغرق المحادثة.
            $caption = $index === 0 ? $this->resolveMediaCaption($request, $fileType) : null;

            $uploadBytes = file_get_contents($file->getRealPath());

            // الصور تُهيَّأ لواتساب قبل الرفع — نفس منطق الملف المفرد.
            if ($fileType === 'image') {
                $prepared = ImageCompressionService::prepareForWhatsapp(
                    $file->getRealPath(),
                    $file->getMimeType(),
                    (int) $file->getSize()
                );

                if ($prepared === false) {
                    return response()->json([
                        'success' => false,
                        'message' => ImageCompressionService::rejectionMessage($file->getRealPath(), $file->getMimeType()),
                    ], 422);
                }

                if ($prepared !== null) {
                    $uploadBytes = $prepared['contents'];
                    $fileName = pathinfo($fileName, PATHINFO_FILENAME) . '.' . $prepared['extension'];
                }
            }

            $extension = pathinfo($fileName, PATHINFO_EXTENSION);
            $tempFilePath = 'temp/send-media/' . uniqid() . '_'
                . Str::slug(pathinfo($fileName, PATHINFO_FILENAME)) . '.' . $extension;
            Storage::disk('local')->put($tempFilePath, $uploadBytes);

            $chain[] = new SendMediaJob(
                $this->organizationId,
                $contact->uuid,
                $fileType,
                $fileName,
                $tempFilePath,
                auth()->id(),
                $tempMessageIds[$index],
                $messageUUIDs[$index] ?? $request->messageUUID,
                $caption,
                // فشل ملف لا يُسقط بقيّة الدفعة: السلسلة تتوقّف عند أول
                // استثناء، والملف المرفوض من واتساب ليس سبباً لحجب الباقي.
                true
            );
        }

        if ($chain === []) {
            return response()->json(['success' => true, 'queued' => 0]);
        }

        Bus::chain($chain)->onQueue('high')->dispatch();

        return response()->json(['success' => true, 'queued' => count($chain)]);
    }

    private function resolveMediaCaption(object $request, ?string $mediaType): ?string
    {
        if ($mediaType === 'audio') {
            return null;
        }

        $caption = trim(strip_tags((string) ($request->caption ?? $request->message ?? '')));
        if ($caption === '' || strcasecmp($caption, 'null') === 0) {
            return null;
        }

        $caption = trim((string) clean($caption));

        return $caption !== '' ? mb_substr($caption, 0, 1024) : null;
    }

    public function sendTemplateMessage(object $request, $uuid)
    {
		$this->initializeWhatsappService();

        $template = Template::where('uuid', $request->template)
            ->where('organization_id', $this->organizationId)
            ->first();

        $contact = $this->findContactByUuidInOrganization((string) $uuid);
        if (!$contact) {
            return (object) [
                'success' => false,
                'message' => __('Contact not found'),
            ];
        }

        $this->assertConversationAccess($contact);

        // القوالب المعتمدة مسبقاً مفهوم خاصّ بواتساب: لا مقابل لها في
        // تيليجرام ولا ميتا ولا تيك توك. الردّ كائن لا JsonResponse لأن
        // هذه الدالّة تُرجع كائناً لمُستدعيها.
        if (!$this->channels()->capabilities($contact->channel ?? Channel::DEFAULT)->templates) {
            return (object) [
                'success' => false,
                'message' => __(':feature is not available on :channel.', [
                    'feature' => __('Templates'),
                    'channel' => Channel::label($contact->channel ?? Channel::DEFAULT),
                ]),
            ];
        }

        // قالب منشأة أخرى أو غير موجود: لا يُرسل شيء.
        if (!$template) {
            return (object) ['success' => false, 'message' => __('Template not found!')];
        }

        // القالب ردٌّ أيضاً: محادثة زميل تُرفض قبل رفع أي ملف، والتي بلا أحد تُستلم.
        $outcome = $this->replyGuard()->send($contact, auth()->user(), fn () => $this->dispatchTemplate($request, $template, $contact));

        return $outcome instanceof ReplyRefusal ? $outcome->legacyObject() : $outcome;
    }

    /** إرسال القالب بعد كل الفحوص: carousel أو قالب عادي برأسه ومتنه وأزراره. */
    private function dispatchTemplate(object $request, ?Template $template, Contact $contact)
    {
        if ($template && CarouselDefinition::isCarousel($template->metadata)) {
            return $this->sendCarouselTemplateMessage($request, $template, $contact);
        }

        $mediaId = null;
	
        if (in_array($request->header['format'], ['IMAGE', 'DOCUMENT', 'VIDEO'])) {
            $header = $request->header;
            
            if ($request->header['parameters']) {
                $metadata['header']['format'] = $header['format'];
                $metadata['header']['parameters'] = [];
        
                foreach ($request->header['parameters'] as $key => $parameter) {
                    if ($parameter['selection'] === 'upload') {
                        $storage = Setting::where('key', 'storage_system')->first()->value;
                        $fileName = $parameter['value']->getClientOriginalName();
                        $fileContent = $parameter['value'];

                        if ($storage === 'local') {
                            $file = Storage::disk('local')->put('public', $fileContent);
                            $mediaFilePath = $file;
            
                            $mediaUrl = rtrim(config('app.url'), '/') . '/media/' . ltrim($mediaFilePath, '/');
                        } elseif ($storage === 'aws') {
                            $file = $parameter['value'];
                            $uploadedFile = $file->store('uploads/media/sent/' . $this->organizationId, 's3');
                            
                            if (empty($uploadedFile)) {
                                throw new \Exception('Failed to upload file to S3 storage');
                            }
                            
                            $mediaFilePath = Storage::disk('s3')->url($uploadedFile);
            
                            $mediaUrl = $mediaFilePath;
                        }

                        // النوع والحجم من الملف المرفوع نفسه كالحملة: جلب الرابط
                        // يفشل حيث لا يصل الخادم إلى عنوانه، و chat_media.size لا يقبل null.
                        $contentType = $fileContent->getMimeType() ?: null;
                        $mediaSize = $fileContent->getSize() ?: null;

                        if (!empty($mediaUrl) && ($contentType === null || $mediaSize === null)) {
                            $contentType ??= $this->getContentTypeFromUrl($mediaUrl);
                            $mediaSize ??= $this->getMediaSizeInBytesFromUrl($mediaUrl);
                        }

                        //save media
                        $chatMedia = new ChatMedia;
                        $chatMedia->name = $fileName;
                        $chatMedia->location = $storage == 'aws' ? 'amazon' : 'local';
                        $chatMedia->path = $mediaUrl;
                        $chatMedia->type = $contentType;
                        $chatMedia->size = $mediaSize;
                        $chatMedia->created_at =  now();
                        $chatMedia->save();

                        $mediaId = $chatMedia->id;
                    } elseif ($parameter['selection'] === TemplateHeaderMedia::SELECTION) {
                        // النوع والرابط من القالب لا من الطلب.
                        $media = app(TemplateHeaderMedia::class)->copyFor($template, $header['format'], (int) $this->organizationId, auth()->id());
                        $parameter['type'] = $header['format'];
                        $mediaUrl = $media['url'];
                        $mediaId = $media['chat_media_id'];
                    } else {
                        $mediaUrl = $parameter['value'];
                    }
        
                    $metadata['header']['parameters'][] = [
                        'type' => $parameter['type'],
                        'selection' => $parameter['selection'],
                        'value' => $mediaUrl,
                    ];
                }
            }
        } else {
            $metadata['header'] = $request->header;
        }

        $metadata['body'] = $request->body;
        $metadata['footer'] = $request->footer;
        $metadata['buttons'] = $request->buttons;
        $metadata['media'] = $mediaId;

        //Build Template to send
        $template = $this->buildTemplate($template->name, $template->language, json_decode(json_encode($metadata)), $contact);
        
        return $this->whatsappService->sendTemplateMessage($contact->uuid, $template, auth()->user()->id, null, $mediaId);
    }

    /**
     * إرسال قالب carousel من المحادثة.
     *
     * التحقّق هنا لا في المتحكّم: مسار الإرسال من المحادثة بلا FormRequest،
     * والاستثناء يعيد النموذج بأخطاء كل بطاقة. والقالب من المنشأة نفسها
     * حصراً.
     */
    private function sendCarouselTemplateMessage(object $request, Template $template, Contact $contact)
    {
        if ((int) $template->organization_id !== (int) $this->organizationId) {
            return (object) ['success' => false, 'message' => __('Template not found!')];
        }

        $input = method_exists($request, 'all') ? $request->all() : (array) $request;
        $carousel = is_array($input['carousel'] ?? null) ? $input['carousel'] : [];

        Validator::make($input, CarouselSendRules::rules($carousel), CarouselSendRules::messages($carousel))->validate();

        $definition = CarouselDefinition::fromMetadata($template->metadata);
        $builder = app(CarouselSendMetadata::class);
        $builder->assertMatches($carousel, $definition, $template);

        $metadata = [
            'header' => ['format' => null, 'parameters' => []],
            'body' => $input['body'] ?? ['parameters' => []],
            'footer' => ['text' => null],
            'buttons' => [],
            'media' => null,
            'carousel' => $builder->build($carousel, $definition, $template, (int) $this->organizationId, auth()->id(), false),
        ];

        $payload = $this->buildTemplate($template->name, $template->language, json_decode(json_encode($metadata)), $contact);

        return $this->whatsappService->sendTemplateMessage($contact->uuid, $payload, auth()->user()->id, null, null);
    }

    public function clearMessage($uuid)
    {
        Chat::where('uuid', $uuid)
            ->update([
                'deleted_by' => auth()->user()->id,
                'deleted_at' => now()
            ]);

        // زائر المحادثة المباشرة لا يبقى يرى رسالةً حذفها الموظّف.
        $chat = Chat::where('uuid', $uuid)->first(['id', 'contact_id', 'channel']);

        if ($chat && $chat->channel === Channel::WEBCHAT) {
            app(\App\Services\WebChat\WebChatVisitorNotifier::class)->refresh(Contact::find($chat->contact_id));
        }
    }

    public function clearContactChat($uuid): bool
    {
        $contact = Contact::with('lastChat')
            ->where('uuid', $uuid)
            ->where('organization_id', $this->organizationId)
            ->first();

        if (!$contact) {
            return false;
        }

        $this->assertConversationAccess($contact);
        Chat::where('contact_id', $contact->id)->update([
            'deleted_by' => auth()->user()->id,
            'deleted_at' =>  now()
        ]);

        ChatLog::where('contact_id', $contact->id)->where('entity_type', 'chat')->update([
            'deleted_by' => auth()->user()->id,
            'deleted_at' =>  now()
        ]);
		
		event(new ContactChatDeletedEvent($this->organizationId, $contact->id));

        app(\App\Services\WebChat\WebChatVisitorNotifier::class)->refresh($contact);

        return true;
    }

    private function getContentTypeFromUrl($url)
    {
        if (empty($url)) {
            return null;
        }
        
        try {
            // Make a HEAD request to fetch headers only
            $response = Http::head($url);
    
            // Check if the Content-Type header is present
            if ($response->hasHeader('Content-Type')) {
                return $response->header('Content-Type');
            }
    
            return null;
        } catch (\Exception $e) {
            // Log the error for debugging
            Log::error('Error fetching headers: ' . $e->getMessage());
            return null;
        }
    }

    private function getMediaSizeInBytesFromUrl($url)
    {
        if (empty($url)) {
            return null;
        }
        
        try {
            $url = ltrim($url, '/');
            $imageContent = file_get_contents($url);
        
            if ($imageContent !== false) {
                return strlen($imageContent);
            }
        } catch (\Exception $e) {
            Log::error('Error getting media size from URL: ' . $e->getMessage());
        }
    
        return null;
    }

    /**
     * هل يرسل هذا المستخدم في المحادثة المفتوحة؟ (ChatForm يقفل صندوق الكتابة)
     *
     * من التذكرة والإعدادات المحمّلة أصلاً — فتح المحادثة طلبٌ محسوب
     * الاستعلامات (InboxQueryBudgetTest). استعلام واحد فقط حين يعمل الخيار
     * والمحادثة لغيره: هل صاحبها ما زال في الفريق؟ والخادم يرفض على أي حال
     * (ReplyGuard)؛ هذا لتعرف الصفحة قبل أن يكتب الموظف.
     *
     * ومعها من يكتب الآن («منع ردّين في الوقت نفسه»): من الكاش، بلا استعلام.
     *
     * @return array<string, mixed> انظر ConversationOwnership::replyState و ReplyLock::state.
     */
    private function replyState(Organization $organization, string $role, ?ChatTicket $ticket, int $contactId): array
    {
        $assignedTo = $ticket && $ticket->is_latest && $ticket->assigned_to !== null ? (int) $ticket->assigned_to : null;
        $name = $assignedTo !== null && $ticket->user
            ? ($ticket->user->first_name ?? '') . ' ' . ($ticket->user->last_name ?? '')
            : null;

        return ConversationOwnership::replyState($organization, $assignedTo, $name, (int) auth()->id(), $role)
            + app(ReplyLock::class)->state($organization, $contactId);
    }

    /**
     * أسماء الفريق لصفحة المحادثات: اسم الموظف على صفّ كل محادثة وفي رأسها،
     * وقائمة «إسناد إلى» — بلا استعلام لكل صفّ وبلا GET /team.
     *
     * من خرج من الفريق (أو أُوقف، أو حُذف حسابه) يبقى باسمه بـ active=false:
     * محادثات قديمة ما زالت مسندة إليه. ومن عاد بعد خروجه يظهر مرّة واحدة.
     * لا بريد ولا رقم: الاسم وحده ما تحتاجه الصفحة.
     *
     * sees_all: يرى هذا المستخدم كل المحادثات (كما تقرّر قائمة المحادثات
     * نفسها) — وإلا تُزال من قائمته المحادثة التي تُسند لغيره لحظة إسنادها.
     *
     * @return array{members: list<array{id: int, first_name: string, last_name: string, full_name: string, active: bool}>, can_assign: bool, sees_all: bool}
     */
    private function chatTeam(string $role, Organization $organization): array
    {
        $rows = DB::table('teams')
            ->join('users', 'users.id', '=', 'teams.user_id')
            ->where('teams.organization_id', $this->organizationId)
            ->orderBy('teams.id')
            ->get([
                'users.id',
                'users.first_name',
                'users.last_name',
                'users.deleted_at as user_deleted_at',
                'teams.deleted_at as team_deleted_at',
                'teams.status',
            ]);

        $members = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $active = $row->team_deleted_at === null && $row->status === 'active' && $row->user_deleted_at === null;
            $first = (string) ($row->first_name ?? '');
            $last = (string) ($row->last_name ?? '');

            $members[$id] = [
                'id' => $id,
                'first_name' => $first,
                'last_name' => $last,
                'full_name' => trim($first . ' ' . $last),
                'active' => $active || ($members[$id]['active'] ?? false),
            ];
        }

        return [
            'members' => array_values($members),
            // الموظف لا يحمّل قائمة الإسناد (GET /team محجوب عنه) — إلا حين يعمل
            // «أول من يرد يستلم المحادثة»: يسلّم محادثته لزميل، والخادم يمنعه من
            // أخذ محادثة غيره (ReplyGuard::reassignRefusal).
            'can_assign' => !OrganizationRole::isAgent($role) || ConversationOwnership::claimActive($organization),
            'sees_all' => !OrganizationRole::isAgent($role)
                || !$organization->getTicketingActive()
                || $organization->getAllowAgentsToViewAllChats(),
        ];
    }

    private function getLocationSettings()
    {
        // Retrieve the settings for the current organization
        $settings = Organization::where('id', $this->organizationId)->first();

        if ($settings) {
            // Decode the JSON metadata column into an associative array
            $metadata = json_decode($settings->metadata, true);

            if (isset($metadata['contacts'])) {
                // If the 'contacts' key exists, retrieve the 'location' value
                $location = $metadata['contacts']['location'];

                // Now, you have the location value available
                return $location;
            } else {
                return null;
            }
        } else {
            return null;
        }
    }

    /**
     * صفحة رسائل محادثة للمستخدم الحالي — أو null إن لم تكن جهة الاتصال من
     * المنشأة الحالية أو لم يكن له حقّ فتحها (وكيلٌ والتذكرة لغيره).
     * المعرّف يأتي من المتصفّح: getChatMessages وحدها تقرأ أي رقم يُعطى لها.
     */
    public function getConversationMessages(int $contactId, int $page = 1): ?array
    {
        $user = auth()->user();
        $contact = Contact::where('id', $contactId)
            ->where('organization_id', $this->organizationId)
            ->first(['id', 'organization_id']);

        if (!$user || !$contact || !$this->canAccessConversation($user, $contact)) {
            return null;
        }

        return $this->getChatMessages($contact->id, $page);
    }

    public function getChatMessages($contactId, $page = 1, $perPage = 50, ?string $createdAt = null , $entityTypes = [])
    {
        $query = ChatLog::where('contact_id', $contactId)
            ->where('deleted_at', null)
            ->orderBy('created_at', 'desc')
            // رسائل الثانية الواحدة بترتيب كتابتها: السجلّ المستورد يحمل مئات
            // الدفعات في الثانية نفسها، وبلا هذا يتبدّل ترتيبها بين صفحة وأخرى.
            ->orderBy('id', 'desc')
          
			->when($createdAt, function ($q) use ($createdAt) {
				$q->where('created_at', '>=', $createdAt);
			})
			->when(count($entityTypes), function ($q) use ($entityTypes) {
				$q->whereIn('entity_type', $entityTypes);
			})
			;

        $chatLogs = ($page && $perPage)
            ? $query->paginate($perPage, ['*'], 'page', $page)
            : $query->get();

        $chatIds = $chatLogs->where('entity_type', 'chat')->pluck('entity_id')->unique()->filter()->values()->all();
        $ticketIds = $chatLogs->where('entity_type', 'ticket')->pluck('entity_id')->unique()->filter()->values()->all();
        $noteIds = $chatLogs->where('entity_type', 'notes')->pluck('entity_id')->unique()->filter()->values()->all();

        $chatsMap = !empty($chatIds)
            // المرسل للفقاعة اسمه فقط (senderName.js): لا بريده ولا هاتفه.
            ? Chat::with('media', 'user:id,first_name,last_name', 'logs')->whereIn('id', $chatIds)->get()->keyBy('id')
            : collect();
        $ticketLogsMap = !empty($ticketIds)
            ? ChatTicketLog::whereIn('id', $ticketIds)->get()->keyBy('id')
            : collect();
        $notesMap = !empty($noteIds)
            ? ChatNote::whereIn('id', $noteIds)->get()->keyBy('id')
            : collect();

        $chats = [];
        foreach ($chatLogs as $chatLog) {
            $value = null;
            if ($chatLog->entity_type === 'chat') {
                $value = $chatsMap->get($chatLog->entity_id);
            } elseif ($chatLog->entity_type === 'ticket') {
                $value = $ticketLogsMap->get($chatLog->entity_id);
            } elseif ($chatLog->entity_type === 'notes') {
                $value = $notesMap->get($chatLog->entity_id);
            }
            $chats[] = [['type' => $chatLog->entity_type, 'value' => $value]];
        }

        $isPaginated = $chatLogs instanceof \Illuminate\Pagination\LengthAwarePaginator;

        return [
            'messages' => array_reverse($chats),
            'hasMoreMessages' => $isPaginated ? $chatLogs->hasMorePages() : false,
            'nextPage' => $isPaginated ? $chatLogs->currentPage() + 1 : null,
        ];
    }
	
    /** عمر الفاصل بين فحصين لتذاكر القائمة لكل منشأة. */
    public const TICKET_BACKFILL_SECONDS = 120;

    /**
     * ensureChatTicketsExist مرّة كل دقيقتين لكل منشأة لا مع كل تحميل.
     *
     * الفحص يمرّ على كل جهات الاتصال التي راسلت المنشأة (عشرات الآلاف عند
     * العملاء الكبار) ولا يجد شيئاً في الغالب: التذاكر تُنشأ عند أول رسالة
     * واردة، وهذا يلحق فقط بمن راسلناهم أولاً. دقيقتان تأخير هنا لا تُخفي
     * محادثة: من لا تذكرة له يظهر في «الكل» أصلاً.
     */
    private function ensureChatTicketsExistThrottled(): void
    {
        if (\Illuminate\Support\Facades\Cache::add('chat_tickets_backfill:' . (int) $this->organizationId, 1, self::TICKET_BACKFILL_SECONDS)) {
            $this->ensureChatTicketsExist();
        }
    }

    private function ensureChatTicketsExist()
    {
        $contactsWithoutTickets = DB::table('contacts')
            ->select('contacts.id')
            ->where('contacts.organization_id', $this->organizationId)
            ->whereNull('contacts.deleted_at')
            ->whereNotNull('contacts.latest_chat_created_at')
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')
                    ->from('chat_tickets')
                    ->whereColumn('chat_tickets.contact_id', 'contacts.id');
            })
            ->limit(500)
            ->pluck('id');

        if ($contactsWithoutTickets->isEmpty()) {
            return;
        }

        $now = now();
        $ticketsData = $contactsWithoutTickets->map(function ($contactId) use ($now) {
            return [
                'contact_id' => $contactId,
                'assigned_to' => null,
                'status' => 'open',
                'is_latest' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        })->toArray();

        collect($ticketsData)->chunk(500)->each(function ($chunk) {
            // insertOrIgnore يتخطّى الصفّ الذي يخالف القيد الفريد على «التذكرة الأحدث»
            // (uq_chat_tickets_single_latest): إن سبقتنا ProcessTicketAssignmentJob
            // إلى هذه الجهة لا تُنشأ ثانية. قبل القيد كان «ignore» بلا أثر لأن الجدول
            // لا يمنع شيئاً، فتُنتج صفحتان تُفتحان معاً — أو هذه الصفحة والـ job —
            // تذكرتين بـ is_latest = 1 ويظهر العميل مرتين في القائمة.
            DB::table('chat_tickets')->insertOrIgnore($chunk->toArray());
        });
    }
    public function blockContact(Organization $organization, Contact $contact)
    {
        $this->assertConversationAccess($contact);

        // الحظر على مستوى المنصّة متاح في واتساب وحدها. غيرها يحتاج قراراً
        // منتَجياً (حظر محلّي يمنع الإرسال من عندنا دون أن يعلم العميل)
        // ولم يُطلب بعد، فنرفض بوضوح.
        if ($rejection = $this->guardCapability($contact, 'blockContact', __('Blocking a contact'))) {
            return $rejection;
        }

        $metadata = json_decode($organization->metadata);
        //  $organizationId = $organization->id;
        $config = json_decode(Organization::where('id', $this->organizationId)->first()->metadata?:'{}', true);
    
        if (empty($metadata) || empty($metadata->whatsapp->access_token) || !isset($config['whatsapp'])) {
            return response()->json([
                'success' => false,
                'message' => 'Access token not found',
            ]);
        }
         
        
        //		  $accessToken = $config['whatsapp']['access_token'] ?? null;
        $apiVersion = config('graph.api_version');
        //          $appId = $config['whatsapp']['app_id'] ?? null;
        $phoneNumberId = $config['whatsapp']['phone_number_id'] ?? null;
        $wabaId = $config['whatsapp']['waba_id'] ?? null;

        
    

        $client = new Client();
        try {
            $url = "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/block_users";
            $requestData = [
                'messaging_product' => 'whatsapp',
                'block_users' => [
                    [
                        'user' => $contact->phone
                    ]
                ]
            ];
    
            $requestOptions = [
                'headers' => [
                    'Authorization' => 'Bearer ' . $metadata->whatsapp->access_token,
                ],
                'json' => $requestData
            ];
    
            $response = $client->request('POST', $url, $requestOptions);
            $result = json_decode($response->getBody()->getContents(), true);
            
            if (isset($result['errors']['code']) && $result['errors']['code'] ==139100) {
                return [
                    'status'=>false ,
                    'message'=>__('Cannot block contact. They must have messaged you within the last 24 hours.')
                ];
            }
            if (isset($result['errors']['code'])) {
    
                return [
                    'status'=>false ,
                    'message'=>__('Cannot block contact.')
                ];
            }
        
            if (!empty($result['block_users']['added_users'])) {
                $contact->markAsBlocked();
                return [
                    'status' => true,
                    'message' => __('Contact blocked successfully'),
                ];
            }
        
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            
            // للحصول على رسالة الخطأ الكاملة
            $response = $e->getResponse();
            $errorBody = $response->getBody()->getContents();
            $errorData = json_decode($errorBody, true);
            return [
                      'status'=>false ,
                      'message'=>__('Cannot block contact.')
                  ];
          
        }
    }
    public function unBlockContact(Organization $organization, Contact $contact)
    {
        $this->assertConversationAccess($contact);
        $metadata = json_decode($organization->metadata);
        //  $organizationId = $organization->id;
        $config = json_decode(Organization::where('id', $this->organizationId)->first()->metadata?:'{}', true);
    
        if (empty($metadata) || empty($metadata->whatsapp->access_token) || !isset($config['whatsapp'])) {
            return response()->json([
                'success' => false,
                'message' => 'Access token not found',
            ]);
        }
         
        
        //		  $accessToken = $config['whatsapp']['access_token'] ?? null;
        $apiVersion = config('graph.api_version');
        //          $appId = $config['whatsapp']['app_id'] ?? null;
        $phoneNumberId = $config['whatsapp']['phone_number_id'] ?? null;
   //     $wabaId = $config['whatsapp']['waba_id'] ?? null;

        
    

        $client = new Client();
        try {
            $url = "https://graph.facebook.com/{$apiVersion}/{$phoneNumberId}/block_users";
            $requestData = [
                'messaging_product' => 'whatsapp',
                'block_users' => [
                    [
                        'user' => $contact->phone
                    ]
                ]
            ];
    
            $requestOptions = [
                'headers' => [
                    'Authorization' => 'Bearer ' . $metadata->whatsapp->access_token,
                ],
                'json' => $requestData
            ];
            $response = $client->request('DELETE', $url, $requestOptions);
            $result = json_decode($response->getBody()->getContents(), true);
            if (isset($result['block_users']['removed_users']) && count($result['block_users']['removed_users'])) {
                $contact->markAsUnBlocked();
                return [
                    'status' => true,
                    'message' => __('Contact unblocked successfully'),
                ];
            }
            return [
                        'status'=>false ,
                        'message'=>__('Cannot unblock contact')
                    ];
        
        
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            
            // للحصول على رسالة الخطأ الكاملة
            $response = $e->getResponse();
            $errorBody = $response->getBody()->getContents();
            $errorData = json_decode($errorBody, true);
            return [
                      'status'=>false ,
                      'message'=>__('Cannot unblock contact')
                  ];
          
        }
    }

    /**
     * مصفوفة مختصرة للـ contact المستخدم في صفحة المحادثة فقط (بدل إرسال الـ model كاملاً).
     * المفاتيح مأخوذة من: Index.vue، ChatHeader، ChatForm، ContactInfo، CampaignForm.
     */
    public static function contactPayloadForChatView(Contact $contact): array
    {
        $messagingWindow = MessagingWindowHelper::payloadForContact($contact);

        return array_merge(
            $contact->only([
                'id',
                'uuid',
                'is_blocked',
                'first_name',
                'last_name',
                'email',
                'metadata',
                'is_favorite',
                'address',
                'location',
                'avatar',
                'channel',
            ]),
            $messagingWindow,
            [
                // القدرات تصل الواجهة لتُخفي ما لا تدعمه القناة بدل أن
                // تعرض زرّ قوالب يرمي خطأً عند الضغط.
                'channel_capabilities' => app(ChannelManager::class)
                    ->capabilities($contact->channel ?? Channel::DEFAULT)
                    ->toArray(),
                // بدونه يصل الـ prop undefined فيظهر المفتاح مطفأً بعد كل reload
                // رغم أن الحفظ في قاعدة البيانات سليم.
                'ai_assistance_enabled' => (bool) $contact->ai_assistance_enabled,
                'full_name' => $contact->full_name,
                'formatted_phone_number' => $contact->formatted_phone_number,
                // كارت «الزائر» للمحادثة المباشرة: من أين جاء وبماذا يتصفّح.
                'webchat_visitor' => ($contact->channel ?? null) === Channel::WEBCHAT
                    ? $contact->webchatVisitor?->agentView(Contact::contactPhoneNumberShouldEncrypted())
                    : null,
                'contact_groups' => $contact->relationLoaded('contactGroups')
                    ? $contact->contactGroups->map(fn ($g) => ['id' => $g->id, 'name' => $g->name])->values()->all()
                    : [],
                'contact_categories' => $contact->relationLoaded('contactCategories')
                    ? $contact->contactCategories->map(fn ($c) => [
                        'id' => $c->id,
                        'uuid' => $c->uuid,
                        'name' => $c->name,
                        'background_color' => $c->background_color ?? '#22c55e',
                        'text_color' => $c->text_color ?? '#ffffff',
                    ])->values()->all()
                    : [],
            ]
        );
    }
}
