<?php

namespace App\Services;

use App\Services\Carousel\CarouselDefinition;
use App\Services\Carousel\CarouselSendMetadata;
use App\Helpers\DateTimeHelper;
use App\Jobs\SendCampaignJob;
use App\Models\Campaign;
use App\Models\CampaignLog;
use App\Models\ChatMedia;
use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Organization;
use App\Models\Setting;
use App\Models\Template;
use App\Services\CampaignMediaHistoryService;
use App\Services\TemplateHeaderMedia;
use App\Services\WhatsappService;
use App\Traits\TemplateTrait;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Validator;

class CampaignService
{
    use TemplateTrait;

    /**
     * @param int|null $organizationId صراحةً من تطبيق الجوال (لا جلسة هناك)؛ الويب يتركه للجلسة.
     */
    public function store(object $request, ?int $organizationId = null): Campaign
    {
        $organizationId = $organizationId ?? session()->get('current_organization');

        $timezone = Setting::where('key', 'timezone')->value('value');
        $organization = Organization::find($organizationId);
        $organizationMetadata = json_decode($organization->metadata ?? '{}', true);
        $timezone = $organizationMetadata['timezone'] ?? $timezone;

        $channel = \App\Services\Messaging\CampaignChannels::normalize($request->channel ?? null)
            ?? \App\Services\Messaging\Channel::DEFAULT;

        $audience = $this->resolveAudience($request, (int) $organizationId);

        // حملة قناة أخرى: رسالة حرّة بلا قالب ولا ترويسة. مسار مستقلّ
        // لأن ما تحته كلّه بناء قالب واتساب — معاملات الترويسة ورفع
        // وسائطها وتسجيلها في سجلّ الوسائط.
        if ($channel !== \App\Services\Messaging\Channel::WHATSAPP) {
            return $this->storeChannelCampaign($request, (int) $organizationId, $channel, $audience, $timezone);
        }

        $template = Template::where('uuid', $request->template)->where('organization_id', $organizationId)->first();

        // القالب المحذوف يُخفيه الموديل الآن، فكانت السطور التالية تقرأ
        // خاصّية من null. ورسالة التحقّق أوضح من خطأ فادح.
        if (!$template) {
            throw ValidationException::withMessages([
                'template' => __('The selected template is no longer available.'),
            ]);
        }

        // قالب carousel: الطلب يجب أن يطابق بطاقاته قبل أي حفظ أو رفع.
        $carouselDefinition = CarouselDefinition::fromMetadata($template->metadata);
        $carouselInput = $carouselDefinition ? ($request->carousel ?? null) : null;
        if ($carouselDefinition) {
            app(CarouselSendMetadata::class)->assertMatches($carouselInput, $carouselDefinition, $template);
        }

        // قبل المعاملة: النسخ تنزيلٌ من Meta لا تنتظره القاعدة.
        $templateMedia = $this->templateMediaFor($request, $template, (int) $organizationId);

        try {
            return DB::transaction(function () use ($request, $organizationId, $template, $audience, $timezone, $carouselDefinition, $carouselInput, $templateMedia) {
                $historyService = app(CampaignMediaHistoryService::class);
                //Request metadata
                $mediaId = null;
                if(in_array($request->header['format'], ['IMAGE', 'DOCUMENT', 'VIDEO'])){
                    $header = $request->header;

                    // الصيغة تُسجَّل ولو لم تصل معاملات: الحملة بلا مفتاح
                    // header كانت تصل إلى buildTemplate فتُرسَل بلا مكوّن
                    // ترويسة، وMeta تملؤها من مثال القالب نفسه.
                    $metadata['header']['format'] = $header['format'];
                    $metadata['header']['parameters'] = [];

                    if ($request->header['parameters']) {
                
                        foreach ($request->header['parameters'] as $key => $parameter) {
                            if ($parameter['selection'] === 'upload') {
                                $storage = Setting::where('key', 'storage_system')->first()->value;
                                $fileName = $parameter['value']->getClientOriginalName();
                                $fileContent = $parameter['value'];
                                $location = 'local';

                                if($storage === 'local'){
                                    $file = Storage::disk('local')->put('public', $fileContent);
                                    $mediaFilePath = $file;
                    
                                    $mediaUrl = rtrim(config('app.url'), '/') . '/media/' . ltrim($mediaFilePath, '/');
                                } else if($storage === 'aws') {
                                    $location = 'amazon';
                                    $file = $parameter['value'];
                                    $uploadedFile = $file->store('uploads/media/sent/' . $organizationId, 's3');
                                    
                                    if (empty($uploadedFile)) {
                                        throw new \Exception('Failed to upload file to S3 storage');
                                    }
                                    
                                    $mediaFilePath = Storage::disk('s3')->url($uploadedFile);
                    
                                    $mediaUrl = $mediaFilePath;
                                } else {
                                    throw new \Exception('Unsupported storage system');
                                }

                                // النوع والحجم من الملف المرفوع نفسه لا من رابطه: جلب
                                // الرابط طلبٌ من الخادم إلى نفسه، يفشل حيث لا يصل
                                // عنوانه (localhost، شبكة مغلقة) فيصل الحجم null
                                // ويسقط الحفظ — chat_media.size لا يقبل null.
                                $contentType = $fileContent->getMimeType() ?: null;
                                $mediaSize = $fileContent->getSize() ?: null;

                                if (!empty($mediaUrl) && ($contentType === null || $mediaSize === null)) {
                                    $contentType ??= $this->getContentTypeFromUrl($mediaUrl);
                                    $mediaSize ??= $this->getMediaSizeInBytesFromUrl($mediaUrl);
                                }

                                $chatMedia = new ChatMedia;
                                $chatMedia->name = $fileName;
                                $chatMedia->path = $mediaUrl;
                                $chatMedia->location = $location;
                                $chatMedia->type = $contentType;
                                $chatMedia->size = $mediaSize;
                                $chatMedia->created_at = now();
                                $chatMedia->save();

                                $mediaId = $chatMedia->id;

                                $historyService->record(
                                    $organizationId,
                                    auth()->id(),
                                    $parameter['type'],
                                    $fileName,
                                    $mediaUrl,
                                    $location,
                                    $contentType,
                                    $mediaSize !== null ? (string) $mediaSize : null,
                                    $chatMedia->id,
                                );
                            } elseif ($parameter['selection'] === 'history') {
                                $historyItem = $historyService->findByReferenceForOrganization(
                                    $organizationId,
                                    (string) $parameter['value']
                                );

                                if (!$historyItem) {
                                    throw ValidationException::withMessages([
                                        'header.parameters.0.value' => __('The selected media file is no longer available.'),
                                    ]);
                                }

                                $mediaUrl = $historyItem->path;
                                $mediaId = $historyItem->chat_media_id;
                            } elseif ($parameter['selection'] === TemplateHeaderMedia::SELECTION) {
                                // النوع والرابط من القالب لا من الطلب.
                                $parameter['type'] = $header['format'];
                                $mediaUrl = $templateMedia['url'];
                                $mediaId = $templateMedia['chat_media_id'];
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
                $metadata = $this->withTemplateTexts($metadata, $template);

                // الـ carousel بلا ترويسة ولا أزرار على المستوى الأعلى، لكن
                // المفاتيح تبقى: buildCampaignTemplateChatMessage وصفحة
                // الحملة يقرآنها بلا فحص null.
                if ($carouselDefinition) {
                    $metadata['header'] = ['format' => null, 'parameters' => []];
                    $metadata['footer'] = ['text' => null];
                    $metadata['buttons'] = [];
                    $metadata['media'] = null;
                    $metadata['carousel'] = app(CarouselSendMetadata::class)->build(
                        $carouselInput,
                        $carouselDefinition,
                        $template,
                        $organizationId,
                        auth()->id(),
                        true
                    );
                }

                // Convert $request->time from organization's timezone to UTC
                $scheduledAt = $request->skip_schedule ? Carbon::now('UTC') : Carbon::parse($request->time, $timezone)->setTimezone('UTC');

                // عملاء لامورا: الجهات الناقصة تُنشأ هنا، داخل معاملة الحفظ.
                [$audience, $metadata] = $this->withLumoraAudience($audience, $metadata);

                //Create campaign
                $campaign = new Campaign;
                $campaign['organization_id'] = $organizationId;
                $campaign['name'] = $request->name;
                $campaign['template_id'] = $template->id;
                $campaign['audience'] = $audience['type'];
                $campaign['contact_group_id'] = $audience['contact_group_id'];
                $campaign['metadata'] = json_encode($metadata);
                $campaign['created_by'] = auth()->user()->id;
                $campaign['status'] = 'scheduled';
                $campaign['scheduled_at'] = $scheduledAt;
                $campaign->save();

                $this->saveSelectedContacts($campaign, $audience['contact_ids']);

                return $campaign;
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to store campaign', [
                'error_message' => $e->getMessage(),
                'organization_id' => $organizationId,
                'template' => $request->template,
                'contacts' => $request->contacts,
                'audience' => $audience['type'],
                'user_id' => auth()->user()->id,
                'stack_trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * نسختنا من ملف القالب حين تختاره الحملة، أو null حين لا تختاره.
     *
     * @return array{url: string, chat_media_id: int}|null
     */
    private function templateMediaFor(object $request, Template $template, int $organizationId): ?array
    {
        $header = $request->header;
        $format = $header['format'] ?? null;

        if (!in_array($format, TemplateHeaderMedia::FORMATS, true)
            || !in_array(TemplateHeaderMedia::SELECTION, array_column((array) ($header['parameters'] ?? []), 'selection'), true)) {
            return null;
        }

        return app(TemplateHeaderMedia::class)->copyFor($template, $format, $organizationId, auth()->id());
    }

    /**
     * من تذهب إليه الحملة، بنطاق المنشأة.
     *
     * مجموعة: uuid مجموعة أو «all» (0). معرّف مجموعة من منشأة أخرى كان يُقبل
     * فتُرسل الحملة إلى جمهور غيرها.
     *
     * جهات اتصال محددة: المختارون من المنشأة نفسها، وcontact_group_id =
     * Campaign::NO_CONTACT_GROUP لا 0 — الصفر «كل المنشأة» عند كل من يقرأ
     * العمود بالطريقة القديمة.
     *
     * @return array{type: string, contact_group_id: int, contact_ids: list<int>|null}
     */
    private function resolveAudience(object $request, int $organizationId): array
    {
        // عملاء لامورا: تُحفظ «جهات محددة»، والقائمة تُحسب داخل المعاملة.
        if ($request instanceof \App\Http\Requests\StoreCampaign && $request->targetsLumora()) {
            $connection = \App\Services\Lumora\LumoraAudience::connection($organizationId);
            if ($connection === null) {
                throw ValidationException::withMessages(['lumora_audience' => __('Lumora customers are not available for this organization.')]);
            }

            return [
                'type' => Campaign::AUDIENCE_CONTACTS,
                'contact_group_id' => Campaign::NO_CONTACT_GROUP,
                'contact_ids' => null,
                'lumora' => ['connection' => $connection, 'filters' => \App\Services\Lumora\LumoraAudience::filters($connection, $request->input('lumora_audience'))],
            ];
        }

        if (($request->audience ?? null) === Campaign::AUDIENCE_CONTACTS) {
            $uuids = \App\Support\CampaignContactSelection::normalize($request->contact_uuids ?? null);
            $contactIds = is_array($uuids)
                ? CampaignAudienceService::contactIdsForUuids($organizationId, $uuids)
                : [];

            if ($contactIds === []) {
                throw ValidationException::withMessages([
                    'contact_uuids' => __('The selected contacts are no longer available.'),
                ]);
            }

            return [
                'type' => Campaign::AUDIENCE_CONTACTS,
                'contact_group_id' => Campaign::NO_CONTACT_GROUP,
                'contact_ids' => $contactIds,
            ];
        }

        if ($request->contacts === 'all') {
            return ['type' => Campaign::AUDIENCE_GROUP, 'contact_group_id' => 0, 'contact_ids' => null];
        }

        $contactGroup = ContactGroup::where('uuid', $request->contacts)->where('organization_id', $organizationId)->whereNull('deleted_at')->first();

        if (!$contactGroup) {
            throw ValidationException::withMessages([
                'contacts' => __('The selected contact group is no longer available.'),
            ]);
        }

        return ['type' => Campaign::AUDIENCE_GROUP, 'contact_group_id' => (int) $contactGroup->id, 'contact_ids' => null];
    }

    /**
     * جمهور لامورا ← معرّفات جهات الاتصال (تُنشأ الناقصة ضمن حد الباقة)،
     * والمرشّحات في metadata للعرض وحده.
     *
     * @return array{0: array, 1: array}
     */
    private function withLumoraAudience(array $audience, array $metadata): array
    {
        if (!isset($audience['lumora'])) {
            return [$audience, $metadata];
        }

        ['connection' => $connection, 'filters' => $filters] = $audience['lumora'];
        $ids = app(\App\Services\Lumora\LumoraAudience::class)->contactIds($connection, $filters);
        if ($ids === []) {
            throw ValidationException::withMessages(['lumora_audience' => __('The Lumora customers changed while saving. Try again.')]);
        }

        $audience['contact_ids'] = $ids;
        $metadata['lumora_audience'] = $filters + ['contacts' => count($ids), 'computed_at' => now()->toIso8601String()];

        return [$audience, $metadata];
    }

    /**
     * قائمة المختارين تُكتب مع الحملة في المعاملة نفسها: المُجدول يلتقط حملة
     * «أرسل الآن» خلال دقيقة، وحملةٌ بلا قائمتها تفشل عنده no_contacts.
     *
     * @param list<int>|null $contactIds
     */
    private function saveSelectedContacts(Campaign $campaign, ?array $contactIds): void
    {
        if ($contactIds === null) {
            return;
        }

        $now = now();

        foreach (array_chunk($contactIds, 1000) as $chunk) {
            DB::table('campaign_contacts')->insert(array_map(fn (int $contactId) => [
                'campaign_id' => $campaign->id,
                'contact_id' => $contactId,
                'created_at' => $now,
            ], $chunk));
        }
    }

    /**
     * نصوص القالب الناقصة من الطلب تُملأ من القالب نفسه.
     *
     * تطبيق الجوال يرسل body بمعاملاته وحدها بلا text، فكانت الرسالة تُسجَّل
     * في المحادثة صورةً بلا نصّ (buildCampaignTemplateChatMessage تقرأ
     * body.text). المستلم كان يراها كاملة لأن Meta تبنيها من القالب، فلا
     * يتغيّر ما يُرسَل — يتغيّر ما نحفظه ونعرضه. الويب يرسل النصوص أصلاً
     * فلا يُمسّ ما وصل.
     */
    private function withTemplateTexts(array $metadata, Template $template): array
    {
        $types = ['body' => 'BODY', 'footer' => 'FOOTER'];

        // ترويسة الوسائط بلا نصّ أصلاً؛ النصّ للترويسة النصّية وحدها.
        if (($metadata['header']['format'] ?? null) === 'TEXT') {
            $types['header'] = 'HEADER';
        }

        foreach ($types as $key => $type) {
            $text = $template->component($type)['text'] ?? null;

            if (!filled($text) || filled($metadata[$key]['text'] ?? null)) {
                continue;
            }

            $metadata[$key] = is_array($metadata[$key] ?? null) ? $metadata[$key] : [];
            $metadata[$key]['text'] = $text;
        }

        return $metadata;
    }

    /**
     * حفظ حملة على قناة غير واتساب.
     *
     * الرسالة الحرّة تُخزَّن في campaigns.message_payload، و template_id
     * يبقى NULL — ولذلك أُرخي القيد في الترحيلة 100400.
     *
     * الوسائط تُرفع مرّة واحدة هنا ويُخزَّن رابطها: المنصّة تُنزّله بنفسها
     * لكل مستلم، فلا نرفعه ألف مرّة.
     */
    /** @param array{type: string, contact_group_id: int, contact_ids: list<int>|null} $audience */
    private function storeChannelCampaign(object $request, int $organizationId, string $channel, array $audience, $timezone)
    {
        $manager = app(\App\Services\Messaging\ChannelManager::class);
        $isEmail = $channel === \App\Services\Messaging\Channel::EMAIL;

        // حساب البريد صفّ SMTP التاجر، لا driver: لا يمرّ بـ activeAccount.
        $account = $isEmail
            ? \App\Services\Messaging\CampaignChannels::emailAccount($organizationId)
            : $manager->activeAccount($organizationId, $channel);

        if (!$account) {
            throw ValidationException::withMessages([
                'channel' => $isEmail
                    ? __('Email is not connected. Connect your email (SMTP) from Settings → Channels.')
                    : $manager->connectionError($organizationId, $channel),
            ]);
        }

        // القالب المحفوظ يُنسخ الآن: تعديله أو حذفه لاحقاً لا يغيّر حملةً
        // مجدولة، والمُرسِل وإعادة المحاولة يقرآن الحمولة نفسها كما كانت.
        $template = $this->savedTemplateFor($request, $organizationId, $channel);

        $text = trim((string) ($template ? $template->body : ($request->message_text ?? '')));

        if ($text === '') {
            throw ValidationException::withMessages([
                'message_text' => __('Message cannot be empty.'),
            ]);
        }

        $subject = null;

        if ($isEmail) {
            $subject = trim((string) ($template ? $template->subject : ($request->subject ?? '')));

            if ($subject === '') {
                throw ValidationException::withMessages([
                    'subject' => __('The subject field is required.'),
                ]);
            }
        }

        $media = null;

        if ($template) {
            $media = $template->campaignPayload()['media'];
            $this->assertTelegramCanSendTemplateMedia($channel, $media);
        } elseif (!$isEmail) {
            $file = method_exists($request, 'file') ? $request->file('message_media') : null;

            if ($file) {
                $media = $this->storeValidatedChannelMedia($file, $organizationId, $channel);
            }
        }

        $scheduledAt = $request->skip_schedule
            ? Carbon::now('UTC')
            : Carbon::parse($request->time, $timezone)->setTimezone('UTC');

        $payload = [
            'text' => $text,
            'media' => $media,
        ];

        if ($subject !== null) {
            $payload['subject'] = $subject;
            // التذييل (رابط إلغاء الاشتراك) يُكتب بلغة من أنشأ الحملة، والإرسال
            // في مهمّة بلا جلسة.
            $payload['locale'] = app()->getLocale();
        }

        if ($template) {
            $payload['template'] = ['uuid' => (string) $template->uuid, 'name' => $template->name];

            // تصميم الـ builder يُنسخ مع النصّ: الحملة تُرسل كما رآها التاجر
            // ولو عُدِّل القالب بعدها.
            if ($isEmail && isset($template->campaignPayload()['design'])) {
                $payload['design'] = \App\Services\Email\EmailDesign::normalize($template->campaignPayload()['design']);
            }
        }

        return DB::transaction(function () use ($request, $organizationId, $channel, $account, $audience, $payload, $scheduledAt) {
            [$audience, $metadata] = $this->withLumoraAudience($audience, []);

            $campaign = new Campaign;
            $campaign['organization_id'] = $organizationId;
            $campaign['name'] = $request->name;
            $campaign['channel'] = $channel;
            $campaign['channel_account_id'] = $account->id;
            $campaign['template_id'] = null;
            $campaign['audience'] = $audience['type'];
            $campaign['contact_group_id'] = $audience['contact_group_id'];
            $campaign['metadata'] = json_encode($metadata);
            $campaign['message_payload'] = \App\Support\JsonText::encode($payload);
            $campaign['created_by'] = auth()->user()->id;
            $campaign['status'] = 'scheduled';
            $campaign['scheduled_at'] = $scheduledAt;
            $campaign->save();

            $this->saveSelectedContacts($campaign, $audience['contact_ids']);

            return $campaign;
        });
    }

    /**
     * القالب المحفوظ المختار، من هذه المنشأة وهذه القناة وحدهما. معرّف
     * أُرسل ولا يُطابق (حُذف، أو من قناة أو منشأة أخرى) يُرفض صراحةً — لا
     * تُنشأ حملة برسالة فارغة.
     */
    private function savedTemplateFor(object $request, int $organizationId, string $channel): ?\App\Models\ChannelTemplate
    {
        $uuid = trim((string) ($request->channel_template ?? ''));

        if ($uuid === '') {
            return null;
        }

        $template = \App\Models\ChannelTemplate::forOrganization($organizationId)
            ->forChannel($channel)
            ->where('uuid', $uuid)
            ->first();

        if (!$template) {
            throw ValidationException::withMessages([
                'channel_template' => __('The selected template is no longer available.'),
            ]);
        }

        return $template;
    }

    /**
     * مرفق حملة أو قالب على القناة: نوعه وحجمه بحدود القناة (تيليجرام يجلبه
     * من رابطنا فحدّ الرابط هو الحدّ)، ثم يُرفع مرّة واحدة.
     *
     * @return array{url: string, name: string, type: string, mime_type: string, size: int, location: string}
     */
    public function storeValidatedChannelMedia($file, int $organizationId, string $channel, string $field = 'message_media'): array
    {
        $mimeType = (string) $file->getMimeType();
        $type = $this->mediaTypeFor($mimeType);
        $limits = \App\Services\Messaging\CampaignChannels::mediaLimits($channel);

        if (!array_key_exists($type, $limits)) {
            throw ValidationException::withMessages([
                $field => __(':feature is not available on :channel.', [
                    'feature' => __(':type attachments', ['type' => $type]),
                    'channel' => \App\Services\Messaging\Channel::label($channel),
                ]),
            ]);
        }

        if ($limits[$type] !== null && $file->getSize() > $limits[$type]) {
            throw ValidationException::withMessages([
                $field => __('This file is larger than :channel allows (:limit MB).', [
                    'channel' => \App\Services\Messaging\Channel::label($channel),
                    'limit' => round($limits[$type] / 1024 / 1024, 1),
                ]),
            ]);
        }

        if ($this->needsTelegramPhotoConversion($channel, $type, $mimeType)) {
            return $this->storeConvertedTelegramPhoto($file, $mimeType, $organizationId, $field, $limits[$type]);
        }

        return $this->storeCampaignMedia($file, $organizationId, $type);
    }

    /**
     * قالب تيليجرام حُفظت صورته قبل التحويل (AVIF وأخواتها): الحملة منه
     * تفشل لكل مستلم. نرفضها الآن بسبب يقود التاجر إلى الحلّ — إعادة رفع
     * الصورة في القالب، فتتحوّل JPG.
     */
    private function assertTelegramCanSendTemplateMedia(string $channel, ?array $media): void
    {
        if ($channel !== \App\Services\Messaging\Channel::TELEGRAM || !$media) {
            return;
        }

        $mimeType = strtolower((string) ($media['mime_type'] ?? ''));

        if (($media['type'] ?? null) !== 'image' || $mimeType === '') {
            return;
        }

        if (!in_array($mimeType, \App\Services\Messaging\CampaignChannels::TELEGRAM_PHOTO_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                'channel_template' => __('This template\'s image is in a format Telegram does not accept. Open the template and upload the image again; it will be converted to JPG automatically.'),
            ]);
        }
    }

    /**
     * صورة لعناصر قالب البريد: تُخزَّن كمرفقات الحملات وتُسجَّل في مكتبة
     * المنشأة (campaign_media_history) فتظهر في «الملفات المستعملة سابقاً»
     * أيضاً. التحقّق من النوع والحجم في الطلب قبلها.
     *
     * @return array{uuid: string, name: string, path: string, media_type: string, size: ?string, created_at: ?string}
     */
    public function storeLibraryImage($file, int $organizationId, ?int $userId): array
    {
        $stored = $this->storeCampaignMedia($file, $organizationId, 'image');

        $item = app(CampaignMediaHistoryService::class)->record(
            $organizationId,
            $userId,
            'IMAGE',
            $stored['name'],
            $stored['url'],
            $stored['location'],
            $stored['mime_type'],
            (string) $stored['size'],
        );

        return [
            'uuid' => (string) $item->uuid,
            'name' => (string) $item->name,
            'path' => (string) $item->path,
            'media_type' => (string) $item->media_type,
            'size' => $item->size,
            'created_at' => $item->created_at?->toDateTimeString(),
        ];
    }

    private function needsTelegramPhotoConversion(string $channel, string $type, string $mimeType): bool
    {
        return $channel === \App\Services\Messaging\Channel::TELEGRAM
            && $type === 'image'
            && !in_array(strtolower($mimeType), \App\Services\Messaging\CampaignChannels::TELEGRAM_PHOTO_MIME_TYPES, true);
    }

    /**
     * صورة لا يقبلها sendPhoto (AVIF وأخواتها) تُخزَّن JPG بدلها: التاجر
     * يرفع ما عنده، والعميل يستلم صورة. وما لا يتحوّل يُرفض هنا بسببه، لا
     * عند الإرسال لكل مستلم.
     */
    private function storeConvertedTelegramPhoto($file, string $mimeType, int $organizationId, string $field, ?int $limit): array
    {
        $unsupported = ValidationException::withMessages([
            $field => __('Telegram accepts JPG or PNG images, and this image could not be converted. Upload a JPG or PNG image.'),
        ]);

        if (!\App\Services\Media\JpegConverter::supports($mimeType)) {
            throw $unsupported;
        }

        try {
            $jpeg = app(\App\Services\Media\JpegConverter::class)
                ->convert((string) file_get_contents($file->getRealPath()), $mimeType);
        } catch (\App\Services\Media\ImageConversionFailed $e) {
            Log::warning('Telegram image conversion failed', [
                'organization_id' => $organizationId,
                'mime_type' => $mimeType,
                'error' => $e->getMessage(),
            ]);

            throw $unsupported;
        }

        if ($limit !== null && strlen($jpeg) > $limit) {
            throw ValidationException::withMessages([
                $field => __('This file is larger than :channel allows (:limit MB).', [
                    'channel' => \App\Services\Messaging\Channel::label(\App\Services\Messaging\Channel::TELEGRAM),
                    'limit' => round($limit / 1024 / 1024, 1),
                ]),
            ]);
        }

        $name = pathinfo((string) $file->getClientOriginalName(), PATHINFO_FILENAME);

        return $this->storeMediaBytes(
            $jpeg,
            ($name !== '' ? $name : 'image') . '.jpg',
            'image/jpeg',
            strlen($jpeg),
            $organizationId,
            'image'
        );
    }

    /** نوع الوسائط كما يفهمه النظام من نوع MIME. */
    private function mediaTypeFor(?string $mimeType): string
    {
        $mimeType = (string) $mimeType;

        return match (true) {
            str_starts_with($mimeType, 'image/') => 'image',
            str_starts_with($mimeType, 'video/') => 'video',
            str_starts_with($mimeType, 'audio/') => 'audio',
            default => 'document',
        };
    }

    /**
     * @return array{url: string, name: string, type: string, mime_type: string, size: int, location: string}
     */
    private function storeCampaignMedia($file, int $organizationId, string $type): array
    {
        return $this->storeMediaBytes(
            (string) file_get_contents($file->getRealPath()),
            (string) $file->getClientOriginalName(),
            (string) $file->getMimeType(),
            (int) $file->getSize(),
            $organizationId,
            $type
        );
    }

    /**
     * @return array{url: string, name: string, type: string, mime_type: string, size: int, location: string}
     */
    private function storeMediaBytes(string $contents, string $fileName, string $mimeType, int $size, int $organizationId, string $type): array
    {
        $safeName = uniqid() . '_' . sanitize_filename_for_storage($fileName);
        $storage = Setting::where('key', 'storage_system')->first()?->value;

        if ($storage === 'aws') {
            $path = 'uploads/media/campaigns/' . $organizationId . '/' . $safeName;
            Storage::disk('s3')->put($path, $contents, ['ContentType' => $mimeType]);
            $url = Storage::disk('s3')->url($path);
            $location = 'amazon';
        } else {
            // put() بمحتوى نصّي يُرجع true لا المسار — فكان الرابط /media/1
            // ويفشل إرسال كل مرفق على التخزين المحلّي.
            $path = 'public/' . $safeName;
            Storage::disk('local')->put($path, $contents);
            $url = rtrim(config('app.url'), '/') . '/media/' . $path;
            $location = 'local';
        }

        return [
            'url' => $url,
            'name' => $fileName,
            'type' => $type,
            'mime_type' => $mimeType,
            'size' => $size,
            'location' => $location,
        ];
    }

    private function getMediaInfo($path)
    {
        $fullPath = storage_path('app/public/' . $path);

        return [
            'name' => pathinfo($fullPath, PATHINFO_FILENAME),
            'type' => File::extension($fullPath),
            'size' => Storage::size($path), // Size in bytes
        ];
    }

    public function sendCampaign(){
        //Laravel jobs implementation
        SendCampaignJob::dispatch();
    }

    public function destroy($uuid, ?int $organizationId = null)
    {
        Campaign::where('uuid', $uuid)
            ->when($organizationId !== null, fn ($query) => $query->where('organization_id', $organizationId))
            ->update([
            'deleted_by' => auth()->user()->id,
            'deleted_at' => now()
        ]);
    }

    private function getContentTypeFromUrl($url) {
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

    private function getMediaSizeInBytesFromUrl($url) {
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
}
