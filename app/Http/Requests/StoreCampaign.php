<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Models\Campaign;
use App\Models\ContactGroup;
use App\Support\CampaignContactSelection;
use App\Rules\CampaignLimit;
use App\Services\Carousel\CarouselSendRules;
use App\Services\CampaignAudienceService;
use App\Services\TemplateHeaderMedia;

class StoreCampaign extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /** قائمة «جهات اتصال محددة» تصل نصّ JSON أو مصفوفة؛ تصير مصفوفة واحدة. */
    protected function prepareForValidation(): void
    {
        if ($this->has('contact_uuids')) {
            $this->merge(['contact_uuids' => CampaignContactSelection::normalize($this->input('contact_uuids'))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        $channel = $this->campaignChannel();

        $rules = [
            'name' => 'required',
            // بلا audience = مجموعة: الويب القديم وتطبيق الجوال المنشور.
            'audience' => ['nullable', \Illuminate\Validation\Rule::in(Campaign::AUDIENCES)],
            // واتساب وتيليجرام والبريد. حملة جديدة على ماسنجر أو إنستغرام أو
            // تيك توك تُرفض؛ القائم منها يكمل إرساله (الإرسال لا يقرأ هذه القائمة).
            'channel' => ['nullable', \Illuminate\Validation\Rule::in(\App\Services\Messaging\CampaignChannels::creatable())],
        ];

        if ($this->targetsLumora()) {
            // المرشّحات تُفحص بعد القواعد (withValidator) لأنها تحتاج الربط.
            $rules['lumora_audience'] = ['required'];
        } elseif ($this->targetsSelectedContacts()) {
            // قاعدة واحدة على القائمة لا contact_uuids.*: قواعد العناصر تتمدّد
            // قاعدةً لكل عنصر، و5000 عنصر كانت تأخذ أكثر من ثانية في التحقّق.
            $rules['contact_uuids'] = ['bail', 'required', 'array', 'max:' . self::maxSelectedContacts(), function (string $attribute, mixed $value, \Closure $fail) {
                foreach ($value as $uuid) {
                    if (!is_string($uuid) || strlen($uuid) > 64) {
                        $fail(__('Select at least one contact.'));

                        return;
                    }
                }
            }];
        } else {
            $rules['contacts'] = 'required';
        }

        // القالب لواتساب وحدها، والرسالة الحرّة لما عداها. القاعدتان
        // متعاكستان فلا تُطلبان معاً.
        if ($channel === \App\Services\Messaging\Channel::WHATSAPP) {
            $rules['template'] = 'required';
        } else {
            $rules = array_merge($rules, $this->messageRules($channel));
        }

        if ($this->isMethod('post')) {
            $rules['name'] = ['required', new CampaignLimit(null, $this->organizationId() ?: null)];
        } else {
            $rules['name'] = ['required'];
        }
    
        if (!$this->input('skip_schedule')) {
            $rules['time'] = 'required';
        }

        // ما بعده كلّه قواعد ترويسة القالب — لا معنى لها خارج واتساب.
        if ($channel !== \App\Services\Messaging\Channel::WHATSAPP) {
            return $rules;
        }

        // Check for header.format and header.parameters[0].value
        $headerParams = $this->input('header.parameters');

        $format = $this->input('header.format');
        $selection = $this->input('header.parameters.0.selection');

        // Rules for image format
        if ($format === 'TEXT' && !empty($headerParams) && !self::isDynamic($headerParams[0] ?? null)) {
            $rules['header.parameters.0.value'] = 'required|max:60'; // Max 60 characters
        }

        // ترويسة الوسائط تُلزم بملف ولو وصلت بلا معاملات إطلاقاً.
        //
        // الشرط كان `if (!empty($headerParams))`، وقالبٌ أنشأه العميل في Meta
        // بلا example يصل بلا header_handle فتبقى القائمة فارغة: لا يظهر زرّ
        // الاختيار في الواجهة، ولا قاعدة تحقّق تُطبَّق هنا، فتُحفظ الحملة بلا
        // وسائط. وMeta ترسل القالب عندها بمثاله المرفق — الفيديو الذي رُفع
        // يوم أُنشئ القالب، أي الأقدم دائماً.
        if (in_array($format, ['IMAGE', 'DOCUMENT', 'VIDEO'], true)) {
            if ($selection === 'history') {
                // معرّف الملف السابق (uuid). نقبل النصّ عامّةً لا uuid حصراً:
                // الصفحات المفتوحة قبل النشر ما زالت ترسل المسار، ورفضها
                // بالتحقّق يُنتج «هذا الحقل مطلوب» على اختيار صحيح. الخدمة
                // تقبل الشكلين وتردّ برسالة مفهومة إن لم يوجد الملف.
                $rules['header.parameters.0.value'] = 'required|string|max:2048';
            } elseif ($selection === 'default') {
                $rules['header.parameters.0.value'] = 'required|url|max:2048';
            } elseif ($selection !== TemplateHeaderMedia::SELECTION) {
                // ملف القالب بلا قيمة في الطلب: الخدمة تنسخه من القالب نفسه.
                $rules['header.parameters.0.value'] = TemplateHeaderMedia::fileRules($format);
            }
        }

        // Check for body.parameters[0].value
        $bodyParams = $this->input('body.parameters');
        $bodyParamValue = $this->input('body.parameters.0.value');

        if(!empty($bodyParams) && !self::isDynamic($bodyParams[0] ?? null)){
            $rules['body.parameters.0.value'] = 'required|max:1028';
        }


        // Check each button for specific validation rules
        $buttons = $this->input('buttons', []);
        $locationButtonIndex = $this->locationButtonIndex();

        foreach ($buttons as $index => $button) {
            $buttonType = $button['type'];

            // المتغيّر الديناميكي يُفحص في dynamicValueRules لا هنا.
            if (self::isDynamic($button['parameters'][0] ?? null)) {
                continue;
            }

            switch ($buttonType) {
                case 'QUICK_REPLY':
                    // زرّ «طلب الموقع» يحمل payload نضعه نحن عند الإرسال، فلا
                    // يُطلب من التاجر.
                    $rules["buttons.$index.parameters.0.value"] = $locationButtonIndex !== null && (int) $index === $locationButtonIndex
                        ? 'nullable|max:25'
                        : 'required|max:25'; // Adjust max as needed
                    break;
                case 'COPY_CODE':
                    $rules["buttons.$index.parameters.0.value"] = 'required|max:15'; // Adjust max as needed
                    break;
                case 'URL':
                    // Check if URL has parameters
                    if (!empty($button['parameters'])) {
                        $rules["buttons.$index.parameters.0.value"] = 'required|url|max:2000'; // Adjust max as needed
                    }
                    break;
                // Add more cases for other button types as needed
            }
        }

        $rules = array_merge($rules, $this->dynamicValueRules());

        // بطاقات الـ carousel: تُضاف قواعدها فقط حين يرسلها النموذج، فطلب
        // القالب العادي يخرج بنفس القواعد تماماً.
        if (is_array($this->input('carousel'))) {
            $rules = array_merge($rules, CarouselSendRules::rules($this->carouselInput()));
        }

        return $rules;
    }

    /**
     * متغيّر ديناميكي يُملأ من بيانات جهة الاتصال: قيمته معرّف حقل لا نصّ
     * يكتبه التاجر، فلا تنطبق عليه قواعد الطول والرابط (اسم حقل مخصّص طويل
     * كان يُرفض بـ max:60، وزرّ الرابط بقاعدة url). يُقبل ما يعرفه المُرسِل
     * وحده: الأساسية، وحقول هذه المنشأة القائمة — حقلٌ حُذف بعد فتح الصفحة
     * أو حقل منشأة أخرى كان سيصل كلَّ عميل «-» أو رقم جواله.
     *
     * @return array<string, array<int, mixed>>
     */
    private function dynamicValueRules(): array
    {
        $paths = [];

        foreach (['header', 'body'] as $component) {
            foreach ((array) $this->input("{$component}.parameters", []) as $index => $parameter) {
                if (self::isDynamic($parameter)) {
                    $paths[] = "{$component}.parameters.{$index}.value";
                }
            }
        }

        foreach ((array) $this->input('buttons', []) as $buttonIndex => $button) {
            foreach ((array) (is_array($button) ? ($button['parameters'] ?? []) : []) as $index => $parameter) {
                if (self::isDynamic($parameter)) {
                    $paths[] = "buttons.{$buttonIndex}.parameters.{$index}.value";
                }
            }
        }

        if ($paths === []) {
            return [];
        }

        $known = \Illuminate\Validation\Rule::in(\App\Services\TemplateDynamicFields::knownIds($this->organizationId()));

        // in وحدها ترفض المصفوفة أيضاً (بلا قاعدة array).
        return array_fill_keys($paths, ['required', $known]);
    }

    /**
     * الترويسة والمتن يحملان selection، والأزرار تحمل النوع في type بلا
     * selection (CampaignForm). القراءة نفسها في TemplateTrait.
     */
    private static function isDynamic(mixed $parameter): bool
    {
        return is_array($parameter) && ($parameter['selection'] ?? $parameter['type'] ?? null) === 'dynamic';
    }

    /** مُدخل الـ carousel مع ملفاته المرفوعة. */
    protected function carouselInput(): array
    {
        $carousel = $this->all()['carousel'] ?? [];

        return is_array($carousel) ? $carousel : [];
    }

    /**
     * حملة بلا جمهور لا تُحفظ.
     *
     * كانت تُقبل ثم تقف صامتة إلى الأبد: لا سجلّات تُنشأ فلا تتحوّل إلى
     * ongoing، والعميل ينتظر ولا يعرف. رُصد في الإنتاج على منشأة أنشأت سبع
     * حملات على مجموعة فارغة.
     *
     * والسؤال يُطرح على الخدمة نفسها التي يسألها المُرسِل، فلا يقبل التحقّق
     * ما سيجده المُرسِل فارغاً.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            // قناة أقفلتها الباقة: لا معنى لفحص الجمهور بعدها.
            $refusal = \App\Services\Subscription\CampaignPlanChannel::refusal($this->organizationId(), $this->campaignChannel());

            if ($refusal !== null) {
                $validator->errors()->forget('channel');
                $validator->errors()->add('channel', $refusal);

                return;
            }

            if ($this->targetsLumora()) {
                $this->validateLumoraAudience($validator);

                return;
            }

            if ($this->targetsSelectedContacts()) {
                $this->validateSelectedContacts($validator);

                return;
            }

            if ($validator->errors()->has('contacts') || !$this->filled('contacts')) {
                return;
            }

            $organizationId = $this->organizationId();

            if ($organizationId <= 0) {
                return;
            }

            $selection = $this->input('contacts');

            if ($selection === 'all') {
                $groupId = 0;
            } else {
                $group = ContactGroup::where('uuid', $selection)
                    ->where('organization_id', $organizationId)
                    ->whereNull('deleted_at')
                    ->first(['id']);

                if (!$group) {
                    $validator->errors()->add('contacts', __('The selected contact group is no longer available.'));

                    return;
                }

                $groupId = $group->id;
            }

            $channel = $this->campaignChannel();

            if (CampaignAudienceService::isEmpty($organizationId, $groupId, $channel)) {
                if ($channel === \App\Services\Messaging\Channel::EMAIL) {
                    $validator->errors()->add('contacts', __('None of these contacts has an email address.'));

                    return;
                }

                $validator->errors()->add(
                    'contacts',
                    $selection === 'all'
                        ? __('There are no contacts to send this campaign to.')
                        : $this->emptyGroupMessage($organizationId, $groupId, $channel)
                );

                return;
            }

            $this->validateMonthlyMessages(
                $validator,
                'contacts',
                $organizationId,
                $channel,
                fn () => CampaignAudienceService::count($organizationId, $groupId, $channel)
            );
        });
    }

    /**
     * حملةٌ أكبر من المتبقّي من رسائل الشهر تُرفض وهي تُنشأ، برسالة تقول العدد
     * (CampaignMessageLimit). موعدٌ في شهر قادم يُقاس بحدّ الشهر كاملاً.
     */
    private function validateMonthlyMessages($validator, string $key, int $organizationId, string $channel, \Closure $recipients): void
    {
        // خطأٌ آخر أولاً: لا عدّ رسائل لطلبٍ سيُرفض على أيّ حال.
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $refusal = \App\Services\Subscription\CampaignMessageLimit::creationRefusal(
            $organizationId,
            $channel,
            $recipients,
            $this->scheduledAt($organizationId)
        );

        if ($refusal !== null) {
            $validator->errors()->add($key, $refusal);
        }
    }

    /** موعد الإرسال بتوقيت UTC كما يحسبه CampaignService::store، أو null = الآن. */
    private function scheduledAt(int $organizationId): ?\Carbon\CarbonInterface
    {
        if ($this->boolean('skip_schedule') || !$this->filled('time')) {
            return null;
        }

        try {
            return \Carbon\Carbon::parse((string) $this->input('time'), \App\Support\OrganizationTimezone::for($organizationId))->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * المختارون: من المنشأة نفسها، ويصل الحملةَ واحدٌ منهم على الأقلّ — بالسؤال
     * نفسه الذي يسأله المُرسِل.
     */
    private function validateSelectedContacts($validator): void
    {
        foreach (array_keys($validator->errors()->messages()) as $key) {
            if ($key === 'contact_uuids' || str_starts_with($key, 'contact_uuids.')) {
                return;
            }
        }

        $organizationId = $this->organizationId();

        if ($organizationId <= 0) {
            return;
        }

        $contactIds = CampaignAudienceService::contactIdsForUuids($organizationId, (array) $this->input('contact_uuids'));

        if ($contactIds === []) {
            $validator->errors()->add('contact_uuids', __('The selected contacts are no longer available.'));

            return;
        }

        $channel = $this->campaignChannel();

        if (!CampaignAudienceService::isEmpty($organizationId, null, $channel, $contactIds)) {
            $this->validateMonthlyMessages(
                $validator,
                'contact_uuids',
                $organizationId,
                $channel,
                fn () => CampaignAudienceService::count($organizationId, null, $channel, $contactIds)
            );

            return;
        }

        if ($channel === \App\Services\Messaging\Channel::EMAIL) {
            $validator->errors()->add('contact_uuids', __('None of these contacts has an email address.'));

            return;
        }

        $exclusions = CampaignAudienceService::exclusions($organizationId, 0, $channel, $contactIds);

        $validator->errors()->add(
            'contact_uuids',
            __('None of the selected contacts can receive this campaign') . $this->exclusionReasons($exclusions)
        );
    }

    /**
     * «عملاء لامورا» من نموذج الويب: جهات محددة تُحسب من مرشّحات. تطبيق
     * الجوال لا يرسلها، فلا تُقبل منه.
     */
    public function targetsLumora(): bool
    {
        return $this->targetsSelectedContacts()
            && $this->filled('lumora_audience')
            && !$this instanceof MobileStoreCampaign;
    }

    private function validateLumoraAudience($validator): void
    {
        if ($validator->errors()->has('lumora_audience')) {
            return;
        }

        if ($this->campaignChannel() !== \App\Services\Messaging\Channel::WHATSAPP) {
            $validator->errors()->add('lumora_audience', __('Lumora customers can receive WhatsApp campaigns only.'));

            return;
        }

        $connection = \App\Services\Lumora\LumoraAudience::connection($this->organizationId());
        if ($connection === null) {
            $validator->errors()->add('lumora_audience', __('Lumora customers are not available for this organization.'));

            return;
        }

        try {
            $filters = \App\Services\Lumora\LumoraAudience::filters($connection, $this->input('lumora_audience'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $validator->errors()->add('lumora_audience', $e->validator->errors()->first('lumora_audience'));

            return;
        }

        // كـ«جهات محددة»: من يصله فعلاً، وحد الرسائل الشهري، قبل إنشاء أي جهة.
        $organizationId = $this->organizationId();
        $channel = \App\Services\Messaging\Channel::WHATSAPP;
        $plan = app(\App\Services\Lumora\LumoraAudience::class)->plan($connection, $filters);
        $existing = array_values($plan['existing']);
        $reach = ($existing === [] ? 0 : CampaignAudienceService::count($organizationId, null, $channel, $existing)) + count($plan['create']);

        if ($reach === 0) {
            $validator->errors()->add('lumora_audience', match (true) {
                $plan['matched'] === 0 => __('No Lumora customer matches these filters.'),
                $plan['over_limit'] > 0 => __('No Lumora customer can receive this campaign: the contacts limit of the plan is full.'),
                default => __('No Lumora customer can receive this campaign: their contacts were deleted, opted out of marketing, or are on another channel.'),
            });

            return;
        }

        $this->validateMonthlyMessages($validator, 'lumora_audience', $organizationId, $channel, fn () => $reach);
    }

    /** وضع «جهات اتصال محددة»؟ بلا audience = مجموعة كما كان. */
    protected function targetsSelectedContacts(): bool
    {
        return $this->input('audience') === Campaign::AUDIENCE_CONTACTS;
    }

    public static function maxSelectedContacts(): int
    {
        return max(1, (int) config('campaigns.max_selected_contacts', 5000));
    }

    /** @param array{members: int, opted_out: int, other_channel: int} $exclusions */
    private function exclusionReasons(array $exclusions): string
    {
        $reasons = array_filter([
            $exclusions['opted_out'] > 0 ? __('Opted out of marketing: :count', ['count' => $exclusions['opted_out']]) : null,
            $exclusions['other_channel'] > 0 ? __('On another channel: :count', ['count' => $exclusions['other_channel']]) : null,
        ]);

        return $reasons === [] ? '' : ' — ' . implode(' · ', $reasons);
    }

    /**
     * مجموعة تعرض جهات اتصال وترفضها الحملة: كانت الرسالة «لا جهات اتصال»
     * والتاجر يرى اثنتين، فلا يعرف السبب. السبب هنا بالعدد.
     */
    private function emptyGroupMessage(int $organizationId, int $groupId, string $channel): string
    {
        $exclusions = CampaignAudienceService::exclusions($organizationId, $groupId, $channel);

        if ($exclusions['members'] === 0) {
            return __('The selected group has no contacts to send to.');
        }

        return __('No contact in this group can receive this campaign') . $this->exclusionReasons($exclusions);
    }

    /** القناة المطلوبة؛ بلا قناة = واتساب (الويب القديم وتطبيق الجوال). */
    protected function campaignChannel(): string
    {
        return \App\Services\Messaging\CampaignChannels::normalize($this->input('channel'))
            ?? \App\Services\Messaging\Channel::DEFAULT;
    }

    /**
     * رسالة القناة غير واتساب: من قالب محفوظ (channel_template)، أو تُكتب
     * مباشرة. لكل قناة شكلها: تيليجرام نصّ ومرفق (والتعليق تحت المرفق
     * 1024 حرفاً لا 4096)، والبريد موضوع ومتن بلا مرفقات.
     *
     * @return array<string, mixed>
     */
    protected function messageRules(string $channel): array
    {
        $fromTemplate = $this->filled('channel_template');

        $rules = [
            'channel_template' => ['nullable', 'string', 'max:64'],
        ];

        if ($channel === \App\Services\Messaging\Channel::EMAIL) {
            return $rules + [
                'subject' => [$fromTemplate ? 'nullable' : 'required', 'string', 'max:' . \App\Services\Messaging\CampaignChannels::EMAIL_SUBJECT_MAX, 'not_regex:/[\x00-\x1F\x7F]/'],
                'message_text' => [$fromTemplate ? 'nullable' : 'required', 'string', 'max:' . \App\Services\Messaging\CampaignChannels::EMAIL_TEXT_MAX],
                'message_media' => ['prohibited'],
            ];
        }

        $withMedia = $this->hasFile('message_media');

        return $rules + [
            'message_text' => [
                $fromTemplate ? 'nullable' : 'required',
                'string',
                'max:' . \App\Services\Messaging\CampaignChannels::textLimit($channel, $withMedia),
            ],
            'message_media' => ['nullable', 'file', function ($attribute, $file, $fail) {
                $extension = strtolower((string) $file->getClientOriginalExtension());

                if (in_array($extension, \App\Services\Messaging\CampaignChannels::BLOCKED_ATTACHMENT_EXTENSIONS, true)) {
                    $fail(__('This file type cannot be sent as an attachment.'));
                }
            }],
        ];
    }

    /**
     * منشأة الحملة. الويب يقرؤها من الجلسة، وتطبيق الجوال يتجاوزها
     * (MobileStoreCampaign) لأن مسارات الـ API بلا جلسة.
     */
    /**
     * فهرس زرّ «طلب الموقع» في قالب الحملة، أو null إن لم يكن فيه.
     *
     * بحسب أزرار القالب كما عند Meta — وهو ترتيب أزرار النموذج نفسه، فالنموذج
     * يبنيها منها.
     */
    private function locationButtonIndex(): ?int
    {
        $uuid = $this->input('template');
        $organizationId = $this->organizationId();

        if (!is_string($uuid) || $uuid === '' || $organizationId <= 0) {
            return null;
        }

        $template = \App\Models\Template::where('uuid', $uuid)
            ->where('organization_id', $organizationId)
            ->whereNotNull('location_request')
            ->first(['metadata', 'location_request']);

        $config = $template ? \App\Services\LocationRequest\TemplateLocationButton::decode($template->location_request) : null;

        return $config ? \App\Services\LocationRequest\TemplateLocationButton::buttonIndex($template->metadata, $config['text']) : null;
    }

    protected function organizationId(): int
    {
        return (int) session()->get('current_organization');
    }

    public function messages()
    {
        $channelMessages = [
            'channel.in' => __('This channel is not available for campaigns.'),
            'message_text.max' => $this->campaignChannel() === \App\Services\Messaging\Channel::TELEGRAM && $this->hasFile('message_media')
                ? __('With an attachment Telegram allows up to :max characters.', ['max' => \App\Services\Messaging\CampaignChannels::TELEGRAM_CAPTION_MAX])
                : __('The message may not be longer than :max characters.', ['max' => \App\Services\Messaging\CampaignChannels::textLimit($this->campaignChannel())]),
            'subject.not_regex' => __('The subject must be on one line.'),
            'message_media.prohibited' => __('Email campaigns cannot carry attachments. Link the file in the message instead.'),
        ];

        $carouselMessages = is_array($this->input('carousel'))
            ? CarouselSendRules::messages($this->carouselInput())
            : [];

        return $carouselMessages + $channelMessages + [
            'name.required' => __('The name field is required.'),
            'template.required' => __('The template field is required.'),
            'contacts.required' => __('The contacts field is required.'),
            'audience.in' => __('Choose who receives the campaign.'),
            'contact_uuids.required' => __('Select at least one contact.'),
            'contact_uuids.array' => __('Select at least one contact.'),
            'contact_uuids.max' => __('You can select up to :max contacts. Send to a group for a larger audience.', ['max' => self::maxSelectedContacts()]),
            // رسائل مترجَمة لا نصوصاً إنجليزية ثابتة: العميلة رأت
            // «This field is required.» وسط واجهة عربية ففهمتها «الصورة غير
            // موجودة». والرسالة الآن تُسمّي المطلوب وتقول كيف يُنفَّذ.
            'header.parameters.0.value.required' => $this->headerRequiredMessage(),
            'header.parameters.0.value.max' => __('The value must not exceed :max characters.'),
            'header.parameters.0.value.image' => __('The value must be an image (PNG or JPG) and should not exceed 5MB.'),
            'header.parameters.0.value.video' => __('The value must be a video (MP4) and should not exceed 16MB.'),
            'body.parameters.0.value.required' => __('This field is required.'),
            'body.parameters.0.value.max' => __('The value must not exceed :max characters.'),
            'buttons.*.parameters.*.value.required' => __('This field is required.'),
            'buttons.*.parameters.*.value.max' => __('The value must not exceed :max characters.'),
            'buttons.*.parameters.*.value.url' => __('This value is not a valid url'),
            'header.parameters.*.value.in' => __('The selected contact field is no longer available.'),
            'body.parameters.*.value.in' => __('The selected contact field is no longer available.'),
            'buttons.*.parameters.*.value.in' => __('The selected contact field is no longer available.'),
            // متغيّر ديناميكي بلا اختيار بعد الموضع الأول (الأول له رسالته أعلاه).
            'header.parameters.*.value.required' => __('This field is required.'),
            'body.parameters.*.value.required' => __('This field is required.'),
            // Add other custom messages as needed
        ];
    }

    /**
     * رسالة الترويسة الفارغة، بحسب نوعها.
     *
     * «هذا الحقل مطلوب» لا تدلّ على شيء في نموذج فيه حقول كثيرة — ولا تقول
     * إن أمام العميل طريقين: الرفع أو ملف استُخدم سابقاً.
     */
    private function headerRequiredMessage(): string
    {
        return match ($this->input('header.format')) {
            'IMAGE' => __('Choose a header image: upload a new one or pick a previously used file.'),
            'VIDEO' => __('Choose a header video: upload a new one or pick a previously used file.'),
            'DOCUMENT' => __('Choose a header document: upload a new one or pick a previously used file.'),
            default => __('This field is required.'),
        };
    }
}
