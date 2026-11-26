<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * إنشاء حملة من تطبيق الجوال — قواعد الويب نفسها.
 *
 * يرث StoreCampaign كي لا تتفرّق القواعد: كل إصلاح في تحقّق الحملة (ترويسة
 * الفيديو، الجمهور الفارغ، الملف السابق، رسالة تيليجرام والبريد) يصل التطبيق
 * تلقائياً. الفروق: المنشأة من التوكن لا من الجلسة، وشكل الخطأ هو شكل نقاط
 * التطبيق (400)، وحقول القالب نصوصٌ يتحقّق منها كما يرسلها التطبيق.
 */
class MobileStoreCampaign extends StoreCampaign
{
    /**
     * التطبيق يرسل multipart حين يرفع ملف الترويسة، وفيه تصل القيم نصوصاً:
     * «false» نصّاً صحيحةٌ في PHP، فكانت كل حملة مجدولة تُرسل فوراً.
     * وقالبٌ بلا ترويسة يصل بلا مفتاح header، والخدمة تقرأ header['format'].
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $header = $this->input('header');

        $this->merge([
            'skip_schedule' => $this->boolean('skip_schedule'),
            'header' => is_array($header) ? $header + ['format' => null, 'parameters' => []] : ['format' => null, 'parameters' => []],
            'body' => is_array($this->input('body')) ? $this->input('body') : ['parameters' => []],
            'footer' => is_array($this->input('footer')) ? $this->input('footer') : ['text' => null],
            'buttons' => is_array($this->input('buttons')) ? $this->input('buttons') : [],
        ]);
    }

    /** قواعد الويب، ووقت الجدولة يُقرأ تاريخاً بتوقيت المنشأة. */
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['name'] = array_merge((array) $rules['name'], ['string', 'max:128']);
        // القالب لواتساب وحدها؛ تيليجرام والبريد برسالة حرّة (messageRules).
        if ($this->campaignChannel() === \App\Services\Messaging\Channel::WHATSAPP) {
            $rules['template'] = 'required|string';
        }
        // «جهات اتصال محددة» تُرسل contact_uuids بدل المجموعة.
        if (!$this->targetsSelectedContacts()) {
            $rules['contacts'] = 'required|string';
        }

        if (!$this->boolean('skip_schedule')) {
            $rules['time'] = 'required|date_format:Y-m-d H:i';
        }

        return $rules;
    }

    protected function organizationId(): int
    {
        return (int) ($this->user()?->current_mobile_organization_id ?? 0);
    }

    /** قناة الحملة كما يقرؤها التحقّق — يسأل عنها المتحكّم أيضاً (فحص الدوّار لواتساب). */
    public function campaignChannel(): string
    {
        return parent::campaignChannel();
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'statusCode' => 400,
            'success' => false,
            'message' => __('The provided data is invalid.'),
            'errors' => $validator->errors()->toArray(),
        ], 400));
    }
}
