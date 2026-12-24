<?php

namespace App\Jobs;

use App\Helpers\WebhookHelper;
use App\Models\Chat;
use App\Models\ChatLog;
use App\Models\Contact;
use App\Models\Template;
use App\Services\LocationRequest\ContactSharedLocation;
use App\Services\LocationRequest\TemplateLocationButton;
use App\Services\WhatsappService;
use App\Services\PhoneService;
use App\Services\Messaging\Channel;
use App\Services\Subscription\PlanChannels;
use App\Services\SubscriptionService;
use App\Services\ContactPlaceholderService;
use App\Services\WorkingHoursService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use App\Support\JsonText;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessIncomingMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    
    public $timeout = 120;
    public $tries = 3;
    public $backoff = [1, 3, 5];
    protected $message;
    protected $contactData;
    protected $organizationId;
    public function __construct($message, $contactData, $organizationId)
    {
        $this->message = $message;
     
        $this->contactData = $contactData;
        $this->organizationId = $organizationId;
    }

    public function handle()
    {
        try {
     
            // if ($this->isDuplicate()) {
            //     return;
            // }

            // ✅ الحصول على/إنشاء contact
            $resolved = $this->getOrCreateContact();

            // رسالة بلا مُرسِل لا سبيل إلى معالجتها، وإعادة المحاولة لن تُغيّر
            // شيئاً — الحمولة نفسها ناقصة. ننصرف بهدوء بدل أن نُفشل الوظيفة
            // خمس مرّات ونملأ Sentry بما لا حيلة فيه.
            if ($resolved === null) {
                return;
            }

            [$contact, $isNewContact] = $resolved;
            $this->updateContactNameIfNull($contact);

            $chat = $this->createChat($contact);
            if ($chat) {
				 // ✅ ChatLog
				 $this->createChatLog($contact->id, $chat->id);

                $this->recordSharedLocation($contact, $chat);
				 
				  // ✅ Ticket في job منفصل
				  $assignedTo = ProcessTicketAssignmentJob::dispatchSync(
                    $contact->id,
                    $this->organizationId,
                    true, // isNewChat
                    (int) $chat->id
                );
				
                // ✅ Media في job منفصل (لا ينتظر)
                $hasMedia = $this->hasMedia();
                if ($hasMedia) {
                    ProcessMediaDownloadJob::dispatch(
                        $chat->id,
                        $this->message,
                        $this->organizationId,
                        $isNewContact,
						$contact->uuid
                    )->onQueue('media');
                }

               

              

                // لا يخرج رد آلي: بلغ حد الشهر، أو أقفلت الباقة واتساب.
                $repliesStopped = SubscriptionService::isSubscriptionFeatureLimitReached($this->organizationId, 'message_limit')
                    || !PlanChannels::allows((int) $this->organizationId, Channel::WHATSAPP);
                // ضغطة زر قاعدة لامورا، أو رد في المسار الذي بدأه: العميل يرد
                // على رسالة التاجر، فلا «نحن خارج ساعات العمل» والمسار يكمل.
                $lumoraTap = $this->lumoraButtonTap();
                $lumoraFlowGoesOn = $lumoraTap === null && \App\Services\Lumora\LumoraTemplateButton::continuesAfterHours((int) $contact->id);
                // زر «تأكيد» أو «إلغاء» في رسالة طلب من سلة.
                $sallaTap = $this->sallaButtonTap();
                if (!$repliesStopped && $lumoraTap === null && !$lumoraFlowGoesOn && $sallaTap === null) {
                    $this->maybeSendWorkingHoursAwayNotice($chat, $contact);
                }

                // ضغطة زرّ «طلب الموقع» في قالب: يُرسل طلب الموقع ولا تصل
                // الضغطة إلى الردود الآلية — الـ payload رمزٌ داخلي لا كلام عميل.
                $locationTemplateUuid = $this->locationRequestTapTemplateUuid();
                if ($locationTemplateUuid !== null) {
                    if (!$repliesStopped) {
                        // تعثّرُه لا يُفشل الوظيفة: إعادتها تجد المحادثة محفوظة
                        // فتنصرف، ويضيع بثّ الرسالة للواجهة.
                        try {
                            $this->sendTemplateLocationRequest($contact, $locationTemplateUuid);
                        } catch (\Throwable $e) {
                            Log::error('Template location request could not be sent', [
                                'organization_id' => $this->organizationId,
                                'contact_id' => $contact->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                } elseif ($sallaTap !== null) {
                    // الطلب يتغير ولو وقفت الردود الآلية: المهمة توقف الرد وحده.
                    \App\Jobs\HandleSallaButtonTap::dispatch((int) $chat->id, $sallaTap[0], $sallaTap[1])->onQueue('autoreplies');
                } elseif ($lumoraTap !== null) {
                    // زر قالب من قاعدة لامورا: يبدأ مسار الزر، ولا تصل الضغطة
                    // إلى الردود الآلية. خارج ساعات العمل أيضاً، كزر الموقع.
                    if (!$repliesStopped) {
                        \App\Jobs\StartLumoraButtonFlow::dispatch((int) $chat->id, $lumoraTap[0], $lumoraTap[1])->onQueue('autoreplies');
                    }
                } elseif (
                    !$repliesStopped
                    && $this->shouldCheckAutoReply()
                    && ($lumoraFlowGoesOn || !WorkingHoursService::isOutsideConfiguredHours($this->organizationId))
                ) {
                    ProcessAutoReplyJob::dispatch(
                        $chat->id,
                        $this->organizationId,
                        $isNewContact
                    )->onQueue('autoreplies');
                }

                if (!$hasMedia) {
                    event(new \App\Events\NewChatEvent(
                        $this->formatChatForEvent($chat, $isNewContact, $contact->uuid),
                        $this->organizationId,
                        $isNewContact,
						false ,
						true
                    ));
					/**
					 * @var Contact $contact
					 */
					

                    WebhookHelper::triggerWebhookEvent(
                        'message.received',
                        ['data' => $this->message],
                        $this->organizationId
                    );
                }
            }
        } catch (\Exception $e) {
            Log::error('ProcessIncomingMessageJob failed', [
                'organization_id' => $this->organizationId,
                'message_id' => $this->message['id'] ?? null,
                'error' => $e->getMessage()
            ]);
            
            throw $e; // للـ retry
        }
    }

    // private function isDuplicate()
    // {
    //     $wamId = $this->message['id'];
        
    //     // ✅ تحقق سريع من cache أولاً
    //     if (Cache::has("msg_processed_{$wamId}")) {
    //         return true;
    //     }
    //     $exists = Chat::where('wam_id', $wamId)
    //         ->where('organization_id', $this->organizationId)
    //         ->exists();

    //     if ($exists) {
    //         Cache::put("msg_processed_{$wamId}", true, 3600);
    //         return true;
    //     }

    //     return false;
    // }

    /**
     * جهة الاتصال المُرسِلة، أو null إن كانت الحمولة بلا مُرسِل.
     *
     * بعض حمولات واتساب تصل بلا "from" — رسائل النظام وبعض الأنواع غير
     * المدعومة. القراءة المباشرة كانت ترمي «Undefined array key» غامضاً،
     * فاستُبدل باستثناء واضح. لكن الاستثناء يُفشل الوظيفة فتُعاد خمس مرّات
     * وتنتهي في failed_jobs — وإعادة المحاولة لا تُضيف مُرسِلاً إلى حمولة
     * ناقصة. فالانصراف الهادئ مع تحذير مُسجَّل هو الصواب: لا ضجيج، والحمولة
     * محفوظة في السجلّ لمن أراد تشخيصها.
     *
     * @return array{0: Contact, 1: bool}|null
     */
    private function getOrCreateContact(): ?array
    {
        $from = $this->message['from'] ?? null;

        if ($from === null || $from === '') {
            Log::warning('Incoming message has no sender, skipping', [
                'organization_id' => $this->organizationId,
                'message_id'      => $this->message['id'] ?? null,
                'message_type'    => $this->message['type'] ?? null,
                'keys'            => array_keys($this->message),
            ]);

            return null;
        }

        $phone = PhoneService::fromWhatsappId($from);

        if ($phone === null) {
            Log::warning('Incoming message sender has no digits, skipping', [
                'organization_id' => $this->organizationId,
                'message_id'      => $this->message['id'] ?? null,
            ]);

            return null;
        }

        try {
            $contact = Contact::firstOrCreate(
                [
                    'organization_id' => $this->organizationId,
                    'phone' => $phone,
                ],
                [
                    'first_name' => $this->contactData['profile']['name'] ?? null,
                    'last_name' => null,
                    'email' => null,
                    'created_by' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        } catch (\Illuminate\Database\QueryException $e) {
            // Duplicate key — جوب آخر سبق وأنشأ نفس الرقم، نجلب الموجود
            if ($e->errorInfo[1] === 1062) {
                $contact = Contact::where('organization_id', $this->organizationId)
                    ->where('phone', $phone)
                    ->firstOrFail();
            } else {
                throw $e;
            }
        }

        return [$contact, $contact->wasRecentlyCreated];
    }

    /**
     * اسم واتساب الظاهر يملأ الاسم الغائب.
     *
     * كان الشرط `=== null` وحده، وجهات الاتصال تُنشأ من مسارات شتّى: بعضها
     * يترك الحقل NULL وبعضها يكتب سلسلة فارغة (الاستيراد، الإنشاء اليدوي).
     * فمن وقع اسمه فارغاً بقي بلا اسم أبداً مهما راسلنا — يظهر «—» في
     * المحادثات والتقييمات ولا شيء يصلحه. الفراغ غيابٌ لا قيمة.
     */
    private function updateContactNameIfNull(Contact $contact): void
    {
        if (trim((string) $contact->first_name) !== '') {
            return;
        }

        $profileName = trim((string) ($this->contactData['profile']['name'] ?? ''));

        if ($profileName === '') {
            return;
        }

        $contact->update(['first_name' => $profileName]);
    }

    private function createChat($contact)
    {
        $wamId = $this->message['id'];

        // تحقق سريع من الـ cache قبل الوصول للـ DB
        if (Cache::has("wam_processed_{$wamId}")) {
            Log::info('ProcessIncomingMessageJob: duplicate wam_id skipped (cache)', ['wam_id' => $wamId]);
            return null;
        }

        try {
            $chat = Chat::create([
                'organization_id' => $this->organizationId,
                'wam_id' => $wamId,
                'contact_id' => $contact->id,
                'type' => 'inbound',
                'metadata' => JsonText::encode(\App\Helpers\ChatMetadataHelper::minimalPayloadForStorage($this->message)),
                'created_at' => now(),
                'status' => 'delivered',
                'is_read' => 0,
            ]);

            Cache::put("wam_processed_{$wamId}", true, 3600);

            return $chat;
        } catch (\Illuminate\Database\QueryException $e) {
            // Duplicate wam_id — الرسالة معالَجة مسبقاً
            if ($e->errorInfo[1] === 1062) {
                Log::info('ProcessIncomingMessageJob: duplicate wam_id skipped (DB)', ['wam_id' => $wamId]);
                Cache::put("wam_processed_{$wamId}", true, 3600);
                return null;
            }
            throw $e;
        }
    }

    private function hasMedia()
    {
        
        return in_array($this->message['type'], [
            'image', 'video', 'audio', 'document', 'sticker'
        ]);
    }

    /**
     * موقعٌ شاركه العميل يُحفظ على جهة الاتصال (آخر موقع).
     *
     * فشله لا يُفشل الوظيفة: إعادة المحاولة تجد المحادثة محفوظة فتنصرف عند
     * فحص التكرار، فيضيع معها الردّ الآلي وبثّ الرسالة للواجهة.
     */
    private function recordSharedLocation(Contact $contact, Chat $chat): void
    {
        if (($this->message['type'] ?? null) !== 'location') {
            return;
        }

        try {
            $location = ContactSharedLocation::fromInbound($this->message, (int) $chat->id);

            if ($location !== null) {
                ContactSharedLocation::record((int) $contact->id, $location);
            }
        } catch (\Throwable $e) {
            Log::warning('Shared location could not be saved on the contact', [
                'organization_id' => $this->organizationId,
                'contact_id' => $contact->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** قالب زرّ «طلب الموقع» الذي ضغطه العميل، أو null إن لم تكن ضغطته. */
    private function locationRequestTapTemplateUuid(): ?string
    {
        if (($this->message['type'] ?? null) !== 'button') {
            return null;
        }

        return TemplateLocationButton::templateUuidFromPayload($this->message['button']['payload'] ?? null);
    }

    /** @return array{0: string, 1: int}|null تشغيل قاعدة لامورا ورقم الزر. */
    private function lumoraButtonTap(): ?array
    {
        if (($this->message['type'] ?? null) !== 'button') {
            return null;
        }

        return \App\Services\Lumora\LumoraTemplateButton::parse($this->message['button']['payload'] ?? null);
    }

    /** @return array{0: string, 1: int}|null رسالة قاعدة سلة ورقم الزر. */
    private function sallaButtonTap(): ?array
    {
        if (($this->message['type'] ?? null) !== 'button') {
            return null;
        }

        return \App\Services\Salla\SallaTemplateButton::parse($this->message['button']['payload'] ?? null);
    }

    /**
     * رسالة طلب الموقع بعد ضغط زرّ القالب.
     *
     * الضغطة نفسها فتحت نافذة الـ 24 ساعة، فالرسالة التفاعلية مسموحة الآن.
     * ولا تُربط بساعات العمل: العميل يجيب عن قالبٍ أرسله التاجر، والطلب جزءٌ
     * منه لا محادثةٌ جديدة. وعلى طابور الردود الآلية كبقية ما يُرسل آلياً.
     *
     * القالب المحذوف يبقى نصّه صالحاً (withTrashed)، وما لا نجده يُجاب
     * بالنصّ الافتراضي — بلغة القالب، فاللغة الافتراضية للتطبيق إنجليزية.
     */
    private function sendTemplateLocationRequest(Contact $contact, string $templateUuid): void
    {
        $template = Template::withTrashed()
            ->where('uuid', $templateUuid)
            ->where('organization_id', $this->organizationId)
            ->first(['language', 'location_request']);

        $config = $template ? TemplateLocationButton::decode($template->location_request) : null;
        $body = trim((string) ($config['body'] ?? ''));

        if ($body !== '') {
            $body = ContactPlaceholderService::replace((int) $this->organizationId, (string) $contact->uuid, $body);
        }

        if ($body === '') {
            $locale = $template && str_starts_with((string) $template->language, 'ar') ? 'ar' : null;
            $body = __('Please share your location so we can reach you accurately.', [], $locale);
        }

        SendTextMessageJob::dispatch(
            (int) $this->organizationId,
            (string) $contact->uuid,
            $body,
            null,
            WhatsappService::TYPE_LOCATION_REQUEST
        )->onQueue('autoreplies');
    }

    private function shouldCheckAutoReply()
    {
        // location: يصل إلى خطوة «طلب الموقع» في مسار وحدها (AutoReplyService).
        return in_array($this->message['type'], [
            'text', 'button', 'audio', 'interactive', 'location'
        ]);
    }

    private function createChatLog($contactId, $chatId)
    {
        $chatlogId = ChatLog::insertGetId([
            'contact_id' => $contactId,
            'entity_type' => 'chat',
            'entity_id' => $chatId,
            'created_at' =>  now()
        ]);
    }

    private function maybeSendWorkingHoursAwayNotice(Chat $chat, Contact $contact): void
    {
        if (!WorkingHoursService::isOutsideConfiguredHours($this->organizationId)) {
            return;
        }
        $cacheKey = 'working_hours_away_' . $this->organizationId . '_' . $contact->id;
        if (Cache::has($cacheKey)) {
            return;
        }
        $body = WorkingHoursService::resolveAwayNoticeBody($this->organizationId);
        $body = trim(ContactPlaceholderService::replace($this->organizationId, $contact->uuid, $body));
        if ($body === '') {
            return;
        }
        SendTextMessageJob::dispatch(
            $this->organizationId,
            $contact->uuid,
            $body
        )->onQueue('high');
        Cache::put($cacheKey, 1, now()->addHour());
    }

    private function formatChatForEvent($chat, bool $isNewContact = false, $contactUuid = null)
    {
        $chatLog = ChatLog::where('entity_id', $chat->id)
            ->where('entity_type', 'chat')
            ->first();
		
		
		
		
		
		
		
		
		/// 
        return [[
            'is_new_contact' => $isNewContact,
			'contact_uuid' => $contactUuid,
            'type' => 'chat',
            'value' => $chatLog->relatedEntities ?? $chat,
        ]];
    }
}
