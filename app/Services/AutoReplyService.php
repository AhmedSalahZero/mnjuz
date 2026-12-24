<?php

namespace App\Services;

use App\Helpers\DateTimeHelper;
use App\Helpers\WebhookHelper;
use App\Http\Resources\AutoReplyResource;
use App\Models\AutoReply;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\LocationRequest\TemplateLocationButton;
use App\Services\Chat\ChatReadService;
use App\Services\ContactPlaceholderService;
use App\Services\MediaService;
use App\Services\WhatsappService;
use App\Services\Messaging\AutomationChannels;
use App\Services\Messaging\AutomationTransport;
use App\Services\Messaging\Contracts\AutomationSender;
use App\Services\Subscription\PlanChannels;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Validator;

class AutoReplyService
{
    /** نوع الردّ الذي يطلب موقع العميل. */
    public const REPLY_LOCATION_REQUEST = 'location_request';

    public function getRows(object $request)
    {
        $organizationId = session()->get('current_organization');
        $model = new AutoReply;
        $searchTerm = $request->query('search');

        return AutoReplyResource::collection($model->listAll($organizationId, $searchTerm));
    }

    public function store(object $request, $uuid = null)
    {
        $model = $uuid == null ? new AutoReply : AutoReply::where('uuid', $uuid)->first();
        $model['name'] = $request->name;
        $model['trigger'] = $request->trigger;
        $model['match_criteria'] = $request->match_criteria;
        // StoreAutoReply: قناة واحدة على الأقل إن أُرسلت. وبلا مفتاح (صفحة فُتحت
        // قبل التحديث) يبقى ما اختير، والجديد يأخذ القنوات الافتراضية.
        if ($request->has('channels')) {
            $model['channels'] = AutomationChannels::normalize($request->input('channels'));
        } elseif (!$model->exists) {
            $model['channels'] = AutomationChannels::defaults();
        }

        $metadata['type'] = $request->response_type;
        if($request->response_type === 'image' || $request->response_type === 'audio'){
            if($request->hasFile('response')){
                $storage = Setting::where('key', 'storage_system')->first()->value;
                $fileName = $request->file('response')->getClientOriginalName();
                $fileContent = $request->file('response');

                if($storage === 'local'){
                    $file = Storage::disk('local')->put('public', $fileContent);
                    $mediaFilePath = $file;
                    $mediaUrl = rtrim(config('app.url'), '/') . '/media/' . ltrim($mediaFilePath, '/');
                } else if($storage === 'aws') {
                    $filePath = 'uploads/media/received'  . session()->get('current_organization') . '/' . $fileName;
                    $file = Storage::disk('s3')->put($filePath, $fileContent, 'public');
                    $mediaFilePath = Storage::disk('s3')->url($filePath);
                    $mediaUrl = $mediaFilePath;
                }

                $uploadedMedia = MediaService::upload($request->file('response'));

                $metadata['data']['file']['name'] = $fileName;
                $metadata['data']['file']['location'] = $mediaFilePath;
                $metadata['data']['file']['url'] = $mediaUrl;
            } else {
                $media = json_decode($model->metadata)->data;
                $metadata['data']['file']['name'] = $media->file->name;
                $metadata['data']['file']['location'] = $media->file->location;
                $metadata['data']['file']['url'] = $media->file->url;
            }
        } else if($request->response_type === 'text' || $request->response_type === self::REPLY_LOCATION_REQUEST) {
            // طلب الموقع يحمل نصّ جسم كالنصّ العادي؛ الفرق في كيفية إرساله لا
            // في ما يُخزَّن، فيتشاركان نفس المفتاح.
            $metadata['data']['text'] = $request->response;
        } else {
            $metadata['data']['template'] = $request->response;
        }

        $model['metadata'] = json_encode($metadata);
        $model['updated_at'] =  now();

        if($uuid === null){
            $model['organization_id'] = session()->get('current_organization');
            $model['created_by'] = auth()->user()->id;
            $model['created_at'] =  now();
        }

        $model->save();

        // Prepare a clean contact object for webhook
        $cleanModel = $model->makeHidden(['id', 'organization_id', 'created_by']);

        // Trigger webhook
        WebhookHelper::triggerWebhookEvent($uuid === null ? 'autoreply.created' : 'autoreply.updated', $cleanModel);
    }

    public function destroy($uuid)
    {
        AutoReply::where('uuid', $uuid)->update([
            'deleted_by' => auth()->user()->id,
            'deleted_at' => now()
        ]);

        // Trigger webhook
        WebhookHelper::triggerWebhookEvent('autoreply.deleted', [
            'list' => [
                'uuid' => $uuid,
                'deleted_at' => now()->toISOString()
            ],
        ]);
    }

