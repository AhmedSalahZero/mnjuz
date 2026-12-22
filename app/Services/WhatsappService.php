<?php

namespace App\Services;

use App\Events\NewChatEvent;
use App\Helpers\DateTimeHelper;
use App\Helpers\WebhookHelper;
use App\Models\Campaign;
use App\Models\Chat;
use App\Models\ChatLog;
use App\Models\ChatMedia;
use App\Models\ChatStatusLog;
use App\Models\Contact;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\Broadcasting\BroadcastProvider;
use App\Services\Carousel\CarouselDefinition;
use App\Services\Carousel\CarouselPayloadBuilder;
use App\Services\Messaging\Channel;
use App\Services\Messaging\ChannelOutboundSender;
use App\Services\Subscription\PlanChannels;
use App\Models\Template;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Request;
use App\Support\JsonText;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Session;

class WhatsappService implements \App\Services\Messaging\Contracts\AutomationSender
{
    /** مهلتا طلبات Graph بالثواني (sendHttpRequest). */
    public const GRAPH_CONNECT_TIMEOUT = 10;
    public const GRAPH_TIMEOUT = 30;

    private $accessToken;
    private $apiVersion;
    private $appId;
    private $phoneNumberId;
    private $organizationId;
    private $wabaId;

    public function __construct($accessToken, $apiVersion, $appId, $phoneNumberId, $wabaId, $organizationId)
    {
        $this->accessToken = $accessToken;
        $this->apiVersion = $apiVersion;
        $this->appId = $appId;
        $this->phoneNumberId = $phoneNumberId;
        $this->wabaId = $wabaId;
        $this->organizationId = $organizationId;
        // مصدر واحد يحمل المزوّد الفعّال بإعداده كاملاً — العنوان والمنفذ
        // معه، فلا يعود البثّ إلى سحابة Pusher بمجرّد إعادة كتابة الإعداد.
        BroadcastProvider::apply();
    }

	/** @var array<string, array{index: int, uuid: string}|null> زرّ «طلب الموقع» لكل قالب (withLocationRequestPayload). */
	private array $locationButtonCache = [];

	/** نوع رسالة طلب الموقع كما نمرّره داخلياً إلى sendMessage. */
	public const TYPE_LOCATION_REQUEST = 'location request';

	/** نوع رسالة «إرسال موقعنا» كما نمرّره داخلياً إلى sendMessage. */
	public const TYPE_LOCATION = 'location';

	/** أقصى طول لاسم الموقع وعنوانه النصّي كما تقبله Meta. */
	public const LOCATION_NAME_MAX = 1000;
	public const LOCATION_ADDRESS_MAX = 1000;

	/** أقصى طول لنصّ الجسم كما تفرضه Meta. */
	public const LOCATION_REQUEST_MAX_BODY = 1024;

	/**
	 * حمولة رسالة «طلب الموقع» كما تنصّ عليها وثيقة Meta بالضبط.
	 *
	 * فُصلت عن sendMessage لتُختبر بلا شبكة: شكل الحمولة هو العقد مع Meta،
	 * وأي انحراف فيه يُرفض الطلب برسالة غامضة.
	 *
	 * النصّ يصل منقّى من المُستدعي — كما تفعل بقية الأنواع — فتبقى هذه الدالّة
	 * نقيّةً بلا حاجة إلى حاوية Laravel.
	 *
	 * @return array{type: string, interactive: array}
	 */
	/**
	 * هل لجهة الاتصال رقم يصلح للإرسال؟
	 *
	 * contacts.phone يقبل NULL، وجهات الاتصال القادمة من webhook كانت تُحفظ
	 * بلا رقم كلّما رفضت libphonenumber صيغة wa_id. والإرسال إلى واحدة منها
	 * يضع to=null في طلب Graph API، فترّد Meta برمز 100 ورسالة
	 * «The parameter to is required» — وتُعيد الوظيفة المحاولة ثلاثاً على
	 * شيء لن يتغيّر. نمنع الطلب من أصله ونكتب سبباً مفهوماً.
	 */
	public static function isSendableNumber(?Contact $contact): bool
	{
		return $contact !== null && trim((string) $contact->phone) !== '';
	}

	public static function buildLocationRequestPayload(string $to, string $bodyText): array
	{
		$body = $bodyText;

		// القصّ بالمحارف لا بالبايتات: العربي حرفان بايتياً، فالقصّ الخام يشطر
		// الحرف ويُنتج نصّاً تالفاً.
		if (mb_strlen($body) > self::LOCATION_REQUEST_MAX_BODY) {
			$body = mb_substr($body, 0, self::LOCATION_REQUEST_MAX_BODY);
		}

		return [
			'type' => 'interactive',
			'interactive' => [
				'type' => 'location_request_message',
				'body' => ['text' => $body],
				'action' => ['name' => 'send_location'],
			],
		];
	}

	/**
	 * حمولة رسالة الموقع الصادرة كما تنصّ عليها وثيقة Meta بالضبط.
	 *
	 * فُصلت عن sendMessage لتُختبر بلا شبكة — كما فُعل مع طلب الموقع: شكل
	 * الحمولة هو العقد مع Meta، وأي انحراف فيه يُرفض الطلب برسالة غامضة.
	 *
	 * الإحداثيات تُرسل أرقاماً لا نصوصاً: Meta ترفض السلاسل النصّية هنا.
	 * name و address اختياريان، وإرسالهما فارغين يُظهر بطاقةً بلا عنوان،
	 * فنُسقطهما بدل تمرير سلسلة فارغة.
	 *
	 * @param  array{latitude: mixed, longitude: mixed, name?: ?string, address?: ?string}  $location
	 * @return array{type: string, location: array}
	 */
	public static function buildLocationPayload(array $location): array
	{
		$payload = [
			'latitude' => round((float) $location['latitude'], 8),
			'longitude' => round((float) $location['longitude'], 8),
		];

		// القصّ بالمحارف لا بالبايتات: العربي حرفان بايتياً، فالقصّ الخام
		// يشطر الحرف ويُنتج نصّاً تالفاً — نفس علّة طلب الموقع.
		$name = trim((string) ($location['name'] ?? ''));
		if ($name !== '') {
			$payload['name'] = mb_substr($name, 0, self::LOCATION_NAME_MAX);
		}

		$address = trim((string) ($location['address'] ?? ''));
		if ($address !== '') {
			$payload['address'] = mb_substr($address, 0, self::LOCATION_ADDRESS_MAX);
		}

		return [
			'type' => 'location',
			'location' => $payload,
		];
	}

	/**
	 * هل الإحداثيات صالحة للإرسال؟
	 *
	 * خط العرض صفر وخط الطول صفر نقطة حقيقية في المحيط الأطلسي، لكنها في
	 * الواقع دائماً حقلٌ لم يُملأ — فنرفضها كي لا يُرسَل موقع «Null Island».
	 */
	public static function isUsableLocation($location): bool
	{
		if (!is_array($location)) {
			return false;
		}

		$latitude = $location['latitude'] ?? null;
		$longitude = $location['longitude'] ?? null;

		if (!is_numeric($latitude) || !is_numeric($longitude)) {
			return false;
		}

		$latitude = (float) $latitude;
		$longitude = (float) $longitude;

		if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
			return false;
		}

