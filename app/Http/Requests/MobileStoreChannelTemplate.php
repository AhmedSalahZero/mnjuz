<?php

namespace App\Http\Requests;

use App\Services\Messaging\Channel;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * قالب محفوظ من تطبيق الجوال — قواعد الويب نفسها (StoreChannelTemplate).
 *
 * الفروق: المنشأة من التوكن لا من الجلسة، وشكل الخطأ شكل نقاط التطبيق
 * (400)، وحماية واحدة لا يحتاجها الويب: الويب يرسل تصميم البريد دائماً،
 * والتطبيق قد يرسل نصّاً فقط. قالب بريد بعناصر (صور، أزرار) لا يُستبدل
 * تصميمه بنصّ، وإلا ضاعت العناصر.
 */
class MobileStoreChannelTemplate extends StoreChannelTemplate
{
    protected function organizationId(): int
    {
        return (int) ($this->user()?->current_mobile_organization_id ?? 0);
    }

    /**
     * التطبيق يرسل multipart مع مرفق تيليجرام، وفيه تصل القيم نصوصاً:
     * «true»/«false» نصّاً يرفضها قانون boolean. كـ skip_schedule في
     * MobileStoreCampaign.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('remove_media')) {
            $this->merge(['remove_media' => $this->boolean('remove_media')]);
        }
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        parent::withValidator($validator);

        if ($this->route('channel') !== Channel::EMAIL || is_array($this->input('design'))) {
            return;
        }

        $validator->after(function (\Illuminate\Validation\Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $blocks = $this->currentTemplate()?->design['blocks'] ?? null;

            if (is_array($blocks) && $blocks !== [] && !self::isSingleTextBlock($blocks)) {
                $validator->errors()->add('design', __('This email is built with elements such as images and buttons. Send its design to edit it, or edit it on the web.'));
            }
        });
    }

    /** تصميم من عنصر نصّ واحد: تعديله بالنصّ لا يُضيّع شيئاً. */
    public static function isSingleTextBlock(array $blocks): bool
    {
        return count($blocks) === 1 && ($blocks[0]['type'] ?? null) === 'text';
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