    public function checkAutoReply(Chat $chat, $isNewContact)
    {
        // واتساب دائماً، وغيرها بحسب config/messaging.php. قبل أي شيء: لا
        // flow يبدأ، ولا مساعد ذكي يدفع لـ OpenAI ثمن ردٍّ لن يصل.
        if (!AutomationChannels::allowsChannel($chat->channel ?? null)) {
            return;
        }

        // قناة أقفلتها الباقة، ولو كان الرد في الطابور قبل القفل.
        if (!PlanChannels::allows((int) $chat->organization_id, $chat->channel ?? null)) {
            return;
        }

        // ضغطة زرّ «طلب الموقع» في قالب: أجابها ProcessIncomingMessageJob
        // بطلب الموقع، ولا يجيبها مسار ولا مساعد ذكي.
        if ($this->isLocationButtonTap($chat)) {
            return;
        }

        // موقعٌ شاركه العميل: يُجيب خطوة «طلب الموقع» في مسار وحدها. لم يكن
        // يصل إلى الأتمتة أصلاً، فلا ردٌّ آلي ولا مساعد ذكي عليه.
        if ($this->chatType($chat) === 'location') {
            $this->replyToSharedLocation($chat, $isNewContact);

            return;
        }

        $organizationId = $chat->organization_id;
		// logger('inside check auto reply: ' . $organizationId . ' ' . $chat->id . ' ' . $isNewContact);
        $this->replySequence($organizationId, $chat, $isNewContact);
    }

    private function replySequence($organizationId, $chat, $isNewContact)
    {
        $organizationConfig = Organization::where('id', $organizationId)->first();
        $metadataArray = $organizationConfig->metadata ? json_decode($organizationConfig->metadata, true) : [];
        $activeFlow = false;
        $modulePath = base_path('modules/FlowBuilder');
        
        if (File::exists($modulePath)) {
            if (class_exists(\Modules\FlowBuilder\Services\FlowExecutionService::class)) {
                $query = new \Modules\FlowBuilder\Services\FlowExecutionService($organizationId);
                $activeFlow = $query->hasActiveFlow($chat);
            }
        }

        // Use the response sequence from metadata or fallback to default
        $response_sequence = $metadataArray['automation']['response_sequence'] ?? ['Basic Replies', 'Automated Flows', 'AI Reply Assistant'];

        // الـ flow الجاري يُجيب أوّلاً، ثم بقية الترتيب إن لم يتولَّ الرسالة.
        // كان وحده في الترتيب: من أنهى الـ flow أو كتب نصّاً حرّاً أمام أزراره
        // تضيع رسالته بلا ردّ، والمساعد الذكي والردود الآلية مغلقة عنه.
        if ($activeFlow) {
            $response_sequence = array_values(array_unique(array_merge(['Automated Flows'], $response_sequence)));
        }

        // Define mapping of sequence items to functions
        $sequenceFunctions = [
            'Basic Replies' => function() use ($chat) {
                return $this->handleBasicReplies($chat);
            },
            'Automated Flows' => function() use ($organizationId, $chat, $isNewContact) {
                return $this->handleAutomatedFlows($organizationId, $chat, $isNewContact);
            },
            'AI Reply Assistant' => function() use ($chat) {
                // المساعد بلا اختيار قنوات بعد: يبقى على واتساب والمحادثة المباشرة.
                if (!AutomationChannels::assistantAllows($chat->channel ?? null)) {
                    return null;
                }

                return $this->handleAIReplyAssistant($chat);
            },
        ];

        // Initialize a variable to hold the response (or handle chaining, etc.)
        $response = null;

        // Iterate through the sequence, applying each function in order
        foreach ($response_sequence as $sequenceItem) {
            if (isset($sequenceFunctions[$sequenceItem])) {
				// logger('inside if'.$sequenceItem);
                $response = $sequenceFunctions[$sequenceItem]();

                // \Log::info($sequenceItem);
                // \Log::info($response);

                if ($response) {
                    // If a response is found, exit the loop
                    break;
                }
            }
        }

        // An automated reply was sent to the customer, so treat the inbound
        // messages as read — unless the organization turned that off in the
        // ticket settings to keep the conversation in Unread for employees.
        if ($response && ChatReadService::autoReplyMarksRead($metadataArray)) {
            ChatReadService::markInboundAsRead((int) $chat->contact_id, (int) $organizationId);
        }

        return $response;
    }