		return !($latitude === 0.0 && $longitude === 0.0);
	}

	 public function sendMessage($contactUuId, $messageContent, $userId = NULL, $type="text", $buttons = [], $header = [], $footer = null, $buttonLabel = null, $location = null)
    {
		$tempMessageId = Request()->get('tempMessageId');
		$messageUUID = Request()->get('msg_uuid');
		$messageContent = $this->normalizeOutboundText($messageContent);
		if ($type === 'text' && $messageContent === '') {
			return (object) ['success' => false, 'message' => __('Message cannot be empty.')];
		}
		// رسالة الموقع لا تمرّ بـSendTextMessageJob: توقيع الـjob لا يحمل
		// الإحداثيات، فتمريرها عبره يُسقطها ويُرسل رسالة نصّية فارغة.
		if ($type !== self::TYPE_LOCATION && $tempMessageId !== null && $tempMessageId !== '') {
			\App\Jobs\SendTextMessageJob::dispatch(
				$this->organizationId,
				$contactUuId,
				$messageContent,
				$userId,
				$type,
				$buttons,
				$header,
				$footer,
				$buttonLabel,
				$messageUUID,
				$tempMessageId
			)->onQueue('high');
			return null;
		}

		return $this->executeSendMessage(
			$contactUuId,
			$messageContent,
			$userId,
			$type,
			$buttons,
			$header,
			$footer,
			$buttonLabel,
			$messageUUID,
			$tempMessageId,
			$location
		);
    }

	/**
	 * أقفلت باقة المنشأة واتساب: لا يخرج شيء ولو كانت الرسالة في الطابور قبل القفل.
	 * null = مفتوح.
	 */
	private function planRefusal(): ?object
	{
		return PlanChannels::allows((int) $this->organizationId, Channel::WHATSAPP)
			? null
			: ChannelOutboundSender::failure(PlanChannels::message(Channel::WHATSAPP), PlanChannels::CODE);
	}

	/**
	 * تنفيذ إرسال الرسالة النصية فعلياً (يُستدعى من الـ job أو مباشرة).
	 * تفادي تسلسل الـ closure والـ WhatsappService في الـ queue لتقليل استهلاك CPU.
	 */
	public function executeSendMessage(
		$contactUuId,
		$messageContent,
		$userId = null,
		$type = 'text',
		$buttons = [],
		$header = [],
		$footer = null,
		$buttonLabel = null,
		$messageUUID = null,
		$tempMessageId = null,
		$location = null,
		array $chatMetadata = []
	) {
		$contact = Contact::where('uuid', $contactUuId)
			->where('organization_id', $this->organizationId)
			->first();
		if (!$contact) {
			return (object) ['success' => false];
		}

		if (!self::isSendableNumber($contact)) {
			Log::error('WhatsApp send skipped: contact has no phone number', [
				'organization_id' => $this->organizationId,
				'contact_uuid'    => $contactUuId,
				'message_type'    => $type,
			]);

			return (object) ['success' => false, 'message' => __('This contact has no phone number.')];
		}

		if ($refusal = $this->planRefusal()) {
			return $refusal;
		}

		$messageContent = $this->normalizeOutboundText($messageContent);
		if ($type === 'text' && $messageContent === '') {
			return (object) ['success' => false, 'message' => __('Message cannot be empty.')];
		}

		// إحداثيات ناقصة تجعل Meta ترفض الطلب برسالة غامضة؛ نُمسكها هنا
		// لنُرجع سبباً مفهوماً للواجهة بدل خطأ Graph API الخام.
		if ($type === self::TYPE_LOCATION && !self::isUsableLocation($location)) {
			return (object) ['success' => false, 'message' => __('A valid location is required.')];
		}

		$url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
		$headers = $this->setHeaders();

		$requestData['messaging_product'] = 'whatsapp';
		$requestData['recipient_type'] = 'individual';
		$requestData['to'] = $contact->phone;
		if ($type == 'text') {
			$requestData['type'] = 'text';
			$requestData['text']['preview_url'] = true;
			$requestData['text']['body'] = clean($messageContent);
		} else if ($type == self::TYPE_LOCATION) {
			// رسالة موقع صادرة من النشاط التجاري إلى العميل. تصل بطاقةً فيها
			// خريطة يفتحها العميل مباشرةً في تطبيق الخرائط عنده.
			// https://developers.facebook.com/docs/whatsapp/cloud-api/messages/location-messages
			$locationPayload = self::buildLocationPayload($location);
			$requestData = array_merge($requestData, $locationPayload);
		} else if ($type == self::TYPE_LOCATION_REQUEST) {
			// طلب موقع العميل. يقبل body و action فقط — لا header ولا footer،
			// خلافاً لبقية الأنواع التفاعلية، وإرسالهما يجعل Meta ترفض الطلب.
			// https://developers.facebook.com/documentation/business-messaging/whatsapp/messages/location-request-messages/
			$requestData = array_merge($requestData, self::buildLocationRequestPayload($contact->phone, clean($messageContent)));
		} else if (in_array($type, self::INTERACTIVE_TYPES, true)) {
			$requestData = array_merge($requestData, self::buildInteractivePayload(
				$type,
				clean($messageContent),
				$buttons,
				$header,
				$footer !== null ? clean($footer) : null,
				$buttonLabel
			));
		}

		$responseObject = $this->sendHttpRequest('POST', $url, $requestData, $headers);

		if ($responseObject->success === true) {
			// نُبقي type=text عن عمد: عملاء اليوم يفرّعون على type، وإدخال نوع
			// جديد يُسقط تطبيق الموبايل في فرعه الافتراضي. العلامة الإضافية
			// يتجاهلها القديم وتكفي واجهةً أحدث لتمييز الطلب.
			$response = ['text' => ['body' => clean($messageContent)], 'type' => 'text'];
			if ($type === self::TYPE_LOCATION_REQUEST) {
				$response['location_request'] = true;
			}
			if ($type === self::CTA_URL) {
				$response = self::ctaUrlMetadata(clean($messageContent), $buttons) ?? $response;
			}
			if ($type === self::TYPE_LOCATION) {
				// نفس شكل الموقع الوارد بالضبط (ChatMetadataHelper) — الفقاعة
				// وتطبيق الجوال يفرّعان على type=location ويقرآن الإحداثيات من
				// هنا، فتوحيد الشكل يجعل الصادر يُعرض بلا كود عرض جديد.
				$response = [
					'type' => 'location',
					'location' => $locationPayload['location'],
				];
			}
			// علامات يطلبها المُرسِل الآلي (busy_notice مثلاً) — كـ location_request
			// أعلاه: تُضاف إلى ما يُحفظ ولا تغيّر ما يُرسل.
			if ($chatMetadata !== []) {
				$response = array_replace($response, $chatMetadata);
			}
			$chat = Chat::create([
				'organization_id' => $contact->organization_id,
				'wam_id' => $responseObject->data->messages[0]->id,
				'contact_id' => $contact->id,
				'type' => 'outbound',
				'user_id' => $userId,
				'metadata' => JsonText::encode($response),
				'status' => 'delivered',
				'created_at' => now(),
			]);
			if ($this->isAssignableMessageUuid($messageUUID, $chat->id)) {
				$chat->uuid = $messageUUID;
				$chat->save();
			}

			$chat = Chat::with('contact', 'media')->where('id', $chat->id)->first();
			$responseObject->data->chat = $chat;

			$chatlogId = ChatLog::insertGetId([
				'contact_id' => $contact->id,
				'entity_type' => 'chat',
				'entity_id' => $chat->id,
				'created_at' => now(),
			]);

			$chatLogArray = ChatLog::where('id', $chatlogId)->whereNull('deleted_at')->first();
			$chatArray = [['type' => 'chat', 'value' => $chatLogArray->relatedEntities, 'tempMessageId' => $tempMessageId]];
			event(new NewChatEvent($chatArray, $contact->organization_id));
		}

		WebhookHelper::triggerWebhookEvent('message.sent', ['data' => $responseObject], $contact->organization_id);

		return $responseObject;
	}
  
	//  public function sendMessage($contactUuId, $messageContent, $userId = NULL, $type="text", $buttons = [], $header = [], $footer = null, $buttonLabel = null)
    // {
	// 	logger('send message WhatsappService');
    //     $contact = Contact::where('uuid', $contactUuId)->first();
    //     $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
        
    //     $headers = $this->setHeaders();

    //     $requestData['messaging_product'] = 'whatsapp';
    //     $requestData['recipient_type'] = 'individual';
    //     $requestData['to'] = $contact->phone;
    //     if($type == "text"){
    //         $requestData['type'] = 'text';
    //         $requestData['text']['preview_url'] = true; //If you have added url either http or https a preview will be displayed
    //         $requestData['text']['body'] = clean($messageContent);
    //     } else if($type == "interactive buttons" || $type == "interactive call to action url" || $type == "interactive list"){
    //         $requestData['type'] = 'interactive';

    //         if($type == "interactive buttons"){
    //             $requestData['interactive']['type'] = 'button';
    //         } else if($type == "interactive call to action url"){
    //             $requestData['interactive']['type'] = 'cta_url';
    //         } else if($type == "interactive list"){
    //             $requestData['interactive']['type'] = 'list';
    //         }

    //         if($type == "interactive buttons"){
    //             foreach($buttons as $button){
    //                 $requestData['interactive']['action']['buttons'][] = [
    //                     'type' => 'reply',
    //                     'reply' => [
    //                         'id' => $button['id'],
    //                         'title' => $button['title'],
    //                     ],
    //                 ];
    //             }
    //         } else if($type == "interactive call to action url"){
    //             $requestData['interactive']['action']['name'] = "cta_url";
    //             $requestData['interactive']['action']['parameters'] = $buttons;
    //         } else if($type == "interactive list"){
    //             $requestData['interactive']['action']['sections'] = $buttons;
    //             $requestData['interactive']['action']['button'] = $buttonLabel;
    //         }

    //         if (!empty($header)) {
    //             $requestData['interactive']['header'] = $header;
    //         }

    //         $requestData['interactive']['body']['text'] = clean($messageContent);

    //         if ($footer != null) {
    //             $requestData['interactive']['footer'] = [
    //                 'text' => clean($footer),
    //             ];
    //         }
    //     }

    //     $responseObject = $this->sendHttpRequest('POST', $url, $requestData, $headers);

    //     if($responseObject->success === true){
    //         $response['text']['body'] = clean($messageContent);
    //         $response['type'] = 'text';

    //         $chat = Chat::create([
    //             'organization_id' => $contact->organization_id,
    //             'wam_id' => $responseObject->data->messages[0]->id,
    //             'contact_id' => $contact->id,
    //             'type' => 'outbound',
    //             'user_id' => $userId,
    //             'metadata' => json_encode($response),
    //             'status' => 'delivered',
	// 			'created_at'=>now()
    //         ]);

    //         $chat = Chat::with('contact','media')->where('id', $chat->id)->first();
    //         $responseObject->data->chat = $chat;

    //         $chatlogId = ChatLog::insertGetId([
    //             'contact_id' => $contact->id,
    //             'entity_type' => 'chat',
    //             'entity_id' => $chat->id,
    //             'created_at' =>now()
    //         ]);

    //         $chatLogArray = ChatLog::where('id', $chatlogId)->where('deleted_at', null)->first();
    //         $chatArray = array([
    //             'type' => 'chat',
    //             'value' => $chatLogArray->relatedEntities
    //         ]);
            
    //         event(new NewChatEvent($chatArray, $contact->organization_id));
    //     }

    //     // Trigger webhook
    //     WebhookHelper::triggerWebhookEvent('message.sent', [
    //         'data' => $responseObject,
    //     ], $contact->organization_id);

    //     return $responseObject;
    // }

    /**
     * This function sends a text message via a POST request to the specified phone number using Facebook's messaging API.
     *
     * @param string $phoneNumber The phone number of the recipient.
     * @param string $messageContent The content of the message to be sent.
     * @return mixed Returns the response from the HTTP request.
     */
    public function sendTemplateMessage($contactUuId, $templateContent, $userId = NULL, $campaignId = NULL, $mediaId = NULL , $sendByQueue = false)
    {

        $service = function() use ($contactUuId, $templateContent, $userId, $campaignId, $mediaId){
			
			$contact = Contact::where('uuid', $contactUuId)
				->where('organization_id', $this->organizationId)
				->first();

			if (!self::isSendableNumber($contact)) {
				Log::error('WhatsApp template send skipped: contact has no phone number', [
					'organization_id' => $this->organizationId,
					'contact_uuid'    => $contactUuId,
					'campaign_id'     => $campaignId,
				]);

				return (object) ['success' => false, 'message' => __('This contact has no phone number.')];
			}

			if ($refusal = $this->planRefusal()) {
				return $refusal;
			}

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
        
        $headers = $this->setHeaders();

        $requestData['messaging_product'] = 'whatsapp';
        $requestData['recipient_type'] = 'individual';
        $requestData['to'] = $contact->phone;
        $requestData['type'] = 'template';
        $requestData['template'] = $this->withLocationRequestPayload($templateContent);

        $responseObject = $this->sendHttpRequest('POST', $url, $requestData, $headers);
		// logger('responseObject: ' . json_encode($responseObject));
        if($responseObject->success === true){
          // Meta قبلت الرسالة ووصلت العميل. ما بعدها حفظٌ عندنا: إن رمى استثناءً
          // كان يصعد إلى ProcessSingleCampaignLogJob فيُعلَّم السجلّ فاشلاً
          // ويُعاد إرساله — فتصل العميلَ مرّتين. يُسجَّل الخطأ وتبقى النتيجة نجاحاً
          // بمعرّف الرسالة. الطلب إلى Meta نفسه لم يتغيّر.
          try {
            if($campaignId != NULL){
                $campaign = Campaign::where('id', $campaignId)->first();
                $templateMetadata = json_decode($campaign->metadata);
            }

            $chat = Chat::create([
                'organization_id' => $contact->organization_id,
                'wam_id' => $responseObject->data->messages[0]->id,
                'contact_id' => $contact->id,
                'type' => 'outbound',
                'user_id' => $userId,
                'metadata' => $campaignId != NULL ? $this->buildCampaignTemplateChatMessage($templateMetadata, $contactUuId) : $this->buildTemplateChatMessage($templateContent, $contact),
                'media_id' => $campaignId != NULL ? $this->getMediaIdFromCampaign($campaignId) : $mediaId,
                'status' => isset($responseObject->data->messages[0]->message_status) ? $responseObject->data->messages[0]->message_status : 'sent',
                'created_at' => now()
            ]);



            $responseObject->data->chat = $chat;
            $chatlogId = ChatLog::insertGetId([
                'contact_id' => $contact->id,
                'entity_type' => 'chat',
                'entity_id' => $chat->id,
                'created_at' =>now()
            ]);

            $chatLogArray = ChatLog::where('id', $chatlogId)->where('deleted_at', null)->first();
            $chatArray = array([
                'type' => 'chat',
                'value' => $chatLogArray->relatedEntities
            ]);

            event(new NewChatEvent($chatArray, $contact->organization_id));
          } catch (\Throwable $e) {
            Log::error('WhatsApp template accepted by Meta but saving it failed', [
                'organization_id' => $this->organizationId,
                'contact_uuid' => $contactUuId,
                'campaign_id' => $campaignId,
                'wam_id' => $responseObject->data->messages[0]->id ?? null,
                'error' => $e->getMessage(),
            ]);
          }
        }

        // Trigger webhook
        try {
            WebhookHelper::triggerWebhookEvent('message.sent', [
                'data' => $responseObject,
            ], $contact->organization_id);
        } catch (\Throwable $e) {
            Log::error('WhatsApp template message.sent webhook failed', [
                'organization_id' => $this->organizationId,
                'error' => $e->getMessage(),
            ]);
        }
		return $responseObject;

		};
		if($sendByQueue){
			dispatch($service)->onQueue('high');
		}else{
			$result = $service() ; 
			return $result;
		}
        
    }

    /**
     * زرّ «طلب الموقع»: payload محجوز على زرّه، أيّاً كان مسار الإرسال.
     *
     * المحادثة والحملات والـ API وتطبيق الجوال تمرّ كلّها بهذه الدالّة، فالحقن
     * هنا وحده. والقالب بلا الزرّ — أو أيّ تعثّر في القراءة — يُرجع الحمولة
     * كما وصلت حرفاً بحرف: لا شيء هنا يستحقّ أن يُفشل إرسالاً.
     */
    private function withLocationRequestPayload($templateContent)
    {
        try {
            $content = \App\Services\LocationRequest\TemplateLocationButton::normalizeContent($templateContent);
            $name = $content['name'] ?? null;
            $language = $content['language']['code'] ?? null;

            if (!is_string($name) || !is_string($language)) {
                return $templateContent;
            }

            // مرّة لكل قالب في عمر الخدمة: الحملة ترسل القالب نفسه آلاف المرّات
            // بالخدمة نفسها، فلا استعلام لكل رسالة.
            $cacheKey = $name . '|' . $language;

            if (!array_key_exists($cacheKey, $this->locationButtonCache)) {
                $template = Template::where('organization_id', $this->organizationId)
                    ->where('name', $name)
                    ->where('language', $language)
                    ->whereNull('deleted_at')
                    ->whereNotNull('location_request')
                    ->first(['uuid', 'metadata', 'location_request']);

                $config = $template ? \App\Services\LocationRequest\TemplateLocationButton::decode($template->location_request) : null;
                $index = $config ? \App\Services\LocationRequest\TemplateLocationButton::buttonIndex($template->metadata, $config['text']) : null;

                $this->locationButtonCache[$cacheKey] = $index === null ? null : ['index' => $index, 'uuid' => (string) $template->uuid];
            }

            $button = $this->locationButtonCache[$cacheKey];

            if ($button === null) {
                return $templateContent;
            }

            return \App\Services\LocationRequest\TemplateLocationButton::inject($content, $button['index'], $button['uuid']);
        } catch (\Throwable $e) {
            Log::warning('Location request payload could not be added to the template', [
                'organization_id' => $this->organizationId,
                'error' => $e->getMessage(),
            ]);

            return $templateContent;
        }
    }

    private function getMediaIdFromCampaign($campaignId){
        $campaign = Campaign::where('id', $campaignId)->first();
        $templateMetadata = json_decode($campaign->metadata);
        $mediaId = null;

        if(isset($templateMetadata->media)){
            $mediaId = $templateMetadata->media;
        }

        return $mediaId;
    }

    private function buildCampaignTemplateChatMessage($templateMetadata, $contactUuId){
        $contact = Contact::where('uuid', $contactUuId)
			->where('organization_id', $this->organizationId)
			->first();
        $array = [];
        
        if($templateMetadata->header->format == 'IMAGE' || $templateMetadata->header->format == 'VIDEO' || $templateMetadata->header->format == 'DOCUMENT' || $templateMetadata->header->format == 'LOCATION'){
            $array['type'] = strtolower($templateMetadata->header->format);
        } else {
            $array['type'] = 'text';
        }

        //HEADER
        if(isset($templateMetadata->header->text)){
            $headerText = $templateMetadata->header->text;

            if (isset($templateMetadata->header->parameters) && !empty($templateMetadata->header->parameters)) {
                $headerParameters = $templateMetadata->header->parameters;

                if($headerParameters && count($headerParameters) >= 1){
                    foreach($headerParameters as $index => $parameter){
                        $placeholder = '{{' . ($index + 1) . '}}';
                        $value = $parameter->selection === 'static' ? $parameter->value : $this->getParameters($contact, $parameter->value);

                        $headerText = str_replace($placeholder, $value, $headerText);
                    }
                }
            }

            $array['header']['text'] = $headerText;
        }

        //BODY
        if(isset($templateMetadata->body->text)){
            $bodyText = $templateMetadata->body->text;



            if (isset($templateMetadata->body->parameters) && !empty($templateMetadata->body->parameters)) {
                $bodyParameters = $templateMetadata->body->parameters;



                if($bodyParameters && count($bodyParameters) >= 1){
                    foreach($bodyParameters as $index => $parameter){
                        $placeholder = '{{' . ($index + 1) . '}}';
                        $value = $parameter->selection === 'static' ? $parameter->value : $this->getParameters($contact, $parameter->value);



                        $bodyText = str_replace($placeholder, $value, $bodyText);
                    }
                }


            }

            if($array['type'] == 'text'){
                $array[$array['type']]['body'] = $bodyText;
            } else {
                $array[$array['type']]['caption'] = $bodyText;
            }
        }

        //FOOTER
        if(isset($templateMetadata->footer->text)){
            $array[$array['type']]['footer'] = $templateMetadata->footer->text;
        }

        //BUTTONS
        if(isset($templateMetadata->buttons)){
            foreach($templateMetadata->buttons as $key => $button){
                $array['buttons'][$key]['type'] = $button->type;
                $array['buttons'][$key]['text'] = $button->text;
                $array['buttons'][$key]['value'] = $button->value;

                if(isset($button->parameters)){
                    $array['buttons'][$key]['parameters'] = $button->parameters;
                }
            }
        }

        $array = $this->withCampaignCarousel($array, $templateMetadata, $contact);

        return JsonText::encode($array);
    }

    private function buildTemplateChatMessage($templateContent, $contact){
        //Get the template
        $template = Template::where('organization_id', $contact->organization_id)
            ->where('name', $templateContent['name'])
            ->where('language', $templateContent['language']['code'])
            ->first();

        if (!$template || empty($template->metadata)) {
            return JsonText::encode([
                'type' => 'text',
                'text' => [
                    'body' => (string) ($templateContent['name'] ?? 'template'),
                ],
            ]);
        }

        $template = json_decode($template->metadata);
        $templateMetadatas = $template->components;
        $array = [];
        $array['type'] = 'text';

        foreach($templateMetadatas as $templateMetadata){
            if($templateMetadata->type == 'HEADER'){
                if($templateMetadata->format == 'IMAGE' || $templateMetadata->format == 'VIDEO' || $templateMetadata->format == 'DOCUMENT' || $templateMetadata->format == 'LOCATION'){
                    $array['type'] = strtolower($templateMetadata->format);
                } else if($templateMetadata->format == 'TEXT' && isset($templateMetadata->text)){
                    $headerText = $templateMetadata->text;

                    // Check for parameters in templateContent components
                    if (isset($templateContent['components']) && !empty($templateContent['components'])) {
                        foreach($templateContent['components'] as $component) {
                            if ($component['type'] === 'header' && isset($component['parameters'])) {
                                $headerParameters = $component['parameters'];

                                if($headerParameters && count($headerParameters) >= 1){
                                    foreach($headerParameters as $index => $parameter){
                                        $placeholder = '{{' . ($index + 1) . '}}';
                                        $value = $this->resolveTemplateParameterValue($parameter, $contact);

                                        $headerText = str_replace($placeholder, $value, $headerText);
                                    }
                                }

                                break; // Found header parameters, no need to continue
                            }
                        }
                    }

                    $array['header']['text'] = $headerText;
                }
            }

            //BODY
            if($templateMetadata->type == 'BODY'){
                if(isset($templateMetadata->text)){
                    $bodyText = $templateMetadata->text;



                    // Check for parameters in templateContent components
                    if (isset($templateContent['components']) && !empty($templateContent['components'])) {
                        foreach($templateContent['components'] as $component) {
                            if ($component['type'] === 'body' && isset($component['parameters'])) {
                                $bodyParameters = $component['parameters'];
                                


                                if($bodyParameters && count($bodyParameters) >= 1){
                                    foreach($bodyParameters as $index => $parameter){
                                        $placeholder = '{{' . ($index + 1) . '}}';
                                        $value = $this->resolveTemplateParameterValue($parameter, $contact);



                                        $bodyText = str_replace($placeholder, $value, $bodyText);
                                    }
                                }


                                break; // Found body parameters, no need to continue
                            }
                        }
                    }

                    if($array['type'] == 'text'){
                        $array[$array['type']]['body'] = $bodyText;
                    } else {
                        $array[$array['type']]['caption'] = $bodyText;
                    }
                }
            }

            //FOOTER
            if($templateMetadata->type == 'FOOTER'){
                $array[$array['type']]['footer'] = $templateMetadata->text;
            }

            //BUTTONS
            if($templateMetadata->type == 'BUTTONS'){
                foreach($templateMetadata->buttons as $key => $button){
                    $array['buttons'][$key]['type'] = $button->type;
                    $array['buttons'][$key]['text'] = $button->text;
                    $array['buttons'][$key]['value'] = $button->text;
    
                    if(isset($button->parameters)){
                        $array['buttons'][$key]['parameters'] = $button->parameters;
                    }
                }
            }
        }

        $array = $this->withSentCarousel($array, $template, $templateContent, $contact);

        //\Log::info(json_encode($array));
        return JsonText::encode($array);
    }

    /**
     * بطاقات الـ carousel في رسالة المحادثة، من metadata الحملة.
     *
     * يجري بعد أن قبلت Meta الرسالة: استثناء هنا يُفشل السجلّ فيُعاد إرساله
     * ويصل العميل مرّتين. لذلك يُسجَّل الخطأ وتبقى الرسالة بشكلها العادي.
     */
    private function withCampaignCarousel(array $array, $templateMetadata, $contact): array
    {
        if (empty($templateMetadata->carousel)) {
            return $array;
        }

        try {
            $carousel = $templateMetadata->carousel;
            $cards = [];

            foreach (array_values((array) ($carousel->cards ?? [])) as $card) {
                $values = [];
                foreach ((array) ($card->body->parameters ?? []) as $parameter) {
                    $values[] = ($parameter->selection ?? 'static') === 'static'
                        ? (string) ($parameter->value ?? '')
                        : (string) $this->getParameters($contact, $parameter->value ?? '');
                }

                $cards[] = [
                    'media' => $card->header->value ?? null,
                    'body' => isset($card->body->text) ? CarouselPayloadBuilder::substitute((string) $card->body->text, $values) : null,
                    'buttons' => array_map(
                        fn ($button) => ['type' => $button->type ?? '', 'text' => $button->text ?? ''],
                        array_values((array) ($card->buttons ?? []))
                    ),
                ];
            }

            $array['carousel'] = CarouselPayloadBuilder::chatCarousel((string) ($carousel->format ?? 'IMAGE'), $cards);
        } catch (\Throwable $e) {
            Log::warning('Carousel chat metadata (campaign) failed; storing the plain message', [
                'organization_id' => $this->organizationId,
                'error' => $e->getMessage(),
            ]);
        }

        return $array;
    }

    /**
     * بطاقات الـ carousel في رسالة المحادثة، من القالب وما أُرسل فعلاً
     * (إرسال المحادثة والـ API). نفس حماية withCampaignCarousel.
     */
    private function withSentCarousel(array $array, $templateMetadata, array $templateContent, $contact): array
    {
        try {
            $definition = CarouselDefinition::fromMetadata($templateMetadata);

            if ($definition === null) {
                return $array;
            }

            $sentCards = [];
            foreach (($templateContent['components'] ?? []) as $component) {
                if (strtolower((string) ($component['type'] ?? '')) === 'carousel') {
                    foreach (array_values($component['cards'] ?? []) as $position => $card) {
                        $sentCards[(int) ($card['card_index'] ?? $position)] = $card;
                    }
                    break;
                }
            }

            $cards = [];
            foreach ($definition['cards'] as $index => $definitionCard) {
                $media = null;
                $values = [];

                foreach (($sentCards[$index]['components'] ?? []) as $component) {
                    $type = strtolower((string) ($component['type'] ?? ''));

                    if ($type === 'header') {
                        $parameter = $component['parameters'][0] ?? [];
                        $key = strtolower((string) ($parameter['type'] ?? ''));
                        $media = $parameter[$key]['link'] ?? null;
                    } elseif ($type === 'body') {
                        foreach (($component['parameters'] ?? []) as $parameter) {
                            $values[] = $this->resolveTemplateParameterValue($parameter, $contact);
                        }
                    }
                }

                $cards[] = [
                    'media' => $media,
                    'body' => $definitionCard['body'] ? CarouselPayloadBuilder::substitute($definitionCard['body']['text'], $values) : null,
                    'buttons' => array_map(
                        fn ($button) => ['type' => $button['type'], 'text' => $button['text']],
                        $definitionCard['buttons']
                    ),
                ];
            }

            $array['carousel'] = CarouselPayloadBuilder::chatCarousel($definition['format'], $cards);
        } catch (\Throwable $e) {
            Log::warning('Carousel chat metadata (send) failed; storing the plain message', [
                'organization_id' => $this->organizationId,
                'error' => $e->getMessage(),
            ]);
        }

        return $array;
    }

    private function resolveTemplateParameterValue(array $parameter, $contact): string
    {
        $type = strtolower((string) ($parameter['type'] ?? 'text'));

        if ($type === 'text') {
            $text = (string) ($parameter['text'] ?? '');

            return $text !== ''
                ? $text
                : (string) ($this->getParameters($contact, (string) ($parameter['value'] ?? '')) ?? '');
        }

        if ($type === 'currency') {
            return (string) ($parameter['currency']['fallback_value'] ?? '');
        }

        if ($type === 'date_time') {
            return (string) ($parameter['date_time']['fallback_value'] ?? '');
        }

        if ($type === 'image') {
            return (string) ($parameter['image']['link'] ?? $parameter['image']['id'] ?? '');
        }

        if ($type === 'video') {
            return (string) ($parameter['video']['link'] ?? $parameter['video']['id'] ?? '');
        }

        if ($type === 'document') {
            return (string) ($parameter['document']['link'] ?? $parameter['document']['id'] ?? '');
        }

        if ($type === 'payload') {
            return (string) ($parameter['payload'] ?? '');
        }

        return (string) ($this->getParameters($contact, (string) ($parameter['text'] ?? $parameter['value'] ?? '')) ?? '');
    }

    private function normalizeOutboundText(mixed $messageContent): string
    {
        $messageContent = trim(strip_tags((string) ($messageContent ?? '')));

        if ($messageContent === '') {
            return '';
        }

        return trim((string) clean($messageContent));
    }

    /**
     * المُحلِّل نفسه الذي بنى القالب لـ Meta (TemplateTrait)، فتعرض المحادثة
     * ما وصل العميل — حقول المنشأة المخصّصة أيضاً.
     */
    private function getParameters($contact, $parameter){
        return $contact ? \App\Services\TemplateDynamicFields::resolve($contact, (string) ($parameter ?? '')) : null;
    }

    /**
     * This function sends media content via a POST request and uploads the media to Facebook's resumable API.
     * Note that media types can only be audio, document, image, sticker, or video.
     *
     * @param string $phoneNumber The phone number of the recipient.
     * @param string $mediaType The type of media being uploaded. Valid options are audio, document, image, sticker, or video.
     * @param string $mediaFile The file to be uploaded as media.
     * @return mixed Returns the response from the HTTP request.
     */
    /*public function sendMedia($contactUuid, $mediaType, $mediaFile)
    {
        $contact = Contact::where('uuid', $contactUuId)->first();
        $mediaFilePath = Storage::path("media/{$mediaFileName}");

        $fileUploadResponse = $this->initiateResumableUploadSession($mediaFilePath);

        if(!$fileUploadResponse->success){
            return $fileUploadResponse;
        }

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
        $headers = $this->setHeaders();

        $requestData['messaging_product'] = 'whatsapp';
        $requestData['recipient_type'] = 'individual';
        $requestData['to'] = $contact->phone;
        $requestData['type'] = $mediaType;
        $requestData[$mediaType]['id'] = $fileUploadResponse->data->h;

        $responseObject = $this->sendHttpRequest('POST', $url, $requestData, $headers);

    }*/

    /**
     * This function sends a stored image as a media file via a POST request to the specified phone number using Facebook's messaging API.
     *
     * @param string $contactUuId The UUID of the contact to whom the image will be sent.
     * @param string $imageUrl The URL of the stored image.
     * @return mixed Returns the response from the HTTP request.
     */
    /**
     * هل نُلبس الرسالة معرّف التطبيق؟
     *
     * عمود uuid فريد. حين يرسل التطبيق عدّة ملفات بمعرّف واحد — أو يُعيد
     * المحاولة بمعرّف سبق استعماله — كان الحفظ يرمي خطأ تكرار بعد أن تكون
     * الرسالة قد وصلت واتساب فعلاً: العميل يستلمها والموظف يرى فشلاً.
     * نتخطّى الإلباس عندها ونُبقي المعرّف المُولَّد.
     */
    private function isAssignableMessageUuid(?string $messageUUID, int $chatId): bool
    {
        if (!$messageUUID) {
            return false;
        }

        $taken = Chat::where('uuid', $messageUUID)->where('id', '!=', $chatId)->exists();

        if ($taken) {
            Log::warning('Duplicate msg_uuid from client, keeping generated uuid', [
                'msg_uuid' => $messageUUID,
                'chat_id' => $chatId,
            ]);
        }

        return !$taken;
    }

    public function sendMedia($contactUuId, $mediaType, $mediaFileName, $mediaFilePath, $mediaUrl, $location, $caption = NULL, $transcription = NULL, $userId = null, $tempMessageId = null, $messageUUID = null, $existingChatId = null)
    {

        $contact = Contact::where('uuid', $contactUuId)
			->where('organization_id', $this->organizationId)
			->first();

        if (!self::isSendableNumber($contact)) {
            Log::error('WhatsApp media send skipped: contact has no phone number', [
                'organization_id' => $this->organizationId,
                'contact_uuid'    => $contactUuId,
                'media_type'      => $mediaType,
                'file_name'       => $mediaFileName,
            ]);

            return (object) ['success' => false, 'message' => __('This contact has no phone number.')];
        }

        if ($refusal = $this->planRefusal()) {
            return $refusal;
        }

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
        
        $headers = $this->setHeaders();

        $requestData['messaging_product'] = 'whatsapp';
        $requestData['recipient_type'] = 'individual';
        $requestData['to'] = $contact->phone;
        $requestData['type'] = $mediaType;
        $requestData[$mediaType]['link'] = $mediaUrl;
        if($mediaType == 'document'){
            $requestData[$mediaType]['filename'] = $mediaFileName;
        }

        if ($caption !== null && $caption !== '' && strcasecmp($caption, 'null') !== 0 && $mediaType != 'audio') {
            $requestData[$mediaType]['caption'] = $caption;
        }

        $responseObject = $this->sendHttpRequest('POST', $url, $requestData, $headers);
	//	logger('responseObject: ' . json_encode($responseObject));
        //Log::info(json_encode($responseObject));

        if($responseObject->success === true){
            //Log::info($mediaUrl);
            $wamId = $responseObject->data->messages[0]->id;
            $rawContentType = $this->getContentTypeFromUrl($mediaUrl);
            $contentType = whatsapp_acceptable_content_type($rawContentType ?? '', $mediaType);
            $mediaData = $this->formatMediaResponse($wamId, $mediaUrl, $mediaType, $contentType, $transcription, $caption);
            $mediaSize = $this->getMediaSizeInBytesFromUrl($mediaUrl);

            if ($existingChatId) {
                $chat = Chat::with('contact', 'media')->find($existingChatId);
                if ($chat) {
                    $chat->update([
                        'wam_id' => $wamId,
                        'status' => 'sent',
                        'metadata' => JsonText::encode($mediaData),
                    ]);

                    if ($chat->media) {
                        $chat->media->update([
                            'name' => $mediaFileName,
                            'path' => $mediaUrl,
                            'location' => $location,
                            'type' => $contentType,
                            'size' => $mediaSize,
                        ]);
                    }

                    ChatStatusLog::create([
                        'chat_id' => $chat->id,
                        'metadata' => JsonText::encode([
                            'id' => $wamId,
                            'status' => 'sent',
                        ]),
                        'created_at' => DateTimeHelper::convertToOrganizationTimezone(now(), null),
                    ]);

                    $chat = Chat::with('contact', 'media', 'logs')->where('id', $chat->id)->first();
                    $responseObject->data->chat = $chat;

                    $chatLogArray = ChatLog::where('entity_id', $chat->id)
                        ->where('entity_type', 'chat')
                        ->whereNull('deleted_at')
                        ->first();

                    if ($chatLogArray) {
                        $chatArray = [[
                            'type' => 'chat',
                            'value' => $chatLogArray->relatedEntities,
                        ]];
                        event(new NewChatEvent($chatArray, $contact->organization_id, false, true));
                    }
                }
            } else {
                $chat = Chat::create([
                    'organization_id' => $contact->organization_id,
                    'wam_id' => $wamId,
                    'contact_id' => $contact->id,
                    'type' => 'outbound',
                    'user_id' => $userId,
                    'metadata' => JsonText::encode($mediaData),
                    'status' => 'sent',
                    'created_at'=>now()
                ]);

                $chatlogId = ChatLog::insertGetId([
                    'contact_id' => $contact->id,
                    'entity_type' => 'chat',
                    'entity_id' => $chat->id,
                    'created_at' => now()
                ]);

                $media = ChatMedia::create([
                    'name' => $mediaFileName,
                    'path' => $mediaUrl,
                    'location' => $location,
                    'type' => $contentType,
                    'size' => $mediaSize,
                     'created_at' => now()
                ]);
                $updateData = [
                    'media_id' => $media->id,
                ];
                if ($this->isAssignableMessageUuid($messageUUID, $chat->id)) { // when sending message from mobile api only
                    $updateData['uuid'] = $messageUUID;
                }
                Chat::where('id', $chat->id)->update($updateData);

                $chat = Chat::with('contact','media')->where('id', $chat->id)->first();
                $responseObject->data->chat = $chat;

                $chatLogArray = ChatLog::where('id', $chatlogId)->where('deleted_at', null)->first();
                $chatArray = array([
                    'type' => 'chat',
                    'value' => $chatLogArray->relatedEntities,
                    'tempMessageId'=> $tempMessageId  // when sending message only
                ]);

                event(new NewChatEvent($chatArray, $contact->organization_id));
            }
        }

        // فشل الإرسال كان يمرّ بلا أثر: لا صفّ يُنشأ ولا سطر يُكتب، فيرى
        // الموظّف «فشل» بلا سبب ولا نجد نحن شيئاً نشخّصه. الرسالة من Meta هي
        // ما يحتاجه الطرفان — 131053 مثلاً تقول إن خصائص الملف مرفوضة.
        if ($responseObject->success !== true) {
            Log::error('WhatsApp media send rejected', [
                'organization_id' => $this->organizationId,
                'contact_uuid'    => $contactUuId,
                'media_type'      => $mediaType,
                'file_name'       => $mediaFileName,
                'media_url'       => $mediaUrl,
                'error'           => self::describeSendError($responseObject),
            ]);
        }

        // Trigger webhook
        WebhookHelper::triggerWebhookEvent('message.sent', [
            'data' => $responseObject,
        ], $contact->organization_id);

        return $responseObject;
    }

    /**
     * رسالة خطأ Meta بشكل مقروء.
     *
     * الردّ يأتي بأشكال مختلفة — error.message أو error.error_data.details أو
     * نصّاً خاماً — فقراءة مفتاح واحد كانت تُعطي null في الحالات المهمّة.
     *
     * @return array<string, mixed>
     */
    public static function describeSendError($responseObject): array
    {
        $error = $responseObject->data->error ?? null;

        if ($error === null) {
            return ['message' => 'Unknown error', 'raw' => json_encode($responseObject->data ?? null)];
        }

        return array_filter([
            'code'    => $error->code ?? null,
            'title'   => $error->error_data->messaging_product ?? ($error->type ?? null),
            'message' => $error->message ?? null,
            'details' => $error->error_data->details ?? null,
            'trace'   => $error->fbtrace_id ?? null,
        ], static fn ($value) => $value !== null && $value !== '');
    }

    function getContentTypeFromUrl($url) {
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

    function formatMediaResponse($wamId, $mediaUrl, $mediaType, $contentType, $transcription = null, $caption = null){
        $response = [
            "id" => $wamId,
            "type" => $mediaType,
            $mediaType => [
                "mime_type" => $contentType,
            ]
        ];

        if ($caption !== null && $caption !== '' && strcasecmp($caption, 'null') !== 0 && $mediaType !== 'audio') {
            $response[$mediaType]['caption'] = $caption;
        }

        if ($mediaType === 'audio' && $transcription) {
            $response['transcript'] = $transcription;
        }

        return $response;
    }

    function getMediaSizeInBytesFromUrl($url) {
        if (empty($url)) {
            return null;
        }
        
        try {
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
     * This function allows you to react to a specific message with an emoji via a POST request to Facebook's messaging API.
     *
     * @param string $phoneNumber The phone number of the recipient.
     * @param string $wamId The ID of the message you want to react to.
     * @param string $emoji The emoji you want to use as a reaction.
     * @return mixed Returns the response from the HTTP request.
     */
    public function reactToMessage($phoneNumber, $wamId, $emoji)
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/messages";
        $headers = $this->setHeaders();

        $requestData['messaging_product'] = 'whatsapp';
        $requestData['recipient_type'] = 'individual';
        $requestData['to'] = $phoneNumber;
        $requestData['type'] = 'reaction';
        $requestData['reaction']['message_id'] = $wamId;
        $requestData['reaction']['emoji'] = $emoji;

        $responseObject = $this->sendHttpRequest('POST', $url, $requestData, $headers);

    }

    /**
     * This function sends a location to a specific phone number via a POST request using Facebook's messaging API.
     *
     * @param string $phoneNumber The phone number of the recipient.
     * @param object $location The location object containing longitude, latitude, name, and address.
     * @return mixed Returns the response from the HTTP request.
     */
    /**
     * إرسال موقع النشاط التجاري إلى العميل.
     *
     * كانت هذه الدالّة تبني الطلب بنفسها وترسله مباشرةً: لا تُنشئ سجلّ محادثة،
     * ولا تُرجع قيمة، ولا تُطلق حدث المحادثة الجديدة. النتيجة أن الرسالة تصل
     * العميل ولا يراها الموظّف في الشاشة إطلاقاً. صارت تمرّ بمسار الإرسال
     * الموحّد فتنال سجلّ المحادثة والبثّ والويبهوك مثل بقية الأنواع.
     *
     * @param  array{latitude: mixed, longitude: mixed, name?: ?string, address?: ?string}  $location
     */
    public function sendLocation(string $contactUuId, array $location, $userId = null)
    {
        return $this->sendMessage(
            $contactUuId,
            '',
            $userId,
            self::TYPE_LOCATION,
            [],
            [],
            null,
            null,
            $location
        );
    }

    /**
     * @param  array{text: string, body: string}|null  $locationRequest  زرّ «طلب الموقع»
     *         (TemplateLocationButton). يُحفظ مع الصفّ نفسه بعد قبول Meta.
     */
    public function createTemplate(Request $request, ?array $locationRequest = null)
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/message_templates";
        
        $requestData = [
            "name" => $request->name,
            "language" => $request->language,
            "category" => $request->category,
        ];

        if($request->customize_ttl && $request->message_send_ttl_seconds){
            $requestData['message_send_ttl_seconds'] = $request->message_send_ttl_seconds;
        }

        if($request->category != 'AUTHENTICATION'){
            if($request->header['format'] === 'TEXT'){
                if(isset($request->header['text'])){
                    $headerComponent = [];

                    $headerComponent['type'] = "HEADER";
                    $headerComponent['format'] = $request->header['format'];
                    $headerComponent['text'] = $request->header['text'];

                    if (!empty($request->header['example'])) {
                        $headerComponent['example']['header_text'] = $request->header['example'];
                    }

                    $requestData['components'][] = $headerComponent;
                }
            }
        

            if(($request->header['format'] === 'IMAGE' || $request->header['format'] === 'VIDEO' || $request->header['format'] === 'DOCUMENT')){
                if(isset($request->header['example'])){
                    $fileUploadResponse = $this->initiateResumableUploadSession($request->header['example']);

                    if(!$fileUploadResponse->success){
                        return $fileUploadResponse;
                    }

                    $requestData['components'][] = [
                        "type" => "HEADER",
                        "format" => $request->header['format'],
                        "example" => [
                            "header_handle" => [
                                $fileUploadResponse->data->h
                            ]
                        ]
                    ];
                }
            }
        }
        
        if($request->category == 'AUTHENTICATION'){
            $bodyComponent = [];
            $bodyComponent['type'] = "BODY";
            $bodyComponent['add_security_recommendation'] = $request->body['add_security_recommendation'];

            $requestData['components'][] = $bodyComponent;
        } else {
            $bodyComponent = [];

            // النموذج قد يصل بلا مفتاح text أصلاً (لا بقيمة فارغة)، فالقراءة
            // المباشرة كانت ترمي «Undefined array key» وتُسقط الطلب بـ 500.
            $bodyText = $request->body['text'] ?? null;

            if($bodyText != null){
                $bodyComponent['type'] = "BODY";
                $bodyComponent['text'] = $bodyText;

                if (!empty($request->body['example'])) {
                    $bodyComponent['example']['body_text'][] = $request->body['example'];
                }

                $requestData['components'][] = $bodyComponent;
            }
        }

        if ($request->has('footer')) {
            if($request->category != 'AUTHENTICATION'){
                if(isset($request->footer['text']) &&  $request->footer['text'] != null){
                    $requestData['components'][] = [
                        "type" => "FOOTER",
                        "text" => $request->footer['text']
                    ];
                }
            } else {
                $requestData['components'][] = [
                    "type" => "FOOTER",
                    "code_expiration_minutes" => $request->footer['code_expiration_minutes']
                ];
            }
        }

        if($request->category != 'AUTHENTICATION'){
            if ($request->has('buttons')) {
                if (!isset($requestData['components'])) {
                    $requestData['components'] = [];
                }
            
                $requestData['components'][] = [
                    'type' => 'BUTTONS',
                    'buttons' => []
                ];

                $quickReplyButtons = [];

                foreach ($request->buttons as $button) {
                    $buttonType = strtoupper($button['type'] ?? '');
                    if ($buttonType === 'QUICK_REPLY') {
                        $quickReplyButtons[] = [
                            'type' => $buttonType,
                            'text' => $button['text'],
                        ];
                    }
                }
            
                foreach ($request->buttons as $button) {
                    $buttonType = strtoupper($button['type'] ?? '');
                    if ($buttonType !== 'QUICK_REPLY') {
                        if ($buttonType === 'URL') {
                            $requestData['components'][count($requestData['components']) - 1]['buttons'][] = [
                                'type' => $buttonType,
                                'text' => $button['text'],
                                'url' => $button['url'],
                            ];
                        } elseif ($buttonType === 'PHONE_NUMBER') {
                            $requestData['components'][count($requestData['components']) - 1]['buttons'][] = [
                                'type' => $buttonType,
                                'text' => $button['text'],
                                'phone_number' => ($button['country'] ?? '').$button['phone_number'],
                            ];
                        } elseif ($buttonType === 'COPY_CODE') {
                            $requestData['components'][count($requestData['components']) - 1]['buttons'][] = [
                                'type' => $buttonType,
                                'example' => $button['example'],
                            ];
                        }
                    }
                }

                // Add the quick reply buttons at the start
                if (!empty($quickReplyButtons)) {
                    $requestData['components'][count($requestData['components']) - 1]['buttons'] = array_merge($quickReplyButtons, $requestData['components'][count($requestData['components']) - 1]['buttons']);
                }
            }
        } else {
            $button = [
                'type' => strtoupper($request->authentication_button['type'] ?? ''),
                'otp_type' => $request->authentication_button['otp_type'],
                'text' => $request->authentication_button['text'],
            ];

            if($request->authentication_button['otp_type'] != 'copy_code'){
                $button['autofill_text'] = $request->authentication_button['autofill_text'];
                $button['supported_apps'] = $request->authentication_button['supported_apps'];
            }

            if ($request->authentication_button['otp_type'] === 'zero_tap') {
                $button['zero_tap_terms_accepted'] = $request->authentication_button['zero_tap_terms_accepted'];
            }

            $requestData['components'][] = [
                'type' => 'BUTTONS',
                'buttons' => [$button],
            ];
        }

        // من الحاوية لا new، كبقية طلبات Graph: السلوك في الإنتاج واحد،
        // وتستطيع الاختبارات اعتراض الطلب بدل أن يخرج إلى الشبكة.
        $client = app(Client::class);
        $responseObject = new \stdClass();

        //\Log::info($requestData);

        try {
            $response = $client->post($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->accessToken,
                    'Content-Type' => 'application/json',
                ],
                'json' => $requestData,
                'connect_timeout' => 10,
                'timeout' => 60,
            ]);

            $responseObject->success = true;
            $responseObject->data = json_decode($response->getBody()->getContents());

            //Save Template To Database
            $template = new Template();
            $template->organization_id = session()->get('current_organization');
            $template->meta_id = $responseObject->data->id;
            $template->name = $request->name;
            $template->category = $request->category;
            $template->language = $request->language;
            $template->metadata = json_encode($requestData);
            $template->location_request = \App\Services\LocationRequest\TemplateLocationButton::encode($locationRequest);
            $template->status = $responseObject->data->status;
            $template->created_by = auth()->user()->id;
            $template->created_at =now();
            $template->updated_at = now();
            $template->save();
        } catch (ConnectException $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->message = $e->getMessage();
        } catch (GuzzleException $e) {
            $response = $e->getResponse();
            $responseObject->success = false;
            $responseObject->data = $response ? json_decode($response->getBody()->getContents()) : null;

            if (isset($responseObject->data->error->error_user_msg)) {
                $responseObject->message = $responseObject->data->error->error_user_msg;
            } else {
                $responseObject->message = $responseObject->data ? $responseObject->data->error->message : $e->getMessage();
            }
        } catch (Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    /**
     * إنشاء قالب عند Meta من حمولة جاهزة، بلا حفظ.
     *
     * نفس طلب createTemplate ونفس شكل الردّ، لكن البناء والحفظ عند
     * المستدعي (CarouselTemplateCreator). createTemplate نفسها لم تُمسّ.
     */
    public function postMessageTemplate(array $payload): object
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/message_templates";
        $responseObject = new \stdClass();

        try {
            $response = app(Client::class)->post($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->accessToken,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
                'connect_timeout' => 10,
                'timeout' => 60,
            ]);

            $responseObject->success = true;
            $responseObject->data = json_decode($response->getBody()->getContents());
        } catch (ConnectException $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->message = $e->getMessage();
        } catch (GuzzleException $e) {
            $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
            $responseObject->success = false;
            $responseObject->data = $response ? json_decode($response->getBody()->getContents()) : null;
            $responseObject->message = $responseObject->data->error->error_user_msg
                ?? $responseObject->data->error->message
                ?? $e->getMessage();
        } catch (\Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
            $responseObject->message = $e->getMessage();
        }

        return $responseObject;
    }

    /**
     * @param  array{text: string, body: string}|null  $locationRequest  زرّ «طلب الموقع»
     *         بعد التعديل، وnull يمسحه (أُزيل الزرّ). لا يُكتب إلا إن قبلت Meta.
     */
    public function updateTemplate(Request $request, $uuid, ?array $locationRequest = null)
    {
        $responseObject = new \stdClass();

        $template = Template::where('uuid', $uuid)
            ->where('organization_id', $this->organizationId)
            ->whereNull('deleted_at')
            ->first();

        if (!$template || empty($template->meta_id)) {
            $responseObject->success = false;
            $responseObject->message = __('Template not found');

            return $responseObject;
        }

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$template->meta_id}";
        
        $requestData = [
            //"name" => $request->name,
            //"language" => $request->language,
            "category" => $template->status == 'APPROVED' ? $template->category : $request->category,
        ];

        if($request->customize_ttl && $request->message_send_ttl_seconds){
            $requestData['message_send_ttl_seconds'] = $request->message_send_ttl_seconds;
        }

        if($request->category != 'AUTHENTICATION'){
            if($request->header['format'] === 'TEXT'){
                if(isset($request->header['text'])){
                    $headerComponent = [];

                    $headerComponent['type'] = "HEADER";
                    $headerComponent['format'] = $request->header['format'];
                    $headerComponent['text'] = $request->header['text'];

                    if (!empty($request->header['example'])) {
                        $headerComponent['example']['header_text'] = $request->header['example'];
                    }

                    $requestData['components'][] = $headerComponent;
                }
            }

            if(($request->header['format'] === 'IMAGE' || $request->header['format'] === 'VIDEO' || $request->header['format'] === 'DOCUMENT')){
                if(isset($request->header['example'])){
                    $fileUploadResponse = $this->initiateResumableUploadSession($request->header['example']);

                    if(!$fileUploadResponse->success){
                        return $fileUploadResponse;
                    }

                    $requestData['components'][] = [
                        "type" => "HEADER",
                        "format" => $request->header['format'],
                        "example" => [
                            "header_handle" => [
                                $fileUploadResponse->data->h
                            ]
                        ]
                    ];
                } else {
                    // Decode existing metadata
                    $metadata = json_decode($template->metadata, true);

                    // Extract existing header if available
                    $existingHeader = [];
                    if (isset($metadata['components'])) {
                        foreach ($metadata['components'] as $component) {
                            if ($component['type'] === 'HEADER') {
                                $existingHeader = $component;
                                break;
                            }
                        }
                    }

                    $requestData['components'][] = $existingHeader;
                }
            }
        }

        if($request->category == 'AUTHENTICATION'){
            $bodyComponent = [];
            $bodyComponent['type'] = "BODY";
            $bodyComponent['add_security_recommendation'] = $request->body['add_security_recommendation'];

            $requestData['components'][] = $bodyComponent;
        } else {
            if($request->body['text'] != null){
                $bodyComponent = [];

                $bodyComponent['type'] = "BODY";
                $bodyComponent['text'] = $request->body['text'];

                if (!empty($request->body['example'])) {
                    $bodyComponent['example']['body_text'][] = $request->body['example'];
                }

                $requestData['components'][] = $bodyComponent;
            }
        }

        if ($request->has('footer')) {
            if($request->category != 'AUTHENTICATION'){
                if($request->footer['text'] != null){
                    $requestData['components'][] = [
                        "type" => "FOOTER",
                        "text" => $request->footer['text']
                    ];
                }
            } else {
                $requestData['components'][] = [
                    "type" => "FOOTER",
                    "code_expiration_minutes" => $request->footer['code_expiration_minutes']
                ];
            }
        }

        if($request->category != 'AUTHENTICATION'){
            if ($request->has('buttons')) {
                if (!isset($requestData['components'])) {
                    $requestData['components'] = [];
                }
            
                $requestData['components'][] = [
                    'type' => 'BUTTONS',
                    'buttons' => []
                ];

                $quickReplyButtons = [];

                foreach ($request->buttons as $button) {
                    $buttonType = strtoupper($button['type'] ?? '');
                    if ($buttonType === 'QUICK_REPLY') {
                        $quickReplyButtons[] = [
                            'type' => $buttonType,
                            'text' => $button['text'],
                        ];
                    }
                }
            
                foreach ($request->buttons as $button) {
                    $buttonType = strtoupper($button['type'] ?? '');
                    if ($buttonType !== 'QUICK_REPLY') {
                        if ($buttonType === 'URL') {
                            $requestData['components'][count($requestData['components']) - 1]['buttons'][] = [
                                'type' => $buttonType,
                                'text' => $button['text'],
                                'url' => $button['url'],
                            ];
                        } elseif ($buttonType === 'PHONE_NUMBER') {
                            $requestData['components'][count($requestData['components']) - 1]['buttons'][] = [
                                'type' => $buttonType,
                                'text' => $button['text'],
                                'phone_number' => ($button['country'] ?? '').$button['phone_number'],
                            ];
                        } elseif ($buttonType === 'COPY_CODE') {
                            $requestData['components'][count($requestData['components']) - 1]['buttons'][] = [
                                'type' => $buttonType,
                                'example' => $button['example'],
                            ];
                        }
                    }
                }

                // Add the quick reply buttons at the start
                if (!empty($quickReplyButtons)) {
                    $requestData['components'][count($requestData['components']) - 1]['buttons'] = array_merge($quickReplyButtons, $requestData['components'][count($requestData['components']) - 1]['buttons']);
                }
            }
        } else {
            $button = [
                'type' => strtoupper($request->authentication_button['type'] ?? ''),
                'otp_type' => $request->authentication_button['otp_type'],
                'text' => $request->authentication_button['text'],
            ];

            if($request->authentication_button['otp_type'] != 'copy_code'){
                $button['autofill_text'] = $request->authentication_button['autofill_text'];
                $button['supported_apps'] = $request->authentication_button['supported_apps'];
            }

            if ($request->authentication_button['otp_type'] === 'zero_tap') {
                $button['zero_tap_terms_accepted'] = $request->authentication_button['zero_tap_terms_accepted'];
            }

            $requestData['components'][] = [
                'type' => 'BUTTONS',
                'buttons' => [$button],
            ];
        }

        $client = app(Client::class);
        $responseObject = new \stdClass();

        try {
            $response = $client->post($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->accessToken,
                    'Content-Type' => 'application/json',
                ],
                'json' => $requestData,
                'connect_timeout' => 10,
                'timeout' => 60,
            ]);

            $responseObject->success = true;
            $responseObject->data = json_decode($response->getBody()->getContents());

            //Update Template In Database
            if ($template) {
                $template->organization_id = session()->get('current_organization');
                $template->category = $template->status == 'APPROVED' ? $template->category : $request->category;
                $template->status = 'PENDING';
                $template->location_request = \App\Services\LocationRequest\TemplateLocationButton::encode($locationRequest);
                $template->created_by = auth()->user()->id;
                $template->updated_at = now(); // No need to set `created_at` when updating
                $template->save();

                // ثمّ نسأل Meta عن القالب ونحفظ ردّها.
                //
                // كان هنا `//$template->metadata = json_encode($requestData);`
                // معلَّقاً منذ أول commit في السكربت الأصلي. فتُحدَّث صورة
                // الترويسة عند Meta وتبقى القديمة عندنا — وكل شاشة تقرأ
                // نسختنا، فيرى العميل صورته القديمة إلى الأبد ويظنّ أن
                // التعديل لم يُحفظ. هذه هي شكوى «الصورة القديمة».
                //
                // ولا نحفظ $requestData: ليس القالب — ينقصه الاسم واللغة
                // والمعرّف، وقد تُعدّل Meta عليه. حفظه كما هو يُتلف الصفّ،
                // وهو على الأرجح سبب تعليق السطر بدل إصلاحه.
                //
                // والفشل هنا غير قاتل: التعديل نجح عند Meta فعلاً، وإفشال
                // الطلب بسبب مزامنة متعثّرة يُوهم المستخدم بالعكس.
                app(\App\Services\TemplateSyncService::class)->refreshOne($template);
            } else {
                // Handle case where template is not found (optional)
                throw new \Exception('Template not found');
            }
        } catch (ConnectException $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->message = $e->getMessage();
        } catch (GuzzleException $e) {
            $response = $e->getResponse();
            $responseObject->success = false;
            $responseObject->data = $response ? json_decode($response->getBody()->getContents()) : null;

            if (isset($responseObject->data->error->error_user_msg)) {
                $responseObject->message = $responseObject->data->error->error_user_msg;
            } else {
                $responseObject->message = $responseObject->data ? $responseObject->data->error->message : $e->getMessage();
            }
        } catch (Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    function syncTemplates()
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/message_templates";

        $client = new Client();
        $responseObject = new \stdClass();

        try {
            do {
                $response = $client->request('GET', $url, [
                    'headers' => [
                        'Authorization' => "OAuth {$this->accessToken}",
                    ],
                ]);

                $responseObject = json_decode($response->getBody()->getContents());


                foreach($responseObject->data as $templateData){
                    // قالب واحد لا يُحفظ لا يُسقط المزامنة كلّها.
                    //
                    // وقع في الإنتاج: قالب اسمه رابط خرائط جوجل (٢٦٨ حرفاً)
                    // تجاوز عمود name فرمى 1406. والـcatch أدناه تلتقط أخطاء
                    // الشبكة وحدها، فوصل الخطأ صفحةً بيضاء للمستخدم وتوقّفت
                    // مزامنة بقيّة قوالبه.
                    try {
                        // withTrashed: مزامنة قوائم Meta بما عندنا، لا استعمال
                        // للقالب. وإخفاء المحذوف يُنشئ صفّاً ثانياً لنفس meta_id.
                        $template = Template::withTrashed()
                            ->where('organization_id', session()->get('current_organization'))
                            ->where('meta_id', $templateData->id)->first();

                        if($template){
                            $template->metadata = json_encode($templateData);
                            $template->status = $templateData->status;
                            $template->updated_at = now();
                            $template->deleted_at = NULL;
                            $template->save();
                        } else {
                            $template = new Template();
                            $template->organization_id = session()->get('current_organization');
                            $template->meta_id = $templateData->id;
                            $template->name = $templateData->name;
                            $template->category = $templateData->category;
                            $template->language = $templateData->language;
                            $template->metadata = json_encode($templateData);
                            $template->status = $templateData->status;
                            $template->created_by = auth()->user()->id;
                            $template->created_at = now();
                            $template->updated_at = now();
                            $template->save();
                        }
                    } catch (\Throwable $e) {
                        Log::warning('syncTemplates skipped one template', [
                            'meta_id' => $templateData->id ?? null,
                            'name' => mb_substr((string)($templateData->name ?? ''), 0, 80),
                            'error' => $e->getMessage(),
                        ]);
                    }
                };

                if(isset($responseObject->paging) && isset($responseObject->paging->next)) {
                    $url = $responseObject->paging->next;
                } else {
                    $url = null; // Break the loop if no next page URL is available
                }
            } while($url);
        } catch (ConnectException $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        } catch (GuzzleException $e) {
            $response = $e->getResponse();
            $responseObject->success = false;
            $responseObject->data = json_decode($response->getBody()->getContents());

            if (isset($responseObject->data->error->error_user_msg)) {
                $responseObject->message = $responseObject->data->error->error_user_msg;
            } else {
                $responseObject->message = $responseObject->data ? $responseObject->data->error->message : $e->getMessage();
            }
        } catch (Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    /**
     * This function deletes a template by its UUID via a DELETE request to Facebook's messaging API.
     *
     * @param string $uuid The UUID of the template to be deleted.
     * @return mixed Returns the response from the HTTP request.
     */
    public function deleteTemplate($uuid)
    {
        $responseObject = new \stdClass();

        $template = Template::where('uuid', $uuid)
            ->where('organization_id', $this->organizationId)
            ->whereNull('deleted_at')
            ->first();

        if (!$template) {
            $responseObject->success = false;
            $responseObject->message = __('Template not found');

            return $responseObject;
        }

        // Local-only template (never synced to Meta) — soft delete without API call.
        if (empty($template->meta_id)) {
            $template->deleted_at = now();
            $template->save();

            $responseObject->success = true;

            return $responseObject;
        }

        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/message_templates";
        $headers = $this->setHeaders();

        $requestData['hsm_id'] = $template->meta_id;
        $requestData['name'] = $template->name;

        $responseObject = $this->sendHttpRequest('DELETE', $url, $requestData, $headers);

        if ($responseObject->success) {
            $template->deleted_at = now();
            $template->save();
        }

        return $responseObject;
    }

    function getMedia($mediaId)
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$mediaId}";
        $headers = $this->setHeaders();

        $responseObject = $this->sendHttpRequest('GET', $url, NULL, $headers);

        return $responseObject;
    }

    function checkHealth()
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}?fields=health_status";
        $headers = $this->setHeaders();

        $responseObject = $this->sendHttpRequest('GET', $url, NULL, $headers);

        return $responseObject;
    }

    function subscribeToWaba()
    {
        $responseObject = new \stdClass();

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken
            ])->post("https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/subscribed_apps")->throw()->json();

            $responseObject->success = true;
            $responseObject->data = new \stdClass();
            $responseObject->data = (object) $response;
        } catch (\Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    function getWabaSubscriptions()
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/subscribed_apps";
        $headers = $this->setHeaders();

        $responseObject = $this->sendHttpRequest('GET', $url, NULL, $headers);

        return $responseObject;
    }

    function overrideCallbackUrl($callbackUrl, $verifyToken)
    {
        $responseObject = new \stdClass();

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken
            ])->post("https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/subscribed_apps", [
                'override_callback_uri' => $callbackUrl,
                'verify_token' => $verifyToken
            ])->throw()->json();

            $responseObject->success = true;
            $responseObject->data = new \stdClass();
            $responseObject->data = (object) $response;
        } catch (\Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    function unSubscribeToWaba()
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/subscribed_apps";
        $headers = $this->setHeaders();

        $responseObject = $this->sendHttpRequest('DELETE', $url, NULL, $headers);

        return $responseObject;
    }

    public function getBusinessProfile(){
        $responseObject = new \stdClass();

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken
            ])->get("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/whatsapp_business_profile", [
                'fields' => 'about,address,description,email,profile_picture_url,websites,vertical',
            ])->throw()->json();

            if (isset($response['data']['error'])) {
                $responseObject->success = false;
                $responseObject->data = new \stdClass();
                $responseObject->data->error = new \stdClass();
                $responseObject->data->error->code = $response['data']['error']['code'];
                $responseObject->data->error->message = $response['data']['error']['message'];
            } else {    
                $responseObject->success = true;
                $responseObject->data = new \stdClass();
                $responseObject->data = (object) $response['data'][0];
            }
        } catch (\Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    public function updateBusinessProfile(Request $request){
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/whatsapp_business_profile";
        
        $headers = $this->setHeaders();

        $requestData['messaging_product'] = 'whatsapp';
        $requestData['about'] = $request->about;
        $requestData['address'] = $request->address;
        $requestData['description'] = $request->description;
        $requestData['vertical'] = $request->industry;
        $requestData['email'] = $request->email;
            
        $profile_picture_url = NULL;

        if($request->hasFile('profile_picture_url')){
            $storage = Setting::where('key', 'storage_system')->first()->value;
            $fileContent = $request->file('profile_picture_url');

            if($storage === 'local'){
                $file = Storage::disk('local')->put('public', $fileContent);
                $mediaFilePath = $file;
                $profile_picture_url = rtrim(config('app.url'), '/') . '/media/' . ltrim($mediaFilePath, '/');
            } else if($storage === 'aws') {
                $file = $request->file('profile_picture_url');
                $uploadedFile = $file->store('uploads/media/sent/' . $this->organizationId, 's3');
                
                if (empty($uploadedFile)) {
                    throw new \Exception('Failed to upload file to S3 storage');
                }
                
                $mediaFilePath = Storage::disk('s3')->url($uploadedFile);
                $profile_picture_url = $mediaFilePath;
            }

            $fileUploadResponse = $this->initiateResumableUploadSession($request->file('profile_picture_url'));

            if($fileUploadResponse->success){
                $requestData['profile_picture_handle'] = $fileUploadResponse->data->h;
            }
        }

        $responseObject = $this->sendHttpRequest('POST', $url, $requestData, $headers);

        if($responseObject->success === true){
            $organizationConfig = Organization::where('id', $this->organizationId)->first();
            $metadataArray = $organizationConfig->metadata ? json_decode($organizationConfig->metadata, true) : [];

            $metadataArray['whatsapp']['business_profile']['about'] = $request->about;
            $metadataArray['whatsapp']['business_profile']['address'] = $request->address;
            $metadataArray['whatsapp']['business_profile']['description'] = $request->description;
            $metadataArray['whatsapp']['business_profile']['industry'] = $request->industry;
            $metadataArray['whatsapp']['business_profile']['email'] = $request->email;
            if($profile_picture_url != NULL){
                $metadataArray['whatsapp']['business_profile']['profile_picture_url'] = $profile_picture_url;
            }

            $updatedMetadataJson = json_encode($metadataArray);

            $organizationConfig->metadata = $updatedMetadataJson;
            $organizationConfig->save();
        }

        return $responseObject;
    }

    public function syncIceBreakers(array $prompts, array $commands = [])
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/conversational_automation";
        $headers = $this->setHeaders();
        $requestData = [
            'prompts' => array_values($prompts),
            'commands' => array_values($commands),
        ];

        return $this->sendHttpRequest('POST', $url, $requestData, $headers);
    }

    public function getConversationalAutomation()
    {
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}?fields=conversational_automation";
        $headers = $this->setHeaders();

        return $this->sendHttpRequest('GET', $url, [], $headers);
    }

    public function deRegisterPhone(){
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/deregister";
        
        $headers = $this->setHeaders();

        $responseObject = $this->sendHttpRequest('POST', $url, NULL, $headers);

      
        return $responseObject;
    }

    /**
     * Coexistence: request a data sync from the WhatsApp Business App.
     * $syncType is either 'smb_app_state_sync' (contacts) or 'history' (past messages).
     * Triggers the corresponding webhooks; can only be performed once per onboarding.
     */
    public function initiateSmbAppDataSync(string $syncType){
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}/smb_app_data";
        $headers = $this->setHeaders();
        $body = [
            'messaging_product' => 'whatsapp',
            'sync_type' => $syncType,
        ];

        return $this->sendHttpRequest('POST', $url, json_encode($body), $headers);
    }

    /**
     * Coexistence: check whether the number is registered for both Cloud API and the
     * WhatsApp Business App (is_on_biz_app = true, platform_type = CLOUD_API).
     */
    public function getCoexistenceStatus(){
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}?fields=is_on_biz_app,platform_type";
        $headers = $this->setHeaders();

        return $this->sendHttpRequest('GET', $url, [], $headers);
    }

    public function getPhoneNumberId(){
        $responseObject = new \stdClass();

        try {
            $fields = 'display_phone_number,certificate,name_status,new_certificate,new_name_status,verified_name,quality_rating,messaging_limit_tier';

            $response = Http::get("https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}/phone_numbers", [
                'fields' => $fields,
                'access_token' => $this->accessToken,
            ])->throw()->json();

            if (isset($response['data']['error'])) {
                $responseObject->success = false;
                $responseObject->data = new \stdClass();
                $responseObject->data->error = new \stdClass();
                $responseObject->data->error->code = $response['data']['error']['code'];
                $responseObject->data->error->message = $response['data']['error']['message'];
            } else {    
                $responseObject->success = true;
                $responseObject->data = new \stdClass();
                $responseObject->data = (object) $response['data'][0];
            }
        } catch (\Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    public function getPhoneNumberStatus(){
        $responseObject = new \stdClass();

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken
            ])->get("https://graph.facebook.com/{$this->apiVersion}/{$this->phoneNumberId}", [
                'fields' => 'status, code_verification_status , quality_score, health_status',
            ])->throw()->json();

            if (isset($response['data']['error'])) {
                $responseObject->success = false;
                $responseObject->data = new \stdClass();
                $responseObject->data->error = new \stdClass();
                $responseObject->data->error->code = $response['data']['error']['code'];
                $responseObject->data->error->message = $response['data']['error']['message'];
            } else {    
                $responseObject->success = true;
                $responseObject->data = new \stdClass();
                $responseObject->data = (object) $response;
            }
        } catch (\Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    public function getAccountReviewStatus(){
        $responseObject = new \stdClass();

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . $this->accessToken
            ])->get("https://graph.facebook.com/{$this->apiVersion}/{$this->wabaId}", [
                'fields' => 'account_review_status',
            ])->throw()->json();

            if (isset($response['data']['error'])) {
                $responseObject->success = false;
                $responseObject->data = new \stdClass();
                $responseObject->data->error = new \stdClass();
                $responseObject->data->error->code = $response['data']['error']['code'];
                $responseObject->data->error->message = $response['data']['error']['message'];
            } else {    
                $responseObject->success = true;
                $responseObject->data = new \stdClass();
                $responseObject->data = (object) $response;
            }
        } catch (\Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    function viewMedia($mediaId)
    {
        $response = $this->getMedia($mediaId);

        if(!$response->success){
            return $response;
        }

        $url = $response->data->url;
        $headers = $this->setHeaders();

        $responseObject = $this->sendHttpRequest('GET', $url, NULL, $headers);

        return $responseObject;
    }

    /**
     * @param int $timeout ثانيتان كما كان لكل المستدعين القدامى؛ بطاقات الـ
     *                     carousel تمرّر مهلة أطول لأنها ترفع حتى عشرة ملفات.
     */
    function initiateResumableUploadSession($file, int $timeout = 2)
    {
        $sessionResponse = $this->createResumableUploadSession($file);

        if(!$sessionResponse->success){
            return $sessionResponse;
        }

        $uploadSessionId = $sessionResponse->data->id;
        $fileName = $file->getPathname();
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$uploadSessionId}";

        // من الحاوية لا new: لا ربط للـ Client خارج الاختبارات، فالناتج
        // نفسه في الإنتاج، والاختبار يستطيع أن يعترض الطلب.
        $client = app(Client::class);
        $responseObject = new \stdClass();

        try {
            $response = $client->request('POST', $url, [
                'headers' => [
                    'Authorization' => "OAuth {$this->accessToken}",
                    'file_offset' => 0,
                ],
                'body' => fopen($fileName, 'r'),
                'timeout' => $timeout,
            ]);

            $responseObject->success = true;
            $responseObject->data = json_decode($response->getBody()->getContents());
        } catch (ConnectException $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        } catch (GuzzleException $e) {
            $response = $e->getResponse();
            $responseObject->success = false;
            $responseObject->data = json_decode($response->getBody()->getContents());

            if (isset($responseObject->data->error->error_user_msg)) {
                $responseObject->message = $responseObject->data->error->error_user_msg;
            } else {
                $responseObject->message = $responseObject->data ? $responseObject->data->error->message : $e->getMessage();
            }
        } catch (Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }

    function createResumableUploadSession($file)
    {
        $fileLength = $file->getSize();
        $fileType = $file->getMimeType();
        $url = "https://graph.facebook.com/{$this->apiVersion}/{$this->appId}/uploads";

        $client = app(Client::class);
        $responseObject = new \stdClass();

        try {
            $response = $client->request('POST', $url, [
                'form_params' => [
                    'file_length' => $fileLength,
                    'file_type' => $fileType,
                    'access_token' => $this->accessToken,
                ]
            ]);
        
            $status = $response->getStatusCode();
            $responseObject->success = true;
            $responseObject->data = json_decode($response->getBody()->getContents());
        } catch (ConnectException $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        } catch (GuzzleException $e) {
            $response = $e->getResponse();
            $responseObject->success = false;
            $responseObject->data = json_decode($response->getBody()->getContents());

            if (isset($responseObject->data->error->error_user_msg)) {
                $responseObject->message = $responseObject->data->error->error_user_msg;
            } else {
                $responseObject->message = $responseObject->data ? $responseObject->data->error->message : $e->getMessage();
            }
        } catch (Exception $e) {
            $response = $e->getResponse();
            $responseObject->success = false;
            $responseObject->data = json_decode($response->getBody()->getContents());
        }

        return $responseObject;
    }

    //Set the headers for request
    public function setHeaders()
    {
        return [
            'Authorization' => 'Bearer ' . $this->accessToken,
            'Content-Type' => 'application/json',
        ];
    }

    // Private method to send an HTTP request
	/** أنواع الرسائل التفاعلية التي تُبنى بالشكل نفسه. */
	public const INTERACTIVE_TYPES = ['interactive buttons', 'interactive call to action url', 'interactive list'];

	public const CTA_URL = 'interactive call to action url';

	/**
	 * حمولة الرسالة التفاعلية كما ترسلها Meta.
	 *
	 * ساكنة ومنفصلة عن الإرسال — كبنّاءات الموقع — ليُختبر ما يصل واتساب فعلاً
	 * بلا شبكة. الشكل حسّاس: مفتاح زائد أو ناقص يجعل Meta ترفض الطلب كلّه،
	 * ورفضها يمرّ صامتاً في مسار لا يراقبه أحد.
	 *
	 * @param  array<string, mixed>  $buttons أزرار ردّ، أو معاملات cta_url، أو أقسام قائمة
	 * @return array<string, mixed>
	 */
	public static function buildInteractivePayload(
		string $type,
		string $body,
		array $buttons = [],
		array $header = [],
		?string $footer = null,
		?string $buttonLabel = null
	): array {
		$interactive = [];

		if ($type === 'interactive buttons') {
			$interactive['type'] = 'button';
			foreach ($buttons as $button) {
				$interactive['action']['buttons'][] = [
					'type' => 'reply',
					'reply' => [
						'id' => $button['id'],
						'title' => $button['title'],
					],
				];
			}
		} elseif ($type === self::CTA_URL) {
			$interactive['type'] = 'cta_url';
			$interactive['action']['name'] = 'cta_url';
			$interactive['action']['parameters'] = $buttons;
		} elseif ($type === 'interactive list') {
			$interactive['type'] = 'list';
			$interactive['action']['sections'] = $buttons;
			$interactive['action']['button'] = $buttonLabel;
		}

		if (!empty($header)) {
			$interactive['header'] = $header;
		}

		$interactive['body']['text'] = $body;

		// التذييل الفارغ يُحذف: Meta ترفض footer.text الفارغ وتُسقط الرسالة كلها.
		if ($footer !== null && trim((string) $footer) !== '') {
			$interactive['footer'] = ['text' => $footer];
		}

		return ['type' => 'interactive', 'interactive' => $interactive];
	}

	/**
	 * ما يُحفظ في سجلّ المحادثة عن رسالة زرّ الرابط.
	 *
	 * العميل يستلم متناً وزرّاً؛ حفظ المتن وحده يترك الموظّف أمام رسالة ناقصة
	 * لا يعرف إلى أين تُفضي. نُلحق الوجهة بالمتن ونحفظ الزرّ في علامة مستقلّة.
	 *
	 * @param  array<string, mixed>  $parameters معاملات cta_url
	 * @return array<string, mixed>|null
	 */
	public static function ctaUrlMetadata(string $body, array $parameters): ?array
	{
		$url = trim((string) ($parameters['url'] ?? ''));
		if ($url === '') {
			return null;
		}

		$label = trim((string) ($parameters['display_text'] ?? ''));

		return [
			'type' => 'text',
			'text' => ['body' => trim($body) . "\n\n" . ($label !== '' ? $label . ': ' : '') . $url],
			'cta_url' => ['display_text' => $label, 'url' => $url],
		];
	}

    private function sendHttpRequest($method, $url, $data = [], $headers = [])
    {
        // من الحاوية لا new: السلوك واحد في الإنتاج، ويستطيع الاختبار حقن
        // عميل وهمي فيمرّ الإرسال كاملاً بلا شبكة.
        $client = app(Client::class);
        $responseObject = new \stdClass();

        try {
            $requestOptions = [
                'headers' => $headers,
                // بلا مهلة ينتظر Guzzle إلى الأبد: ردٌّ بطيء من Meta يحجز عامل
                // الطابور حتى تقتله مهلة الوظيفة، وخلفه على high كل إرسال وكل
                // بثّ للواجهة. Meta يردّ في ثوانٍ؛ ثلاثون تقطع المعلّق وحده.
                'connect_timeout' => self::GRAPH_CONNECT_TIMEOUT,
                'timeout' => self::GRAPH_TIMEOUT,
            ];

            if (isset($data) && $method === 'POST' || $method === 'PUT' || $method === 'DELETE') {
                $requestOptions['json'] = $data;
            }

            $response = $client->request($method, $url, $requestOptions);
            $responseObject->success = true;
            $responseObject->data = json_decode($response->getBody()->getContents());
        } catch (ConnectException $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        } catch (GuzzleException $e) {
            $response = $e->getResponse();
            $responseObject->success = false;
            $responseObject->data = json_decode($response->getBody()->getContents());

            if (isset($responseObject->data->error->error_user_msg)) {
                $responseObject->message = $responseObject->data->error->error_user_msg;
            } else {
                $responseObject->message = $responseObject->data ? $responseObject->data->error->message : $e->getMessage();
            }
        } catch (Exception $e) {
            $responseObject->success = false;
            $responseObject->data = new \stdClass();
            $responseObject->data->error = new \stdClass();
            $responseObject->data->error->message = $e->getMessage();
        }

        return $responseObject;
    }
	
	
	
}