    private function replyToSharedLocation(Chat $chat, $isNewContact): void
    {
        if (!File::exists(base_path('modules/FlowBuilder'))
            || !class_exists(\Modules\FlowBuilder\Services\FlowExecutionService::class)) {
            return;
        }

        $flows = new \Modules\FlowBuilder\Services\FlowExecutionService($chat->organization_id);

        if (!$flows->isAwaitingLocation($chat) || !$flows->executeFlow($chat, $isNewContact, '')) {
            return;
        }

        $metadata = json_decode((string) Organization::where('id', $chat->organization_id)->value('metadata'), true) ?: [];

        if (ChatReadService::autoReplyMarksRead($metadata)) {
            ChatReadService::markInboundAsRead((int) $chat->contact_id, (int) $chat->organization_id);
        }
    }

    private function chatType($chat): ?string
    {
        $metadata = json_decode((string) $chat->metadata, true);

        return is_array($metadata) && is_string($metadata['type'] ?? null) ? $metadata['type'] : null;
    }

    private function isLocationButtonTap($chat): bool
    {
        $metadata = json_decode((string) $chat->metadata, true);

        return is_array($metadata)
            && ($metadata['type'] ?? null) === 'button'
            && TemplateLocationButton::isReservedPayload($metadata['button']['payload'] ?? null);
    }

    private function extractTextFromChat($chat): string
    {
        $metadata = json_decode($chat->metadata, true);
        if (!is_array($metadata) || empty($metadata['type'])) {
            return '';
        }

        $type = $metadata['type'];

        if ($type === 'text') {
            return $metadata['text']['body'] ?? '';
        }

        if ($type === 'button') {
            $payload = $metadata['button']['payload'] ?? '';

            // payload زرّ «طلب الموقع» رمزٌ داخلي لا كلام عميل.
            return TemplateLocationButton::isReservedPayload($payload)
                || \App\Services\Lumora\LumoraTemplateButton::isReservedPayload($payload)
                || \App\Services\Salla\SallaTemplateButton::isReservedPayload($payload) ? '' : $payload;
        }

        if ($type === 'interactive') {
            $interactiveType = $metadata['interactive']['type'] ?? '';
            if ($interactiveType === 'button_reply') {
                return $metadata['interactive']['button_reply']['title'] ?? '';
            }
            if ($interactiveType === 'list_reply') {
                return $metadata['interactive']['list_reply']['title'] ?? '';
            }
        }

        return '';
    }

    private function handleBasicReplies($chat)
    {
        $organizationId = $chat->organization_id;
        $text = $this->extractTextFromChat($chat);
        $receivedMessage = " " . $text;

        //Check basic reply flow
        $autoReplies = AutoReply::where('organization_id', $organizationId)
            ->where('deleted_at', null)
            ->get();

        foreach ($autoReplies as $autoReply) {
            // ردٌّ اختار التاجر له قنوات غير قناة هذه الرسالة لا يُجرَّب.
            if (!AutomationChannels::covers($autoReply->channels, $chat->channel ?? null)) {
                continue;
            }

            $triggerValues = $this->getTriggerValues($autoReply->trigger);

            foreach ($triggerValues as $trigger) {
                if ($this->checkMatch($receivedMessage, $trigger, $autoReply->match_criteria)) {
                    $this->sendReply($chat, $autoReply);
                    return true;
                }
            }
        }

        return false; // No reply was sent
    }

    private function handleAIReplyAssistant($chat)
    {
        $text = $this->extractTextFromChat($chat);
        $receivedMessage = " " . $text;

        if (file_exists(base_path('modules/IntelliReply/Services/AIResponseService.php'))) {
            // من الحاوية لا new: الخدمة بلا مُنشئ فالسلوك واحد في الإنتاج، ويستطيع
            // الاختبار ربط نسخة تتجاوز البحث بالـ embeddings (مكتبة openai-php
            // لا تمرّ بـ Http::fake) فيمرّ ما سواه كاملاً بلا شبكة.
            $query = app(\Modules\IntelliReply\Services\AIResponseService::class);
            if ($query->handleAIResponse($chat, $receivedMessage)) {
                return true;
            }
        }

        return false; // No reply was sent
    }

    private function handleAutomatedFlows($organizationId, $chat, $isNewContact)
    {
        $text = $this->extractTextFromChat($chat);
        $receivedMessage = " " . $text;

        if (file_exists(base_path('modules/FlowBuilder/Services/FlowExecutionService.php'))) {
				// logger('--start execute flow');
            $query = new \Modules\FlowBuilder\Services\FlowExecutionService($organizationId);
            return $query->executeFlow($chat, $isNewContact, $receivedMessage);
        }
    }

    private function getTriggerValues($trigger)
    {
		// logger('get trigger values');
        return is_string($trigger) && strpos($trigger, ',') !== false
            ? explode(',', $trigger)
            : (array) $trigger;
    }

    private function checkMatch($receivedMessage, $trigger, $criteria)
    {
		//		logger('check matching');
        $normalizedTrigger = trim($trigger);

        if ($criteria === 'exact match') {
	//		logger('inside exact match');
            // Check if the text contains Arabic characters
            $hasArabic = preg_match('/[\p{Arabic}]/u', $receivedMessage . $normalizedTrigger);
            
            if ($hasArabic) {
                // For Arabic text, use exact case-sensitive matching
                return $receivedMessage === " " . $normalizedTrigger;
            } else {
                // For English text, use case-insensitive matching
                return strtolower($receivedMessage) === " " . strtolower($normalizedTrigger);
            }
        } else if ($criteria === 'contains') {
	//				logger('inside contains ');
            $triggerWords = explode(' ', $normalizedTrigger);
            
            // Check if the text contains Arabic characters
            $hasArabic = preg_match('/[\p{Arabic}]/u', $receivedMessage . $normalizedTrigger);
            
            if ($hasArabic) {
                // For Arabic text, use simple string matching without word boundaries
                foreach ($triggerWords as $word) {
                    if (strpos($receivedMessage, $word) !== false) {
				//				logger('good found ');
                        return true;
                    }
                }
			//			logger('not found !');
                return false;
            } else {
                // For non-Arabic text, use case-insensitive regex approach
                $pattern = '/\b(' . implode('|', array_map('preg_quote', $triggerWords)) . ')\b/i';
				$patternFound = preg_match($pattern, strtolower($receivedMessage)) === 1;
				if($patternFound){
			//		logger('pattern found !');
					}else{
			//		logger('pattern not found !');
				}
                return $patternFound ;
            }
        }
    
        return false;
    }

    protected function sendReply(Chat $chat, AutoReply $autoreply)
    {
	//	logger('send replay');
        $contact = Contact::where('id', $chat->contact_id)->first();
        $organization_id = $chat->organization_id;
        $metadata = json_decode($autoreply->metadata);
        $replyType = $metadata->type;

        if($replyType === 'text'){
	//		logger('inside text');
            $message = trim($this->replacePlaceholders($organization_id, $contact->uuid, $metadata->data->text ?? ''));
            if ($message === '') {
                return;
            }
            $this->senderFor($contact, $organization_id)->sendMessage($contact->uuid, $message);
        } else if($replyType === self::REPLY_LOCATION_REQUEST){
            // رسالة تفاعلية بزرّ «إرسال الموقع». تخضع لنافذة الأربع وعشرين
            // ساعة كأي رسالة عادية — ونحن هنا نردّ على رسالة واردة للتوّ،
            // فالنافذة مفتوحة قطعاً.
            $message = trim($this->replacePlaceholders($organization_id, $contact->uuid, $metadata->data->text ?? ''));
            if ($message === '') {
                return;
            }
            $this->senderFor($contact, $organization_id)->sendMessage(
                $contact->uuid,
                $message,
                null,
                WhatsappService::TYPE_LOCATION_REQUEST
            );
        } else if($replyType === 'audio' || $replyType === 'image'){
	//		logger('inside audio image');
            $location = strpos($metadata->data->file->location, 'public\\') === 0 ? 'local' : 'amazon';
            $this->senderFor($contact, $organization_id)->sendMedia($contact->uuid, $replyType, $metadata->data->file->name, $metadata->data->file->location, $metadata->data->file->url, $location);
        }
    }

    /**
     * واتساب: الخدمة نفسها كما كانت تُبنى لكل ردّ. وغيرها: ناقل القنوات.
     */
    private function senderFor(?Contact $contact, $organizationId): AutomationSender
    {
        return AutomationTransport::for($contact, fn () => $this->initializeWhatsappService($organizationId));
    }

    private function initializeWhatsappService($organizationId)
    {
//		logger('inside initializeWhatsappService');
        $config = Organization::where('id', $organizationId)->first()->metadata;
        $config = $config ? json_decode($config, true) : [];

        $accessToken = $config['whatsapp']['access_token'] ?? null;
        $apiVersion = config('graph.api_version');
        $appId = $config['whatsapp']['app_id'] ?? null;
        $phoneNumberId = $config['whatsapp']['phone_number_id'] ?? null;
        $wabaId = $config['whatsapp']['waba_id'] ?? null;

        return new WhatsappService($accessToken, $apiVersion, $appId, $phoneNumberId, $wabaId, $organizationId);
    }

    private function replacePlaceholders($organizationId, $contactUuid, $message)
    {
        return ContactPlaceholderService::replace((int) $organizationId, $contactUuid, $message);
    }
}
